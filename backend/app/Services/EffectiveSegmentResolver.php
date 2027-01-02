<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FacultyDprTask;
use App\Models\FacultyDprTaskSegment;
use App\Models\TaskTypeOption;
use App\Support\SchemaMemo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth resolving effective minute-level teacher ownership
 * for both normal (unshifted) and mid-lecture-shifted FacultyDprTask records.
 */
final class EffectiveSegmentResolver
{
    public static function hasSchema(): bool
    {
        return SchemaMemo::hasTable('faculty_dpr_task_segments')
            && SchemaMemo::hasColumn('faculty_dpr_tasks', 'has_mid_lecture_shift');
    }

    public static function toMinutes(string $time): int
    {
        $parts = explode(':', substr(trim($time), 0, 5));

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }

    public static function toHis(int $minutes): string
    {
        $clamped = max(0, min(1439, $minutes));

        return sprintf('%02d:%02d:00', intdiv($clamped, 60), $clamped % 60);
    }

    public static function toHm(string $time): string
    {
        return substr(trim($time), 0, 5);
    }

    /**
     * Load active segments for a collection of tasks without triggering lazy loading.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     */
    public static function preloadActiveSegments(Collection $tasks): void
    {
        if ($tasks->isEmpty() || ! self::hasSchema()) {
            return;
        }
        $shifted = $tasks->filter(
            static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false) && ! $t->relationLoaded('activeSegments')
        );
        if ($shifted->isEmpty()) {
            return;
        }
        $grouped = FacultyDprTaskSegment::query()
            ->with(['assignedFaculty:id,faculty_code,name,subject', 'originalFaculty:id,faculty_code,name', 'campus:id,code', 'room:id,room_no'])
            ->whereIn('dpr_task_id', $shifted->pluck('id')->all())
            ->where('is_active', true)
            ->orderBy('segment_order')
            ->get()
            ->groupBy('dpr_task_id');

