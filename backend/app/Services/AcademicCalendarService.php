<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FloorCoverageOverride;
use App\Models\OcsSlot;
use App\Models\StaffCoverageOverride;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use App\Support\SchemaMemo;
use Illuminate\Support\Facades\Schema;

final class AcademicCalendarService
{
    public function hasExtendedColumns(): bool
    {
        return SchemaMemo::hasTable('academic_calendar_days')
            && SchemaMemo::hasColumn('academic_calendar_days', 'is_active');
    }

    /**
     * Standard fixed-date annual holidays (India / Rajasthan institute baseline).
     * Variable festival dates (Diwali, Holi, Eid, etc.) can be added/edited via Add Holiday Range.
     *
     * @return list<array{calendar_date: string, day_type: string, title: string, description: string}>
     */
    public function fixedHolidayPresets(int $year): array
    {
        $y = max(2020, min(2099, $year));

        return [
            [
                'calendar_date' => "{$y}-01-01",
                'day_type' => 'EVENT',
                'title' => 'New Year Day',
                'description' => 'Fixed annual calendar day (schedule lock off by default).',
            ],
            [
                'calendar_date' => "{$y}-01-14",
                'day_type' => 'HOLIDAY',
                'title' => 'Makar Sankranti',
                'description' => 'Fixed annual festival holiday.',
            ],
            [
                'calendar_date' => "{$y}-01-26",
                'day_type' => 'HOLIDAY',
                'title' => 'Republic Day',
                'description' => 'Fixed national holiday.',
            ],
            [
                'calendar_date' => "{$y}-04-14",
                'day_type' => 'HOLIDAY',
                'title' => 'Dr. B. R. Ambedkar Jayanti',
                'description' => 'Fixed public holiday.',
            ],
            [
                'calendar_date' => "{$y}-08-15",
                'day_type' => 'HOLIDAY',
                'title' => 'Independence Day',
                'description' => 'Fixed national holiday.',
            ],
            [
                'calendar_date' => "{$y}-10-02",
                'day_type' => 'HOLIDAY',
                'title' => 'Gandhi Jayanti',
                'description' => 'Fixed national holiday.',
            ],
            [
                'calendar_date' => "{$y}-12-25",
                'day_type' => 'HOLIDAY',
                'title' => 'Christmas Day',
                'description' => 'Fixed annual public holiday.',
            ],
        ];
    }

    /**
     * Idempotently load fixed annual holidays for a year & wing (never deletes existing entries or schedules).
     *
     * @return array{created_count: int, skipped_count: int, year: int, items: list<array<string, mixed>>}
     */
    public function seedFixedHolidays(int $year, ?int $campusId, User $actor): array
    {
        $presets = $this->fixedHolidayPresets($year);
        $hasExt = $this->hasExtendedColumns();
        $created = [];
        $skipped = 0;

        foreach ($presets as $p) {
            $existsQ = AcademicCalendarDay::query()
                ->where('title', $p['title'])
                ->when($campusId !== null, fn ($q) => $q->where('campus_id', $campusId), fn ($q) => $q->whereNull('campus_id'));
            if ($hasExt) {
                $existsQ->where('is_active', true);
            }
            DateFilter::eq($existsQ, 'calendar_date', $p['calendar_date']);
            if ($existsQ->exists()) {
                $skipped++;

                continue;
            }

            $isHol = AcademicCalendarDay::isHolidayType($p['day_type']);
            $attrs = [
                'calendar_date' => $p['calendar_date'],
                'campus_id' => $campusId,
                'day_type' => $p['day_type'],
                'title' => $p['title'],
                'created_by_user_id' => $actor->id,
            ];
            if ($hasExt) {
                $attrs['end_date'] = $p['calendar_date'];
                $attrs['description'] = $p['description'];
                $attrs['applies_to'] = 'ALL';
                $attrs['is_half_day'] = false;
                $attrs['day_weight'] = $isHol ? 1.0 : 0.0;
                $attrs['lock_schedule'] = $isHol;
                $attrs['is_active'] = true;
            }
            $row = AcademicCalendarDay::query()->create($attrs)->load(['campus:id,code,name', 'createdBy:id,name']);
            $created[] = $this->serializeDay($row);
        }

        return [
            'year' => $year,
            'created_count' => count($created),
            'skipped_count' => $skipped,
            'items' => $created,
        ];
    }

