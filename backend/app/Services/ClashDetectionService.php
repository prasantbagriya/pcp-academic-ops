<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaskTypeOption;
use App\Support\DateFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ClashDetectionService
{
    /**
     * Task types where multiple teachers can be allotted simultaneously in any room
     * without triggering room clashes against other slots of the same type.
     *
     * @var list<string>
     */
    private const SHARED_MULTI_TEACHER_TASK_TYPES = ['SMDP', 'DOUBT_CLEARING'];

    /**
     * Detect potential faculty (including cross-campus & substitute), room, and batch overlaps
     * BEFORE or AFTER writing a slot/task using half-open [start, end) intervals.
     *
     * @return array{
     *   has_clash: bool,
     *   faculty_clashes: list<array<string, mixed>>,
     *   room_clashes: list<array<string, mixed>>,
     *   batch_clashes: list<array<string, mixed>>
     * }
     */
    public function detectForCandidate(
        string $scheduleDate,
        ?int $facultyId,
        int $campusId,
        ?int $buildingId,
        ?int $roomId,
        string $startTime,
        string $endTime,
        TaskType|string|null $taskType = null,
        ?int $ignoreOcsSlotId = null,
        ?int $ignoreDprTaskId = null,
        ?int $batchId = null,
        ?string $batchDisplay = null,
    ): array {
        $startHis = $this->normalizeHis($startTime);
        $endHis = $this->normalizeHis($endTime);
        $taskCode = $taskType !== null ? TaskTypeOption::normalizeCode($taskType) : null;

        if ($startHis >= $endHis) {
            return [
                'has_clash' => false,
                'faculty_clashes' => [],
                'room_clashes' => [],
                'batch_clashes' => [],
            ];
        }

        $facultyClashes = [];
        $roomClashes = [];
        $batchClashes = [];

        $skipFacClash = in_array($taskCode, ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING'], true);
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();

        if ($facultyId !== null && ! $skipFacClash) {
            $facQuery = FacultyDprTask::query()
                ->with(['faculty', 'campus', 'building', 'room', 'monitoringLog'])
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING'])
                ->where('start_time', '<', $endHis)
                ->where('end_time', '>', $startHis)
                ->where(function ($q) use ($facultyId, $hasShiftSchema): void {
                    $q->where('faculty_id', $facultyId)
                        ->orWhere('substitute_faculty_id', $facultyId)
                        ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $facultyId));
                    if ($hasShiftSchema) {
                        $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $facultyId));
                    }
                });

            DateFilter::eq($facQuery, 'schedule_date', $scheduleDate);
            $this->applyIgnoreFilters($facQuery, $ignoreOcsSlotId, $ignoreDprTaskId);
            $facCandidates = $facQuery->get();
            EffectiveSegmentResolver::preloadActiveSegments($facCandidates);

            foreach ($facCandidates as $conflict) {
                if ($this->monitoringCancelsTask($conflict)) {
                    continue;
                }
                if ((bool) ($conflict->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                    foreach (EffectiveSegmentResolver::activeSegmentsForTask($conflict) as $seg) {
                        if (
                            $seg['assigned_faculty_id'] === null
                            || (int) $seg['assigned_faculty_id'] !== $facultyId
                            || in_array($seg['segment_kind'], [
                                \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                                \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                            ], true)
                        ) {
                            continue;
                        }
                        $overlapMinutes = $this->overlapMinutes($startHis, $endHis, $seg['start_time'], $seg['end_time']);
                        if ($overlapMinutes <= 0) {
                            continue;
                        }
                        $facultyClashes[] = [
                            'conflicting_task_id' => $conflict->id,
                            'ocs_slot_id' => $conflict->ocs_slot_id,
                            'faculty_code' => $conflict->faculty?->faculty_code,
                            'faculty_name' => $conflict->faculty?->name,
                            'campus_code' => $conflict->campus?->code,
                            'building_code' => $conflict->building?->code,
                            'room_no' => $conflict->room?->room_no,
                            'task_type' => $conflict->task_type,
                            'batch_display' => $conflict->batch_display,
                            'start_time' => $this->shortTime($seg['start_time']),
                            'end_time' => $this->shortTime($seg['end_time']),
                            'overlap_minutes' => $overlapMinutes,
                            'cross_campus' => $conflict->campus_id !== $campusId,
                            'via_substitute' => (int) $conflict->faculty_id !== $facultyId,
                        ];
                    }

                    continue;
                }
                // If scheduled faculty was replaced by an assigned/monitored substitute,
                // only treat it as conflicting with the substitute, not the absent scheduled teacher.
                $subId = $conflict->monitoringLog?->substitute_faculty_id ?? $conflict->substitute_faculty_id;
                if ($subId !== null && $subId !== $facultyId && $conflict->faculty_id === $facultyId) {
                    continue;
                }

                $overlapMinutes = $this->overlapMinutes(
                    $startHis,
                    $endHis,
                    (string) $conflict->start_time,
                    (string) $conflict->end_time,
                );
                if ($overlapMinutes <= 0) {
                    continue;
                }

                $facultyClashes[] = [
                    'conflicting_task_id' => $conflict->id,
                    'ocs_slot_id' => $conflict->ocs_slot_id,
                    'faculty_code' => $conflict->faculty?->faculty_code,
                    'faculty_name' => $conflict->faculty?->name,
                    'campus_code' => $conflict->campus?->code,
                    'building_code' => $conflict->building?->code,
                    'room_no' => $conflict->room?->room_no,
                    'task_type' => $conflict->task_type,
                    'batch_display' => $conflict->batch_display,
                    'start_time' => $this->shortTime((string) $conflict->start_time),
                    'end_time' => $this->shortTime((string) $conflict->end_time),
                    'overlap_minutes' => $overlapMinutes,
                    'cross_campus' => $conflict->campus_id !== $campusId,
                    'via_substitute' => $subId === $facultyId && $conflict->faculty_id !== $facultyId,
                ];
            }
        }

        $occupiesExclusiveRoom = $this->taskOccupiesRoom($taskCode) && $roomId !== null && $buildingId !== null;
        if ($occupiesExclusiveRoom) {
            $nonOccupyingCodes = TaskTypeOption::nonOccupyingCodes();
            $room = Room::query()->find($roomId);
            if ($this->isExclusiveRoom($room)) {
                $roomQuery = FacultyDprTask::query()
                    ->with(['faculty', 'campus', 'building', 'room', 'monitoringLog.substituteFaculty'])
                    ->where('campus_id', $campusId)
                    ->where('building_id', $buildingId)
                    ->where('room_id', $roomId)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                    ->whereNotIn('task_type', $nonOccupyingCodes)
                    ->where('start_time', '<', $endHis)
                    ->where('end_time', '>', $startHis);

                DateFilter::eq($roomQuery, 'schedule_date', $scheduleDate);
                $this->applyIgnoreFilters($roomQuery, $ignoreOcsSlotId, $ignoreDprTaskId);
                $roomCandidates = $roomQuery->get();
                EffectiveSegmentResolver::preloadActiveSegments($roomCandidates);

                foreach ($roomCandidates as $conflict) {
                    if ($this->monitoringCancelsTask($conflict)) {
                        continue;
                    }
                    if ($this->bothAllowSharedRoom($taskCode, $conflict->task_type)) {
                        continue;
                    }
                    $overlapMinutes = $this->activeSpaceOverlapMinutes($conflict, $startHis, $endHis);
                    if ($overlapMinutes <= 0) {
                        continue;
                    }

                    $effFac = $conflict->monitoringLog?->substituteFaculty ?: $conflict->faculty;
                    $roomClashes[] = [
                        'conflicting_task_id' => $conflict->id,
                        'ocs_slot_id' => $conflict->ocs_slot_id,
                        'faculty_code' => $effFac?->faculty_code,
                        'faculty_name' => $effFac?->name,
                        'campus_code' => $conflict->campus?->code,
                        'building_code' => $conflict->building?->code,
                        'room_no' => $conflict->room?->room_no,
                        'batch_display' => $conflict->batch_display,
                        'start_time' => $this->shortTime((string) $conflict->start_time),
                        'end_time' => $this->shortTime((string) $conflict->end_time),
                        'overlap_minutes' => $overlapMinutes,
                    ];
                }

                // Also catch unassigned OCS slots (faculty_id IS NULL) holding this exclusive room
                $unassignedRoomQuery = OcsSlot::query()
                    ->with(['campus', 'building', 'room'])
                    ->whereNull('faculty_id')
                    ->where('campus_id', $campusId)
                    ->where('building_id', $buildingId)
                    ->where('room_id', $roomId)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                    ->whereNotIn('task_type', $nonOccupyingCodes)
                    ->where('start_time', '<', $endHis)
                    ->where('end_time', '>', $startHis);

                DateFilter::eq($unassignedRoomQuery, 'schedule_date', $scheduleDate);
                if ($ignoreOcsSlotId !== null) {
                    $unassignedRoomQuery->where('id', '!=', $ignoreOcsSlotId);
                }

                foreach ($unassignedRoomQuery->get() as $slotConflict) {
                    if ($this->bothAllowSharedRoom($taskCode, $slotConflict->task_type)) {
                        continue;
                    }
                    $overlapMinutes = $this->overlapMinutes(
                        $startHis,
                        $endHis,
                        (string) $slotConflict->start_time,
                        (string) $slotConflict->end_time,
                    );
                    if ($overlapMinutes <= 0) {
                        continue;
                    }

                    $roomClashes[] = [
                        'ocs_slot_id' => $slotConflict->id,
                        'faculty_code' => 'UNASSIGNED',
                        'faculty_name' => 'Unassigned OCS Slot',
                        'campus_code' => $slotConflict->campus?->code,
                        'building_code' => $slotConflict->building?->code,
                        'room_no' => $slotConflict->room?->room_no,
                        'batch_display' => $slotConflict->batch_display,
                        'start_time' => $this->shortTime((string) $slotConflict->start_time),
                        'end_time' => $this->shortTime((string) $slotConflict->end_time),
                        'overlap_minutes' => $overlapMinutes,
                    ];
                }
            }
        }

        $batchKey = $this->normalizeBatchMatchKey($campusId, $batchId, $batchDisplay);
        if ($this->isBatchConflictEligible($taskCode) && $batchKey !== null) {
            $batchEligibleCodes = TaskTypeOption::batchConflictEligibleCodes();
            $batchTasksQuery = FacultyDprTask::query()
                ->with(['faculty', 'campus', 'building', 'room'])
                ->where('campus_id', $campusId)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereIn('task_type', $batchEligibleCodes)
                ->where('start_time', '<', $endHis)
                ->where('end_time', '>', $startHis);

            DateFilter::eq($batchTasksQuery, 'schedule_date', $scheduleDate);
            $this->applyIgnoreFilters($batchTasksQuery, $ignoreOcsSlotId, $ignoreDprTaskId);
            $batchCandidates = $batchTasksQuery->get();
            EffectiveSegmentResolver::preloadActiveSegments($batchCandidates);

            foreach ($batchCandidates as $conflict) {
                if ($this->monitoringCancelsTask($conflict)) {
                    continue;
                }
                if (! $this->batchesMatch($campusId, $batchId, $batchDisplay, $conflict->batch_id, $conflict->batch_display)) {
                    continue;
                }

                $overlapMinutes = $this->activeSpaceOverlapMinutes($conflict, $startHis, $endHis);
                if ($overlapMinutes <= 0) {
                    continue;
                }

                $batchClashes[] = [
                    'conflicting_task_id' => $conflict->id,
                    'ocs_slot_id' => $conflict->ocs_slot_id,
                    'batch_display' => $conflict->batch_display,
                    'faculty_code' => $conflict->faculty?->faculty_code,
                    'faculty_name' => $conflict->faculty?->name,
                    'campus_code' => $conflict->campus?->code,
                    'building_code' => $conflict->building?->code,
                    'room_no' => $conflict->room?->room_no,
                    'start_time' => $this->shortTime((string) $conflict->start_time),
                    'end_time' => $this->shortTime((string) $conflict->end_time),
                    'overlap_minutes' => $overlapMinutes,
                ];
            }

            $unassignedBatchQuery = OcsSlot::query()
                ->with(['campus', 'building', 'room'])
                ->whereNull('faculty_id')
                ->where('campus_id', $campusId)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereIn('task_type', $batchEligibleCodes)
                ->where('start_time', '<', $endHis)
                ->where('end_time', '>', $startHis);

            DateFilter::eq($unassignedBatchQuery, 'schedule_date', $scheduleDate);
            if ($ignoreOcsSlotId !== null) {
                $unassignedBatchQuery->where('id', '!=', $ignoreOcsSlotId);
            }

            foreach ($unassignedBatchQuery->get() as $slotConflict) {
                if (! $this->batchesMatch($campusId, $batchId, $batchDisplay, $slotConflict->batch_id, $slotConflict->batch_display)) {
                    continue;
                }

                $overlapMinutes = $this->overlapMinutes(
                    $startHis,
                    $endHis,
                    (string) $slotConflict->start_time,
                    (string) $slotConflict->end_time,
                );
                if ($overlapMinutes <= 0) {
                    continue;
                }

                $batchClashes[] = [
                    'ocs_slot_id' => $slotConflict->id,
                    'batch_display' => $slotConflict->batch_display,
                    'faculty_code' => 'UNASSIGNED',
                    'faculty_name' => 'Unassigned OCS Slot',
                    'campus_code' => $slotConflict->campus?->code,
                    'building_code' => $slotConflict->building?->code,
                    'room_no' => $slotConflict->room?->room_no,
                    'start_time' => $this->shortTime((string) $slotConflict->start_time),
                    'end_time' => $this->shortTime((string) $slotConflict->end_time),
                    'overlap_minutes' => $overlapMinutes,
                ];
            }
        }

        $roomBreakWarnings = [];
        if ($roomId !== null && $roomId > 0 && $this->taskOccupiesRoom($taskCode)) {
            $roomBreakWarnings = app(RoomBreakSlotService::class)
                ->overlappingBreaksForRoom($roomId, $scheduleDate, $startHis, $endHis);
        }

        return [
            'has_clash' => $facultyClashes !== [] || $roomClashes !== [] || $batchClashes !== [],
            'faculty_clashes' => $facultyClashes,
            'room_clashes' => $roomClashes,
            'batch_clashes' => $batchClashes,
            'room_break_warnings' => $roomBreakWarnings,
        ];
    }

    /**
     * Recompute stored clash flags across all tasks and unassigned OCS slots on a schedule_date (O(N) sweep).
     *
     * @return array{
     *   tasks_checked: int,
     *   fac_clash_tasks: int,
     *   room_clash_tasks: int,
     *   batch_clash_tasks: int,
     *   unassigned_clash_slots: int
     * }
     */
    public function recomputeForDate(string $scheduleDate): array
    {
        $tasksQuery = FacultyDprTask::query()
            ->with([
                'campus:id,code',
                'building:id,code',
                'room:id,room_no,room_type',
                'faculty:id,faculty_code',
                'substituteFaculty:id,faculty_code',
                'monitoringLog.substituteFaculty:id,faculty_code',
            ])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time');
        DateFilter::eq($tasksQuery, 'schedule_date', $scheduleDate);

        $taskSelectCols = [
            'id',
            'ocs_slot_id',
            'schedule_date',
            'faculty_id',
            'substitute_faculty_id',
            'campus_id',
            'building_id',
            'room_id',
            'batch_id',
            'batch_display',
            'task_type',
            'start_time',
            'end_time',
            'has_fac_clash',
            'has_room_clash',
            'has_batch_clash',
            'clash_details',
        ];
        if (EffectiveSegmentResolver::hasSchema()) {
            $taskSelectCols[] = 'has_mid_lecture_shift';
        }

        /** @var Collection<int, FacultyDprTask> $tasks */
        $tasks = $tasksQuery->get($taskSelectCols);

        $unassignedQuery = OcsSlot::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no,room_type'])
            ->whereNull('faculty_id')
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time');
        DateFilter::eq($unassignedQuery, 'schedule_date', $scheduleDate);

        /** @var Collection<int, OcsSlot> $unassignedSlots */
        $unassignedSlots = $unassignedQuery->get([
            'id',
            'schedule_date',
            'campus_id',
            'building_id',
            'room_id',
            'batch_id',
            'batch_display',
            'task_type',
            'start_time',
            'end_time',
            'clash_summary',
        ]);

        $items = [];
        $segKeysByTaskId = [];
        EffectiveSegmentResolver::preloadActiveSegments($tasks);
        foreach ($tasks as $t) {
            if ($this->monitoringCancelsTask($t)) {
                continue;
            }
            if ((bool) ($t->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::hasSchema()) {
                // Keep room/batch check only on non-cancelled merged windows (never self-clash between its own segments).
                foreach ($this->activeSpaceIntervalsForTask($t) as [$spaceStart, $spaceEnd]) {
                    $items[] = [
                        'key' => "dpr:{$t->id}",
                        'kind' => 'dpr',
                        'id' => $t->id,
                        'ocs_slot_id' => $t->ocs_slot_id,
                        'faculty_id' => null,
                        'faculty_code' => $t->faculty?->faculty_code,
                        'campus_id' => $t->campus_id,
                        'campus_code' => $t->campus?->code,
                        'building_id' => $t->building_id,
                        'room_id' => $t->room_id,
                        'room' => $t->room,
                        'batch_id' => $t->batch_id,
                        'batch_display' => $t->batch_display,
                        'task_type' => $t->task_type,
                        'start_time' => $spaceStart,
                        'end_time' => $spaceEnd,
                    ];
                }

                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    if (
                        $seg['assigned_faculty_id'] === null
                        || in_array($seg['segment_kind'], [
                            \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)
                    ) {
                        continue;
                    }
                    $segKey = "dpr_seg:{$t->id}:{$seg['segment_order']}";
                    $segKeysByTaskId[$t->id][] = $segKey;
                    $items[] = [
                        'key' => $segKey,
                        'kind' => 'dpr',
                        'id' => $t->id,
                        'ocs_slot_id' => $t->ocs_slot_id,
                        'faculty_id' => $seg['assigned_faculty_id'],
                        'faculty_code' => $seg['assigned_faculty_code'] ?? $t->faculty?->faculty_code,
                        'campus_id' => $t->campus_id,
                        'campus_code' => $t->campus?->code,
                        'building_id' => $t->building_id,
                        'room_id' => null,
                        'room' => null,
                        'batch_id' => null,
                        'batch_display' => null,
                        'task_type' => $t->task_type,
                        'start_time' => $seg['start_time'],
                        'end_time' => $seg['end_time'],
                    ];
                }

                continue;
            }

            $effFacultyId = $t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id ?? $t->faculty_id;
            $effFacultyCode = $t->monitoringLog?->substituteFaculty?->faculty_code
                ?? $t->substituteFaculty?->faculty_code
                ?? $t->faculty?->faculty_code;
            $items[] = [
                'key' => "dpr:{$t->id}",
                'kind' => 'dpr',
                'id' => $t->id,
                'ocs_slot_id' => $t->ocs_slot_id,
                'faculty_id' => $effFacultyId,
                'faculty_code' => $effFacultyCode,
                'campus_id' => $t->campus_id,
                'campus_code' => $t->campus?->code,
                'building_id' => $t->building_id,
                'room_id' => $t->room_id,
                'room' => $t->room,
                'batch_id' => $t->batch_id,
                'batch_display' => $t->batch_display,
                'task_type' => $t->task_type,
                'start_time' => $this->normalizeHis((string) $t->start_time),
                'end_time' => $this->normalizeHis((string) $t->end_time),
            ];
        }

        foreach ($unassignedSlots as $s) {
            $items[] = [
                'key' => "ocs:{$s->id}",
                'kind' => 'ocs',
                'id' => $s->id,
                'ocs_slot_id' => $s->id,
                'faculty_id' => null,
                'faculty_code' => 'UNASSIGNED',
                'campus_id' => $s->campus_id,
                'campus_code' => $s->campus?->code,
                'building_id' => $s->building_id,
                'room_id' => $s->room_id,
                'room' => $s->room,
                'batch_id' => $s->batch_id,
                'batch_display' => $s->batch_display,
                'task_type' => $s->task_type,
                'start_time' => $this->normalizeHis((string) $s->start_time),
                'end_time' => $this->normalizeHis((string) $s->end_time),
            ];
        }

        $swept = $this->sweepItems($items);

        $facClashCount = 0;
        $roomClashCount = 0;
        $batchClashCount = 0;

        foreach ($tasks as $task) {
            $k = "dpr:{$task->id}";
            $fList = $swept['fac'][$k] ?? [];
            foreach ($segKeysByTaskId[$task->id] ?? [] as $segKey) {
                if (! empty($swept['fac'][$segKey])) {
                    $fList = array_merge($fList, $swept['fac'][$segKey]);
                }
            }
            $rList = $swept['room'][$k] ?? [];
            $bList = $swept['batch'][$k] ?? [];
            $hasFac = $fList !== [];
            $hasRoom = $rList !== [];
            $hasBatch = $bList !== [];

            if ($hasFac) {
                $facClashCount++;
            }
            if ($hasRoom) {
                $roomClashCount++;
            }
            if ($hasBatch) {
                $batchClashCount++;
            }

            $details = ($hasFac || $hasRoom || $hasBatch)
                ? [
                    'faculty_clashes' => $fList,
                    'room_clashes' => $rList,
                    'batch_clashes' => $bList,
                ]
                : null;

            $existingJson = $task->clash_details !== null ? json_encode($task->clash_details) : null;
            $nextJson = $details !== null ? json_encode($details) : null;

            if (
                (bool) $task->has_fac_clash !== $hasFac
                || (bool) $task->has_room_clash !== $hasRoom
                || (bool) $task->has_batch_clash !== $hasBatch
                || $existingJson !== $nextJson
            ) {
                DB::table('faculty_dpr_tasks')
                    ->where('id', $task->id)
                    ->update([
                        'has_fac_clash' => $hasFac,
                        'has_room_clash' => $hasRoom,
                        'has_batch_clash' => $hasBatch,
                        'clash_details' => $nextJson,
                    ]);
            }
        }

        $unassignedClashCount = 0;
        foreach ($unassignedSlots as $slot) {
            $k = "ocs:{$slot->id}";
            $rList = $swept['room'][$k] ?? [];
            $bList = $swept['batch'][$k] ?? [];
            $hasAny = $rList !== [] || $bList !== [];
            if ($hasAny) {
                $unassignedClashCount++;
            }
            $summary = $hasAny
                ? [
                    'has_clash' => true,
                    'faculty_clashes' => [],
                    'room_clashes' => $rList,
                    'batch_clashes' => $bList,
                ]
                : null;
            $existingJson = $slot->clash_summary !== null ? json_encode($slot->clash_summary) : null;
            $nextJson = $summary !== null ? json_encode($summary) : null;
            if ($existingJson !== $nextJson) {
                DB::table('ocs_slots')
                    ->where('id', $slot->id)
                    ->update(['clash_summary' => $nextJson]);
            }
        }

        return [
            'tasks_checked' => $tasks->count(),
            'fac_clash_tasks' => $facClashCount,
            'room_clash_tasks' => $roomClashCount,
            'batch_clash_tasks' => $batchClashCount,
            'unassigned_clash_slots' => $unassignedClashCount,
        ];
    }

    /**
     * In-memory dry-run overlap predictor for ScheduleTextSetService without DB writes.
     *
     * @param  list<array<string, mixed>>  $plannedRows
     * @param  list<int>  $replacedSlotIds
     * @return array{
     *   has_clash: bool,
     *   fac_clash_tasks: int,
     *   room_clash_tasks: int,
     *   batch_clash_tasks: int,
     *   conflicts_preview: list<string>
     * }
     */
    public function predictDryRunOverlaps(string $scheduleDate, array $plannedRows, array $replacedSlotIds = []): array
    {
        $replacedSet = array_flip($replacedSlotIds);
        $items = [];

        $existingQuery = FacultyDprTask::query()
            ->with(['campus:id,code', 'room:id,room_no,room_type', 'faculty:id,faculty_code', 'substituteFaculty:id,faculty_code', 'monitoringLog.substituteFaculty:id,faculty_code'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value);
        DateFilter::eq($existingQuery, 'schedule_date', $scheduleDate);
        $existingTasks = $existingQuery->get();
        EffectiveSegmentResolver::preloadActiveSegments($existingTasks);
        $hasShiftSchema = EffectiveSegmentResolver::hasSchema();
        foreach ($existingTasks as $t) {
            if ($t->ocs_slot_id !== null && isset($replacedSet[$t->ocs_slot_id])) {
                continue;
            }
            if ($this->monitoringCancelsTask($t)) {
                continue;
            }
            if ((bool) ($t->has_mid_lecture_shift ?? false) && $hasShiftSchema) {
                foreach ($this->activeSpaceIntervalsForTask($t) as [$spaceStart, $spaceEnd]) {
                    $items[] = [
                        'key' => "db_dpr:{$t->id}",
                        'kind' => 'dpr',
                        'id' => $t->id,
                        'ocs_slot_id' => $t->ocs_slot_id,
                        'faculty_id' => null,
                        'faculty_code' => $t->faculty?->faculty_code,
                        'campus_id' => $t->campus_id,
                        'campus_code' => $t->campus?->code,
                        'building_id' => $t->building_id,
                        'room_id' => $t->room_id,
                        'room' => $t->room,
                        'batch_id' => $t->batch_id,
                        'batch_display' => $t->batch_display,
                        'task_type' => $t->task_type,
                        'start_time' => $spaceStart,
                        'end_time' => $spaceEnd,
                    ];
                }
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    if (
                        $seg['assigned_faculty_id'] === null
                        || in_array($seg['segment_kind'], [
                            \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)
                    ) {
                        continue;
                    }
                    $items[] = [
                        'key' => "db_dpr_seg:{$t->id}:{$seg['segment_order']}",
                        'kind' => 'dpr',
                        'id' => $t->id,
                        'ocs_slot_id' => $t->ocs_slot_id,
                        'faculty_id' => $seg['assigned_faculty_id'],
                        'faculty_code' => $seg['assigned_faculty_code'] ?? $t->faculty?->faculty_code,
                        'campus_id' => $t->campus_id,
                        'campus_code' => $t->campus?->code,
                        'building_id' => $t->building_id,
                        'room_id' => null,
                        'room' => null,
                        'batch_id' => null,
                        'batch_display' => null,
                        'task_type' => $t->task_type,
                        'start_time' => $seg['start_time'],
                        'end_time' => $seg['end_time'],
                    ];
                }

                continue;
            }
            $items[] = [
                'key' => "db_dpr:{$t->id}",
                'kind' => 'dpr',
                'id' => $t->id,
                'ocs_slot_id' => $t->ocs_slot_id,
                'faculty_id' => $t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id ?? $t->faculty_id,
                'faculty_code' => $t->monitoringLog?->substituteFaculty?->faculty_code ?? $t->substituteFaculty?->faculty_code ?? $t->faculty?->faculty_code,
                'campus_id' => $t->campus_id,
                'campus_code' => $t->campus?->code,
                'building_id' => $t->building_id,
                'room_id' => $t->room_id,
                'room' => $t->room,
                'batch_id' => $t->batch_id,
                'batch_display' => $t->batch_display,
                'task_type' => $t->task_type,
                'start_time' => $this->normalizeHis((string) $t->start_time),
                'end_time' => $this->normalizeHis((string) $t->end_time),
            ];
        }

        $rooms = Room::query()->get()->keyBy('id');
        $faculties = Faculty::query()->pluck('faculty_code', 'id')->all();
        $campusCodes = Campus::query()->pluck('code', 'id')->all();

        $plannedKeys = [];
        foreach ($plannedRows as $idx => $r) {
            $k = "plan:{$idx}";
            $plannedKeys[$k] = true;
            $typeCode = TaskTypeOption::normalizeCode((string) ($r['task_type'] ?? 'OFFLINE_CLASS'));
            $items[] = [
                'key' => $k,
                'kind' => 'plan',
                'id' => $r['ref_id'] ?? $idx,
                'ocs_slot_id' => $r['ref_id'] ?? null,
                'faculty_id' => $r['faculty_id'] ?? null,
                'faculty_code' => ($r['faculty_id'] ?? null) !== null ? ($faculties[$r['faculty_id']] ?? 'FAC') : 'UNASSIGNED',
                'campus_id' => (int) $r['campus_id'],
                'campus_code' => $campusCodes[$r['campus_id']] ?? null,
                'building_id' => $r['building_id'] ?? null,
                'room_id' => $r['room_id'] ?? null,
                'room' => ($r['room_id'] ?? null) !== null ? $rooms->get((int) $r['room_id']) : null,
                'batch_id' => $r['batch_id'] ?? null,
                'batch_display' => $r['batch_display'] ?? null,
                'task_type' => $typeCode,
                'start_time' => $this->normalizeHis((string) $r['start_time']),
                'end_time' => $this->normalizeHis((string) $r['end_time']),
                'line' => $r['line'] ?? ($idx + 1),
            ];
        }

        $swept = $this->sweepItems($items);

        $facCount = 0;
        $plannedFacCount = 0;
        $roomCount = 0;
        $batchCount = 0;
        $preview = [];
        $plannedFacPreview = [];

        foreach ($items as $it) {
            $k = $it['key'];
            $f = $swept['fac'][$k] ?? [];
            $rm = $swept['room'][$k] ?? [];
            $b = $swept['batch'][$k] ?? [];
            if ($f !== []) {
                $facCount++;
                if (isset($plannedKeys[$k])) {
                    $plannedFacCount++;
                    if (count($plannedFacPreview) < 8) {
                        $lineTag = isset($it['line']) ? "Line {$it['line']} " : '';
                        $tRange = $this->shortTime($it['start_time']).'-'.$this->shortTime($it['end_time']);
                        $where = ! empty($f[0]['cross_campus']) ? 'another wing' : (string) ($f[0]['campus_code'] ?? 'same wing');
                        $plannedFacPreview[] = "{$lineTag}({$tRange} · {$it['faculty_code']}): Busy at {$f[0]['time']} ({$where})";
                    }
                }
            }
            if ($rm !== []) {
                $roomCount++;
            }
            if ($b !== []) {
                $batchCount++;
            }
            if (isset($plannedKeys[$k]) && ($f !== [] || $rm !== [] || $b !== []) && count($preview) < 8) {
                $lineTag = isset($it['line']) ? "Line {$it['line']} " : '';
                $tRange = $this->shortTime($it['start_time']).'-'.$this->shortTime($it['end_time']);
                if ($f !== []) {
                    $preview[] = "{$lineTag}({$tRange} · {$it['faculty_code']}): Faculty overlap ({$f[0]['time']} @ {$f[0]['campus_code']})";
                }
                if ($rm !== []) {
                    $preview[] = "{$lineTag}({$tRange} · Room): Room overlap with {$rm[0]['with_faculty']} ({$rm[0]['time']})";
                }
                if ($b !== []) {
                    $preview[] = "{$lineTag}({$tRange} · {$it['batch_display']}): Batch overlap with {$b[0]['with_faculty']} ({$b[0]['time']})";
                }
            }
        }

        return [
            'has_clash' => $facCount > 0 || $roomCount > 0 || $batchCount > 0,
            'fac_clash_tasks' => $facCount,
            'planned_fac_clash_tasks' => $plannedFacCount,
            'planned_fac_preview' => array_slice($plannedFacPreview, 0, 8),
            'room_clash_tasks' => $roomCount,
            'batch_clash_tasks' => $batchCount,
            'conflicts_preview' => array_slice($preview, 0, 8),
        ];
    }

    /**
     * Unified O(N) sweep over interval items for faculty, room, and batch overlaps.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{
     *   fac: array<string, list<array<string, mixed>>>,
     *   room: array<string, list<array<string, mixed>>>,
     *   batch: array<string, list<array<string, mixed>>>
     * }
     */
    private function sweepItems(array $items): array
    {
        $facGroups = [];
        $roomGroups = [];
        $batchGroups = [];
        $exclusiveRoomCodes = array_flip(RoomType::exclusiveCodes());
        $roomOccupyCache = [];
        $batchEligibleCache = [];

        foreach ($items as $it) {
            $type = TaskTypeOption::normalizeCode($it['task_type'] ?? null);
            if ($it['faculty_id'] !== null && ! in_array($type, ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING'], true)) {
                $facGroups[$it['faculty_id']][] = $it;
            }
            $roomOccupyCache[$type] ??= $this->taskOccupiesRoom($type);
            if (
                $roomOccupyCache[$type]
                && $it['room_id'] !== null
                && $it['building_id'] !== null
                && $it['room'] !== null
                && ! in_array(strtoupper((string) $it['room']->room_no), ['COMMON', 'LV PARC', 'PCP PRIME'], true)
                && isset($exclusiveRoomCodes[strtoupper((string) $it['room']->room_type)])
            ) {
                $roomGroups["{$it['campus_id']}:{$it['building_id']}:{$it['room_id']}"][] = $it;
            }
            $batchEligibleCache[$type] ??= $this->isBatchConflictEligible($type);
            if ($batchEligibleCache[$type]) {
                $batchKey = $this->normalizeBatchMatchKey((int) $it['campus_id'], $it['batch_id'] ? (int) $it['batch_id'] : null, $it['batch_display']);
                if ($batchKey !== null) {
                    $batchGroups[$batchKey][] = $it;
                }
            }
        }

        $sortByStart = static fn (array &$group): bool => usort($group, fn (array $a, array $b): int => [$a['start_time'], $a['end_time']] <=> [$b['start_time'], $b['end_time']]);

        $facAlerts = [];
        foreach ($facGroups as $group) {
            $sortByStart($group);
            $n = count($group);
            for ($i = 0; $i < $n; $i++) {
                $a = $group[$i];
                for ($j = $i + 1; $j < $n; $j++) {
                    $b = $group[$j];
                    if ($b['start_time'] >= $a['end_time']) {
                        break;
                    }
                    $mins = $this->overlapMinutes($a['start_time'], $a['end_time'], $b['start_time'], $b['end_time']);
                    if ($mins > 0) {
                        $facAlerts[$a['key']][] = [
                            'with_task_id' => $b['id'],
                            'with_kind' => $b['kind'] ?? 'dpr',
                            'campus_code' => $b['campus_code'],
                            'task_type' => TaskTypeOption::normalizeCode($b['task_type']),
                            'time' => $this->shortTime($b['start_time']).'-'.$this->shortTime($b['end_time']),
                            'overlap_minutes' => $mins,
                            'cross_campus' => $a['campus_id'] !== $b['campus_id'],
                        ];
                        $facAlerts[$b['key']][] = [
                            'with_task_id' => $a['id'],
                            'with_kind' => $a['kind'] ?? 'dpr',
                            'campus_code' => $a['campus_code'],
                            'task_type' => TaskTypeOption::normalizeCode($a['task_type']),
                            'time' => $this->shortTime($a['start_time']).'-'.$this->shortTime($a['end_time']),
                            'overlap_minutes' => $mins,
                            'cross_campus' => $a['campus_id'] !== $b['campus_id'],
                        ];
                    }
                }
            }
        }

        $roomAlerts = [];
        foreach ($roomGroups as $group) {
            $sortByStart($group);
            $n = count($group);
            for ($i = 0; $i < $n; $i++) {
                $a = $group[$i];
                for ($j = $i + 1; $j < $n; $j++) {
                    $b = $group[$j];
                    if ($b['start_time'] >= $a['end_time']) {
                        break;
                    }
                    if ($a['key'] === $b['key']) {
                        continue;
                    }
                    if ($this->bothAllowSharedRoom($a['task_type'] ?? null, $b['task_type'] ?? null)) {
                        continue;
                    }
                    $mins = $this->overlapMinutes($a['start_time'], $a['end_time'], $b['start_time'], $b['end_time']);
                    if ($mins > 0) {
                        $roomAlerts[$a['key']][] = [
                            'with_task_id' => $b['id'],
                            'with_kind' => $b['kind'] ?? 'dpr',
                            'with_faculty' => $b['faculty_code'],
                            'time' => $this->shortTime($b['start_time']).'-'.$this->shortTime($b['end_time']),
                            'overlap_minutes' => $mins,
                        ];
                        $roomAlerts[$b['key']][] = [
                            'with_task_id' => $a['id'],
                            'with_kind' => $a['kind'] ?? 'dpr',
                            'with_faculty' => $a['faculty_code'],
                            'time' => $this->shortTime($a['start_time']).'-'.$this->shortTime($a['end_time']),
                            'overlap_minutes' => $mins,
                        ];
                    }
                }
            }
        }

        $batchAlerts = [];
        foreach ($batchGroups as $group) {
            $sortByStart($group);
            $n = count($group);
            for ($i = 0; $i < $n; $i++) {
                $a = $group[$i];
                for ($j = $i + 1; $j < $n; $j++) {
                    $b = $group[$j];
                    if ($b['start_time'] >= $a['end_time']) {
                        break;
                    }
                    if ($a['key'] === $b['key']) {
                        continue;
                    }
                    $mins = $this->overlapMinutes($a['start_time'], $a['end_time'], $b['start_time'], $b['end_time']);
                    if ($mins > 0) {
                        $batchAlerts[$a['key']][] = [
                            'with_task_id' => $b['id'],
                            'with_kind' => $b['kind'] ?? 'dpr',
                            'with_faculty' => $b['faculty_code'],
                            'batch_display' => $b['batch_display'],
                            'time' => $this->shortTime($b['start_time']).'-'.$this->shortTime($b['end_time']),
                            'overlap_minutes' => $mins,
                        ];
                        $batchAlerts[$b['key']][] = [
                            'with_task_id' => $a['id'],
                            'with_kind' => $a['kind'] ?? 'dpr',
                            'with_faculty' => $a['faculty_code'],
                            'batch_display' => $a['batch_display'],
                            'time' => $this->shortTime($a['start_time']).'-'.$this->shortTime($a['end_time']),
                            'overlap_minutes' => $mins,
                        ];
                    }
                }
            }
        }

        return [
            'fac' => $facAlerts,
            'room' => $roomAlerts,
            'batch' => $batchAlerts,
        ];
    }

    public function overlapMinutes(string $startA, string $endA, string $startB, string $endB): int
    {
        $sA = $this->toMinutes($startA);
        $eA = $this->toMinutes($endA);
        $sB = $this->toMinutes($startB);
        $eB = $this->toMinutes($endB);

        return max(0, min($eA, $eB) - max($sA, $sB));
    }

    public function toMinutes(string $timeStr): int
    {
        $parts = explode(':', $timeStr);
        $h = (int) ($parts[0] ?? 0);
        $m = (int) ($parts[1] ?? 0);

        return $h * 60 + $m;
    }

    private function shortTime(string $timeStr): string
    {
        return substr($timeStr, 0, 5);
    }

    private function normalizeHis(string $timeStr): string
    {
        $clean = trim($timeStr);

        return strlen($clean) === 5 ? "{$clean}:00" : substr($clean, 0, 8);
    }

    /**
     * @param  Builder<FacultyDprTask>  $query
     */
    private function applyIgnoreFilters($query, ?int $ignoreOcsSlotId, ?int $ignoreDprTaskId): void
    {
        if ($ignoreOcsSlotId !== null) {
            $query->where(function ($q) use ($ignoreOcsSlotId): void {
                $q->whereNull('ocs_slot_id')
                    ->orWhere('ocs_slot_id', '!=', $ignoreOcsSlotId);
            });
        }
        if ($ignoreDprTaskId !== null) {
            $query->where('id', '!=', $ignoreDprTaskId);
        }
    }

    /**
     * Merged [start_time, end_time) intervals where a task physically occupies its room & batch
     * (excludes CANCELLED_REMAINDER segments after a mid-lecture shift / ADJUST_FORWARD).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function activeSpaceIntervalsForTask(FacultyDprTask $task): array
    {
        if (! (bool) ($task->has_mid_lecture_shift ?? false) || ! EffectiveSegmentResolver::hasSchema()) {
            return [[$this->normalizeHis((string) $task->start_time), $this->normalizeHis((string) $task->end_time)]];
        }

        $raw = [];
        foreach (EffectiveSegmentResolver::activeSegmentsForTask($task) as $seg) {
            if ($seg['segment_kind'] === \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER) {
                continue;
            }
            if ($seg['end_min'] > $seg['start_min']) {
                $raw[] = [$seg['start_min'], $seg['end_min']];
            }
        }
        if ($raw === []) {
            return [];
        }
        usort($raw, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($raw as [$s, $e]) {
            if ($merged === [] || $s > $merged[count($merged) - 1][1]) {
                $merged[] = [$s, $e];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $e);
            }
        }

        return array_map(
            static fn (array $iv): array => [EffectiveSegmentResolver::toHis($iv[0]), EffectiveSegmentResolver::toHis($iv[1])],
            $merged,
        );
    }

    private function activeSpaceOverlapMinutes(FacultyDprTask $conflict, string $startHis, string $endHis): int
    {
        $total = 0;
        foreach ($this->activeSpaceIntervalsForTask($conflict) as [$s, $e]) {
            $total += $this->overlapMinutes($startHis, $endHis, $s, $e);
        }

        return $total;
    }

    private function monitoringCancelsTask(FacultyDprTask $task): bool
    {
        return $task->monitoringLog !== null && $task->monitoringLog->status === MonitoringStatus::CANCELLED;
    }

    private function taskOccupiesRoom(?string $taskType): bool
    {
        if ($taskType === null) {
            return true;
        }

        return TaskTypeOption::occupiesRoomFor($taskType);
    }

    private function bothAllowSharedRoom(TaskType|string|null $taskTypeA, TaskType|string|null $taskTypeB): bool
    {
        if ($taskTypeA === null || $taskTypeB === null) {
            return false;
        }

        $codeA = TaskTypeOption::normalizeCode($taskTypeA);
        $codeB = TaskTypeOption::normalizeCode($taskTypeB);

        return in_array($codeA, self::SHARED_MULTI_TEACHER_TASK_TYPES, true)
            && in_array($codeB, self::SHARED_MULTI_TEACHER_TASK_TYPES, true);
    }

    private function isExclusiveRoom(?Room $room): bool
    {
        if ($room === null || in_array(strtoupper($room->room_no), ['COMMON', 'LV PARC', 'PCP PRIME'], true)) {
            return false;
        }

        return in_array(strtoupper($room->room_type), RoomType::exclusiveCodes(), true);
    }

    private function isBatchConflictEligible(?string $taskType): bool
    {
        if ($taskType === null) {
            return true;
        }

        return TaskTypeOption::isBatchConflictEligibleFor($taskType);
    }

    private function normalizeBatchToken(?string $batchDisplay): ?string
    {
        $clean = strtoupper(preg_replace('/\s+/', ' ', trim((string) $batchDisplay)) ?: '');
        if ($clean === '' || in_array($clean, ['COMMON', 'ALL', 'GENERAL', 'MIXED', '—', '-', 'N/A', 'NA'], true)) {
            return null;
        }

        return $clean;
    }

    private function normalizeBatchMatchKey(int $campusId, ?int $batchId, ?string $batchDisplay): ?string
    {
        $rawTrimmed = trim((string) $batchDisplay);
        $tok = $this->normalizeBatchToken($batchDisplay);
        if ($rawTrimmed !== '' && $tok === null) {
            return null;
        }
        if ($batchId !== null && $batchId > 0) {
            return "{$campusId}:B:{$batchId}";
        }
        if ($tok !== null) {
            return "{$campusId}:N:{$tok}";
        }

        return null;
    }

    private function batchesMatch(
        int $campusId,
        ?int $aBatchId,
        ?string $aDisplay,
        ?int $bBatchId,
        ?string $bDisplay,
    ): bool {
        $keyA = $this->normalizeBatchMatchKey($campusId, $aBatchId, $aDisplay);
        $keyB = $this->normalizeBatchMatchKey($campusId, $bBatchId, $bDisplay);
        if ($keyA === null || $keyB === null) {
            return false;
        }
        if ($keyA === $keyB) {
            return true;
        }
        $aTok = $this->normalizeBatchToken($aDisplay);
        $bTok = $this->normalizeBatchToken($bDisplay);

        return $aTok !== null && $bTok !== null && $aTok === $bTok;
    }

    /**
     * Redact cross-wing conflict details and identifiers for wing-restricted users.
     *
     * @param  array<string, mixed>  $clash
     * @param  int|list<int>|null  $wingCampusId
     * @return array<string, mixed>
     */
    public function redactForWing(array $clash, int|array|null $wingCampusId): array
    {
        if ($wingCampusId === null) {
            return $clash;
        }
        $allowedIds = is_array($wingCampusId)
            ? array_values(array_unique(array_map('intval', $wingCampusId)))
            : [(int) $wingCampusId];

        if (! empty($clash['faculty_clashes']) && is_array($clash['faculty_clashes'])) {
            $clash['faculty_clashes'] = array_map(static function (array $item): array {
                if (empty($item['cross_campus'])) {
                    return $item;
                }

                return array_merge($item, [
                    'conflicting_task_id' => null,
                    'ocs_slot_id' => null,
                    'with_task_id' => null,
                    'with_kind' => null,
                    'campus_code' => 'OTHER_WING',
                    'building_code' => null,
                    'room_no' => null,
                    'batch_display' => 'Busy in another wing',
                ]);
            }, $clash['faculty_clashes']);
        }

        $allowedCodes = Campus::query()
            ->whereIn('id', $allowedIds !== [] ? $allowedIds : [-1])
            ->pluck('code')
            ->map(static fn ($c): string => strtoupper((string) $c))
            ->all();
        if ($allowedCodes !== [] && ! empty($clash['clash_summary']) && is_array($clash['clash_summary'])) {
            foreach (['conflicts_preview', 'planned_fac_preview'] as $previewKey) {
                if (! empty($clash['clash_summary'][$previewKey]) && is_array($clash['clash_summary'][$previewKey])) {
                    $clash['clash_summary'][$previewKey] = array_map(
                        static fn (string $line): string => (string) preg_replace_callback(
                            '/@ ([A-Z0-9_\-]+)\)/',
                            static fn (array $m): string => in_array(strtoupper($m[1]), $allowedCodes, true) ? $m[0] : '@ Another Wing)',
                            $line,
                        ),
                        $clash['clash_summary'][$previewKey],
                    );
                }
            }
        }

        return $clash;
    }
}
