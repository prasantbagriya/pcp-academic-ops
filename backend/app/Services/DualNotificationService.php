<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Enums\PublicationStage;
use App\Models\Faculty;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;

final class DualNotificationService
{
    public function __construct(private readonly FcmNotificationService $fcmService) {}

    /**
     * Dispatch dual Teacher alert (Web/PWA Push + FCM + WhatsApp Business API)
     * and persist immutable delivery logs including reason & changed fields.
     *
     * @param  array<int, array{field: string, old: string, new: string}>  $changes
     * @return array{web_push_logged: int, whatsapp_logged: int}
     */
    public function sendScheduleUpdatedAlert(
        Faculty $faculty,
        string $scheduleDate,
        PublicationStage $stage,
        int $taskCount,
        int $totalMinutes,
        ?User $actor = null,
        array $changes = [],
    ): array {
        $hoursFormatted = number_format($totalMinutes / 60, 2);
        $stageText = match ($stage) {
            PublicationStage::TARGET_5PM => 'Evening Release (5:00 PM)',
            PublicationStage::FINAL_10PM => 'Final Cutoff Schedule (10:00 PM)',
            PublicationStage::MORNING_EMERGENCY => 'Urgent Schedule Update',
            PublicationStage::DRAFT => 'Draft Update',
        };

        $reason = "{$stageText} published for {$scheduleDate}";
        $diffChanges = $changes !== [] ? $changes : [
            ['field' => 'Release Stage', 'old' => 'Draft / Previous', 'new' => $stageText],
            ['field' => 'Scheduled Load', 'old' => '—', 'new' => "{$taskCount} tasks ({$hoursFormatted} hrs)"],
        ];

        $title = "Schedule Published ({$scheduleDate})";
        $body = "{$stageText}: {$faculty->faculty_code}, your schedule for {$scheduleDate} has been published ({$taskCount} tasks, {$hoursFormatted} hrs).";

        $payload = $this->buildPayload(
            scheduleDate: $scheduleDate,
            eventLabel: 'Schedule Published',
            reason: $reason,
            changes: $diffChanges,
            actor: $actor,
            facultyCode: $faculty->faculty_code,
            targetUrl: "/teacher?date={$scheduleDate}",
            extra: [
                'stage' => $stage->value,
                'task_count' => $taskCount,
                'total_minutes' => $totalMinutes,
            ],
        );

        $webPushCount = $this->dispatchWebOrFcmLog(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $scheduleDate,
            eventType: 'SCHEDULE_UPDATED',
            title: $title,
            body: $body,
            payload: $payload,
        );

        $whatsappCount = $this->dispatchWhatsAppLog(
            faculty: $faculty,
            scheduleDate: $scheduleDate,
            eventType: 'SCHEDULE_UPDATED',
            title: $title,
            body: $body,
            payload: $payload,
        );

        return [
            'web_push_logged' => $webPushCount,
            'whatsapp_logged' => $whatsappCount,
        ];
    }

    /**
     * Log & push any schedule/DPR/monitoring/EOD change with explicit WHY (reason) & WHAT CHANGED (old -> new).
     *
     * @param  array<int, array{field: string, old: string, new: string}>  $changes
     * @return array{web_push_logged: int}
     */
    public function notifyChange(
        ?Faculty $faculty,
        ?User $targetUser,
        string $scheduleDate,
        string $eventType,
        string $eventLabel,
        string $title,
        string $reason,
        array $changes = [],
        ?User $actor = null,
        string $targetUrl = '/teacher',
    ): array {
        $resolvedUser = $targetUser ?? $faculty?->user;
        $actorName = $actor?->name ?? 'System';

        $changeSnippets = array_map(
            fn (array $c): string => "{$c['field']}: {$c['old']} → {$c['new']}",
            array_slice($changes, 0, 3),
        );
        $diffText = $changeSnippets !== [] ? ' | '.implode(' ; ', $changeSnippets) : '';
        $body = "{$reason}{$diffText} (By: {$actorName})";

        $payload = $this->buildPayload(
            scheduleDate: $scheduleDate,
            eventLabel: $eventLabel,
            reason: $reason,
            changes: $changes,
            actor: $actor,
            facultyCode: $faculty?->faculty_code,
            targetUrl: $targetUrl,
        );

        $logged = $this->dispatchWebOrFcmLog(
            faculty: $faculty,
            targetUser: $resolvedUser,
            scheduleDate: $scheduleDate,
            eventType: $eventType,
            title: $title,
            body: $body,
            payload: $payload,
        );

        return ['web_push_logged' => $logged];
    }