    /**
     * Resolve effective calendar entry on a single date for a wing (`campusId`).
     * Wing-specific entries override Global (`campus_id = null`) entries.
     * `WORKING_OVERRIDE` cleanly supersedes a Global holiday for that wing without deleting anything.
     */
    public function activeDayOnDate(string $date, ?int $campusId = null): ?AcademicCalendarDay
    {
        if (! SchemaMemo::hasTable('academic_calendar_days')) {
            return null;
        }

        $q = AcademicCalendarDay::query()
            ->with('campus:id,code,name')
            ->where(function ($sub) use ($campusId): void {
                if ($campusId !== null && $campusId > 0) {
                    $sub->whereNull('campus_id')->orWhere('campus_id', $campusId);
                } else {
                    $sub->whereNull('campus_id');
                }
            });

        if ($this->hasExtendedColumns()) {
            $q->where('is_active', true);
        }

        DateFilter::eq($q, 'calendar_date', $date);
        $rows = $q->orderByRaw('CASE WHEN campus_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('id')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        // Priority: wing-specific WORKING_OVERRIDE > wing-specific HOLIDAY/VACATION > wing-specific other > global WORKING_OVERRIDE > global HOLIDAY/VACATION > global other
        $wingRows = $campusId !== null && $campusId > 0
            ? $rows->where('campus_id', $campusId)->values()
            : collect();
        $candidates = $wingRows->isNotEmpty() ? $wingRows : $rows;

        $workingOverride = $candidates->firstWhere('day_type', 'WORKING_OVERRIDE');
        if ($workingOverride !== null) {
            return $workingOverride;
        }

        $holiday = $candidates->first(fn (AcademicCalendarDay $d): bool => AcademicCalendarDay::isHolidayType((string) $d->day_type));
        if ($holiday !== null) {
            return $holiday;
        }

        return $candidates->first();
    }

    /**
     * Active date map for DSP / DPR compliance: date ('Y-m-d') => weight (0.5 or 1.0).
     * Wing-specific `WORKING_OVERRIDE` removes the holiday effect for that wing.
     *
     * @param  int|list<int>|null  $campusId
     * @return array<string, float>
     */
    public function holidayWeightsMap(?string $dateFrom = null, ?string $dateTo = null, int|array|null $campusId = null, bool $includeExamsAndEvents = false): array
    {
        if (! SchemaMemo::hasTable('academic_calendar_days')) {
            return [];
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $q = AcademicCalendarDay::query()
            ->where(function ($sub) use ($campusIds): void {
                if ($campusIds !== null) {
                    $sub->whereNull('campus_id')->orWhereIn('campus_id', $campusIds);
                } else {
                    $sub->whereNull('campus_id');
                }
            })
            ->orderByRaw('CASE WHEN campus_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id');

        if ($this->hasExtendedColumns()) {
            $q->where('is_active', true);
        }

        if ($dateFrom !== null && $dateTo !== null && $dateFrom !== '' && $dateTo !== '') {
            DateFilter::range($q, 'calendar_date', $dateFrom, $dateTo);
        }

        $map = [];
        foreach ($q->get() as $d) {
            $dStr = $d->calendar_date->toDateString();
            $type = strtoupper(trim((string) $d->day_type));

            if ($type === 'WORKING_OVERRIDE') {
                // Wing override clears global holiday; global override clears only if wing didn't override.
                unset($map[$dStr]);

                continue;
            }

            if (AcademicCalendarDay::isHolidayType($type)) {
                $map[$dStr] = $d->effectiveWeight();
            } elseif ($includeExamsAndEvents && in_array($type, ['EXAM_DAY', 'EVENT'], true) && (bool) ($d->lock_schedule ?? false)) {
                $map[$dStr] = 1.0;
            }
        }

        return $map;
    }

    /**
     * Count existing non-cancelled schedules on a given date (proves zero records are ever deleted).
     *
     * @return array{ocs_slots: int, dpr_tasks: int}
     */
    public function preservedScheduleCounts(string $date, ?int $campusId = null): array
    {
        $ocsCount = 0;
        if (SchemaMemo::hasTable('ocs_slots')) {
            $oq = OcsSlot::query()->where('status', '!=', ScheduleStatus::CANCELLED->value);
            DateFilter::eq($oq, 'schedule_date', $date);
            if ($campusId !== null && $campusId > 0) {
                $oq->where('campus_id', $campusId);
            }
            $ocsCount = $oq->count();
        }

        $dprCount = 0;
        if (SchemaMemo::hasTable('faculty_dpr_tasks')) {
            $dq = FacultyDprTask::query()->where('status', '!=', ScheduleStatus::CANCELLED->value);
            DateFilter::eq($dq, 'schedule_date', $date);
            if ($campusId !== null && $campusId > 0) {
                $dq->where('campus_id', $campusId);
            }
            $dprCount = $dq->count();
        }

        return [
            'ocs_slots' => $ocsCount,
            'dpr_tasks' => $dprCount,
        ];
    }

    /**
     * Serialize an AcademicCalendarDay row with preserved schedule counts and metadata.
     *
     * @param  array<string, int>|null  $ocsCountsMap
     * @param  array<string, int>|null  $dprCountsMap
     * @return array<string, mixed>
     */
    public function serializeDay(AcademicCalendarDay $d, ?array $ocsCountsMap = null, ?array $dprCountsMap = null): array
    {
        $dStr = $d->calendar_date->toDateString();
        $scopeKey = $d->campus_id !== null ? "{$dStr}|{$d->campus_id}" : "{$dStr}|ALL";

        $preservedOcs = $ocsCountsMap[$scopeKey] ?? null;
        $preservedDpr = $dprCountsMap[$scopeKey] ?? null;
        if ($preservedOcs === null || $preservedDpr === null) {
            $counts = $this->preservedScheduleCounts($dStr, $d->campus_id);
            $preservedOcs = $counts['ocs_slots'];
            $preservedDpr = $counts['dpr_tasks'];
        }

        $type = strtoupper(trim((string) $d->day_type));
        $isActive = $this->hasExtendedColumns() ? (bool) ($d->is_active ?? true) : true;

        return [
            'id' => $d->id,
            'calendar_date' => $dStr,
            'end_date' => $d->end_date?->toDateString() ?? $dStr,
            'group_uuid' => $d->group_uuid,
            'campus_id' => $d->campus_id,
            'campus_code' => $d->campus?->code ?? 'ALL WINGS',
            'campus_name' => $d->campus?->name ?? 'All Wings (Institute-Wide)',
            'day_type' => $type,
            'title' => $d->title,
            'description' => $d->description,
            'applies_to' => $d->applies_to ?: 'ALL',
            'is_half_day' => (bool) ($d->is_half_day ?? false),
            'day_weight' => AcademicCalendarDay::isHolidayType($type) ? $d->effectiveWeight() : 0.0,
            'lock_schedule' => (bool) ($d->lock_schedule ?? true),
            'blocks_schedule' => $isActive && $d->blocksSchedule(),
            'is_active' => $isActive,
            'archived_at' => $d->archived_at?->toIso8601String(),
            'created_by_name' => $d->relationLoaded('createdBy') ? $d->createdBy?->name : null,
            'preserved_ocs_slots' => $preservedOcs,
            'preserved_dpr_tasks' => $preservedDpr,
        ];
    }

    /**
     * Build bulk maps of preserved OCS/DPR counts for a collection of calendar days (no N+1 queries).
     *
     * @param  Collection<int, AcademicCalendarDay>  $days
     * @return array{ocs: array<string, int>, dpr: array<string, int>}
     */
    public function bulkPreservedCounts(Collection $days): array
    {
        if ($days->isEmpty()) {
            return ['ocs' => [], 'dpr' => []];
        }

        $dates = $days->map(fn (AcademicCalendarDay $d): string => $d->calendar_date->toDateString())->unique()->values()->all();
        $minDate = min($dates);
        $maxDate = max($dates);

        $ocsByDateCampus = [];
        $ocsByDateAll = [];
        if (SchemaMemo::hasTable('ocs_slots')) {
            $oq = OcsSlot::query()
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->select(['schedule_date', 'campus_id']);
            DateFilter::range($oq, 'schedule_date', $minDate, $maxDate);
            foreach ($oq->get() as $row) {
                $ds = $row->schedule_date->toDateString();
                $ocsByDateAll[$ds] = ($ocsByDateAll[$ds] ?? 0) + 1;
                $cid = (int) ($row->campus_id ?? 0);
                $ocsByDateCampus["{$ds}|{$cid}"] = ($ocsByDateCampus["{$ds}|{$cid}"] ?? 0) + 1;
            }
        }

        $dprByDateCampus = [];
        $dprByDateAll = [];
        if (SchemaMemo::hasTable('faculty_dpr_tasks')) {
            $dq = FacultyDprTask::query()
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->select(['schedule_date', 'campus_id']);
            DateFilter::range($dq, 'schedule_date', $minDate, $maxDate);
            foreach ($dq->get() as $row) {
                $ds = $row->schedule_date->toDateString();
                $dprByDateAll[$ds] = ($dprByDateAll[$ds] ?? 0) + 1;
                $cid = (int) ($row->campus_id ?? 0);
                $dprByDateCampus["{$ds}|{$cid}"] = ($dprByDateCampus["{$ds}|{$cid}"] ?? 0) + 1;
            }
        }

        $ocsOut = [];
        $dprOut = [];
        foreach ($days as $d) {
            $ds = $d->calendar_date->toDateString();
            $key = $d->campus_id !== null ? "{$ds}|{$d->campus_id}" : "{$ds}|ALL";
            $ocsOut[$key] = $d->campus_id !== null ? ($ocsByDateCampus["{$ds}|{$d->campus_id}"] ?? 0) : ($ocsByDateAll[$ds] ?? 0);
            $dprOut[$key] = $d->campus_id !== null ? ($dprByDateCampus["{$ds}|{$d->campus_id}"] ?? 0) : ($dprByDateAll[$ds] ?? 0);
        }

        return ['ocs' => $ocsOut, 'dpr' => $dprOut];
    }

    /**
     * Complete Holiday & Staff Leave Accountability Report (leave days per person).
     *
     * @param  Collection<int, FacultyLeave>|null  $preloadedLeaves
     * @param  int|list<int>|null  $campusId
     * @param  Collection<int, Faculty>|null  $preloadedFaculties
     * @return array<string, mixed>
     */
    public function buildHolidayAndLeaveReport(
        string $dateFrom,
        string $dateTo,
        int|array|null $campusId,
        ?int $facultyId,
        User $viewer,
        string $effectiveScope = 'ALL',
        ?Collection $preloadedLeaves = null,
        ?Collection $preloadedFaculties = null,
    ): array {
        $start = Carbon::parse($dateFrom, 'Asia/Kolkata')->startOfDay();
        $end = Carbon::parse($dateTo, 'Asia/Kolkata')->startOfDay();
        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
            $dateFrom = $start->toDateString();
            $dateTo = $end->toDateString();
        }
        $totalCalendarDays = max(1, (int) $start->diffInDays($end) + 1);

        $wingCampusIds = $viewer->wingRestrictedCampusIds();
        $requestedIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        $effectiveCampusIds = $wingCampusIds !== null
            ? ($requestedIds !== null ? array_values(array_intersect($wingCampusIds, $requestedIds)) : $wingCampusIds)
            : $requestedIds;
        if ($effectiveCampusIds !== null && $effectiveCampusIds === []) {
            $effectiveCampusIds = [-1];
        }

        $calendarDays = collect();
        if (SchemaMemo::hasTable('academic_calendar_days')) {
            $cq = AcademicCalendarDay::query()
                ->with(['campus:id,code,name', 'createdBy:id,name'])
                ->when($effectiveCampusIds !== null, fn ($q) => $q->where(function ($sub) use ($effectiveCampusIds): void {
                    $sub->whereNull('campus_id')->orWhereIn('campus_id', $effectiveCampusIds);
                }))
                ->orderBy('calendar_date')
                ->orderBy('id');
            if ($this->hasExtendedColumns()) {
                $cq->where('is_active', true);
            }
            DateFilter::range($cq, 'calendar_date', $dateFrom, $dateTo);
            $calendarDays = $cq->get();
        }

        $countsMap = $this->bulkPreservedCounts($calendarDays);
        $serializedDays = $calendarDays
            ->map(fn (AcademicCalendarDay $d): array => $this->serializeDay($d, $countsMap['ocs'], $countsMap['dpr']))
            ->values()
            ->all();

        $overrideDatesSet = $calendarDays
            ->where('day_type', 'WORKING_OVERRIDE')
            ->mapWithKeys(static fn (AcademicCalendarDay $d): array => [$d->calendar_date->toDateString() => $d->title])
            ->all();

        $sundayDates = [];
        $sundaysOffCount = 0;
        $sundayCursor = $start->copy();
        while ($sundayCursor->lessThanOrEqualTo($end)) {
            if ($sundayCursor->isSunday()) {
                $sd = $sundayCursor->toDateString();
                $sundayDates[$sd] = true;
                if (! isset($overrideDatesSet[$sd])) {
                    $sundaysOffCount++;
                }
            }
            $sundayCursor->addDay();
        }

        // Detect teachers / faculty called in on Sunday (weekly off override duty)
        $sundayDutyRecords = [];
        $sundayDutyByFac = [];
        if ($sundayDates !== [] && SchemaMemo::hasTable('faculty_dpr_tasks')) {
            $sunList = array_keys($sundayDates);
            $dq = FacultyDprTask::query()
                ->with(['faculty:id,faculty_code,name,home_campus_id', 'campus:id,code'])
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->whereNotNull('faculty_id')
                ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
                ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId));
            DateFilter::range($dq, 'schedule_date', $dateFrom, $dateTo);
            $groupedSun = [];
            foreach ($dq->get() as $task) {
                $dStr = $task->schedule_date->toDateString();
                if (! isset($sundayDates[$dStr])) {
                    continue;
                }
                $fid = (int) $task->faculty_id;
                $gk = "{$dStr}|{$fid}";
                if (! isset($groupedSun[$gk])) {
                    $groupedSun[$gk] = [
                        'schedule_date' => $dStr,
                        'faculty_id' => $fid,
                        'faculty_code' => $task->faculty?->faculty_code ?? '—',
                        'faculty_name' => $task->faculty?->name ?? 'Faculty',
                        'campus_code' => $task->campus?->code ?? '—',
                        'slots_count' => 0,
                        'duty_minutes' => 0,
                        'task_types' => [],
                        'override_note' => $overrideDatesSet[$dStr] ?? 'Called on Sunday Weekly Off',
                    ];
                }
                $groupedSun[$gk]['slots_count']++;
                $groupedSun[$gk]['duty_minutes'] += (int) ($task->duration_minutes ?: 0);
                $groupedSun[$gk]['task_types'][$task->task_type] = true;
            }

            foreach ($groupedSun as $item) {
                $item['duty_hours'] = round($item['duty_minutes'] / 60, 2);
                $item['task_types'] = implode(', ', array_keys($item['task_types']));
                $sundayDutyRecords[] = $item;

                $fk = "FAC_{$item['faculty_id']}";
                if (! isset($sundayDutyByFac[$fk])) {
                    $sundayDutyByFac[$fk] = ['days' => 0, 'minutes' => 0, 'dates' => []];
                }
                $sundayDutyByFac[$fk]['days']++;
                $sundayDutyByFac[$fk]['minutes'] += $item['duty_minutes'];
                $sundayDutyByFac[$fk]['dates'][] = $item['schedule_date'];
            }
            usort($sundayDutyRecords, static fn (array $a, array $b): int => strcmp($b['schedule_date'], $a['schedule_date']) ?: strcmp($a['faculty_name'], $b['faculty_name']));
        }
        $totalSundayDutyMinutes = array_sum(array_column($sundayDutyRecords, 'duty_minutes'));
        $sundayDutyPeopleCount = count($sundayDutyByFac);

