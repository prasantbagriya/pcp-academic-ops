<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AcademicCalendarService;
use App\Services\LeaveAndCoverageService;
use Illuminate\Console\Command;

final class FlagUncoveredFloorLeavesCommand extends Command
{
    protected $signature = 'floor:flag-uncovered-leaves {--date= : Specific YYYY-MM-DD date in IST}';

    protected $description = 'Automatically flag Building Incharges when a Floor Incharge on approved leave lacks a replacement assignment.';

    public function handle(
        LeaveAndCoverageService $leaveService,
        AcademicCalendarService $calendarService,
    ): int {
        $date = trim((string) ($this->option('date') ?: now('Asia/Kolkata')->toDateString()));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = now('Asia/Kolkata')->toDateString();
        }

        // Skip global full-day holidays where floor operations are closed.
        $day = $calendarService->activeDayOnDate($date, null);
        if ($day !== null && $day->blocksSchedule()) {
            $this->info("Skipped {$date}: full-day holiday ({$day->title}).");

            return self::SUCCESS;
        }

        $systemActor = User::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->where('is_super_admin', true)->orWhere('role', UserRole::ADMIN_HEAD->value);
            })
            ->orderByDesc('is_super_admin')
            ->orderBy('id')
            ->first();

        if ($systemActor === null) {
            $this->warn('No active Super Admin / Academic Head found to record uncovered floor flags.');

            return self::SUCCESS;
        }

        $flagged = $leaveService->flagUncoveredFloorsForBuildingIncharge($date, $systemActor);
        $this->info("Checked {$date}: {$flagged} new uncovered-floor fault warning(s) issued.");

        return self::SUCCESS;
    }
}
