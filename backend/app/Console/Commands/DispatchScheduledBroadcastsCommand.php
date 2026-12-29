<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CustomPushBroadcast;
use App\Services\CustomBroadcastService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class DispatchScheduledBroadcastsCommand extends Command
{
    protected $signature = 'broadcasts:dispatch-scheduled';

    protected $description = 'Dispatch due scheduled Academy Head / Wing Admin custom Firebase & Web Push broadcasts.';

    public function handle(CustomBroadcastService $service): int
    {
        if (! Schema::hasTable('custom_push_broadcasts')) {
            return self::SUCCESS;
        }

        $due = CustomPushBroadcast::query()
            ->with('createdBy:id,name')
            ->where('status', 'SCHEDULED')
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->limit(25)
            ->get();

        foreach ($due as $broadcast) {
            // Atomically claim the row so overlapping cron invocations cannot double-send.
            $claimed = CustomPushBroadcast::query()
                ->whereKey($broadcast->id)
                ->where('status', 'SCHEDULED')
                ->update(['status' => 'PROCESSING']);
            if ($claimed !== 1) {
                continue;
            }

            try {
                $broadcast->status = 'PROCESSING';
                $sent = $service->dispatchBroadcast($broadcast);
                $this->info("Dispatched broadcast #{$sent->id} ({$sent->title}) -> {$sent->recipients_count} recipients, {$sent->push_delivered_count} delivered.");
            } catch (\Throwable $e) {
                Log::error('scheduled_broadcast_dispatch_failed', [
                    'broadcast_id' => $broadcast->id,
                    'error_class' => $e::class,
                ]);
                CustomPushBroadcast::query()->whereKey($broadcast->id)->update([
                    'status' => 'FAILED',
                    'delivery_summary' => [
                        'error' => 'Scheduled dispatch encountered an internal error.',
                        'failed_at_ist' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
                    ],
                ]);
                $this->error("Failed broadcast #{$broadcast->id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
