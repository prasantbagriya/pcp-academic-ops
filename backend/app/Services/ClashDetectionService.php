<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Models\FacultyDprTask;
use App\Models\Room;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ClashDetectionService
{
    /**
     * Detect potential cross-campus faculty overlaps and (Campus, Building, Room) overlaps
     * BEFORE or AFTER writing a slot/task.
     *
     * @return array{
     *   has_clash: bool,
     *   faculty_clashes: list<array<string, mixed>>,
     *   room_clashes: list<array<string, mixed>>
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
        ?TaskType $taskType = null,
        ?int $ignoreOcsSlotId = null,
        ?int $ignoreDprTaskId = null,
    ): array {
        $facultyClashes = [];
        $roomClashes = [];

        if ($startTime >= $endTime) {
            return [
                'has_clash' => false,
                'faculty_clashes' => [],
                'room_clashes' => [],
            ];
        }

        $skipFacClash = in_array($taskType, [TaskType::LUNCH_BREAK, TaskType::SELF_REPORTING], true);

        if ($facultyId !== null && ! $skipFacClash) {
            $facQuery = FacultyDprTask::query()
                ->with(['campus', 'building', 'room'])
                ->whereDate('schedule_date', $scheduleDate)
                ->where('faculty_id', $facultyId)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereNotIn('task_type', [TaskType::LUNCH_BREAK->value, TaskType::SELF_REPORTING->value])
                ->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime);

            if ($ignoreOcsSlotId !== null) {
                $facQuery->where(function ($q) use ($ignoreOcsSlotId): void {
                    $q->whereNull('ocs_slot_id')
                        ->orWhere('ocs_slot_id', '!=', $ignoreOcsSlotId);
                });
            }

            if ($ignoreDprTaskId !== null) {
                $facQuery->where('id', '!=', $ignoreDprTaskId);
            }

            foreach ($facQuery->get() as $conflict) {
                $overlapMinutes = $this->overlapMinutes(
                    $startTime,
                    $endTime,
                    (string) $conflict->start_time,
                    (string) $conflict->end_time,
                );
                if ($overlapMinutes <= 0) {
                    continue;
                }

                $facultyClashes[] = [
                    'conflicting_task_id' => $conflict->id,
                    'campus_code' => $conflict->campus?->code,
                    'building_code' => $conflict->building?->code,
                    'room_no' => $conflict->room?->room_no,
                    'task_type' => $conflict->task_type->value,
                    'batch_display' => $conflict->batch_display,
                    'start_time' => $this->shortTime((string) $conflict->start_time),
                    'end_time' => $this->shortTime((string) $conflict->end_time),
                    'overlap_minutes' => $overlapMinutes,
                    'cross_campus' => $conflict->campus_id !== $campusId,
                ];
            }
        }

        $checksRoomExclusivity = $taskType === null || $taskType->isOcsGridTask();

        if ($checksRoomExclusivity && $roomId !== null && $buildingId !== null) {
            $room = Room::query()->find($roomId);
            $isExclusiveRoom = $room !== null
                && in_array(strtoupper($room->room_type), ['CLASSROOM', 'STUDIO'], true)
                && ! in_array(strtoupper($room->room_no), ['COMMON', 'LV PARC', 'PCP PRIME'], true);

            if ($isExclusiveRoom) {
                $roomQuery = FacultyDprTask::query()
                    ->with(['faculty', 'campus', 'building', 'room'])
                    ->whereDate('schedule_date', $scheduleDate)
                    ->where('campus_id', $campusId)
                    ->where('building_id', $buildingId)
                    ->where('room_id', $roomId)
                    ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                    ->whereIn('task_type', [TaskType::OFFLINE_CLASS->value, TaskType::VIDEO_RECORDING->value])
                    ->where('start_time', '<', $endTime)
                    ->where('end_time', '>', $startTime);

                if ($ignoreOcsSlotId !== null) {
                    $roomQuery->where(function ($q) use ($ignoreOcsSlotId): void {
                        $q->whereNull('ocs_slot_id')
                            ->orWhere('ocs_slot_id', '!=', $ignoreOcsSlotId);
                    });
                }

                if ($ignoreDprTaskId !== null) {
                    $roomQuery->where('id', '!=', $ignoreDprTaskId);
                }

                foreach ($roomQuery->get() as $conflict) {
                    // Self-overlap in the exact same room is already caught unless team-taught; check faculty difference or duplicate slot
                    $overlapMinutes = $this->overlapMinutes(
                        $startTime,
                        $endTime,
                        (string) $conflict->start_time,
                        (string) $conflict->end_time,
                    );
                    if ($overlapMinutes <= 0) {
                        continue;
                    }

                    $roomClashes[] = [
                        'conflicting_task_id' => $conflict->id,
                        'faculty_code' => $conflict->faculty?->faculty_code,
                        'faculty_name' => $conflict->faculty?->name,
                        'campus_code' => $conflict->campus?->code,
                        'building_code' => $conflict->building?->code,
                        'room_no' => $conflict->room?->room_no,
                        'batch_display' => $conflict->batch_display,
                        'start_time' => $this->shortTime((string) $conflict->start_time),
                        'end_time' => $this->shortTime((string) $conflict->end_time),
                        'overlap_minutes' => $overlapMinutes,
                    ];
                }
            }
        }

        return [
            'has_clash' => $facultyClashes !== [] || $roomClashes !== [],
            'faculty_clashes' => $facultyClashes,
            'room_clashes' => $roomClashes,
        ];
    }

    /**
     * Recompute stored clash flags across all tasks on a schedule_date (O(N) sweep).
     *
     * @return array{tasks_checked: int, fac_clash_tasks: int, room_clash_tasks: int}
     */
    public function recomputeForDate(string $scheduleDate): array
    {
        /** @var Collection<int, FacultyDprTask> $tasks */
        $tasks = FacultyDprTask::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no,room_type', 'faculty:id,faculty_code'])
            ->whereDate('schedule_date', $scheduleDate)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time')
            ->get([
                'id',
                'schedule_date',
                'faculty_id',
                'campus_id',
                'building_id',
                'room_id',
                'task_type',
                'start_time',
                'end_time',
                'has_fac_clash',
                'has_room_clash',
                'clash_details',
            ]);

        $facGroups = $tasks
            ->filter(fn (FacultyDprTask $t): bool => ! in_array($t->task_type, [TaskType::LUNCH_BREAK, TaskType::SELF_REPORTING], true))
            ->groupBy('faculty_id');

        $roomGroups = $tasks
            ->filter(function (FacultyDprTask $t): bool {
                if (! $t->task_type->isOcsGridTask() || $t->room_id === null || $t->building_id === null || $t->room === null) {
                    return false;
                }

                return in_array(strtoupper($t->room->room_type), ['CLASSROOM', 'STUDIO'], true)
                    && ! in_array(strtoupper($t->room->room_no), ['COMMON', 'LV PARC', 'PCP PRIME'], true);
            })
            ->groupBy(fn (FacultyDprTask $t) => "{$t->campus_id}:{$t->building_id}:{$t->room_id}");

        $facAlerts = [];
        foreach ($facGroups as $group) {
            $list = $group->values();
            $count = $list->count();
            for ($i = 0; $i < $count; $i++) {
                $a = $list[$i];
                for ($j = $i + 1; $j < $count; $j++) {
                    $b = $list[$j];
                    if ((string) $b->start_time >= (string) $a->end_time) {
                        break;
                    }
                    $mins = $this->overlapMinutes(
                        (string) $a->start_time,
                        (string) $a->end_time,
                        (string) $b->start_time,
                        (string) $b->end_time,
                    );
                    if ($mins > 0) {
                        $facAlerts[$a->id][] = [
                            'with_task_id' => $b->id,
                            'campus_code' => $b->campus?->code,
                            'task_type' => $b->task_type->value,
                            'time' => $this->shortTime((string) $b->start_time).'-'.$this->shortTime((string) $b->end_time),
                            'overlap_minutes' => $mins,
                            'cross_campus' => $a->campus_id !== $b->campus_id,
                        ];
                        $facAlerts[$b->id][] = [
                            'with_task_id' => $a->id,
                            'campus_code' => $a->campus?->code,
                            'task_type' => $a->task_type->value,
                            'time' => $this->shortTime((string) $a->start_time).'-'.$this->shortTime((string) $a->end_time),
                            'overlap_minutes' => $mins,
                            'cross_campus' => $a->campus_id !== $b->campus_id,
                        ];
                    }
                }
            }
        }

        $roomAlerts = [];
        foreach ($roomGroups as $group) {
            $list = $group->values();
            $count = $list->count();
            for ($i = 0; $i < $count; $i++) {
                $a = $list[$i];
                for ($j = $i + 1; $j < $count; $j++) {
                    $b = $list[$j];
                    if ((string) $b->start_time >= (string) $a->end_time) {
                        break;
                    }
                    $mins = $this->overlapMinutes(
                        (string) $a->start_time,
                        (string) $a->end_time,
                        (string) $b->start_time,
                        (string) $b->end_time,
                    );
                    if ($mins > 0) {
                        $roomAlerts[$a->id][] = [
                            'with_task_id' => $b->id,
                            'with_faculty' => $b->faculty?->faculty_code,
                            'time' => $this->shortTime((string) $b->start_time).'-'.$this->shortTime((string) $b->end_time),
                            'overlap_minutes' => $mins,
                        ];
                        $roomAlerts[$b->id][] = [
                            'with_task_id' => $a->id,
                            'with_faculty' => $a->faculty?->faculty_code,
                            'time' => $this->shortTime((string) $a->start_time).'-'.$this->shortTime((string) $a->end_time),
                            'overlap_minutes' => $mins,
                        ];
                    }
                }
            }
        }

        $facClashCount = 0;
        $roomClashCount = 0;

        foreach ($tasks as $task) {
            $fList = $facAlerts[$task->id] ?? [];
            $rList = $roomAlerts[$task->id] ?? [];
            $hasFac = $fList !== [];
            $hasRoom = $rList !== [];

            if ($hasFac) {
                $facClashCount++;
            }
            if ($hasRoom) {
                $roomClashCount++;
            }

            $details = ($hasFac || $hasRoom)
                ? ['faculty_clashes' => $fList, 'room_clashes' => $rList]
                : null;

            $existingJson = $task->clash_details !== null ? json_encode($task->clash_details) : null;
            $nextJson = $details !== null ? json_encode($details) : null;

            if ((bool) $task->has_fac_clash !== $hasFac || (bool) $task->has_room_clash !== $hasRoom || $existingJson !== $nextJson) {
                DB::table('faculty_dpr_tasks')
                    ->where('id', $task->id)
                    ->update([
                        'has_fac_clash' => $hasFac,
                        'has_room_clash' => $hasRoom,
                        'clash_details' => $nextJson,
                    ]);
            }
        }

        return [
            'tasks_checked' => $tasks->count(),
            'fac_clash_tasks' => $facClashCount,
            'room_clash_tasks' => $roomClashCount,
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
}