        $holidayWeights = $this->holidayWeightsMap($dateFrom, $dateTo, $effectiveCampusIds, false);
        $totalHolidayDays = round(array_sum($holidayWeights), 2);
        $examDaysCount = $calendarDays->where('day_type', 'EXAM_DAY')->pluck('calendar_date')->map(fn ($d) => $d->toDateString())->unique()->count();
        $eventDaysCount = $calendarDays->where('day_type', 'EVENT')->pluck('calendar_date')->map(fn ($d) => $d->toDateString())->unique()->count();
        $overrideDaysCount = $calendarDays->where('day_type', 'WORKING_OVERRIDE')->pluck('calendar_date')->map(fn ($d) => $d->toDateString())->unique()->count();
        $nonSundayHolidayDays = 0.0;
        foreach ($holidayWeights as $hd => $wt) {
            if (! isset($sundayDates[$hd])) {
                $nonSundayHolidayDays += $wt;
            }
        }
        $netWorkingDays = max(0.0, round($totalCalendarDays - $nonSundayHolidayDays - $sundaysOffCount, 2));
        $preservedOcsTotal = array_sum(array_column($serializedDays, 'preserved_ocs_slots'));
        $preservedDprTotal = array_sum(array_column($serializedDays, 'preserved_dpr_tasks'));

