<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Enums\PublicationStage;
use App\Models\Faculty;
use App\Models\NotificationLog;
use Illuminate\Support\Facades\Http;

final class DualNotificationService
{
    /**
     * Dispatch dual Teacher alert (Web/PWA Push + WhatsApp Business API)
     * and persist immutable delivery logs for observability.
     *
     * @return array{web_push_logged: int, whatsapp_logged: int}
     */
    public function sendScheduleUpdatedAlert(
        Faculty $faculty,
        string $scheduleDate,
        PublicationStage $stage,
        int $taskCount,
        int $totalMinutes,
    ): array {
        $hoursFormatted = number_format($totalMinutes / 60, 2);
        $stageText = match ($stage) {
            PublicationStage::TARGET_5PM => 'Evening Release (5:00 PM)',
            PublicationStage::FINAL_10PM => 'Final Cutoff Schedule (10:00 PM)',
            PublicationStage::MORNING_EMERGENCY => 'Urgent Schedule Update',
            PublicationStage::DRAFT => 'Draft Update',
        };

        $title = "Schedule Updated ({$scheduleDate})";
        $body = "{$stageText}: {$faculty->faculty_code}, aapka {$scheduleDate} ka schedule update ho gaya hai ({$taskCount} tasks, {$hoursFormatted} hrs).";

        $payload = [
            'schedule_date' => $scheduleDate,
            'stage' => $stage->value,
            'faculty_code' => $faculty->faculty_code,
            'task_count' => $taskCount,
            'total_minutes' => $totalMinutes,
            'url' => "/teacher?date={$scheduleDate}",
        ];

        $webPushCount = 0;
        $whatsappCount = 0;

        if ($faculty->user !== null) {
            $subscriptions = $faculty->user->pushSubscriptions;
            $recipient = $subscriptions->isNotEmpty()
                ? (string) $subscriptions->count().' browser device(s)'
                : ($faculty->email ?? "user:{$faculty->user->id}");

            NotificationLog::query()->create([
                'user_id' => $faculty->user_id,
                'faculty_id' => $faculty->id,
                'channel' => NotificationChannel::WEB_PUSH->value,
                'event_type' => 'SCHEDULE_UPDATED',
                'schedule_date' => $scheduleDate,
                'recipient' => $recipient,
                'title' => $title,
                'body' => $body,
                'payload' => $payload,
                'status' => $subscriptions->isNotEmpty() ? 'QUEUED' : 'IN_APP_READY',
                'sent_at' => now(),
            ]);
            $webPushCount++;
        }

        if ($faculty->phone !== null && trim($faculty->phone) !== '') {
            $waStatus = 'QUEUED';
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
            } else {
                // Local sandbox mode until Meta/Provider WhatsApp Business credentials are supplied in .env
                $waStatus = 'SANDBOX_LOGGED';
            }

            NotificationLog::query()->create([
                'user_id' => $faculty->user_id,
                'faculty_id' => $faculty->id,
                'channel' => NotificationChannel::WHATSAPP->value,
                'event_type' => 'SCHEDULE_UPDATED',
                'schedule_date' => $scheduleDate,
                'recipient' => $faculty->phone,
                'title' => $title,
                'body' => $body,
                'payload' => $payload,
                'status' => $waStatus,
                'error_message' => $waError,
                'sent_at' => now(),
            ]);
            $whatsappCount++;
        }

        return [
            'web_push_logged' => $webPushCount,
            'whatsapp_logged' => $whatsappCount,
        ];
    }
}
