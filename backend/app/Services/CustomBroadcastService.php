<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Models\CustomPushBroadcast;
use App\Models\NotificationLog;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CustomBroadcastService
{
    public function __construct(
        private readonly FcmNotificationService $fcmService,
    ) {}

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
        $targetUrl = trim((string) ($broadcast->target_url ?: '/teacher'));
        if (! str_starts_with($targetUrl, '/') || str_starts_with($targetUrl, '//')) {
            $targetUrl = '/teacher';
        }

        $attempted = 0;
        $delivered = 0;
        $inAppLogged = 0;
        $errors = [];

        foreach ($recipients as $recipient) {
            try {
                $pushRes = $this->fcmService->sendToUser(
                    user: $recipient,
                    title: $broadcast->title,
                    body: $broadcast->body,
                    eventType: $eventType,
                    payload: [
                        'broadcast_id' => $broadcast->id,
                        'category' => $broadcast->category,
                        'url' => $targetUrl,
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
                        'url' => $targetUrl,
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