        // Wing-wise holiday count map for per-person holiday attribution
        $campuses = Campus::query()
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('id', $effectiveCampusIds))
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name']);

        $campusHolidayWeights = [];
        $campusHolidayDaysTotals = [];
        $wingBreakdown = [];
        foreach ($campuses as $c) {
            $hw = $this->holidayWeightsMap($dateFrom, $dateTo, $c->id, false);
            $campusHolidayWeights[$c->id] = $hw;
            $campusHolidayDaysTotals[$c->id] = round(array_sum($hw), 2);
            $nonSundayWingHolidayDays = 0.0;
            foreach ($hw as $hd => $wt) {
                if (! isset($sundayDates[$hd])) {
                    $nonSundayWingHolidayDays += $wt;
                }
            }
            $wingEvents = $calendarDays->filter(fn (AcademicCalendarDay $d): bool => $d->campus_id === null || (int) $d->campus_id === (int) $c->id);
            $wingBreakdown[] = [
                'campus_id' => $c->id,
                'campus_code' => $c->code,
                'campus_name' => $c->name,
                'holiday_days' => $campusHolidayDaysTotals[$c->id],
                'exam_days' => $wingEvents->where('day_type', 'EXAM_DAY')->count(),
                'event_days' => $wingEvents->where('day_type', 'EVENT')->count(),
                'working_overrides' => $wingEvents->where('day_type', 'WORKING_OVERRIDE')->count(),
                'net_working_days' => max(0.0, round($totalCalendarDays - $nonSundayWingHolidayDays - $sundaysOffCount, 2)),
            ];
        }

        // Load leaves cleanly within range & scope
        $leaves = $preloadedLeaves;
        if ($leaves === null) {
            $leaves = SchemaMemo::hasTable('faculty_leaves')
                ? DateFilter::range(
                    FacultyLeave::query()
                        ->with(['faculty.homeCampus', 'user.campus', 'replacementUser:id,name', 'approvedBy:id,name'])
                        ->orderByDesc('leave_date')
                        ->orderByDesc('id'),
                    'leave_date',
                    $dateFrom,
                    $dateTo,
                )->get()
                : collect();
        }

        $floorOverrides = SchemaMemo::hasTable('floor_coverage_overrides')
            ? DateFilter::range(
                FloorCoverageOverride::query()->select(['original_floor_user_id', 'coverage_date']),
                'coverage_date',
                $dateFrom,
                $dateTo,
            )->get()->groupBy(fn (FloorCoverageOverride $o): string => "{$o->original_floor_user_id}|{$o->coverage_date->toDateString()}")
            : collect();

        $staffOverrides = SchemaMemo::hasTable('staff_coverage_overrides')
            ? DateFilter::range(
                StaffCoverageOverride::query()->where('is_active', true)->select(['original_user_id', 'coverage_date']),
                'coverage_date',
                $dateFrom,
                $dateTo,
            )->get()->groupBy(fn (StaffCoverageOverride $o): string => "{$o->original_user_id}|{$o->coverage_date->toDateString()}")
            : collect();

        // Filter leaves by scope & wing
        $scopedLeaves = $leaves->filter(function (FacultyLeave $lv) use ($viewer, $effectiveScope, $facultyId, $effectiveCampusIds): bool {
            if ($lv->user?->role === UserRole::PLATFORM_OWNER) {
                return false;
            }
            if ($effectiveScope === 'SELF') {
                return ($facultyId !== null && (int) $lv->faculty_id === $facultyId)
                    || ((int) $lv->user_id === (int) $viewer->id);
            }
            if ($facultyId !== null) {
                return (int) $lv->faculty_id === $facultyId;
            }
            if ($effectiveCampusIds !== null) {
                $lvCampusId = (int) ($lv->faculty?->home_campus_id ?? $lv->user?->campus_id ?? 0);
                $facMatches = $lv->faculty !== null && collect($effectiveCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $lv->faculty->isVisibleInCampus($cid));

                return $facMatches || in_array($lvCampusId, $effectiveCampusIds, true);
            }

            return true;
        })->values();

        // Build per-person leave-days summary
        $faculties = $preloadedFaculties;
        if ($faculties === null) {
            $fq = Faculty::query()->excludeAdminAccounts()->with('homeCampus')->orderBy('faculty_code');
            if ($facultyId !== null) {
                $fq->where('id', $facultyId);
            } elseif ($effectiveCampusIds !== null) {
                $fq->whereIn('home_campus_id', $effectiveCampusIds);
            }
            $faculties = $fq->get()->keyBy('id');
        }

        /** @var array<string, array<string, mixed>> $people */
        $people = [];
        $initPerson = function (
            string $key,
            string $name,
            string $code,
            string $roleLabel,
            ?int $pCampusId,
            string $campusCode,
        ) use (&$people, $campusHolidayDaysTotals, $totalHolidayDays, $totalCalendarDays): void {
            if (isset($people[$key])) {
                return;
            }
            $holDays = $pCampusId !== null && isset($campusHolidayDaysTotals[$pCampusId])
                ? $campusHolidayDaysTotals[$pCampusId]
                : $totalHolidayDays;
            $people[$key] = [
                'person_key' => $key,
                'name' => $name,
                'code' => $code,
                'role_label' => $roleLabel,
                'campus_id' => $pCampusId,
                'campus_code' => $campusCode,
                'wing_holiday_days' => $holDays,
                'approved_leave_days' => 0.0,
                'cl_days' => 0.0,
                'sl_days' => 0.0,
                'el_days' => 0.0,
                'od_days' => 0.0,
                'other_leave_days' => 0.0,
                'half_days_count' => 0,
                'pending_leave_days' => 0.0,
                'rejected_leave_days' => 0.0,
                'leave_on_holiday_days' => 0.0,
                'total_days_off' => $holDays,
                'net_working_days' => max(0.0, round($totalCalendarDays - $holDays, 2)),
                'covered_count' => 0,
                'uncovered_count' => 0,
                'leave_dates' => [],
            ];
        };

        if ($effectiveScope !== 'SELF') {
            foreach ($faculties as $fac) {
                if ($facultyId !== null && (int) $fac->id !== $facultyId) {
                    continue;
                }
                if ($effectiveCampusIds !== null && ! in_array((int) $fac->home_campus_id, $effectiveCampusIds, true)) {
                    continue;
                }
                $initPerson(
                    "FAC_{$fac->id}",
                    $fac->name,
                    $fac->faculty_code,
                    'Teacher / Faculty',
                    $fac->home_campus_id ? (int) $fac->home_campus_id : null,
                    $fac->homeCampus?->code ?? '—',
                );
            }
        } elseif ($facultyId !== null && $faculties->has($facultyId)) {
            $fac = $faculties->get($facultyId);
            $initPerson(
                "FAC_{$fac->id}",
                $fac->name,
                $fac->faculty_code,
                'Teacher / Faculty',
                $fac->home_campus_id ? (int) $fac->home_campus_id : null,
                $fac->homeCampus?->code ?? '—',
            );
        } else {
            $initPerson(
                "USR_{$viewer->id}",
                $viewer->name,
                $viewer->role?->value ?? 'STAFF',
                $viewer->role?->label() ?? 'Staff',
                $viewer->campus_id ? (int) $viewer->campus_id : null,
                $viewer->campus?->code ?? '—',
            );
        }

        $totalPersonalLeaveDays = 0.0;
        $approvedCount = 0;
        $pendingCount = 0;
        $rejectedCount = 0;
        $leaveEntries = [];

        foreach ($scopedLeaves as $lv) {
            $key = $lv->faculty_id !== null ? "FAC_{$lv->faculty_id}" : "USR_{$lv->user_id}";
            $pName = $lv->faculty?->name ?? $lv->user?->name ?? 'Unknown';
            $pCode = $lv->faculty?->faculty_code ?? ($lv->role_snapshot ?: ($lv->user?->role?->value ?? 'STAFF'));
            $pCampusId = $lv->faculty?->home_campus_id ?? $lv->user?->campus_id;
            $pCampusCode = $lv->faculty?->homeCampus?->code ?? $lv->user?->campus?->code ?? '—';
            $roleVal = $lv->role_snapshot ?: ($lv->user?->role?->value ?? ($lv->faculty_id !== null ? UserRole::TEACHER->value : 'STAFF'));
            $roleLabel = match ($roleVal) {
                UserRole::TEACHER->value => 'Teacher / Faculty',
                UserRole::FLOOR_INCHARGE->value => 'Floor Manager',
                UserRole::BUILDING_INCHARGE->value => 'Building Incharge',
                UserRole::SCHEDULER->value => 'Scheduler',
                UserRole::ACADEMIC_HEAD->value => 'Academic Head',
                UserRole::ADMIN_HEAD->value => 'Super Admin',
                UserRole::CA_ACCOUNTS->value => 'CA / Accounts',
                default => $roleVal,
            };

            $initPerson($key, $pName, $pCode, $roleLabel, $pCampusId ? (int) $pCampusId : null, $pCampusCode);

            $weight = $lv->dayWeight();
            $status = strtoupper((string) $lv->status);
            $dStr = $lv->leave_date->toDateString();
            $type = strtoupper(trim((string) ($lv->leave_type ?: 'CL')));
            $scope = strtoupper(trim((string) ($lv->leave_scope ?: 'FULL_DAY')));
            $isOnHoliday = isset(($pCampusId !== null && isset($campusHolidayWeights[(int) $pCampusId]) ? $campusHolidayWeights[(int) $pCampusId] : $holidayWeights)[$dStr]);

            $hasCoverage = $lv->replacement_user_id !== null
                || ($lv->user_id !== null && ($floorOverrides->has("{$lv->user_id}|{$dStr}") || $staffOverrides->has("{$lv->user_id}|{$dStr}")));

            if ($status === 'APPROVED') {
                $approvedCount++;
                $totalPersonalLeaveDays += $weight;
                $people[$key]['approved_leave_days'] = round($people[$key]['approved_leave_days'] + $weight, 2);
                if (in_array($type, ['CL', 'CASUAL', 'CASUAL_LEAVE'], true)) {
                    $people[$key]['cl_days'] = round($people[$key]['cl_days'] + $weight, 2);
                } elseif (in_array($type, ['SL', 'SICK', 'MEDICAL', 'SICK_LEAVE'], true)) {
                    $people[$key]['sl_days'] = round($people[$key]['sl_days'] + $weight, 2);
                } elseif (in_array($type, ['EL', 'EARNED', 'EARNED_LEAVE', 'PL'], true)) {
                    $people[$key]['el_days'] = round($people[$key]['el_days'] + $weight, 2);
                } elseif (in_array($type, ['OD', 'OFFICIAL_DUTY', 'ON_DUTY'], true)) {
                    $people[$key]['od_days'] = round($people[$key]['od_days'] + $weight, 2);
                } else {
                    $people[$key]['other_leave_days'] = round($people[$key]['other_leave_days'] + $weight, 2);
                }
                if ($weight < 1.0 || str_contains($scope, 'HALF')) {
                    $people[$key]['half_days_count']++;
                }
                if ($isOnHoliday) {
                    $people[$key]['leave_on_holiday_days'] = round($people[$key]['leave_on_holiday_days'] + $weight, 2);
                }
                if ($hasCoverage) {
                    $people[$key]['covered_count']++;
                } else {
                    $people[$key]['uncovered_count']++;
                }
                $people[$key]['leave_dates'][] = $dStr.($weight < 1.0 ? ' (½)' : '');
            } elseif ($status === 'PENDING') {
                $pendingCount++;
                $people[$key]['pending_leave_days'] = round($people[$key]['pending_leave_days'] + $weight, 2);
            } else {
                $rejectedCount++;
                $people[$key]['rejected_leave_days'] = round($people[$key]['rejected_leave_days'] + $weight, 2);
            }

            $leaveEntries[] = [
                'id' => $lv->id,
                'leave_date' => $dStr,
                'name' => $pName,
                'code' => $pCode,
                'role_label' => $roleLabel,
                'campus_code' => $pCampusCode,
                'leave_type' => $type,
                'leave_scope' => $scope,
                'days_count' => $weight,
                'status' => $status,
                'reason' => $lv->reason,
                'on_holiday' => $isOnHoliday,
                'replacement_name' => $lv->replacementUser?->name,
                'approved_by_name' => $lv->approvedBy?->name,
            ];
        }

        // Compute non-double-counted total_days_off & net_working_days
        $staffSummary = [];
        $peopleWithLeaves = 0;
        foreach ($people as $row) {
            if ($row['approved_leave_days'] > 0) {
                $peopleWithLeaves++;
            }
            $sunDuty = $sundayDutyByFac[$row['person_key']] ?? ['days' => 0, 'minutes' => 0, 'dates' => []];
            $row['sunday_off_days'] = $sundaysOffCount;
            $row['sunday_duty_days'] = $sunDuty['days'];
            $row['sunday_duty_minutes'] = $sunDuty['minutes'];
            $row['sunday_duty_dates'] = $sunDuty['dates'];
            $nonHolidayPersonalLeave = max(0.0, round($row['approved_leave_days'] - $row['leave_on_holiday_days'], 2));
            $row['total_days_off'] = round($row['wing_holiday_days'] + $nonHolidayPersonalLeave, 2);
            $row['net_working_days'] = max(0.0, round($totalCalendarDays - $row['total_days_off'], 2));
            $row['leave_dates'] = array_values(array_unique($row['leave_dates']));
            sort($row['leave_dates']);
            $staffSummary[] = $row;
        }

        usort($staffSummary, static function (array $a, array $b): int {
            $cmp = $b['approved_leave_days'] <=> $a['approved_leave_days'];

            return $cmp !== 0 ? $cmp : strcmp((string) $a['name'], (string) $b['name']);
        });

        // Monthly visual trend (Holiday Days vs Exam Days vs Personal Leave Days)
        $monthlyMap = [];
        foreach ($calendarDays as $cd) {
            $mk = $cd->calendar_date->format('Y-m');
            $ml = $cd->calendar_date->format('M Y');
            if (! isset($monthlyMap[$mk])) {
                $monthlyMap[$mk] = ['month' => $mk, 'label' => $ml, 'holiday_days' => 0.0, 'exam_days' => 0, 'personal_leave_days' => 0.0];
            }
            if (AcademicCalendarDay::isHolidayType((string) $cd->day_type)) {
                $monthlyMap[$mk]['holiday_days'] = round($monthlyMap[$mk]['holiday_days'] + $cd->effectiveWeight(), 2);
            } elseif ($cd->day_type === 'EXAM_DAY') {
                $monthlyMap[$mk]['exam_days']++;
            }
        }
        foreach ($scopedLeaves->where('status', 'APPROVED') as $lv) {
            $mk = $lv->leave_date->format('Y-m');
            $ml = $lv->leave_date->format('M Y');
            if (! isset($monthlyMap[$mk])) {
                $monthlyMap[$mk] = ['month' => $mk, 'label' => $ml, 'holiday_days' => 0.0, 'exam_days' => 0, 'personal_leave_days' => 0.0];
            }
            $monthlyMap[$mk]['personal_leave_days'] = round($monthlyMap[$mk]['personal_leave_days'] + $lv->dayWeight(), 2);
        }
        ksort($monthlyMap);

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'summary' => [
                'total_calendar_days' => $totalCalendarDays,
                'total_holiday_days' => $totalHolidayDays,
                'sunday_off_days' => $sundaysOffCount,
                'sunday_duty_count' => count($sundayDutyRecords),
                'sunday_duty_people_count' => $sundayDutyPeopleCount,
                'sunday_duty_hours' => round($totalSundayDutyMinutes / 60, 2),
                'exam_days_count' => $examDaysCount,
                'event_days_count' => $eventDaysCount,
                'working_override_days_count' => $overrideDaysCount,
                'net_working_days' => $netWorkingDays,
                'approved_leave_requests' => $approvedCount,
                'pending_leave_requests' => $pendingCount,
                'rejected_leave_requests' => $rejectedCount,
                'total_personal_leave_days' => round($totalPersonalLeaveDays, 2),
                'people_with_leaves_count' => $peopleWithLeaves,
                'preserved_ocs_slots' => $preservedOcsTotal,
                'preserved_dpr_tasks' => $preservedDprTotal,
            ],
            'wing_breakdown' => $wingBreakdown,
            'calendar_days' => $serializedDays,
            'sunday_duty_records' => $sundayDutyRecords,
            'staff_summary' => $staffSummary,
            'leave_entries' => $leaveEntries,
            'monthly_summary' => array_values($monthlyMap),
        ];
    }
}
