<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\FacultyDprTask;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Computes weekly (Monday–Sunday) occurrence frequency and weekday labels
 * for a faculty member's DPR task rows using a single batched query.
 */
final class WeeklySlotFrequencyService
{
    private const DAY_NAMES = [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array<int, array<string, mixed>> Map of dpr_task_id => weekly frequency payload
     */
    public static function buildMapForTasks(
        Collection $tasks,
        int $facultyId,
        int|array|null $restrictCampusId = null,
        bool $publishedOnly = false,
        ?string $maxDate = null,
    ): array {
        $restrictCampusIds = is_array($restrictCampusId)
            ? array_values(array_unique(array_map('intval', $restrictCampusId)))
            : ($restrictCampusId !== null ? [(int) $restrictCampusId] : null);
        if ($facultyId <= 0 || $tasks->isEmpty()) {
            return [];
        }

        $eligibleTasks = $tasks
            ->filter(static fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type))
            ->values();
        if ($eligibleTasks->isEmpty()) {
            return [];
        }

        $minWeekStart = null;
        $maxWeekEnd = null;
        $weekBoundsByTaskId = [];

        foreach ($eligibleTasks as $t) {
            $dateStr = $t->schedule_date->toDateString();
            $d = Carbon::createFromFormat('Y-m-d', $dateStr, 'Asia/Kolkata');
            if (! $d) {
                continue;
            }
            $ws = $d->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $we = $d->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();
            $weekBoundsByTaskId[(int) $t->id] = [$ws, $we];

            if ($minWeekStart === null || $ws < $minWeekStart) {
                $minWeekStart = $ws;
            }
            if ($maxWeekEnd === null || $we > $maxWeekEnd) {
                $maxWeekEnd = $we;
            }
        }

        if ($minWeekStart === null || $maxWeekEnd === null) {
            return [];
        }

        if ($maxDate !== null && $maxDate < $maxWeekEnd) {
            $effectiveMax = $maxDate < $minWeekStart ? $minWeekStart : $maxDate;
        } else {
            $effectiveMax = $maxWeekEnd;
        }

        $peerQuery = FacultyDprTask::query()
            ->select([
                'id',
                'schedule_date',
                'faculty_id',
                'substitute_faculty_id',
                'campus_id',
                'room_id',
                'batch_id',
                'batch_display',
                'task_type',
                'start_time',
                'end_time',
                'status',
            ])
            ->where(function ($q) use ($facultyId): void {
                $q->where('faculty_id', $facultyId)
                    ->orWhere('substitute_faculty_id', $facultyId);
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($publishedOnly, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->when($restrictCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $restrictCampusIds !== [] ? $restrictCampusIds : [-1]))
            ->orderBy('schedule_date')
            ->orderBy('start_time');

        $peerRows = DateFilter::range($peerQuery, 'schedule_date', $minWeekStart, $effectiveMax)->get();

        // Group dates by week + slot signature
        /** @var array<string, array<string, true>> $datesBySignature */
        $datesBySignature = [];

        foreach ($peerRows as $row) {
            if (CrossWingBreakAnalysisService::isBreakSlot($row->task_type)) {
                continue;
            }
            $rowDate = $row->schedule_date->toDateString();
            $d = Carbon::createFromFormat('Y-m-d', $rowDate, 'Asia/Kolkata');
            if (! $d) {
                continue;
            }
            $ws = $d->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $sig = self::signatureForTask($row, $ws, $facultyId);
            $datesBySignature[$sig][$rowDate] = true;
        }

        $result = [];
        foreach ($eligibleTasks as $t) {
            $tid = (int) $t->id;
            if (! isset($weekBoundsByTaskId[$tid])) {
                continue;
            }
            [$ws, $we] = $weekBoundsByTaskId[$tid];
            $sig = self::signatureForTask($t, $ws, $facultyId);
            $matchedDates = array_keys($datesBySignature[$sig] ?? []);
            sort($matchedDates);

            $selfDate = $t->schedule_date->toDateString();
            if ($matchedDates === []) {
                $matchedDates = [$selfDate];
            }

            $isoSet = [];
            foreach ($matchedDates as $md) {
                $mdObj = Carbon::createFromFormat('Y-m-d', $md, 'Asia/Kolkata');
                if ($mdObj) {
                    $isoSet[$mdObj->dayOfWeekIso] = true;
                }
            }
            $isoDays = array_keys($isoSet);
            sort($isoDays);

            $dayLabels = array_values(array_map(static fn (int $iso): string => self::DAY_NAMES[$iso] ?? '', $isoDays));
            $shortLabel = self::formatIsoDaysCompact($isoDays);
            $count = count($matchedDates);

            $result[$tid] = [
                'days_count' => $count,
                'weekdays_iso' => $isoDays,
                'day_labels' => $dayLabels,
                'short_label' => $shortLabel,
                'day_numbers_label' => self::formatIsoDaysNumbers($isoDays),
                'badge_label' => "{$count}d/wk · {$shortLabel}",
                'dates' => $matchedDates,
                'week_start' => $ws,
                'week_end' => $we,
            ];
        }

        return $result;
    }

    /**
     * Format ISO weekday numbers (1=Mon..7=Sun) cleanly:
     * [1,2,3,4,5,6] -> "Mon–Sat", [1,3,5] -> "Mon, Wed, Fri", [1,2,3,4] -> "Mon–Thu", [3] -> "Wed".
     *
     * @param  array<int, int>  $isoDays
     */
    public static function formatIsoDaysCompact(array $isoDays): string
    {
        $days = array_values(array_unique(array_filter(array_map('intval', $isoDays), static fn (int $d): bool => $d >= 1 && $d <= 7)));
        sort($days);
        if ($days === []) {
            return '';
        }

        $parts = [];
        $start = $days[0];
        $prev = $days[0];

        $flush = static function (int $from, int $to) use (&$parts): void {
            if ($to - $from >= 2) {
                $parts[] = (self::DAY_NAMES[$from] ?? '').'–'.(self::DAY_NAMES[$to] ?? '');
            } elseif ($to === $from + 1) {
                $parts[] = self::DAY_NAMES[$from] ?? '';
                $parts[] = self::DAY_NAMES[$to] ?? '';
            } else {
                $parts[] = self::DAY_NAMES[$from] ?? '';
            }
        };

        for ($i = 1, $len = count($days); $i < $len; $i++) {
            $cur = $days[$i];
            if ($cur === $prev + 1) {
                $prev = $cur;
            } else {
                $flush($start, $prev);
                $start = $cur;
                $prev = $cur;
            }
        }
        $flush($start, $prev);

        return implode(', ', array_filter($parts));
    }

    /**
     * Format ISO weekday numbers (1=Mon..7=Sun) in the Excel DPR 1–7 notation:
     * [1..6] -> "1–6", [1..7] -> "1–7", [1,2,3] -> "1,2,3", [4,5,6] -> "4,5,6", [1,3,5] -> "1,3,5".
     *
     * @param  array<int, int>  $isoDays
     */
    public static function formatIsoDaysNumbers(array $isoDays): string
    {
        $days = array_values(array_unique(array_filter(array_map('intval', $isoDays), static fn (int $d): bool => $d >= 1 && $d <= 7)));
        sort($days);
        if ($days === []) {
            return '';
        }
        if ($days === [1, 2, 3, 4, 5, 6]) {
            return '1–6';
        }
        if ($days === [1, 2, 3, 4, 5, 6, 7]) {
            return '1–7';
        }

        return implode(',', $days);
    }

    /**
     * Convert a stored day_rule string (e.g. "DAILY", "1,2,3", "4,5,6", "MON,WED,FRI")
     * into compact 1–7 numeric notation, falling back to the date's ISO weekday.
     */
    public static function formatDayRuleAsNumbers(?string $dayRule, ?string $fallbackDate = null): string
    {
        $raw = strtoupper(trim((string) $dayRule));
        if ($raw === 'DAILY' || $raw === 'ALL' || $raw === 'MON-SAT' || $raw === 'MON–SAT') {
            return '1–6';
        }
        if ($raw === 'MON-SUN' || $raw === 'MON–SUN' || $raw === '1-7' || $raw === '1–7') {
            return '1–7';
        }

        if ($raw !== '') {
            $nameToIso = [
                'MON' => 1, 'MONDAY' => 1,
                'TUE' => 2, 'TUES' => 2, 'TUESDAY' => 2,
                'WED' => 3, 'WEDNESDAY' => 3,
                'THU' => 4, 'THUR' => 4, 'THURS' => 4, 'THURSDAY' => 4,
                'FRI' => 5, 'FRIDAY' => 5,
                'SAT' => 6, 'SATURDAY' => 6,
                'SUN' => 7, 'SUNDAY' => 7,
            ];
            $normalized = str_replace(['–', '—', ' '], ['-', '-', ','], $raw);
            $tokens = array_filter(explode(',', $normalized), static fn (string $t): bool => $t !== '');
            $isoDays = [];
            foreach ($tokens as $tok) {
                if (str_contains($tok, '-')) {
                    [$a, $b] = array_pad(explode('-', $tok, 2), 2, '');
                    $start = is_numeric($a) ? (int) $a : ($nameToIso[$a] ?? 0);
                    $end = is_numeric($b) ? (int) $b : ($nameToIso[$b] ?? 0);
                    if ($start >= 1 && $start <= 7 && $end >= $start && $end <= 7) {
                        for ($i = $start; $i <= $end; $i++) {
                            $isoDays[] = $i;
                        }
                    }
                    continue;
                }
                if (is_numeric($tok)) {
                    $n = (int) $tok;
                    if ($n >= 1 && $n <= 7) {
                        $isoDays[] = $n;
                    }
                } elseif (isset($nameToIso[$tok])) {
                    $isoDays[] = $nameToIso[$tok];
                }
            }
            $formatted = self::formatIsoDaysNumbers($isoDays);
            if ($formatted !== '') {
                return $formatted;
            }
        }

        if ($fallbackDate !== null && Carbon::canBeCreatedFromFormat($fallbackDate, 'Y-m-d')) {
            $dObj = Carbon::createFromFormat('Y-m-d', $fallbackDate, 'Asia/Kolkata');
            if ($dObj) {
                return (string) $dObj->dayOfWeekIso;
            }
        }

        return '1–6';
    }

    /**
     * Derive a compact DB day_rule string (<= 32 chars) from planned YYYY-MM-DD dates.
     *
     * @param  array<int, string>  $dates
     */
    public static function dayRuleFromDates(array $dates): string
    {
        $isoSet = [];
        foreach ($dates as $dStr) {
            $obj = Carbon::createFromFormat('Y-m-d', trim($dStr), 'Asia/Kolkata');
            if ($obj) {
                $isoSet[$obj->dayOfWeekIso] = true;
            }
        }
        $isoDays = array_keys($isoSet);
        sort($isoDays);
        if ($isoDays === []) {
            return 'DAILY';
        }
        if ($isoDays === [1, 2, 3, 4, 5, 6, 7]) {
            return 'MON-SUN';
        }
        if ($isoDays === [1, 2, 3, 4, 5, 6]) {
            return 'DAILY';
        }
        $codes = array_map(static fn (int $iso): string => strtoupper(self::DAY_NAMES[$iso] ?? ''), $isoDays);
        $joined = implode(',', array_filter($codes));

        return $joined !== '' ? mb_substr($joined, 0, 32) : 'DAILY';
    }

    private static function signatureForTask(FacultyDprTask $t, string $weekStart, int $viewerFacultyId): string
    {
        $isSubDuty = (int) $t->faculty_id !== $viewerFacultyId && (int) $t->substitute_faculty_id === $viewerFacultyId ? '1' : '0';
        $batchKey = $t->batch_id ? 'B:'.$t->batch_id : 'N:'.mb_strtolower(trim((string) ($t->batch_display ?: '')));
        $roomKey = $t->room_id ? 'R:'.$t->room_id : 'R:0';
        $start = substr((string) $t->start_time, 0, 5);
        $end = substr((string) $t->end_time, 0, 5);

        return implode('|', [
            $weekStart,
            $isSubDuty,
            $start,
            $end,
            (string) ($t->campus_id ?? 0),
            $roomKey,
            strtoupper(trim((string) $t->task_type)),
            $batchKey,
        ]);
    }
}
