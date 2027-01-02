<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OperationalPolicy;
use App\Models\TaskTypeOption;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Support\DateFilter;
use Illuminate\Support\Collection;

final class PunctualityGovernanceService
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly ResolutionWindowService $windowService,
        private readonly DualNotificationService $notificationService,
        private readonly CrossWingBreakAnalysisService $breakAnalysisService,
        private readonly PenaltyLedgerService $penaltyLedgerService,
    ) {}

    /**
     * Automatically evaluate single-class late, post-lunch late notification, and rolling weekly late flags
     * whenever Floor Monitoring saves an attendance entry.
     */
    public function syncAndAlertForMonitoringLog(FacultyDprTask $task, MonitoringLog $log, User $actor): void
    {
        $task->loadMissing(['faculty.user.pushSubscriptions', 'faculty.homeCampus', 'substituteFaculty.user.pushSubscriptions', 'substituteFaculty.homeCampus', 'campus', 'creditCampus', 'room']);
        $effectiveFacId = (int) ($log->substitute_faculty_id ?? $task->substitute_faculty_id ?? $task->faculty_id ?? 0);
        $faculty = ($effectiveFacId > 0 && $effectiveFacId !== (int) $task->faculty_id)
            ? Faculty::query()->with(['user.pushSubscriptions', 'homeCampus'])->find($effectiveFacId)
            : $task->faculty;
        if ($faculty === null) {
            return;
        }

        $taskDate = $task->schedule_date->toDateString();
        $lateMins = ($log->status === MonitoringStatus::HELD && ! $log->teacher_arrived_on_time)
            ? $this->computeGenuineLateMinutes($task, $log)
            : 0;

        $this->penaltyLedgerService->syncAutoLatePenalty($task, $log, $lateMins, $actor);

        if ($lateMins <= 0) {
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $faculty->id)
                ->whereIn('flag_scope', ['SINGLE_LATE', 'LUNCH_LATE'])
                ->where('trigger_mode', 'AUTO_DETECTED')
                ->where('status', 'OPEN')
                ->tap(fn ($q) => DateFilter::eq($q, 'flag_date', $taskDate))
                ->update([
                    'status' => 'DISMISSED',
                    'resolution_note' => 'Auto-resolved after attendance/timing correction.',
                    'resolved_by_user_id' => $actor->id,
                    'resolved_at' => now(),
                ]);

            $this->reconcileWeeklyLateFlag($faculty, $taskDate, OperationalPolicy::forDate($taskDate), $actor);

            return;
        }

        $policy = OperationalPolicy::forDate($taskDate);
        $wingEffective = $this->resolveEffectiveWingPolicy($task, $policy, $taskDate);
        $lunchAlertMins = (int) $wingEffective['lunch_break_late_alert_minutes'];
        $wingCampus = $wingEffective['campus'];
        $win = $this->windowService->windowForDate($taskDate);
        $weekStart = $win['week_start'];

        // 1. Single-Class Late Flag (>= single_class_late_flag_minutes, default 5m)
        if ($lateMins >= $policy->single_class_late_flag_minutes) {
            $slotLabel = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
            $this->upsertAutoDetectedFlag(
                keys: [
                    'faculty_id' => $faculty->id,
                    'flag_scope' => 'SINGLE_LATE',
                    'flag_date' => $taskDate,
                ],
                attrs: [
                    'trigger_mode' => 'AUTO_DETECTED',
                    'week_start_date' => $weekStart,
                    'late_days_count' => 1,
                    'late_minutes_total' => $lateMins,
                    'trigger_reason' => "Late by {$lateMins}m on {$slotLabel} (threshold ≥{$policy->single_class_late_flag_minutes}m)",
                ],
            );
        }

        // 2. Post-Lunch Break Late Alert (>= lunch_break_late_alert_minutes, wing override or global default)
        if ($lateMins >= $lunchAlertMins && $this->isPostLunchTask($task, $policy, null, $wingCampus, $taskDate)) {
            $slotLabel = substr((string) $task->start_time, 0, 5);
            $actualIn = $log->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : '—';
            $wingTag = $wingCampus !== null ? " [{$wingCampus->code}]" : '';
            $reason = "Lunch break overrun{$wingTag}: returned {$lateMins}m late for post-lunch slot {$slotLabel} (Actual In {$actualIn}, alert threshold ≥{$lunchAlertMins}m).";

            $this->upsertAutoDetectedFlag(
                keys: [
                    'faculty_id' => $faculty->id,
                    'flag_scope' => 'LUNCH_LATE',
                    'flag_date' => $taskDate,
                ],
                attrs: [
                    'trigger_mode' => 'AUTO_DETECTED',
                    'week_start_date' => $weekStart,
                    'late_days_count' => 1,
                    'late_minutes_total' => $lateMins,
                    'trigger_reason' => $reason,
                ],
            );

            $adminHeads = User::query()
                ->where('role', UserRole::ADMIN_HEAD->value)
                ->where('is_active', true)
                ->with('pushSubscriptions')
                ->get();

            foreach ($adminHeads as $head) {
                $this->notificationService->notifyChange(
                    faculty: $faculty,
                    targetUser: $head,
                    scheduleDate: $taskDate,
                    eventType: 'LUNCH_BREAK_LATE_ALERT',
                    eventLabel: 'Lunch Break Late Alert',
                    title: "Lunch Late Alert: {$faculty->faculty_code} (+{$lateMins}m)",
                    reason: $reason,
                    changes: [
                        ['field' => 'Post-Lunch Slot', 'old' => $slotLabel, 'new' => $actualIn],
                        ['field' => 'Lunch Delay', 'old' => '0m', 'new' => "+{$lateMins}m (≥{$lunchAlertMins}m)"],
                    ],
                    actor: $actor,
                    targetUrl: '/reports',
                );
            }
        }

        // 3. Rolling Weekly Multi-Day Cumulative Flag (default: >= 3 late days / >= 8m total)
        $weekTasksQuery = FacultyDprTask::query()
            ->with('monitoringLog')
            ->where(function ($fq) use ($faculty): void {
                $fq->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $faculty->id));
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value);
        $weekTasks = DateFilter::range($weekTasksQuery, 'schedule_date', $win['week_start'], $win['week_end'])->get();

        $lateDates = [];
        $weeklyLateTotal = 0;
        foreach ($weekTasks as $wt) {
            if ($wt->monitoringLog === null) {
                continue;
            }
            $wtEffectiveFacId = (int) ($wt->monitoringLog->substitute_faculty_id ?? $wt->substitute_faculty_id ?? $wt->faculty_id ?? 0);
            if ($wtEffectiveFacId !== (int) $faculty->id) {
                continue;
            }
            $wm = $this->computeGenuineLateMinutes($wt, $wt->monitoringLog);
            if ($wm > 0) {
                $lateDates[$wt->schedule_date->toDateString()] = true;
                $weeklyLateTotal += $wm;
            }
        }

        $lateDaysCount = count($lateDates);
        $shouldFlagWeekly = $this->shouldTriggerWeeklyFlag($lateDaysCount, $weeklyLateTotal, $policy);

        if ($shouldFlagWeekly) {
            $this->upsertAutoDetectedFlag(
                keys: [
                    'faculty_id' => $faculty->id,
                    'flag_scope' => 'WEEKLY_LATE',
                    'week_start_date' => $weekStart,
                ],
                attrs: [
                    'trigger_mode' => 'AUTO_DETECTED',
                    'flag_date' => $taskDate,
                    'late_days_count' => $lateDaysCount,
                    'late_minutes_total' => $weeklyLateTotal,
                    'trigger_reason' => "Weekly cumulative late: {$lateDaysCount} days, {$weeklyLateTotal}m total (rule: {$policy->weekly_late_days_threshold}d / {$policy->weekly_late_total_minutes_threshold}m)",
                ],
            );
        }
    }

    /**
     * Evaluate live flag candidates & merge with persisted TeacherPunctualityFlag rows for Academic Head.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function evaluateOverviewFlags(
        Collection $tasks,
        string $dateFrom,
        string $dateTo,
        ?int $facultyId = null,
        int|array|null $campusId = null,
    ): array {
        $policy = OperationalPolicy::forDate($dateTo);

        $computedCandidates = [];
        $weeklyBuckets = [];
        $dayTasksIndex = $tasks->groupBy(
            fn (FacultyDprTask $t): string => ($t->faculty_id ?? 0).'::'.$t->schedule_date->toDateString()
        );

        foreach ($tasks as $t) {
            $log = $t->monitoringLog;
            if ($log === null) {
                continue;
            }
            $effFacId = (int) ($log->substitute_faculty_id ?? $t->substitute_faculty_id ?? $t->faculty_id ?? 0);
            $fac = ($effFacId > 0 && $effFacId !== (int) $t->faculty_id)
                ? ($log->substituteFaculty ?? $t->substituteFaculty ?? Faculty::query()->with('homeCampus')->find($effFacId))
                : $t->faculty;
            if ($fac === null) {
                continue;
            }
            $lateMins = $this->computeGenuineLateMinutes($t, $log);
            if ($lateMins <= 0) {
                continue;
            }

            $dStr = $t->schedule_date->toDateString();
            $dayPolicy = OperationalPolicy::forDate($dStr);
            $win = $this->windowService->windowForDate($dStr);
            $wk = $win['week_start'];

            if ($lateMins >= $dayPolicy->single_class_late_flag_minutes) {
                $slotLabel = substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5);
                $computedCandidates[] = [
                    'candidate_key' => "SINGLE_LATE::{$fac->id}::{$dStr}::{$t->id}",
                    'faculty_id' => $fac->id,
                    'faculty_code' => $fac->faculty_code,
                    'faculty_name' => $fac->name,
                    'campus_code' => $fac->homeCampus?->code ?? ($t->campus?->code ?? 'NA'),
                    'flag_scope' => 'SINGLE_LATE',
                    'flag_date' => $dStr,
                    'week_start_date' => $wk,
                    'week_label' => $win['week_label'],
                    'late_days_count' => 1,
                    'late_minutes_total' => $lateMins,
                    'trigger_reason' => "Single class late +{$lateMins}m on {$slotLabel} (≥{$dayPolicy->single_class_late_flag_minutes}m)",
                ];
            }

            $dayGroupKey = "{$fac->id}::{$dStr}";
            $preloadedDayTasks = $dayTasksIndex->get($dayGroupKey);
            $wingEffective = $this->resolveEffectiveWingPolicy($t, $dayPolicy, $dStr);
            $lunchAlertMins = (int) $wingEffective['lunch_break_late_alert_minutes'];
            $wingCampus = $wingEffective['campus'];
            if ($lateMins >= $lunchAlertMins && $this->isPostLunchTask($t, $dayPolicy, $preloadedDayTasks, $wingCampus, $dStr)) {
                $slotStart = substr((string) $t->start_time, 0, 5);
                $actualIn = substr((string) $log->actual_in_time, 0, 5);
                $wingTag = $wingCampus !== null ? " [{$wingCampus->code}]" : '';
                $computedCandidates[] = [
                    'candidate_key' => "LUNCH_LATE::{$fac->id}::{$dStr}::{$t->id}",
                    'faculty_id' => $fac->id,
                    'faculty_code' => $fac->faculty_code,
                    'faculty_name' => $fac->name,
                    'campus_code' => $fac->homeCampus?->code ?? ($t->campus?->code ?? 'NA'),
                    'flag_scope' => 'LUNCH_LATE',
                    'flag_date' => $dStr,
                    'week_start_date' => $wk,
                    'week_label' => $win['week_label'],
                    'late_days_count' => 1,
                    'late_minutes_total' => $lateMins,
                    'trigger_reason' => "Post-lunch late{$wingTag} +{$lateMins}m at {$actualIn} for {$slotStart} (alert ≥{$lunchAlertMins}m)",
                ];
            }

            $wbKey = "{$fac->id}::{$wk}";
            if (! isset($weeklyBuckets[$wbKey])) {
                $weeklyBuckets[$wbKey] = [
                    'faculty' => $fac,
                    'campus_code' => $fac->homeCampus?->code ?? ($t->campus?->code ?? 'NA'),
                    'week_start' => $wk,
                    'week_label' => $win['week_label'],
                    'last_date' => $dStr,
                    'late_dates' => [],
                    'late_minutes' => 0,
                ];
            }
            $weeklyBuckets[$wbKey]['late_dates'][$dStr] = true;
            $weeklyBuckets[$wbKey]['late_minutes'] += $lateMins;
            if ($dStr > $weeklyBuckets[$wbKey]['last_date']) {
                $weeklyBuckets[$wbKey]['last_date'] = $dStr;
            }
        }

        foreach ($weeklyBuckets as $wb) {
            $daysCount = count($wb['late_dates']);
            $minsTotal = (int) $wb['late_minutes'];
            $wkPolicy = OperationalPolicy::forDate($wb['last_date']);
            if ($this->shouldTriggerWeeklyFlag($daysCount, $minsTotal, $wkPolicy)) {
                /** @var Faculty $fac */
                $fac = $wb['faculty'];
                $computedCandidates[] = [
                    'candidate_key' => "WEEKLY_LATE::{$fac->id}::{$wb['week_start']}",
                    'faculty_id' => $fac->id,
                    'faculty_code' => $fac->faculty_code,
                    'faculty_name' => $fac->name,
                    'campus_code' => $wb['campus_code'],
                    'flag_scope' => 'WEEKLY_LATE',
                    'flag_date' => $wb['last_date'],
                    'week_start_date' => $wb['week_start'],
                    'week_label' => $wb['week_label'],
                    'late_days_count' => $daysCount,
                    'late_minutes_total' => $minsTotal,
                    'trigger_reason' => "Weekly late breach: {$daysCount} day(s), {$minsTotal}m total (policy: {$wkPolicy->weekly_late_days_threshold}d / {$wkPolicy->weekly_late_total_minutes_threshold}m)",
                ];
            }
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }
        $flagsQuery = TeacherPunctualityFlag::query()
            ->with(['faculty.homeCampus', 'flaggedBy:id,name', 'resolvedBy:id,name'])
            ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusIds !== null, fn ($q) => $q->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIds)))
            ->orderByDesc('id');
        DateFilter::range($flagsQuery, 'flag_date', $dateFrom, $dateTo);
        $persistedFlags = $flagsQuery
            ->get()
            ->map(fn (TeacherPunctualityFlag $f): array => [
                'id' => $f->id,
                'faculty_id' => $f->faculty_id,
                'faculty_code' => $f->faculty?->faculty_code,
                'faculty_name' => $f->faculty?->name,
                'campus_code' => $f->faculty?->homeCampus?->code ?? 'NA',
                'flag_scope' => $f->flag_scope,
                'trigger_mode' => $f->trigger_mode,
                'flag_date' => $f->flag_date->toDateString(),
                'week_start_date' => $f->week_start_date->toDateString(),
                'late_days_count' => $f->late_days_count,
                'late_minutes_total' => $f->late_minutes_total,
                'trigger_reason' => $f->trigger_reason,
                'status' => $f->status,
                'flagged_by_name' => $f->flaggedBy?->name ?? 'System Rule',
                'resolved_by_name' => $f->resolvedBy?->name,
                'resolution_note' => $f->resolution_note,
            ])
            ->values()
            ->all();

        return [
            'thresholds' => [
                'single_class_late_flag_minutes' => $policy->single_class_late_flag_minutes,
                'weekly_late_days_threshold' => $policy->weekly_late_days_threshold,
                'weekly_late_total_minutes_threshold' => $policy->weekly_late_total_minutes_threshold,
                'weekly_flag_require_both' => $policy->weekly_flag_require_both,
                'lunch_break_enabled' => (bool) ($policy->lunch_break_enabled ?? true),
                'lunch_break_late_alert_minutes' => $policy->lunch_break_late_alert_minutes,
                'lunch_window' => (bool) ($policy->lunch_break_enabled ?? true)
                    ? "{$policy->lunch_window_start}–{$policy->lunch_window_end}"
                    : 'Off',
            ],
            'live_candidates' => $computedCandidates,
            'persisted_flags' => $persistedFlags,
        ];
    }

    public function computeGenuineLateMinutes(FacultyDprTask $task, MonitoringLog $log): int
    {
        if (
            $log->teacher_arrived_on_time
            || $log->status !== MonitoringStatus::HELD
            || $log->actual_in_time === null
            || (string) $task->source === 'SHIFT_EXTENSION'
        ) {
            return 0;
        }

        $schedStart = $this->clashService->toMinutes((string) $task->start_time);
        if ((bool) ($task->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::hasSchema()) {
            $firstActiveStart = null;
            foreach (EffectiveSegmentResolver::activeSegmentsForTask($task) as $seg) {
                if (in_array($seg['segment_kind'], [
                    \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true)) {
                    continue;
                }
                if ($firstActiveStart === null || $seg['start_min'] < $firstActiveStart) {
                    $firstActiveStart = $seg['start_min'];
                }
            }
            if ($firstActiveStart === null) {
                return 0;
            }
            $schedStart = $firstActiveStart;
        }

        $actualIn = $this->clashService->toMinutes((string) $log->actual_in_time);

        return max(0, $actualIn - $schedStart);
    }

    /**
     * @param  Collection<int, FacultyDprTask>|null  $preloadedDayTasks
     */
    public function isPostLunchTask(
        FacultyDprTask $task,
        OperationalPolicy $policy,
        ?Collection $preloadedDayTasks = null,
        ?Campus $wingCampus = null,
        ?string $dateYmd = null,
    ): bool {
        if ($task->faculty_id === null || CrossWingBreakAnalysisService::isBreakSlot($task->task_type)) {
            return false;
        }

        $dateStr = $dateYmd ?? $task->schedule_date->toDateString();
        $dayTasks = $preloadedDayTasks !== null
            ? $preloadedDayTasks->sortBy('start_time')->values()
            : DateFilter::eq(
                FacultyDprTask::query()
                    ->with('campus')
                    ->where('faculty_id', $task->faculty_id)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                    ->orderBy('start_time'),
                'schedule_date',
                $dateStr,
            )->get();

        $task->loadMissing(['campus', 'creditCampus']);
        $resolvedWing = $wingCampus ?? $task->campus ?? $task->creditCampus;
        $effectiveBreak = $this->breakAnalysisService->resolveEffectiveBreakPolicy($dayTasks, $policy, $resolvedWing, $dateStr);
        $resolvedLunch = $this->breakAnalysisService->resolveLunchWindow($dayTasks, $policy, $resolvedWing, $dateStr);
        $lunchStart = $resolvedLunch['start'];
        $lunchEnd = $resolvedLunch['end'];
        $hasExplicitLunch = $resolvedLunch['has_explicit_lunch'];

        // Do not fire post-lunch alerts when default lunch break is disabled and no explicit lunch slot exists.
        if (! $hasExplicitLunch && ! ($effectiveBreak['lunch_break_enabled'] ?? true)) {
            return false;
        }

        $dutyTasks = $dayTasks
            ->filter(fn (FacultyDprTask $dt): bool => TaskTypeOption::countsTowardDutyHoursFor($dt->task_type, $dateStr))
            ->sortBy('start_time')
            ->values();

        $hasMorningWork = $hasExplicitLunch || $dutyTasks->contains(
            fn (FacultyDprTask $dt): bool => $this->clashService->toMinutes((string) $dt->end_time) <= $lunchEnd
        );

        if (! $hasMorningWork) {
            return false;
        }

        $firstPostLunch = $dutyTasks->first(function (FacultyDprTask $dt) use ($lunchStart, $lunchEnd): bool {
            $s = $this->clashService->toMinutes((string) $dt->start_time);

            return $s >= $lunchStart && $s <= ($lunchEnd + 60);
        });

        return $firstPostLunch !== null && $firstPostLunch->id === $task->id;
    }

    public function shouldTriggerWeeklyFlag(int $lateDays, int $lateMinutesTotal, OperationalPolicy $policy): bool
    {
        $daysHit = $lateDays >= $policy->weekly_late_days_threshold;
        $minsHit = $lateMinutesTotal >= $policy->weekly_late_total_minutes_threshold;

        if ($policy->weekly_flag_require_both) {
            return $daysHit && $minsHit;
        }

        return $daysHit || $minsHit;
    }

    /**
     * Recompute an open AUTO_DETECTED WEEKLY_LATE flag after a day's late minutes are corrected down.
     * Dismisses the flag cleanly if weekly totals drop below threshold; otherwise refreshes its counts.
     */
    private function reconcileWeeklyLateFlag(
        Faculty $faculty,
        string $taskDate,
        OperationalPolicy $policy,
        User $actor,
    ): void {
        $win = $this->windowService->windowForDate($taskDate);
        $openWeeklyFlag = TeacherPunctualityFlag::query()
            ->where('faculty_id', $faculty->id)
            ->where('flag_scope', 'WEEKLY_LATE')
            ->where('trigger_mode', 'AUTO_DETECTED')
            ->where('status', 'OPEN')
            ->tap(fn ($q) => DateFilter::eq($q, 'week_start_date', $win['week_start']))
            ->first();

        if ($openWeeklyFlag === null) {
            return;
        }

        $weekTasksQuery = FacultyDprTask::query()
            ->with('monitoringLog')
            ->where('faculty_id', $faculty->id)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value);
        $weekTasks = DateFilter::range($weekTasksQuery, 'schedule_date', $win['week_start'], $win['week_end'])->get();

        $lateDates = [];
        $weeklyLateTotal = 0;
        foreach ($weekTasks as $wt) {
            if ($wt->monitoringLog === null) {
                continue;
            }
            $wm = $this->computeGenuineLateMinutes($wt, $wt->monitoringLog);
            if ($wm > 0) {
                $lateDates[$wt->schedule_date->toDateString()] = true;
                $weeklyLateTotal += $wm;
            }
        }

        $lateDaysCount = count($lateDates);
        if (! $this->shouldTriggerWeeklyFlag($lateDaysCount, $weeklyLateTotal, $policy)) {
            $openWeeklyFlag->update([
                'late_days_count' => $lateDaysCount,
                'late_minutes_total' => $weeklyLateTotal,
                'status' => 'DISMISSED',
                'resolution_note' => 'Auto-resolved after attendance/timing correction dropped weekly total below threshold.',
                'resolved_by_user_id' => $actor->id,
                'resolved_at' => now(),
            ]);

            return;
        }

        $openWeeklyFlag->update([
            'late_days_count' => $lateDaysCount,
            'late_minutes_total' => $weeklyLateTotal,
            'trigger_reason' => "Weekly cumulative late: {$lateDaysCount} days, {$weeklyLateTotal}m total (rule: {$policy->weekly_late_days_threshold}d / {$policy->weekly_late_total_minutes_threshold}m)",
        ]);
    }

    /**
     * Create or refresh an auto-detected flag without clobbering already ACKNOWLEDGED/DISMISSED flags.
     *
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attrs
     */
    private function upsertAutoDetectedFlag(array $keys, array $attrs): void
    {
        $flag = TeacherPunctualityFlag::query()->firstOrNew($keys);
        if (! $flag->exists) {
            $flag->status = 'OPEN';
        }
        $flag->fill($attrs);
        $flag->save();
    }

    /**
     * @return array{
     *   campus: ?Campus,
     *   lunch_window_start: string,
     *   lunch_window_end: string,
     *   mid_break_max_minutes: int,
     *   cross_wing_transit_max_minutes: int,
     *   lunch_break_late_alert_minutes: int,
     *   is_wing_override: bool
     * }
     */
    private function resolveEffectiveWingPolicy(FacultyDprTask $task, OperationalPolicy $globalPolicy, ?string $dateYmd = null): array
    {
        $task->loadMissing(['campus', 'creditCampus', 'faculty.homeCampus']);
        $campus = $task->campus ?? $task->creditCampus ?? $task->faculty?->homeCampus;

        if ($campus !== null) {
            return array_merge($campus->effectiveBreakPolicy($globalPolicy, $dateYmd), ['campus' => $campus]);
        }

        return [
            'campus' => null,
            'lunch_window_start' => $globalPolicy->lunch_window_start,
            'lunch_window_end' => $globalPolicy->lunch_window_end,
            'mid_break_max_minutes' => (int) $globalPolicy->mid_break_max_minutes,
            'cross_wing_transit_max_minutes' => (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
            'lunch_break_late_alert_minutes' => (int) $globalPolicy->lunch_break_late_alert_minutes,
            'is_wing_override' => false,
        ];
    }
}