        foreach ($shifted as $task) {
            $task->setRelation('activeSegments', $grouped->get($task->id, collect()));
        }
    }

    /**
     * Return active normalized segments for a task (falling back to 1 virtual segment when unshifted).
     *
     * @return list<array{
     *   id: int|null,
     *   segment_order: int,
     *   start_time: string,
     *   end_time: string,
     *   start_min: int,
     *   end_min: int,
     *   duration_minutes: int,
     *   assigned_faculty_id: int|null,
     *   assigned_faculty_code: string|null,
     *   assigned_faculty_name: string|null,
     *   original_faculty_id: int|null,
     *   campus_id: int,
     *   credit_campus_id: int,
     *   building_id: int|null,
     *   room_id: int|null,
     *   segment_kind: string,
     *   outgoing_disposition: string|null,
     *   target_dpr_task_id: int|null,
     *   source_dpr_task_id: int|null,
     *   handover_note: string|null,
     *   dsp_subject_mismatch: bool,
     *   is_virtual: bool
     * }>
     */
    public static function activeSegmentsForTask(FacultyDprTask $task): array
    {
        if ((bool) ($task->has_mid_lecture_shift ?? false) && self::hasSchema()) {
            /** @var Collection<int, FacultyDprTaskSegment> $segs */
            $segs = $task->relationLoaded('activeSegments')
                ? $task->activeSegments
                : FacultyDprTaskSegment::query()
                    ->with(['assignedFaculty:id,faculty_code,name'])
                    ->where('dpr_task_id', $task->id)
                    ->where('is_active', true)
                    ->orderBy('segment_order')
                    ->get();

            if ($segs->isNotEmpty()) {
                return $segs->map(static function (FacultyDprTaskSegment $s): array {
                    $st = self::toHis(self::toMinutes((string) $s->start_time));
                    $en = self::toHis(self::toMinutes((string) $s->end_time));
                    $sMin = self::toMinutes($st);
                    $eMin = self::toMinutes($en);

                    return [
                        'id' => (int) $s->id,
                        'segment_order' => (int) $s->segment_order,
                        'start_time' => $st,
                        'end_time' => $en,
                        'start_min' => $sMin,
                        'end_min' => $eMin,
                        'duration_minutes' => max(0, $eMin - $sMin),
                        'assigned_faculty_id' => $s->assigned_faculty_id !== null ? (int) $s->assigned_faculty_id : null,
                        'assigned_faculty_code' => $s->relationLoaded('assignedFaculty') ? $s->assignedFaculty?->faculty_code : null,
                        'assigned_faculty_name' => $s->relationLoaded('assignedFaculty') ? $s->assignedFaculty?->name : null,
                        'original_faculty_id' => $s->original_faculty_id !== null ? (int) $s->original_faculty_id : null,
                        'campus_id' => (int) $s->campus_id,
                        'credit_campus_id' => (int) $s->credit_campus_id,
                        'building_id' => $s->building_id !== null ? (int) $s->building_id : null,
                        'room_id' => $s->room_id !== null ? (int) $s->room_id : null,
                        'segment_kind' => (string) $s->segment_kind,
                        'outgoing_disposition' => $s->outgoing_disposition,
                        'target_dpr_task_id' => $s->target_dpr_task_id !== null ? (int) $s->target_dpr_task_id : null,
                        'source_dpr_task_id' => $s->source_dpr_task_id !== null ? (int) $s->source_dpr_task_id : null,
                        'handover_note' => $s->handover_note,
                        'dsp_subject_mismatch' => (bool) $s->dsp_subject_mismatch,
                        'is_virtual' => false,
                    ];
                })->values()->all();
            }
        }

        $log = $task->relationLoaded('monitoringLog') ? $task->monitoringLog : null;
        $subFacId = $log?->substitute_faculty_id ?? $task->substitute_faculty_id;
        $ownerFacId = $subFacId !== null ? (int) $subFacId : ($task->faculty_id !== null ? (int) $task->faculty_id : null);
        $ownerFacCode = null;
        $ownerFacName = null;
        if ($log !== null && $log->relationLoaded('substituteFaculty') && $log->substituteFaculty !== null) {
            $ownerFacCode = $log->substituteFaculty->faculty_code;
            $ownerFacName = $log->substituteFaculty->name;
        } elseif ($task->relationLoaded('substituteFaculty') && $task->substituteFaculty !== null) {
            $ownerFacCode = $task->substituteFaculty->faculty_code;
            $ownerFacName = $task->substituteFaculty->name;
        } elseif ($task->relationLoaded('faculty') && $task->faculty !== null) {
            $ownerFacCode = $task->faculty->faculty_code;
            $ownerFacName = $task->faculty->name;
        }

        $st = self::toHis(self::toMinutes((string) $task->start_time));
        $en = self::toHis(self::toMinutes((string) $task->end_time));
        $sMin = self::toMinutes($st);
        $eMin = self::toMinutes($en);

        return [[
            'id' => null,
            'segment_order' => 1,
            'start_time' => $st,
            'end_time' => $en,
            'start_min' => $sMin,
            'end_min' => $eMin,
            'duration_minutes' => max(0, $eMin - $sMin),
            'assigned_faculty_id' => $ownerFacId,
            'assigned_faculty_code' => $ownerFacCode,
            'assigned_faculty_name' => $ownerFacName,
            'original_faculty_id' => $task->faculty_id !== null ? (int) $task->faculty_id : null,
            'campus_id' => (int) $task->campus_id,
            'credit_campus_id' => (int) ($task->credit_campus_id ?? $task->campus_id),
            'building_id' => $task->building_id !== null ? (int) $task->building_id : null,
            'room_id' => $task->room_id !== null ? (int) $task->room_id : null,
            'segment_kind' => FacultyDprTaskSegment::KIND_PRIMARY,
            'outgoing_disposition' => null,
            'target_dpr_task_id' => null,
            'source_dpr_task_id' => null,
            'handover_note' => null,
            'dsp_subject_mismatch' => false,
            'is_virtual' => true,
        ]];
    }

    /**
     * Exact credited minutes for a faculty on a task, clipping mid-lecture segments
     * against MonitoringLog actual_in_time / actual_out_time when recorded.
     */
    public static function creditMinutesForFacultyTask(FacultyDprTask $task, ?int $facultyId = null): int
    {
        $log = $task->relationLoaded('monitoringLog') ? $task->monitoringLog : $task->monitoringLog;
        if ($log === null) {
            return 0;
        }

        $statusVal = $log->status instanceof \BackedEnum ? (string) $log->status->value : (string) $log->status;
        $activityVal = $log->hui_activity instanceof \BackedEnum ? (string) $log->hui_activity->value : (string) $log->hui_activity;
        if (
            in_array($statusVal, ['NAHI_HUA', 'CHHUTTI', 'CANCELLED'], true)
            || $activityVal === 'SELF_STUDY'
            || (int) $log->credit_minutes <= 0
        ) {
            return 0;
        }

        if (! (bool) ($task->has_mid_lecture_shift ?? false) || ! self::hasSchema()) {
            if ($facultyId !== null && $log->credit_faculty_id !== null && (int) $log->credit_faculty_id !== $facultyId) {
                return 0;
            }

            return max(0, (int) $log->credit_minutes);
        }

        $segments = self::activeSegmentsForTask($task);
        // Preserve existing teacher_arrived_on_time wait-time protection rule from FloorMonitoringController.
        $inStr = $log->effectiveTeacherInTime((string) $task->start_time);
        $outStr = $log->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null;
        $hasClockWindow = $inStr !== null && $outStr !== null && $outStr > $inStr;
        $winStart = $hasClockWindow ? self::toMinutes($inStr) : null;
        $winEnd = $hasClockWindow ? self::toMinutes($outStr) : null;

        $total = 0;
        foreach ($segments as $seg) {
            if ($seg['assigned_faculty_id'] === null) {
                continue;
            }
            if (in_array($seg['segment_kind'], [
                FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
            ], true)) {
                continue;
            }
            if ($facultyId !== null && (int) $seg['assigned_faculty_id'] !== $facultyId) {
                continue;
            }

            if ($hasClockWindow && $winStart !== null && $winEnd !== null) {
                $total += max(0, min($seg['end_min'], $winEnd) - max($seg['start_min'], $winStart));
            } else {
                // No exit clock yet: allocate proportionally against logged credit_minutes.
                $taskDur = max(1, self::toMinutes((string) $task->end_time) - self::toMinutes((string) $task->start_time));
                $total += (int) round(((int) $log->credit_minutes) * ($seg['duration_minutes'] / $taskDur));
            }
        }

        return max(0, $total);
    }

    /**
     * Scheduled active teaching minutes across one or more days using segment splits when shifted.
     * Falls back to CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks() for unshifted days
     * so existing unshifted report numbers remain 100% unchanged.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     */
    public static function scheduledMinutesForTasks(Collection $tasks, ?int $facultyId = null): int
    {
        if ($tasks->isEmpty()) {
            return 0;
        }
        $hasAnyShifted = $tasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
        if (! $hasAnyShifted || ! self::hasSchema()) {
            return CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($tasks);
        }

        $total = 0;
        $byDate = $tasks->groupBy(static fn (FacultyDprTask $t): string => $t->schedule_date instanceof \DateTimeInterface
            ? $t->schedule_date->format('Y-m-d')
            : substr((string) $t->schedule_date, 0, 10));

        foreach ($byDate as $dStr => $dayTasks) {
            $dayHasShifted = $dayTasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
            if (! $dayHasShifted) {
                $total += CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($dayTasks);
                continue;
            }

            if ($facultyId !== null) {
                $intervals = [];
                foreach ($dayTasks as $dt) {
                    if (CrossWingBreakAnalysisService::isBreakSlot($dt->task_type) || ! TaskTypeOption::countsTowardDutyHoursFor($dt->task_type, (string) $dStr)) {
                        continue;
                    }
                    foreach (self::activeSegmentsForTask($dt) as $seg) {
                        if ($seg['assigned_faculty_id'] === null || (int) $seg['assigned_faculty_id'] !== $facultyId) {
                            continue;
                        }
                        if (in_array($seg['segment_kind'], [
                            FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)) {
                            continue;
                        }
                        if ($seg['end_min'] > $seg['start_min']) {
                            $intervals[] = [$seg['start_min'], $seg['end_min']];
                        }
                    }
                }
                $total += self::mergeIntervalMinutes($intervals);
                continue;
            }

            // Aggregate ALL view: sum per assigned faculty's unique teaching intervals (matching credit sum semantics).
            $byFac = [];
            foreach ($dayTasks as $dt) {
                if (CrossWingBreakAnalysisService::isBreakSlot($dt->task_type) || ! TaskTypeOption::countsTowardDutyHoursFor($dt->task_type, (string) $dStr)) {
                    continue;
                }
                foreach (self::activeSegmentsForTask($dt) as $seg) {
                    if ($seg['assigned_faculty_id'] === null) {
                        continue;
                    }
                    if (in_array($seg['segment_kind'], [
                        FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        continue;
                    }
                    if ($seg['end_min'] > $seg['start_min']) {
                        $byFac[(int) $seg['assigned_faculty_id']][] = [$seg['start_min'], $seg['end_min']];
                    }
                }
            }
            foreach ($byFac as $intervals) {
                $total += self::mergeIntervalMinutes($intervals);
            }
        }

        return $total;
    }

    /**
     * Per-teacher credit breakdown for shifted tasks (shown alongside the physical room MonitoringLog clock).
     *
     * @return list<array<string, mixed>>
     */
    public static function segmentCreditsForTask(FacultyDprTask $task): array
    {
        if (! (bool) ($task->has_mid_lecture_shift ?? false) || ! self::hasSchema()) {
            return [];
        }
        $log = $task->relationLoaded('monitoringLog') ? $task->monitoringLog : $task->monitoringLog;
        if ($log === null) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach (self::activeSegmentsForTask($task) as $seg) {
            $fid = $seg['assigned_faculty_id'];
            if ($fid === null || isset($seen[$fid])) {
                continue;
            }
            if (in_array($seg['segment_kind'], [
                FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
            ], true)) {
                continue;
            }
            $seen[$fid] = true;
            $out[] = [
                'faculty_id' => $fid,
                'faculty_code' => $seg['assigned_faculty_code'],
                'faculty_name' => $seg['assigned_faculty_name'],
                'credit_minutes' => self::creditMinutesForFacultyTask($task, $fid),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $intervals
     */
    private static function mergeIntervalMinutes(array $intervals): int
    {
        if ($intervals === []) {
            return 0;
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as $iv) {
            if ($merged === [] || $iv[0] > $merged[count($merged) - 1][1]) {
                $merged[] = $iv;
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $iv[1]);
            }
        }

        return array_reduce($merged, static fn (int $sum, array $iv): int => $sum + ($iv[1] - $iv[0]), 0);
    }

    /**
     * Format active segments for JSON APIs (Live board, Floor board, Teacher portal, Shift Drawer).
     *
     * @return list<array<string, mixed>>
     */
    public static function serializeSegmentsForTask(FacultyDprTask $task): array
    {
        if (! (bool) ($task->has_mid_lecture_shift ?? false) || ! self::hasSchema()) {
            return [];
        }

        return array_map(static fn (array $s): array => [
            'id' => $s['id'],
            'segment_order' => $s['segment_order'],
            'start_time' => self::toHm($s['start_time']),
            'end_time' => self::toHm($s['end_time']),
            'duration_minutes' => $s['duration_minutes'],
            'assigned_faculty_id' => $s['assigned_faculty_id'],
            'assigned_faculty_code' => $s['assigned_faculty_code'],
            'assigned_faculty_name' => $s['assigned_faculty_name'],
            'original_faculty_id' => $s['original_faculty_id'],
            'segment_kind' => $s['segment_kind'],
            'outgoing_disposition' => $s['outgoing_disposition'],
            'target_dpr_task_id' => $s['target_dpr_task_id'],
            'source_dpr_task_id' => $s['source_dpr_task_id'],
            'handover_note' => $s['handover_note'],
            'dsp_subject_mismatch' => $s['dsp_subject_mismatch'],
        ], self::activeSegmentsForTask($task));
    }

    /**
     * Check whether a faculty member is actively assigned to any non-cancelled teaching segment of a task.
     */
    public static function taskHasActiveFaculty(FacultyDprTask $task, int $facultyId): bool
    {
        foreach (self::activeSegmentsForTask($task) as $seg) {
            if (
                $seg['assigned_faculty_id'] !== null
                && (int) $seg['assigned_faculty_id'] === $facultyId
                && ! in_array($seg['segment_kind'], [
                    FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true)
            ) {
                return true;
            }
        }

        return false;
    }
}
