<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\SupportDesk\Models\SupportTicket;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

final class PruneSupportScreenshotsCommand extends Command
{
    protected $signature = 'support-desk:prune-screenshots
                            {--days=90 : Remove screenshot files from RESOLVED/CLOSED tickets older than N days (min 7)}
                            {--dry-run : Report how many screenshots would be cleared without removing files}';

    protected $description = 'Safely prune expired support-ticket screenshot files from disk while retaining all ticket records.';

    public function handle(): int
    {
        $days = max(7, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $tickets = SupportTicket::query()
            ->whereIn('status', ['RESOLVED', 'CLOSED'])
            ->whereNotNull('screenshot_path')
            ->where(function ($q) use ($cutoff): void {
                $q->where('resolved_at', '<=', $cutoff)
                    ->orWhere(function ($fallback) use ($cutoff): void {
                        $fallback->whereNull('resolved_at')
                            ->where('updated_at', '<=', $cutoff);
                    });
            })
            ->orderBy('id')
            ->limit(500)
            ->get();

        $filesRemoved = 0;
        $recordsCleared = 0;

        foreach ($tickets as $ticket) {
            $path = trim((string) $ticket->screenshot_path);
            if ($path === '') {
                continue;
            }

            if ($dryRun) {
                $recordsCleared++;
                if (Storage::disk('local')->exists($path)) {
                    $filesRemoved++;
                }

                continue;
            }

            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
                $filesRemoved++;
            }

            $ticket->screenshot_path = null;
            $ticket->screenshot_mime = null;
            $ticket->save();
            $recordsCleared++;
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Pruned {$filesRemoved} expired screenshot file(s) across {$recordsCleared} resolved/closed ticket(s) (older than {$days} day(s)). All DB ticket records retained.");

        return self::SUCCESS;
    }
}