    /**
     * @param  array<int, array{field: string, old: string, new: string}>  $changes
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function buildPayload(
        string $scheduleDate,
        string $eventLabel,
        string $reason,
        array $changes,
        ?User $actor,
        ?string $facultyCode,
        string $targetUrl,
        array $extra = [],
    ): array {
        return array_merge($extra, [
            'schedule_date' => $scheduleDate,
            'event_label' => $eventLabel,
            'reason' => $reason,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name ?? 'System',
            'actor_role' => $actor?->role?->label() ?? 'System',
            'faculty_code' => $facultyCode,
            'changes' => array_values($changes),
            'url' => $targetUrl,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchWebOrFcmLog(
        ?Faculty $faculty,
        ?User $targetUser,
        string $scheduleDate,
        string $eventType,
        string $title,
        string $body,
        array $payload,
    ): int {
        $resolvedTarget = $targetUser ?? $faculty?->user;
        if ($resolvedTarget !== null && ! $resolvedTarget->is_active) {
            return 0;
        }

        $status = 'IN_APP_READY';
        $errorMsg = null;
        $recipient = $faculty?->faculty_code
            ? "Faculty {$faculty->faculty_code}"
            : ($faculty?->email ?? 'In-App Audit Feed');

        if ($targetUser !== null) {
            $targetUser->loadMissing('pushSubscriptions');
            $subCount = $targetUser->pushSubscriptions->count();
            $recipient = $subCount > 0
                ? "{$subCount} subscribed device(s)"
                : ($targetUser->email ?? "user:{$targetUser->id}");

            $fcmResult = $this->fcmService->sendToUser($targetUser, $title, $body, $eventType, $payload);
            $status = $fcmResult['status'];
            $errorMsg = $fcmResult['error'];
        }

        NotificationLog::query()->create([
            'user_id' => $targetUser?->id ?? $faculty?->user_id,
            'faculty_id' => $faculty?->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => $eventType,
            'schedule_date' => $scheduleDate,
            'recipient' => $recipient,
            'title' => $title,
            'body' => $body,
            'payload' => $payload,
            'status' => $status,
            'error_message' => $errorMsg,
            'sent_at' => now(),
        ]);

        return 1;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchWhatsAppLog(
        Faculty $faculty,
        string $scheduleDate,
        string $eventType,
        string $title,
        string $body,
        array $payload,
    ): int {
        $faculty->loadMissing('user:id,is_active');
        if ($faculty->user !== null && ! $faculty->user->is_active) {
            return 0;
        }

        if ($faculty->phone === null || trim($faculty->phone) === '') {
            return 0;
        }

        $waStatus = 'SANDBOX_LOGGED';
        $waError = null;
        $whatsappEndpoint = config('services.whatsapp.api_url');
        $whatsappToken = config('services.whatsapp.token');

        if (is_string($whatsappEndpoint) && $whatsappEndpoint !== '' && is_string($whatsappToken) && $whatsappToken !== '') {
            try {
                $response = Http::withToken($whatsappToken)
                    ->timeout(5)
                    ->post($whatsappEndpoint, [
                        'messaging_product' => 'whatsapp',
                        'to' => $faculty->phone,
                        'type' => 'text',
                        'text' => ['body' => "{$title}\n{$body}"],
                    ]);

                $waStatus = $response->successful() ? 'SENT' : 'FAILED';
                if (! $response->successful()) {
                    $waError = 'HTTP '.$response->status();
                }
            } catch (\Throwable $e) {
                $waStatus = 'FAILED';
                $waError = $e->getMessage();
            }
        }

        NotificationLog::query()->create([
            'user_id' => $faculty->user_id,
            'faculty_id' => $faculty->id,
            'channel' => NotificationChannel::WHATSAPP->value,
            'event_type' => $eventType,
            'schedule_date' => $scheduleDate,
            'recipient' => $faculty->phone,
            'title' => $title,
            'body' => $body,
            'payload' => $payload,
            'status' => $waStatus,
            'error_message' => $waError,
            'sent_at' => now(),
        ]);

        return 1;
    }
}
