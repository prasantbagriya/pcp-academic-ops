<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Enums\PublicationStage;
use App\Models\Faculty;
use App\Models\NotificationLog;
use App\Models\User;
use App\Support\DurationFormatter;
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
        $durationText = DurationFormatter::formatMinutes($totalMinutes);
        $dateObj = \Carbon\Carbon::canBeCreatedFromFormat($scheduleDate, 'Y-m-d')
            ? \Carbon\Carbon::createFromFormat('Y-m-d', $scheduleDate, 'Asia/Kolkata')
            : null;
        $dayNum = $dateObj?->dayOfWeekIso;
        $shortDay = $dateObj?->format('D');
        $dayTag = $dayNum !== null && $shortDay ? "Day {$dayNum} ({$shortDay})" : $scheduleDate;
        $tomorrowIst = now('Asia/Kolkata')->addDay()->toDateString();
        $isNextDayFinal = $scheduleDate === $tomorrowIst;
        $teacherNote = TeacherReportPdfService::SCHEDULE_CHANGE_NOTE;

        $stageText = match ($stage) {
            PublicationStage::TARGET_5PM => 'Scheduled Wing Publish',
            PublicationStage::FINAL_10PM => 'Updated Schedule Publish',
            PublicationStage::MORNING_EMERGENCY => 'Urgent Schedule Update',
            PublicationStage::SCHEDULED_RELEASE => 'Scheduled Timetable Release',
            PublicationStage::MANUAL_UPDATE => 'Schedule Update',
            PublicationStage::DRAFT => 'Draft Update',
        };

        $planLabel = $isNextDayFinal ? 'Next Day Final Plan' : $stageText;
        $reason = "{$planLabel} published for {$scheduleDate} · {$dayTag}";
        $diffChanges = $changes !== [] ? $changes : [
            ['field' => 'Release Stage', 'old' => 'Draft / Previous', 'new' => $planLabel],
            ['field' => 'Day (1–7)', 'old' => '—', 'new' => $dayTag],
            ['field' => 'Scheduled Load', 'old' => '—', 'new' => "{$taskCount} tasks ({$durationText})"],
        ];

        $previewLines = [];
        foreach ($diffChanges as $dc) {
            if (($dc['field'] ?? '') === 'Plan (Time | Task | Room | Day)') {
                $previewLines[] = (string) ($dc['new'] ?? '');
            }
        }
        $previewSummary = $previewLines !== [] ? ' | '.implode(' ; ', array_slice($previewLines, 0, 4)) : '';

        $title = $isNextDayFinal
            ? "Next Day Final Plan ({$scheduleDate} · {$dayTag})"
            : "Schedule Published ({$scheduleDate} · {$dayTag})";
        $body = "{$planLabel}: {$faculty->faculty_code}, {$scheduleDate} [{$dayTag}] — {$taskCount} tasks ({$durationText}){$previewSummary}. {$teacherNote}";

        $payload = $this->buildPayload(
            scheduleDate: $scheduleDate,
            eventLabel: $isNextDayFinal ? 'Next Day Final Plan' : 'Schedule Published',
            reason: $reason,
            changes: $diffChanges,
            actor: $actor,
            facultyCode: $faculty->faculty_code,
            targetUrl: "/teacher?date={$scheduleDate}",
            extra: [
                'stage' => $stage->value,
                'day_num' => $dayNum,
                'day_label' => $shortDay,
                'is_next_day_final_plan' => $isNextDayFinal,
                'teacher_note' => $teacherNote,
                'task_count' => $taskCount,
                'total_minutes' => $totalMinutes,
            ],
        );

        $webPushRes = $this->dispatchWebOrFcmLog(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $scheduleDate,
            eventType: 'SCHEDULE_UPDATED',
            title: $title,
            body: $body,
            payload: $payload,
        );
        $webPushCount = $webPushRes['logged'];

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
        bool $sync = false,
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

        $dispatchRes = $this->dispatchWebOrFcmLog(
            faculty: $faculty,
            targetUser: $resolvedUser,
            scheduleDate: $scheduleDate,
            eventType: $eventType,
            title: $title,
            body: $body,
            payload: $payload,
            sync: $sync,
        );

        return [
            'web_push_logged' => $dispatchRes['logged'],
            'delivery_status' => $dispatchRes['delivery_status'],
            'delivery_error' => $dispatchRes['delivery_error'],
        ];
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
    /**
     * @param  array<string, mixed>  $payload
     * @return array{logged: int, delivery_status: string, delivery_error: ?string}
     */
    private function dispatchWebOrFcmLog(
        ?Faculty $faculty,
        ?User $targetUser,
        string $scheduleDate,
        string $eventType,
        string $title,
        string $body,
        array $payload,
        bool $sync = false,
    ): array {
        $resolvedTarget = $targetUser ?? $faculty?->user;
        if ($resolvedTarget !== null && ! $resolvedTarget->is_active) {
            return ['logged' => 0, 'delivery_status' => 'SKIPPED', 'delivery_error' => null];
        }

        $status = 'IN_APP_READY';
        $errorMsg = null;
        $recipient = $faculty?->faculty_code
            ? "Faculty {$faculty->faculty_code}"
            : ($faculty?->email ?? 'In-App Audit Feed');

        if ($resolvedTarget !== null) {
            $resolvedTarget->loadMissing('pushSubscriptions');
            $subCount = $resolvedTarget->pushSubscriptions->count();
            $recipient = $subCount > 0
                ? "{$subCount} subscribed device(s)"
                : ($resolvedTarget->email ?? "user:{$resolvedTarget->id}");
        }

        $log = NotificationLog::query()->create([
            'user_id' => $resolvedTarget?->id ?? $faculty?->user_id,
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

        $deliveryStatus = $status;
        $deliveryError = null;

        if ($resolvedTarget !== null) {
            $sendFcm = function () use ($log, $resolvedTarget, $title, $body, $eventType, $payload, &$deliveryStatus, &$deliveryError): void {
                $fcmResult = $this->fcmService->sendToUser($resolvedTarget, $title, $body, $eventType, $payload);
                $deliveryStatus = $fcmResult['status'];
                $deliveryError = $fcmResult['error'];
                $log->update([
                    'status' => $fcmResult['status'],
                    'error_message' => $fcmResult['error'],
                ]);
            };

            if ($sync || app()->runningUnitTests()) {
                $sendFcm();
            } else {
                dispatch($sendFcm)->afterResponse();
                $deliveryStatus = 'QUEUED';
            }
        }

        return ['logged' => 1, 'delivery_status' => $deliveryStatus, 'delivery_error' => $deliveryError];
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
        $whatsappEndpoint = config('services.whatsapp.api_url');
        $whatsappToken = config('services.whatsapp.token');
        $hasGateway = is_string($whatsappEndpoint) && $whatsappEndpoint !== '' && is_string($whatsappToken) && $whatsappToken !== '';

        $log = NotificationLog::query()->create([
            'user_id' => $faculty->user_id,
            'faculty_id' => $faculty->id,
            'channel' => NotificationChannel::WHATSAPP->value,
            'event_type' => $eventType,
            'schedule_date' => $scheduleDate,
            'recipient' => $faculty->phone,
            'title' => $title,
            'body' => $body,
            'payload' => $payload,
            'status' => $hasGateway ? 'QUEUED_WHATSAPP' : $waStatus,
            'error_message' => null,
            'sent_at' => now(),
        ]);

        if ($hasGateway) {
            $phone = $this->normalizeWhatsAppRecipient((string) $faculty->phone);
            $sendWa = function () use ($log, $whatsappEndpoint, $whatsappToken, $phone, $title, $body): void {
                $waStatusNext = 'SENT';
                $waError = null;
                try {
                    $response = Http::withToken($whatsappToken)
                        ->timeout(5)
                        ->post($whatsappEndpoint, [
                            'messaging_product' => 'whatsapp',
                            'to' => $phone,
                            'type' => 'text',
                            'text' => ['body' => "{$title}\n{$body}"],
                        ]);

                    if (! $response->successful()) {
                        $waStatusNext = 'FAILED';
                        $waError = 'HTTP '.$response->status();
                    }
                } catch (\Throwable $e) {
                    $waStatusNext = 'FAILED';
                    $waError = $e->getMessage();
                }

                $log->update([
                    'status' => $waStatusNext,
                    'error_message' => $waError,
                ]);
            };

            if (app()->runningUnitTests()) {
                $sendWa();
            } else {
                dispatch($sendWa)->afterResponse();
            }
        }

        return 1;
    }

    private function normalizeWhatsAppRecipient(string $rawPhone): string
    {
        $digits = preg_replace('/\D+/', '', trim($rawPhone)) ?? '';
        if (strlen($digits) === 10 && preg_match('/^[6-9]/', $digits) === 1) {
            return '91'.$digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '91'.substr($digits, 1);
        }

        return $digits !== '' ? $digits : trim($rawPhone);
    }
}
