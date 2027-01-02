<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Enums\UserRole;
use App\Models\CustomPushBroadcast;
use App\Models\NotificationLog;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CustomBroadcastService
{
    /**
     * Strictly whitelisted real app routes that push notifications can open on tap.
     * `AUTO` resolves per recipient to their own authorized home portal.
     */
    public const ALLOWED_TARGET_URLS = [
        'AUTO',
        '/',
        '/teacher',
        '/qa',
        '/ocs',
        '/floor',
        '/notices',
        '/calendar',
        '/reports',
        '/governance',
        '/resolutions',
        '/profile',
        '/ca',
    ];

    /**
     * Required permission modules for each non-AUTO tap route.
     *
     * @var array<string, list<string>>
     */
    private const ROUTE_PERMISSIONS = [
        '/teacher' => ['teacher_portal'],
        '/qa' => ['qa_paper_manager'],
        '/ocs' => ['ocs_scheduler'],
        '/floor' => ['floor_manager', 'building_incharge'],
        '/notices' => ['notices_self', 'notices_dispatch'],
        '/calendar' => ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'user_access_management', 'teacher_portal', 'floor_manager', 'building_incharge', 'ca_payroll_approval'],
        '/reports' => ['reports_self', 'reports_all_faculty', 'floor_manager', 'building_incharge'],
        '/governance' => ['ocs_scheduler', 'faculty_dpr', 'building_incharge', 'reports_all_faculty', 'resolutions_approval', 'user_access_management'],
        '/resolutions' => ['resolutions_self', 'resolutions_approval'],
        '/ca' => ['ca_payroll_approval', 'reports_all_faculty', 'user_access_management'],
    ];

    public function __construct(
        private readonly FcmNotificationService $fcmService,
    ) {}

    public function resolveTargetUrlForUser(string $requestedUrl, User $recipient): string
    {
        $url = strtoupper(trim($requestedUrl)) === 'AUTO' ? 'AUTO' : trim($requestedUrl);
        if (! in_array($url, self::ALLOWED_TARGET_URLS, true)) {
            $url = 'AUTO';
        }

        if ($url !== 'AUTO' && $url !== '/' && $url !== '/profile') {
            $perms = self::ROUTE_PERMISSIONS[$url] ?? [];
            if ($perms === [] || $recipient->isSuperAdmin() || $recipient->hasPermission(...$perms)) {
                return $url;
            }
            // Fall through to recipient's own authorized home portal so tap never lands on a blocked page
        } elseif ($url === '/' || $url === '/profile') {
            return $url;
        }

        $role = $recipient->role instanceof UserRole
            ? $recipient->role->value
            : strtoupper((string) $recipient->role);

        return match ($role) {
            UserRole::TEACHER->value => '/teacher',
            UserRole::QA_MANAGER->value => '/qa',
            UserRole::FLOOR_INCHARGE->value, UserRole::BUILDING_INCHARGE->value => '/floor',
            UserRole::SCHEDULER->value, UserRole::ACADEMIC_HEAD->value => '/ocs',
            UserRole::CA_ACCOUNTS->value => '/ca',
            UserRole::ADMIN_HEAD->value => '/governance',
            default => '/',
        };
    }

    /**
     * Resolve active target recipients respecting strict wing isolation (`campus_id`).
     *
     * @return Collection<int, User>
     */
    public function resolveRecipients(CustomPushBroadcast $broadcast): Collection
    {
        $campusId = $broadcast->campus_id !== null ? (int) $broadcast->campus_id : null;
        $mode = strtoupper((string) $broadcast->target_mode);
        $roles = array_values(array_filter(array_map('strval', is_array($broadcast->target_roles) ? $broadcast->target_roles : [])));
        $userIds = array_values(array_filter(array_map('intval', is_array($broadcast->target_user_ids) ? $broadcast->target_user_ids : [])));

        $query = User::query()
            ->with(['faculty:id,user_id,faculty_code,home_campus_id', 'pushSubscriptions'])
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value)
            ->where('is_active', true);

        if ($campusId !== null && $campusId > 0) {
            $query->where(function ($wq) use ($campusId): void {
                $wq->where('campus_id', $campusId)
                    ->orWhereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $campusId));
            });
        }

        if ($mode === 'ROLES' && $roles !== []) {
            $query->whereIn('role', $roles);
        } elseif ($mode === 'SELECTED_USERS') {
            if ($userIds === []) {
                return collect();
            }
            $query->whereIn('id', $userIds);
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Live Firebase HTTP v1 + Web Push device readiness summary (optionally scoped to one wing).
     *
     * @return array<string, mixed>
     */
    public function firebaseHealth(?int $campusId = null): array
    {
        $hasSubs = Schema::hasTable('push_subscriptions');
        $subsQuery = $hasSubs
            ? PushSubscription::query()
                ->whereHas('user', function ($uq) use ($campusId): void {
                    $uq->where('is_active', true);
                    if ($campusId !== null && $campusId > 0) {
                        $uq->where(function ($wq) use ($campusId): void {
                            $wq->where('campus_id', $campusId)
                                ->orWhereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $campusId));
                        });
                    }
                })
            : null;

        $totalDevices = $subsQuery ? (clone $subsQuery)->count() : 0;
        $fcmDevices = $subsQuery ? (clone $subsQuery)->where('content_encoding', 'fcm')->count() : 0;
        $webPushDevices = max(0, $totalDevices - $fcmDevices);
        $uniqueUsers = $subsQuery ? (clone $subsQuery)->distinct('user_id')->count('user_id') : 0;

        return [
            'is_fcm_configured' => $this->fcmService->isFcmConfigured(),
            'project_id' => (string) config('services.firebase.project_id', ''),
            'total_active_devices' => $totalDevices,
            'fcm_devices' => $fcmDevices,
            'web_push_devices' => $webPushDevices,
            'users_with_push' => $uniqueUsers,
        ];
    }

    /**
     * Dispatch a custom broadcast via Firebase HTTP v1 + Web Push + immutable In-App NotificationLog.
     */
    public function dispatchBroadcast(CustomPushBroadcast $broadcast): CustomPushBroadcast
    {
        $recipients = $this->resolveRecipients($broadcast);
        $actor = $broadcast->createdBy;
        $nowIst = now('Asia/Kolkata');
        $scheduleDate = $nowIst->toDateString();
        $fcmConfigured = $this->fcmService->isFcmConfigured();
        $eventType = 'CUSTOM_BROADCAST_'.strtoupper((string) ($broadcast->category ?: 'ANNOUNCEMENT'));
        $requestedTargetUrl = trim((string) ($broadcast->target_url ?: 'AUTO'));
        if (! in_array($requestedTargetUrl, self::ALLOWED_TARGET_URLS, true)) {
            $requestedTargetUrl = 'AUTO';
        }

        $attempted = 0;
        $delivered = 0;
        $inAppLogged = 0;
        $errors = [];

        foreach ($recipients as $recipient) {
            $recipientTargetUrl = $this->resolveTargetUrlForUser($requestedTargetUrl, $recipient);
            try {
                $pushRes = $this->fcmService->sendToUser(
                    user: $recipient,
                    title: $broadcast->title,
                    body: $broadcast->body,
                    eventType: $eventType,
                    payload: [
                        'broadcast_id' => $broadcast->id,
                        'category' => $broadcast->category,
                        'url' => $recipientTargetUrl,
                        'actor_name' => $actor?->name ?? 'Academy Head',
                        'reason' => $broadcast->body,
                    ],
                );
                $attempted += (int) ($pushRes['attempted'] ?? 0);
                $delivered += (int) ($pushRes['delivered'] ?? 0);
                $status = (string) ($pushRes['status'] ?? 'IN_APP_READY');
                if (! empty($pushRes['error'])) {
                    $errors[] = "{$recipient->name}: {$pushRes['error']}";
                }

                NotificationLog::query()->create([
                    'user_id' => $recipient->id,
                    'faculty_id' => $recipient->faculty?->id,
                    'schedule_date' => $scheduleDate,
                    'channel' => NotificationChannel::WEB_PUSH,
                    'event_type' => $eventType,
                    'recipient' => (string) ($recipient->email ?: ($recipient->phone ?: $recipient->name)),
                    'title' => $broadcast->title,
                    'body' => $broadcast->body,
                    'payload' => [
                        'broadcast_id' => $broadcast->id,
                        'category' => $broadcast->category,
                        'url' => $recipientTargetUrl,
                        'actor_name' => $actor?->name ?? 'Academy Head',
                        'sent_at_ist' => $nowIst->format('d M Y, h:i A').' IST',
                    ],
                    'status' => $status,
                    'error_message' => ! empty($pushRes['error']) ? (string) $pushRes['error'] : null,
                    'sent_at' => now(),
                ]);
                $inAppLogged++;
            } catch (Throwable $e) {
                $errors[] = "{$recipient->name}: {$e->getMessage()}";
            }
        }

        $broadcast->update([
            'status' => 'SENT',
            'sent_at' => now(),
            'recipients_count' => $recipients->count(),
            'push_attempted_count' => $attempted,
            'push_delivered_count' => $delivered,
            'fcm_configured' => $fcmConfigured,
            'delivery_summary' => [
                'in_app_logged' => $inAppLogged,
                'push_attempted' => $attempted,
                'push_delivered' => $delivered,
                'errors_count' => count($errors),
                'errors_sample' => array_slice($errors, 0, 5),
                'sent_at_ist' => $nowIst->format('d M Y, h:i A').' IST',
            ],
        ]);

        return $broadcast->fresh(['campus:id,code,name', 'createdBy:id,name']);
    }
}
