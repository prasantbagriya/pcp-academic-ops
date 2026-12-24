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
                            {--open-days=180 : Maximum retention for OPEN/IN_PROGRESS ticket screenshot files (min 30)}
                            {--dry-run : Report how many screenshots would be cleared without removing files}';

    protected $description = 'Safely prune expired support-ticket screenshot files from disk while retaining all ticket records.';

    public function handle(): int
    {
        $days = max(7, (int) $this->option('days'));
        $openDays = max(30, (int) $this->option('open-days'));
        $dryRun = (bool) $this->option('dry-run');
        $resolvedCutoff = now()->subDays($days);
        $openCutoff = now()->subDays($openDays);

        $tickets = SupportTicket::query()
            ->whereNotNull('screenshot_path')
            ->where(function ($outer) use ($resolvedCutoff, $openCutoff): void {
                $outer->where(function ($resolved) use ($resolvedCutoff): void {
                    $resolved->whereIn('status', ['RESOLVED', 'CLOSED'])
                        ->where(function ($q) use ($resolvedCutoff): void {
                            $q->where('resolved_at', '<=', $resolvedCutoff)
                                ->orWhere(function ($fallback) use ($resolvedCutoff): void {
                                    $fallback->whereNull('resolved_at')
                                        ->where('updated_at', '<=', $resolvedCutoff);
                                });
                        });
                })->orWhere(function ($open) use ($openCutoff): void {
                    $open->whereNotIn('status', ['RESOLVED', 'CLOSED'])
                        ->where('created_at', '<=', $openCutoff);
                });
            })
            ->orderBy('id')
            ->limit(500)
            ->get();

        $filesRemoved = 0;
        $resolvedCleared = 0;
        $openCleared = 0;

        foreach ($tickets as $ticket) {
            $path = trim((string) $ticket->screenshot_path);
            if ($path === '') {
                continue;
            }

            $isResolved = in_array(strtoupper((string) $ticket->status), ['RESOLVED', 'CLOSED'], true);

            if ($dryRun) {
                $isResolved ? $resolvedCleared++ : $openCleared++;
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
            $isResolved ? $resolvedCleared++ : $openCleared++;
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Pruned {$filesRemoved} expired screenshot file(s) ({$resolvedCleared} resolved/closed >{$days}d, {$openCleared} open/in-progress >{$openDays}d). All DB ticket records retained.");

        return self::SUCCESS;
    }
}
