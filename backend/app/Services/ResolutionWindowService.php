<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;

final class ResolutionWindowService
{
    private const TIMEZONE = 'Asia/Kolkata';

    /**
     * Weekly cycle: Monday to Sunday.
     * Teacher resolution requests remain enabled until the following Monday 23:59:59 IST.
     * Once that next Monday passes, the entire week's data is finalized/locked.
     *
     * @return array{
     *   schedule_date: string,
     *   day_name: string,
     *   week_start: string,
     *   week_end: string,
     *   week_label: string,
     *   resolution_deadline: string,
     *   resolution_deadline_label: string,
     *   is_finalized: bool,
     *   can_submit_resolution: bool,
     *   deadline_carbon: Carbon
     * }
     */
    public function windowForDate(string $scheduleDate, ?Carbon $referenceNow = null): array
    {
        $date = Carbon::createFromFormat('Y-m-d', $scheduleDate, self::TIMEZONE)
            ?: Carbon::parse($scheduleDate, self::TIMEZONE);

        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6)->endOfDay();
        $deadline = $weekStart->copy()->addDays(7)->endOfDay();

        $now = ($referenceNow ?? now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $isFinalized = $now->greaterThan($deadline);

        return [
            'schedule_date' => $date->toDateString(),
            'day_name' => $date->format('l'),
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'week_label' => $weekStart->format('d M').' – '.$weekEnd->format('d M Y'),
            'resolution_deadline' => $deadline->toIso8601String(),
            'resolution_deadline_label' => $deadline->format('D, d M Y (h:i A').' IST)',
            'is_finalized' => $isFinalized,
            'can_submit_resolution' => ! $isFinalized,
            'deadline_carbon' => $deadline,
        ];
    }

    /**
     * Teacher Evening EOD Daily Progress Report window:
     * Editable on the same calendar day until 23:59:59 IST (12:00 AM midnight cutoff).
     * Automatically disabled starting 00:00:00 IST of the next day.
     *
     * @return array{
     *     schedule_date: string,
     *     is_same_day: bool,
     *     is_same_day: bool,
     *     is_future_day: bool,
     *     is_late_window: bool,
     *     late_by_minutes: int,
     *     can_edit_eod: bool,
     *     is_locked: bool,
     *     eod_deadline: string,
     *     eod_deadline_label: string,
     *     server_now: string,
     * }
     */
    public function eodWindowForDate(string $scheduleDate, ?Carbon $referenceNow = null): array
    {
        $now = ($referenceNow ? $referenceNow->copy() : Carbon::now(self::TIMEZONE))
            ->setTimezone(self::TIMEZONE);
        $day = (Carbon::createFromFormat('Y-m-d', $scheduleDate, self::TIMEZONE)
            ?: Carbon::parse($scheduleDate, self::TIMEZONE))->startOfDay();
        $deadline = $day->copy()->endOfDay();
        $isSameDay = $now->toDateString() === $day->toDateString();
        $isFutureDay = $day->toDateString() > $now->toDateString();
        $isLateWindow = ! $isFutureDay && $now->greaterThan($deadline);
        $lateByMinutes = $isLateWindow ? max(1, (int) ceil($deadline->diffInSeconds($now) / 60)) : 0;
        // Teachers can still submit EOD after 12:00 AM midnight; it is saved & flagged as LATE in reports.
        $canEdit = ! $isFutureDay;

        return [
            'schedule_date' => $day->toDateString(),
            'is_same_day' => $isSameDay,
            'is_future_day' => $isFutureDay,
            'is_late_window' => $isLateWindow,
            'late_by_minutes' => $lateByMinutes,
            'can_edit_eod' => $canEdit,
            'is_locked' => ! $canEdit,
            'eod_deadline' => $deadline->toIso8601String(),
            'eod_deadline_label' => $day->format('d M Y').' · 11:59 PM IST',
            'server_now' => $now->toIso8601String(),
        ];
    }
}
