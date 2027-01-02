<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FloorCoverageOverride;
use App\Models\FloorInchargeWarning;
use App\Models\OcsSlot;
use App\Models\StaffCoverageOverride;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LeaveAndCoverageService
{
    public function __construct(
        private readonly DualNotificationService $notificationService,
        private readonly ClashDetectionService $clashService,
        private readonly OcsToDprSyncService $syncService,
    ) {}

    public function activeFacultyLeave(
        int $facultyId,
        string $date,
        ?string $startTime = null,
        ?string $endTime = null,
    ): ?FacultyLeave {
        if (! Schema::hasTable('faculty_leaves')) {
            return null;
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->where('faculty_id', $facultyId)
                ->where('status', 'APPROVED')
                ->orderBy('id'),
            'leave_date',
            $date,
        )->get();

        foreach ($leaves as $leave) {
            if ($leave->overlapsTimeWindow($startTime, $endTime)) {
                return $leave;
            }
        }

        return null;
    }

    public function activeUserLeave(
        int $userId,
        string $date,
        ?string $startTime = null,
        ?string $endTime = null,
    ): ?FacultyLeave {
        if (! Schema::hasTable('faculty_leaves')) {
            return null;
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->where('user_id', $userId)
                ->where('status', 'APPROVED')
                ->orderBy('id'),
            'leave_date',
            $date,
        )->get();

        foreach ($leaves as $leave) {
            if ($leave->overlapsTimeWindow($startTime, $endTime)) {
                return $leave;
            }
        }

        return null;
    }

    /**
     * Batch-load all approved leaves inside [dateFrom, dateTo] keyed by "facultyId|Y-m-d" and "userId|Y-m-d".
     *
     * @return array{
     *   by_faculty_date: array<string, list<FacultyLeave>>,
     *   by_user_date: array<string, list<FacultyLeave>>
     * }
     */
    public function activeLeavesMapForRange(string $dateFrom, string $dateTo): array
    {
        if (! Schema::hasTable('faculty_leaves')) {
            return ['by_faculty_date' => [], 'by_user_date' => []];
        }

        $leaves = DateFilter::range(
            FacultyLeave::query()
                ->with(['replacementUser:id,name'])
                ->where('status', 'APPROVED')
                ->orderBy('leave_date')
                ->orderBy('id'),
            'leave_date',
            $dateFrom,
            $dateTo,
        )->get();

        $byFaculty = [];
        $byUser = [];
        foreach ($leaves as $leave) {
            $dStr = $leave->leave_date->toDateString();
            if ($leave->faculty_id !== null) {
                $byFaculty["{$leave->faculty_id}|{$dStr}"][] = $leave;
            }
            if ($leave->user_id !== null) {
                $byUser["{$leave->user_id}|{$dStr}"][] = $leave;
            }
        }

        return [
            'by_faculty_date' => $byFaculty,
            'by_user_date' => $byUser,
        ];
    }

    /**
     * @return array{
     *   by_faculty_date: array<string, list<FacultyLeave>>,
     *   by_user_date: array<string, list<FacultyLeave>>
     * }
     */
    public function activeLeavesMapForDate(string $date): array
    {
        return $this->activeLeavesMapForRange($date, $date);
    }

    /**
     * Resolve matching active FacultyLeave from a preloaded map returned by activeLeavesMapForRange().
     *
     * @param  array{by_faculty_date: array<string, list<FacultyLeave>>, by_user_date: array<string, list<FacultyLeave>>}  $map
     */
    public function matchLeaveFromMap(
        array $map,
        ?int $facultyId,
        ?int $userId,
        string $date,
        ?string $startTime = null,
        ?string $endTime = null,
    ): ?FacultyLeave {
        $candidates = [];
        if ($facultyId !== null) {
            $candidates = $map['by_faculty_date']["{$facultyId}|{$date}"] ?? [];
        } elseif ($userId !== null) {
            $candidates = $map['by_user_date']["{$userId}|{$date}"] ?? [];
        }

        foreach ($candidates as $leave) {
            if ($leave->overlapsTimeWindow($startTime, $endTime)) {
                return $leave;
            }
        }

        return null;
    }

    /**
     * Create one or more daily leave rows across [fromDate, toDate] sharing a leave_group_uuid.
     *
     * @param  array<string, mixed>  $attrs
     * @return Collection<int, FacultyLeave>
     */
    public function createLeavesForRange(
        ?Faculty $faculty,
        ?User $targetUser,
        string $fromDate,
        string $toDate,
        User $actor,
        array $attrs,
    ): Collection {
        $start = Carbon::createFromFormat('Y-m-d', $fromDate, 'Asia/Kolkata');
        $end = Carbon::createFromFormat('Y-m-d', $toDate, 'Asia/Kolkata');
        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
        }

        $groupUuid = (string) Str::uuid();
        $scope = strtoupper(trim((string) ($attrs['leave_scope'] ?? 'FULL_DAY')));
        if (! in_array($scope, ['FULL_DAY', 'HALF_FIRST', 'HALF_SECOND', 'CUSTOM_WINDOW'], true)) {
            $scope = 'FULL_DAY';
        }
        $startTime = isset($attrs['start_time']) && trim((string) $attrs['start_time']) !== ''
            ? substr(trim((string) $attrs['start_time']), 0, 5).':00'
            : ($scope === 'HALF_FIRST' ? '00:00:00' : ($scope === 'HALF_SECOND' ? '13:00:00' : null));
        $endTime = isset($attrs['end_time']) && trim((string) $attrs['end_time']) !== ''
            ? substr(trim((string) $attrs['end_time']), 0, 5).':00'
            : ($scope === 'HALF_FIRST' ? '13:00:00' : ($scope === 'HALF_SECOND' ? '23:59:59' : null));

        $roleSnapshot = $targetUser?->role?->value ?? ($faculty !== null ? UserRole::TEACHER->value : null);
        $status = (string) ($attrs['status'] ?? 'APPROVED');

        $created = collect();
        $cursor = $start->copy();
        $guard = 0;
        while ($cursor->lessThanOrEqualTo($end) && $guard < 60) {
            $guard++;
            $dStr = $cursor->toDateString();

            // Skip duplicates if an identical active/pending record already exists for that person & date & scope
            $existing = FacultyLeave::query()
                ->when($faculty !== null, fn ($q) => $q->where('faculty_id', $faculty->id))
                ->when($faculty === null && $targetUser !== null, fn ($q) => $q->where('user_id', $targetUser->id))
                ->whereIn('status', ['APPROVED', 'PENDING'])
                ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $dStr))
                ->get()
                ->first(fn (FacultyLeave $l): bool => $l->overlapsTimeWindow($startTime, $endTime));

            if ($existing !== null) {
                $existingStatus = strtoupper((string) ($existing->status ?: 'PENDING'));
                $incomingSource = strtoupper((string) ($attrs['source'] ?? 'MANUAL'));
                // Never let a self-request or lower-status request overwrite or downgrade an already-APPROVED leave.
                if ($existingStatus === 'APPROVED' && ($status !== 'APPROVED' || $incomingSource === 'SELF_REQUEST')) {
                    $created->push($existing);
                    $cursor->addDay();

                    continue;
                }

                $existing->update([
                    'leave_type' => $attrs['leave_type'] ?? $existing->leave_type,
                    'leave_scope' => $scope,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'status' => $status,
                    'reason' => $attrs['reason'] ?? $existing->reason,
                    'approved_by_user_id' => $status === 'APPROVED' ? $actor->id : $existing->approved_by_user_id,
                ]);
                $created->push($existing->fresh());
            } else {
                $leave = FacultyLeave::query()->create([
                    'faculty_id' => $faculty?->id,
                    'user_id' => $targetUser?->id,
                    'leave_date' => $dStr,
                    'leave_type' => $attrs['leave_type'] ?? 'CL',
                    'leave_scope' => $scope,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'leave_group_uuid' => $groupUuid,
                    'role_snapshot' => $roleSnapshot,
                    'status' => $status,
                    'source' => $attrs['source'] ?? 'MANUAL',
                    'reason' => $attrs['reason'] ?? null,
                    'requested_by_user_id' => $attrs['requested_by_user_id'] ?? $actor->id,
                    'approved_by_user_id' => $status === 'APPROVED' ? $actor->id : null,
                ]);
                $created->push($leave);
            }

            $cursor->addDay();
        }

        foreach ($created as $leaveRow) {
            $this->notifyOnLeaveImpact($leaveRow, $actor);
        }

        return $created;
    }

    /**
     * @return Collection<int, OcsSlot>
     */
    public function affectedSlotsForFacultyLeave(int $facultyId, string $date, ?FacultyLeave $leave = null): Collection
    {
        $slots = DateFilter::eq(
            OcsSlot::query()
                ->with(['campus:id,code', 'building:id,code', 'room:id,room_no', 'ocsDivision:id,code,name', 'substituteFaculty:id,faculty_code,name'])
                ->where('faculty_id', $facultyId)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
                ->orderBy('start_time'),
            'schedule_date',
            $date,
        )->get();

        if ($leave === null) {
            return $slots;
        }

        return $slots->filter(
            fn (OcsSlot $s): bool => $leave->overlapsTimeWindow((string) $s->start_time, (string) $s->end_time)
        )->values();
    }

    /**
     * Inspect all OCS slots on $date where the scheduled teacher is on APPROVED leave.
     *
     * @return array{
     *   uncovered_slots: list<array<string, mixed>>,
     *   covered_slots: list<array<string, mixed>>,
     *   teachers_on_leave_count: int
     * }
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function uncoveredSlotsOnDate(string $date, int|array|null $campusId = null): array
    {
        if (! Schema::hasTable('faculty_leaves')) {
            return [
                'uncovered_slots' => [],
                'covered_slots' => [],
                'teachers_on_leave_count' => 0,
            ];
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->with(['faculty:id,faculty_code,name,home_campus_id'])
                ->where('status', 'APPROVED')
                ->whereNotNull('faculty_id'),
            'leave_date',
            $date,
        )->get();

        if ($leaves->isEmpty()) {
            return [
                'uncovered_slots' => [],
                'covered_slots' => [],
                'teachers_on_leave_count' => 0,
            ];
        }

        $leavesByFac = $leaves->groupBy('faculty_id');
        $facIds = $leavesByFac->keys()->map(static fn ($id): int => (int) $id)->all();

        $slots = DateFilter::eq(
            OcsSlot::query()
                ->with(['campus:id,code', 'building:id,code', 'room:id,room_no', 'ocsDivision:id,code,name', 'faculty:id,faculty_code,name', 'substituteFaculty:id,faculty_code,name'])
                ->whereIn('faculty_id', $facIds)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
                ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
                ->orderBy('start_time'),
            'schedule_date',
            $date,
        )->get();

        $uncovered = [];
        $covered = [];
        $activeLeaveFacIds = [];

        foreach ($leaves as $lv) {
            if ($campusIds !== null && $lv->faculty !== null && ! collect($campusIds)->contains(fn (int $cid): bool => $cid > 0 && $lv->faculty->isVisibleInCampus($cid))) {
                continue;
            }
            $activeLeaveFacIds[(int) $lv->faculty_id] = true;
        }

        foreach ($slots as $slot) {
            /** @var Collection<int, FacultyLeave> $facLeaves */
            $facLeaves = $leavesByFac->get((int) $slot->faculty_id, collect());
            $matchingLeave = $facLeaves->first(
                fn (FacultyLeave $l): bool => $l->overlapsTimeWindow((string) $slot->start_time, (string) $slot->end_time)
            );
            if ($matchingLeave === null) {
                continue;
            }

            $activeLeaveFacIds[(int) $slot->faculty_id] = true;
            $item = [
                'slot_id' => $slot->id,
                'ocs_division_id' => $slot->ocs_division_id,
                'ocs_division_code' => $slot->ocsDivision?->code,
                'campus_id' => $slot->campus_id,
                'campus_code' => $slot->campus?->code,
                'building_id' => $slot->building_id,
                'building_code' => $slot->building?->code,
                'room_id' => $slot->room_id,
                'room_no' => $slot->room?->room_no ?: 'COMMON',
                'start_time' => substr((string) $slot->start_time, 0, 5),
                'end_time' => substr((string) $slot->end_time, 0, 5),
                'time_key' => substr((string) $slot->start_time, 0, 5).'-'.substr((string) $slot->end_time, 0, 5),
                'subject' => $slot->subject,
                'batch_display' => $slot->batch_display ?: $slot->short_class_label ?: TaskTypeOption::labelFor($slot->task_type),
                'task_type' => $slot->task_type,
                'task_label' => TaskTypeOption::labelFor($slot->task_type),
                'faculty_id' => $slot->faculty_id,
                'faculty_code' => $slot->faculty?->faculty_code,
                'faculty_name' => $slot->faculty?->name,
                'leave_id' => $matchingLeave->id,
                'leave_type' => $matchingLeave->leave_type,
                'leave_scope' => $matchingLeave->leave_scope ?: 'FULL_DAY',
                'substitute_faculty_id' => $slot->substitute_faculty_id,
                'substitute_faculty_code' => $slot->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $slot->substituteFaculty?->name,
                'needs_substitute' => $slot->substitute_faculty_id === null,
            ];

            if ($slot->substitute_faculty_id === null) {
                $uncovered[] = $item;
            } else {
                $covered[] = $item;
            }
        }

        return [
            'uncovered_slots' => $uncovered,
            'covered_slots' => $covered,
            'teachers_on_leave_count' => count($activeLeaveFacIds),
        ];
    }

    /**
     * Assign or clear a Substitute Faculty on an OCS Slot safely (leave check, visibility check, clash check, DPR sync, audit, alert).
     *
     * @return array{ok: bool, status: int, code?: string, message: string, data?: array<string, mixed>}
     */
    public function assignSlotSubstitute(
        OcsSlot $slot,
        ?Faculty $substituteFaculty,
        User $actor,
        bool $allowClash = false,
    ): array {
        $slot->loadMissing(['faculty', 'substituteFaculty', 'campus:id,code', 'building:id,code', 'room:id,room_no', 'dprTask']);
        $dateStr = $slot->schedule_date->toDateString();

        if ($substituteFaculty === null) {
            $oldSubUserId = $slot->substituteFaculty?->user_id;
            $oldSubName = $slot->substituteFaculty?->faculty_code ?: 'None';
            $slot->substitute_faculty_id = null;
            $slot->has_unpublished_changes = true;
            $slot->last_change_note = 'Cleared substitute teacher';
            $slot->save();

            if ($slot->faculty_id !== null && $oldSubUserId !== null) {
                FacultyLeave::query()
                    ->where('faculty_id', $slot->faculty_id)
                    ->where('status', 'APPROVED')
                    ->where('replacement_user_id', $oldSubUserId)
                    ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $dateStr))
                    ->get()
                    ->filter(fn (FacultyLeave $lv): bool => $lv->overlapsTimeWindow((string) $slot->start_time, (string) $slot->end_time))
                    ->each(fn (FacultyLeave $lv) => $lv->update(['replacement_user_id' => null]));
            }

            $dprTask = $this->syncService->syncSlot($slot);

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'OcsSlot',
                'entity_id' => $slot->id,
                'action' => 'CLEAR_SUBSTITUTE',
                'old_values' => ['substitute' => $oldSubName],
                'new_values' => ['substitute' => null],
            ]);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'Substitute assignment cleared.',
                'data' => [
                    'slot' => $slot->fresh(['faculty', 'substituteFaculty', 'campus', 'building', 'room', 'dprTask']),
                    'dpr_task' => $dprTask,
                ],
            ];
        }

        if ($slot->faculty_id !== null && $substituteFaculty->id === $slot->faculty_id) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Substitute teacher must be different from the originally scheduled teacher.',
            ];
        }

        if ($slot->hasStartedInIst()) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'SLOT_ALREADY_STARTED',
                'message' => 'Class has already started. Use Mid-Lecture Teacher Shift while the class is running (not allowed after class ends).',
            ];
        }

        $allowClash = false;
        $substituteFaculty->loadMissing(['user.pushSubscriptions', 'campusAssignments']);
        if ($substituteFaculty->user !== null && ! $substituteFaculty->user->is_active) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Selected substitute {$substituteFaculty->faculty_code} is deactivated.",
            ];
        }

        if (! $substituteFaculty->isVisibleInCampus((int) $slot->campus_id)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Substitute {$substituteFaculty->faculty_code} is scoped outside {$slot->campus?->code}. Primary Branch must share them first.",
            ];
        }

        $subLeave = $this->activeFacultyLeave(
            $substituteFaculty->id,
            $dateStr,
            (string) $slot->start_time,
            (string) $slot->end_time,
        );
        if ($subLeave !== null) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'SUBSTITUTE_ON_LEAVE',
                'message' => "Cannot assign {$substituteFaculty->faculty_code} as substitute — they are on approved leave ({$subLeave->leave_type}) during this time.",
            ];
        }

        $outcome = Cache::lock("ocs_slot_write_{$dateStr}", 10)->block(5, function () use ($slot, $substituteFaculty, $actor, $allowClash, $dateStr): array {
            return DB::transaction(function () use ($slot, $substituteFaculty, $actor, $allowClash, $dateStr): array {
                $lockedSlot = OcsSlot::query()
                    ->with(['faculty', 'substituteFaculty', 'campus:id,code', 'building:id,code', 'room:id,room_no', 'dprTask'])
                    ->whereKey($slot->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $clash = $this->clashService->detectForCandidate(
                    scheduleDate: $dateStr,
                    facultyId: $substituteFaculty->id,
                    campusId: (int) $lockedSlot->campus_id,
                    buildingId: $lockedSlot->building_id,
                    roomId: null,
                    startTime: (string) $lockedSlot->start_time,
                    endTime: (string) $lockedSlot->end_time,
                    taskType: $lockedSlot->task_type,
                    ignoreOcsSlotId: $lockedSlot->id,
                    ignoreDprTaskId: $lockedSlot->dprTask?->id,
                );

                if (! empty($clash['faculty_clashes'])) {
                    return [
                        'ok' => false,
                        'status' => 409,
                        'code' => 'SUBSTITUTE_CLASH',
                        'message' => "Substitute teacher {$substituteFaculty->faculty_code} already has an overlapping class/duty during this time.",
                        'data' => $clash,
                    ];
                }

                $oldSubCode = $lockedSlot->substituteFaculty?->faculty_code ?? 'None';
                $lockedSlot->substitute_faculty_id = $substituteFaculty->id;
                $lockedSlot->has_unpublished_changes = true;
                $lockedSlot->last_change_note = "Substitute assigned: {$substituteFaculty->faculty_code}";
                $lockedSlot->save();

                $dprTask = $this->syncService->syncSlot($lockedSlot);

                // Link leave record's replacement_user_id only for leaves overlapping this slot's time window.
                if ($lockedSlot->faculty_id !== null && $substituteFaculty->user_id !== null) {
                    FacultyLeave::query()
                        ->where('faculty_id', $lockedSlot->faculty_id)
                        ->where('status', 'APPROVED')
                        ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $dateStr))
                        ->get()
                        ->filter(fn (FacultyLeave $lv): bool => $lv->overlapsTimeWindow((string) $lockedSlot->start_time, (string) $lockedSlot->end_time))
                        ->each(function (FacultyLeave $lv) use ($substituteFaculty): void {
                            $lv->update(['replacement_user_id' => $substituteFaculty->user_id]);
                        });
                }

                AuditTrail::query()->create([
                    'actor_user_id' => $actor->id,
                    'entity_type' => 'OcsSlot',
                    'entity_id' => $lockedSlot->id,
                    'action' => 'ASSIGN_SUBSTITUTE',
                    'old_values' => ['substitute_faculty' => $oldSubCode],
                    'new_values' => ['substitute_faculty' => $substituteFaculty->faculty_code, 'substitute_faculty_id' => $substituteFaculty->id],
                ]);

                return [
                    'ok' => true,
                    'slot' => $lockedSlot->fresh(['faculty', 'substituteFaculty', 'campus', 'building', 'room', 'dprTask']),
                    'dpr_task' => $dprTask,
                ];
            }, 3);
        });

        if (! $outcome['ok']) {
            return $outcome;
        }

        /** @var OcsSlot $updatedSlot */
        $updatedSlot = $outcome['slot'];
        $dprTask = $outcome['dpr_task'];

        $timeLabel = substr((string) $updatedSlot->start_time, 0, 5).'–'.substr((string) $updatedSlot->end_time, 0, 5);
        $locLabel = trim(($updatedSlot->campus?->code ?? '').' '.($updatedSlot->building?->code ?? '').' '.($updatedSlot->room?->room_no ?? 'COMMON'));
        $origCode = $updatedSlot->faculty?->faculty_code ?? 'Faculty';
        $this->notificationService->notifyChange(
            faculty: $substituteFaculty,
            targetUser: $substituteFaculty->user,
            scheduleDate: $dateStr,
            eventType: 'SUBSTITUTE_DUTY_ASSIGNED',
            eventLabel: 'Substitute Class Assigned',
            title: "Substitute Duty ({$dateStr} · {$timeLabel})",
            reason: "Assigned to cover {$origCode} in {$locLabel} ({$updatedSlot->batch_display}).",
            changes: [
                ['field' => 'Time & Room', 'old' => '—', 'new' => "{$timeLabel} · {$locLabel}"],
                ['field' => 'Covering For', 'old' => $origCode, 'new' => "{$substituteFaculty->faculty_code} ({$updatedSlot->subject})"],
            ],
            actor: $actor,
            targetUrl: '/teacher?date='.$dateStr,
        );

        return [
            'ok' => true,
            'status' => 200,
            'message' => "Substitute {$substituteFaculty->faculty_code} assigned cleanly for {$timeLabel}.",
            'data' => [
                'slot' => $updatedSlot,
                'dpr_task' => $dprTask,
            ],
        ];
    }

    /**
     * Assign or clear a Substitute Faculty directly on a manual FacultyDprTask (delegates to OcsSlot if synced).
     *
     * @return array{ok: bool, status: int, code?: string, message: string, data?: array<string, mixed>}
     */
    public function assignDprTaskSubstitute(
        FacultyDprTask $task,
        ?Faculty $substituteFaculty,
        User $actor,
        bool $allowClash = false,
    ): array {
        if ($task->ocs_slot_id !== null) {
            $slot = OcsSlot::query()->find($task->ocs_slot_id);
            if ($slot !== null) {
                return $this->assignSlotSubstitute($slot, $substituteFaculty, $actor, $allowClash);
            }
        }

        $task->loadMissing(['faculty', 'substituteFaculty', 'campus:id,code', 'building:id,code', 'room:id,room_no']);
        $dateStr = $task->schedule_date->toDateString();

        if ($substituteFaculty === null) {
            $task->substitute_faculty_id = null;
            $task->save();
            $this->clashService->recomputeForDate($dateStr);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'Substitute assignment cleared.',
                'data' => ['dpr_task' => $task->fresh(['faculty', 'substituteFaculty', 'campus', 'building', 'room'])],
            ];
        }

        if ($substituteFaculty->id === $task->faculty_id) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Substitute teacher must be different from the originally scheduled teacher.',
            ];
        }

        if ($task->hasStartedInIst()) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'SLOT_ALREADY_STARTED',
                'message' => 'Class has already started. Use Mid-Lecture Teacher Shift while the class is running (not allowed after class ends).',
            ];
        }

        $allowClash = false;
        $substituteFaculty->loadMissing(['user.pushSubscriptions', 'campusAssignments']);
        if ($substituteFaculty->user !== null && ! $substituteFaculty->user->is_active) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Selected substitute {$substituteFaculty->faculty_code} is deactivated.",
            ];
        }
        if (! $substituteFaculty->isVisibleInCampus((int) $task->campus_id)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Substitute {$substituteFaculty->faculty_code} is not shared with this wing.",
            ];
        }

        $subLeave = $this->activeFacultyLeave($substituteFaculty->id, $dateStr, (string) $task->start_time, (string) $task->end_time);
        if ($subLeave !== null) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'SUBSTITUTE_ON_LEAVE',
                'message' => "Substitute {$substituteFaculty->faculty_code} is also on approved leave ({$subLeave->leave_type}).",
            ];
        }

        $outcome = Cache::lock("ocs_slot_write_{$dateStr}", 10)->block(5, function () use ($task, $substituteFaculty, $allowClash, $dateStr): array {
            return DB::transaction(function () use ($task, $substituteFaculty, $allowClash, $dateStr): array {
                $lockedTask = FacultyDprTask::query()
                    ->with(['faculty', 'substituteFaculty', 'campus', 'building', 'room'])
                    ->whereKey($task->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $clash = $this->clashService->detectForCandidate(
                    scheduleDate: $dateStr,
                    facultyId: $substituteFaculty->id,
                    campusId: (int) $lockedTask->campus_id,
                    buildingId: $lockedTask->building_id,
                    roomId: null,
                    startTime: (string) $lockedTask->start_time,
                    endTime: (string) $lockedTask->end_time,
                    taskType: $lockedTask->task_type,
                    ignoreDprTaskId: $lockedTask->id,
                );
                if (! empty($clash['faculty_clashes'])) {
                    return [
                        'ok' => false,
                        'status' => 409,
                        'code' => 'SUBSTITUTE_CLASH',
                        'message' => "Substitute {$substituteFaculty->faculty_code} already has an overlapping task.",
                        'data' => $clash,
                    ];
                }

                $lockedTask->substitute_faculty_id = $substituteFaculty->id;
                $lockedTask->save();
                $this->clashService->recomputeForDate($dateStr);

                return [
                    'ok' => true,
                    'dpr_task' => $lockedTask->fresh(['faculty', 'substituteFaculty', 'campus', 'building', 'room']),
                ];
            }, 3);
        });

        if (! $outcome['ok']) {
            return $outcome;
        }

        /** @var FacultyDprTask $updatedTask */
        $updatedTask = $outcome['dpr_task'];

        $timeLabel = substr((string) $updatedTask->start_time, 0, 5).'–'.substr((string) $updatedTask->end_time, 0, 5);
        $this->notificationService->notifyChange(
            faculty: $substituteFaculty,
            targetUser: $substituteFaculty->user,
            scheduleDate: $dateStr,
            eventType: 'SUBSTITUTE_DUTY_ASSIGNED',
            eventLabel: 'Substitute Duty Assigned',
            title: "Substitute Duty ({$dateStr} · {$timeLabel})",
            reason: "Assigned to cover {$updatedTask->faculty?->faculty_code} ({$updatedTask->task_type}).",
            changes: [
                ['field' => 'Time', 'old' => '—', 'new' => $timeLabel],
                ['field' => 'Covering For', 'old' => (string) ($updatedTask->faculty?->faculty_code ?? 'Faculty'), 'new' => $substituteFaculty->faculty_code],
            ],
            actor: $actor,
            targetUrl: '/teacher?date='.$dateStr,
        );

        return [
            'ok' => true,
            'status' => 200,
            'message' => "Substitute {$substituteFaculty->faculty_code} assigned.",
            'data' => ['dpr_task' => $updatedTask],
        ];
    }

    public function assignFloorReplacement(
        string $coverageDate,
        Building $building,
        string $floorLabel,
        User $originalFloorUser,
        User $replacementFloorUser,
        User $assignedBy,
        ?string $reason = null,
    ): FloorCoverageOverride {
        $override = FloorCoverageOverride::query()->updateOrCreate(
            [
                'coverage_date' => $coverageDate,
                'building_id' => $building->id,
                'floor_label' => trim($floorLabel) ?: 'ALL',
                'original_floor_user_id' => $originalFloorUser->id,
            ],
            [
                'campus_id' => $building->campus_id,
                'replacement_floor_user_id' => $replacementFloorUser->id,
                'assigned_by_user_id' => $assignedBy->id,
                'reason' => $reason ? trim($reason) : "Covering {$originalFloorUser->name} on leave",
            ],
        );

        FacultyLeave::query()
            ->where('user_id', $originalFloorUser->id)
            ->where('status', 'APPROVED')
            ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $coverageDate))
            ->update(['replacement_user_id' => $replacementFloorUser->id]);

        $this->notificationService->notifyChange(
            faculty: null,
            targetUser: $replacementFloorUser,
            scheduleDate: $coverageDate,
            eventType: 'FLOOR_COVERAGE_ASSIGNED',
            eventLabel: 'Floor Replacement Duty',
            title: "Floor Coverage: {$building->code} ({$override->floor_label})",
            reason: "Assigned to cover {$originalFloorUser->name} on {$coverageDate}.",
            changes: [
                ['field' => 'Building / Floor', 'old' => '—', 'new' => "{$building->code} · {$override->floor_label}"],
                ['field' => 'Covering For', 'old' => $originalFloorUser->name, 'new' => $replacementFloorUser->name],
            ],
            actor: $assignedBy,
            targetUrl: '/floor',
        );

        return $override->fresh(['campus:id,code', 'building:id,code', 'originalFloorUser:id,name', 'replacementFloorUser:id,name', 'assignedBy:id,name']);
    }

    public function assignStaffReplacement(
        string $coverageDate,
        string $roleType,
        Campus $campus,
        ?Building $building,
        User $originalUser,
        User $replacementUser,
        User $assignedBy,
        ?string $reason = null,
    ): StaffCoverageOverride {
        $normRole = strtoupper(trim($roleType)) === 'BUILDING_INCHARGE' ? 'BUILDING_INCHARGE' : 'OCS_SCHEDULER';

        $override = StaffCoverageOverride::query()->updateOrCreate(
            [
                'coverage_date' => $coverageDate,
                'role_type' => $normRole,
                'campus_id' => $campus->id,
                'building_id' => $building?->id,
                'original_user_id' => $originalUser->id,
            ],
            [
                'replacement_user_id' => $replacementUser->id,
                'assigned_by_user_id' => $assignedBy->id,
                'reason' => $reason ? trim($reason) : "Covering {$originalUser->name} on leave",
                'is_active' => true,
            ],
        );

        FacultyLeave::query()
            ->where('user_id', $originalUser->id)
            ->tap(fn ($q) => DateFilter::eq($q, 'leave_date', $coverageDate))
            ->update(['replacement_user_id' => $replacementUser->id]);

        AuditTrail::query()->create([
            'actor_user_id' => $assignedBy->id,
            'entity_type' => 'StaffCoverageOverride',
            'entity_id' => $override->id,
            'action' => 'ASSIGN_STAFF_COVERAGE',
            'new_values' => $override->toArray(),
        ]);

        $scopeText = $normRole === 'BUILDING_INCHARGE'
            ? ('Building '.($building?->code ?? $campus->code))
            : ("Wing {$campus->code} OCS");
        $targetUrl = $normRole === 'BUILDING_INCHARGE' ? '/floor' : '/ocs?date='.$coverageDate;

        $this->notificationService->notifyChange(
            faculty: null,
            targetUser: $replacementUser,
            scheduleDate: $coverageDate,
            eventType: 'STAFF_COVERAGE_ASSIGNED',
            eventLabel: $normRole === 'BUILDING_INCHARGE' ? 'Building Coverage Duty' : 'Wing Scheduler Cover',
            title: "{$scopeText} Coverage ({$coverageDate})",
            reason: "Assigned to cover {$originalUser->name} on leave.",
            changes: [
                ['field' => 'Scope', 'old' => '—', 'new' => $scopeText],
                ['field' => 'Covering For', 'old' => $originalUser->name, 'new' => $replacementUser->name],
            ],
            actor: $assignedBy,
            targetUrl: $targetUrl,
        );

        return $override->fresh(['campus:id,code', 'building:id,code', 'originalUser:id,name,role', 'replacementUser:id,name,role', 'assignedBy:id,name']);
    }

    /**
     * Find Floor Incharges on approved leave who lack a mandatory replacement assignment for $date.
     *
     * @param  int|list<int>|null  $campusId
     * @return list<array<string, mixed>>
     */
    public function uncoveredFloorLeaves(string $date, int|array|null $campusId = null): array
    {
        if (! Schema::hasTable('faculty_leaves') || ! Schema::hasTable('floor_coverage_overrides')) {
            return [];
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->with(['user.campus', 'user.assignedBuilding'])
                ->where('status', 'APPROVED')
                ->whereNotNull('user_id')
                ->whereHas('user', fn ($q) => $q->where('role', UserRole::FLOOR_INCHARGE->value)),
            'leave_date',
            $date,
        )->get();

        if ($leaves->isEmpty()) {
            return [];
        }

        $coveredFloorUserIds = DateFilter::eq(
            FloorCoverageOverride::query()->whereIn('original_floor_user_id', $leaves->pluck('user_id')->filter()->unique()->values()),
            'coverage_date',
            $date,
        )->pluck('original_floor_user_id')->map(static fn ($id): int => (int) $id)->flip()->all();

        $uncovered = [];
        foreach ($leaves as $leave) {
            $fi = $leave->user;
            if ($fi === null) {
                continue;
            }
            if ($campusIds !== null && ! in_array((int) $fi->campus_id, $campusIds, true)) {
                continue;
            }
            if (isset($coveredFloorUserIds[(int) $fi->id])) {
                continue;
            }
            $uncovered[] = [
                'leave_id' => $leave->id,
                'leave_date' => $date,
                'leave_type' => $leave->leave_type,
                'floor_user_id' => $fi->id,
                'floor_user_name' => $fi->name,
                'campus_id' => $fi->campus_id,
                'campus_code' => $fi->campus?->code,
                'building_id' => $fi->assigned_building_id,
                'building_code' => $fi->assignedBuilding?->code,
                'assigned_floor' => $fi->assigned_floor ?: 'ALL',
            ];
        }

        return $uncovered;
    }

    /**
     * Find Schedulers or Building Incharges on approved leave who lack a covering override on $date.
     *
     * @param  int|list<int>|null  $campusId
     * @return list<array<string, mixed>>
     */
    public function uncoveredStaffLeaves(string $date, int|array|null $campusId = null): array
    {
        if (! Schema::hasTable('faculty_leaves') || ! Schema::hasTable('staff_coverage_overrides')) {
            return [];
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $leaves = DateFilter::eq(
            FacultyLeave::query()
                ->with(['user.campus', 'user.assignedBuilding', 'user.assignedBuildings'])
                ->where('status', 'APPROVED')
                ->whereNotNull('user_id')
                ->whereHas('user', fn ($q) => $q->whereIn('role', [
                    UserRole::SCHEDULER->value,
                    UserRole::BUILDING_INCHARGE->value,
                ])),
            'leave_date',
            $date,
        )->get();

        $coveredUserIds = DateFilter::eq(
            StaffCoverageOverride::query()->where('is_active', true),
            'coverage_date',
            $date,
        )->pluck('original_user_id')->map(static fn ($id): int => (int) $id)->unique()->all();

        $out = [];
        foreach ($leaves as $leave) {
            $staff = $leave->user;
            if ($staff === null || in_array($staff->id, $coveredUserIds, true)) {
                continue;
            }
            if ($campusIds !== null && ! in_array((int) $staff->campus_id, $campusIds, true)) {
                continue;
            }
            $firstBld = $staff->assignedBuildings->first() ?? $staff->assignedBuilding;
            $out[] = [
                'leave_id' => $leave->id,
                'leave_date' => $date,
                'leave_type' => $leave->leave_type,
                'user_id' => $staff->id,
                'user_name' => $staff->name,
                'user_role' => $staff->role->value,
                'role_label' => $staff->role->label(),
                'coverage_role_type' => $staff->role === UserRole::BUILDING_INCHARGE ? 'BUILDING_INCHARGE' : 'OCS_SCHEDULER',
                'campus_id' => $staff->campus_id ?? $firstBld?->campus_id,
                'campus_code' => $staff->campus?->code,
                'building_id' => $firstBld?->id,
                'building_code' => $firstBld?->code,
            ];
        }

        return $out;
    }

    /**
     * Wing IDs temporarily delegated to a covering Scheduler on $date.
     *
     * @return list<int>
     */
    public function coveringCampusIdsForScheduler(User $user, string $date): array
    {
        if (! Schema::hasTable('staff_coverage_overrides')) {
            return [];
        }

        return DateFilter::eq(
            StaffCoverageOverride::query()
                ->where('replacement_user_id', $user->id)
                ->where('role_type', 'OCS_SCHEDULER')
                ->where('is_active', true),
            'coverage_date',
            $date,
        )->pluck('campus_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Building IDs temporarily delegated to a covering Building Incharge on $date.
     *
     * @return list<int>
     */
    public function coveringBuildingIdsForIncharge(User $user, string $date): array
    {
        if (! Schema::hasTable('staff_coverage_overrides')) {
            return [];
        }

        $overrides = DateFilter::eq(
            StaffCoverageOverride::query()
                ->where('replacement_user_id', $user->id)
                ->where('role_type', 'BUILDING_INCHARGE')
                ->where('is_active', true),
            'coverage_date',
            $date,
        )->get(['campus_id', 'building_id']);

        $ids = [];
        foreach ($overrides as $ov) {
            if ($ov->building_id !== null) {
                $ids[] = (int) $ov->building_id;
            } elseif ($ov->campus_id !== null) {
                $campusBlds = Building::query()->where('campus_id', $ov->campus_id)->pluck('id')->all();
                foreach ($campusBlds as $bid) {
                    $ids[] = (int) $bid;
                }
            }
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    public function canSchedulerOperateCampus(User $user, int $campusId, string $date): bool
    {
        $wingIds = $user->wingRestrictedCampusIds();
        if ($wingIds === null || in_array($campusId, $wingIds, true)) {
            return true;
        }

        return in_array($campusId, $this->coveringCampusIdsForScheduler($user, $date), true);
    }

    /**
     * Notify Building Incharges when a Floor Incharge leave remains uncovered without replacement.
     *
     * @param  list<int>|null  $onlyBuildingIds
     * @param  int|list<int>|null  $onlyCampusId
     */
    public function flagUncoveredFloorsForBuildingIncharge(
        string $date,
        User $actor,
        ?array $onlyBuildingIds = null,
        int|array|null $onlyCampusId = null,
    ): int {
        $uncovered = $this->uncoveredFloorLeaves($date, $onlyCampusId);
        if ($onlyBuildingIds !== null) {
            $allowedMap = array_flip(array_map('intval', $onlyBuildingIds));
            $uncovered = array_values(array_filter(
                $uncovered,
                static fn (array $item): bool => isset($allowedMap[(int) ($item['building_id'] ?? -1)]),
            ));
        }
        $flagged = 0;
        $buildingIds = array_values(array_unique(array_filter(array_map(
            static fn (array $item): int => (int) ($item['building_id'] ?? 0),
            $uncovered,
        ))));
        if ($buildingIds === []) {
            return 0;
        }

        $allBiUsers = User::query()
            ->with('assignedBuildings:id')
            ->where('role', UserRole::BUILDING_INCHARGE->value)
            ->where('is_active', true)
            ->get();

        $existingWarningPairs = DateFilter::eq(
            FloorInchargeWarning::query()
                ->whereIn('building_id', $buildingIds)
                ->where('category', 'UNCOVERED_FLOOR'),
            'warning_date',
            $date,
        )->get(['floor_user_id', 'building_id'])
            ->mapWithKeys(static fn (FloorInchargeWarning $w): array => [
                ((int) $w->floor_user_id).'|'.((int) $w->building_id) => true,
            ])
            ->all();

        $calService = app(AcademicCalendarService::class);
        foreach ($uncovered as $item) {
            $buildingId = (int) ($item['building_id'] ?? 0);
            if ($buildingId <= 0) {
                continue;
            }
            $itemCampusId = isset($item['campus_id']) && (int) $item['campus_id'] > 0
                ? (int) $item['campus_id']
                : null;
            if ($itemCampusId !== null) {
                $wingDay = $calService->activeDayOnDate($date, $itemCampusId);
                if ($wingDay !== null && $wingDay->blocksOperations()) {
                    continue;
                }
            }
            $biUsers = $allBiUsers->filter(
                static fn (User $bi): bool => in_array($buildingId, $bi->effectiveAccessibleBuildingIds(), true),
            );

            foreach ($biUsers as $bi) {
                $pairKey = ((int) $bi->id).'|'.$buildingId;
                $alreadyForLeave = FloorInchargeWarning::query()
                    ->where('floor_user_id', $bi->id)
                    ->where('building_id', $buildingId)
                    ->where('category', 'UNCOVERED_FLOOR')
                    ->where('reason', 'like', "%{$item['floor_user_name']}%");
                $alreadyExists = DateFilter::eq($alreadyForLeave, 'warning_date', $date)->exists();
                if ($alreadyExists) {
                    continue;
                }
                $existingWarningPairs[$pairKey] = true;

                FloorInchargeWarning::query()->create([
                    'floor_user_id' => $bi->id,
                    'building_id' => $buildingId,
                    'warning_date' => $date,
                    'category' => 'UNCOVERED_FLOOR',
                    'issued_by_user_id' => $actor->id,
                    'week_start_date' => Carbon::parse($date, 'Asia/Kolkata')->startOfWeek(Carbon::MONDAY)->toDateString(),
                    'reason' => "Floor Incharge {$item['floor_user_name']} is on approved leave without a mandatory replacement assigned for {$item['building_code']} ({$item['assigned_floor']}).",
                ]);

                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $bi,
                    scheduleDate: $date,
                    eventType: 'UNCOVERED_FLOOR_ALERT',
                    eventLabel: 'Mandatory Floor Replacement Missing',
                    title: "Action Required: Assign Replacement for {$item['building_code']} ({$item['assigned_floor']})",
                    reason: "{$item['floor_user_name']} is on approved leave on {$date}. Assign a replacement Floor Incharge immediately (recorded in Building Oversight Report).",
                    changes: [],
                    actor: $actor,
                    targetUrl: '/floor?tab=coverage&date='.$date,
                );
                $flagged++;
            }
        }

        return $flagged;
    }

    public function notifyOnLeaveImpact(FacultyLeave $leave, User $actor): void
    {
        $leave->loadMissing(['faculty', 'user.campus']);
        $dateStr = $leave->leave_date->toDateString();

        if ($leave->status === 'PENDING') {
            $targetName = $leave->faculty?->name ?? $leave->user?->name ?? 'Staff';
            $wingId = $leave->faculty?->home_campus_id ?? $leave->user?->campus_id;
            $isFloorRequest = $leave->user !== null && $leave->user->role === UserRole::FLOOR_INCHARGE;
            $floorBuildingId = $isFloorRequest ? $leave->user->assigned_building_id : null;

            $reviewers = User::query()
                ->with('assignedBuildings:id')
                ->where('is_active', true)
                ->where('id', '!=', $actor->id)
                ->where(function ($q) use ($wingId): void {
                    $q->where('role', UserRole::ADMIN_HEAD->value)
                        ->orWhere('is_super_admin', true)
                        ->orWhere('role', UserRole::BUILDING_INCHARGE->value)
                        ->when($wingId !== null, fn ($sq) => $sq->orWhere(function ($wq) use ($wingId): void {
                            $wq->where('campus_id', $wingId)
                                ->where('role', UserRole::SCHEDULER->value);
                        }));
                })
                ->get()
                ->filter(function (User $rev) use ($isFloorRequest, $floorBuildingId, $wingId): bool {
                    if ($rev->isSuperAdmin() || $rev->role === UserRole::ADMIN_HEAD) {
                        return true;
                    }
                    if ($rev->role === UserRole::BUILDING_INCHARGE) {
                        if ($isFloorRequest && $floorBuildingId !== null) {
                            return in_array((int) $floorBuildingId, $rev->assignedBuildingIds(), true);
                        }

                        return $wingId !== null && (int) $rev->campus_id === (int) $wingId;
                    }

                    // Schedulers review teacher/wing leaves, not unrelated building floor leaves when BI handles them.
                    return ! $isFloorRequest;
                })
                ->take(10)
                ->values();

            $targetUrl = $isFloorRequest
                ? '/floor?tab=coverage&date='.$dateStr
                : '/governance?tab=leaves&date='.$dateStr;

            foreach ($reviewers as $rev) {
                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $rev,
                    scheduleDate: $dateStr,
                    eventType: 'LEAVE_REQUESTED',
                    eventLabel: $isFloorRequest ? 'Floor Leave — Assign Cover' : 'Leave Approval Pending',
                    title: $isFloorRequest
                        ? "Floor Leave Request: {$targetName} ({$dateStr})"
                        : "Leave Request: {$targetName} ({$dateStr})",
                    reason: $isFloorRequest
                        ? "{$targetName} requested {$leave->leave_type} leave ({$leave->scopeLabel()}). Approve & assign a replacement Floor Incharge on Floor Queue."
                        : "{$targetName} requested {$leave->leave_type} leave ({$leave->scopeLabel()}).",
                    changes: [['field' => 'Date & Type', 'old' => '—', 'new' => "{$dateStr} · {$leave->leave_type}"]],
                    actor: $actor,
                    targetUrl: $targetUrl,
                );
            }

            return;
        }

        if ($leave->status !== 'APPROVED') {
            return;
        }

        // Notify assigned Building Incharge immediately when a Floor Incharge leave is APPROVED so replacement is assigned on time.
        if ($leave->user !== null && $leave->user->role === UserRole::FLOOR_INCHARGE) {
            $buildingId = $leave->user->assigned_building_id;
            $hasOverride = Schema::hasTable('floor_coverage_overrides')
                && DateFilter::eq(
                    FloorCoverageOverride::query()->where('original_floor_user_id', $leave->user->id),
                    'coverage_date',
                    $dateStr,
                )->exists();
            if (! $hasOverride && $buildingId !== null) {
                $biUsers = User::query()
                    ->with('assignedBuildings:id')
                    ->where('role', UserRole::BUILDING_INCHARGE->value)
                    ->where('is_active', true)
                    ->get()
                    ->filter(fn (User $bi): bool => in_array((int) $buildingId, $bi->assignedBuildingIds(), true));
                foreach ($biUsers as $bi) {
                    $this->notificationService->notifyChange(
                        faculty: null,
                        targetUser: $bi,
                        scheduleDate: $dateStr,
                        eventType: 'FLOOR_REPLACEMENT_NEEDED',
                        eventLabel: 'Assign Floor Replacement',
                        title: "Action: {$leave->user->name} On Leave ({$dateStr})",
                        reason: "Approved {$leave->leave_type} leave. Assign a replacement Floor Incharge immediately to avoid an Uncovered Floor fault in your Building Report.",
                        changes: [['field' => 'Replacement Status', 'old' => 'PENDING', 'new' => 'REQUIRED']],
                        actor: $actor,
                        targetUrl: '/floor?tab=coverage&date='.$dateStr,
                    );
                }
            }
        }

        if ($leave->faculty_id !== null) {
            $affected = $this->affectedSlotsForFacultyLeave($leave->faculty_id, $dateStr, $leave)
                ->filter(fn (OcsSlot $s): bool => $s->substitute_faculty_id === null);
            if ($affected->isNotEmpty()) {
                $campusIds = $affected->pluck('campus_id')->filter()->unique()->values()->all();
                $schedulers = User::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($campusIds): void {
                        $q->where('role', UserRole::ADMIN_HEAD->value)
                            ->orWhere('is_super_admin', true)
                            ->when($campusIds !== [], fn ($sq) => $sq->orWhere(function ($wq) use ($campusIds): void {
                                $wq->where('role', UserRole::SCHEDULER->value)
                                    ->whereIn('campus_id', $campusIds);
                            }));
                    })
                    ->limit(8)
                    ->get();

                $facCode = $leave->faculty?->faculty_code ?? 'Teacher';
                foreach ($schedulers as $sch) {
                    $this->notificationService->notifyChange(
                        faculty: $leave->faculty,
                        targetUser: $sch,
                        scheduleDate: $dateStr,
                        eventType: 'TEACHER_LEAVE_NEEDS_SUB',
                        eventLabel: 'Substitute Needed',
                        title: "Action: {$facCode} On Leave · {$affected->count()} Slot(s) Uncovered",
                        reason: "{$leave->faculty?->name} is marked {$leave->leave_type} on {$dateStr}. Assign substitute teacher(s) in OCS.",
                        changes: [['field' => 'Uncovered Classes', 'old' => $facCode, 'new' => $affected->count().' slot(s)']],
                        actor: $actor,
                        targetUrl: '/ocs?date='.$dateStr,
                    );
                }
            }
        }
    }

    public function canMarkFacultyLeave(User $user, Faculty $faculty): bool
    {
        if ($user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD) {
            return true;
        }
        $faculty->loadMissing('user');
        if ($faculty->user !== null && ($faculty->user->isSuperAdmin() || $faculty->user->role === UserRole::ADMIN_HEAD)) {
            return false;
        }
        $wingIds = $user->wingRestrictedCampusIds();

        return $wingIds !== null && $user->hasPermission('ocs_scheduler') && collect($wingIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid));
    }

    public function canManageUserLeave(User $actor, User $targetUser): bool
    {
        if ($actor->isSuperAdmin() || $actor->role === UserRole::ADMIN_HEAD) {
            return true;
        }
        // Self-service leaves must go through /my-leaves (PENDING), never direct APPROVED creation.
        if ($targetUser->id === $actor->id) {
            return false;
        }
        // Non-super-admins cannot mark or approve leave for Super Admin, Academic Head, CA, or Support Owner.
        if ($targetUser->isSuperAdmin() || in_array($targetUser->role, [UserRole::ACADEMIC_HEAD, UserRole::CA_ACCOUNTS, UserRole::PLATFORM_OWNER], true)) {
            return false;
        }
        $actor->loadMissing(['assignedBuildings', 'assignedRooms']);
        if ($actor->isBuildingIncharge()) {
            $targetUser->loadMissing(['assignedBuildings', 'assignedRooms']);
            // Building Incharge may only manage Floor Incharges assigned to their building(s)/room(s), never peer BIs.
            return $targetUser->role === UserRole::FLOOR_INCHARGE
                && array_intersect($targetUser->effectiveAccessibleBuildingIds(), $actor->effectiveAccessibleBuildingIds()) !== [];
        }
        $wingIds = $actor->wingRestrictedCampusIds();
        if ($wingIds === null || ! in_array((int) $targetUser->campus_id, $wingIds, true)) {
            return false;
        }
        if ($actor->isAcademicHead()) {
            return true;
        }

        // Schedulers cannot mark/approve leave for Building Incharges or peers above them.
        return $actor->hasPermission('ocs_scheduler')
            && in_array($targetUser->role, [UserRole::TEACHER, UserRole::FLOOR_INCHARGE], true);
    }
}
