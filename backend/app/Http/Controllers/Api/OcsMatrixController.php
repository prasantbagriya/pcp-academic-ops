<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApplyOcsTextSetRequest;
use App\Http\Requests\CloneOcsSetRequest;
use App\Http\Requests\PublishScheduleRequest;
use App\Http\Requests\StoreOcsSlotRequest;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\ClashDetectionService;
use App\Services\DualNotificationService;
use App\Services\OcsToDprSyncService;
use App\Services\SchedulePublicationService;
use App\Services\ScheduleTextSetService;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class OcsMatrixController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly OcsToDprSyncService $syncService,
        private readonly SchedulePublicationService $publicationService,
        private readonly DualNotificationService $notificationService,
        private readonly ScheduleTextSetService $textSetService,
    ) {}

    public function matrix(Request $request): JsonResponse
    {
        $user = $request->user();
        $wingCampusId = $user->wingRestrictedCampusId();
        $rawDiv = trim((string) $request->query('division_id', '0'));
        $campusId = (int) $request->query('campus_id', 0);
        $streamFilter = strtoupper(trim((string) $request->query('stream', '')));
        $date = (string) $request->query('date', now('Asia/Kolkata')->toDateString());
        $isAllDivisions = strtoupper($rawDiv) === 'ALL' || $request->boolean('all');
        $divisionId = is_numeric($rawDiv) ? (int) $rawDiv : 0;

        if ($wingCampusId !== null && $campusId > 0 && $campusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        if ($wingCampusId !== null) {
            $campusId = $wingCampusId;
        }

        $division = null;
        if (! $isAllDivisions) {
            $division = $divisionId > 0
                ? OcsDivision::query()->with('campus')->findOrFail($divisionId)
                : OcsDivision::query()
                    ->with('campus')
                    ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
                    ->orderBy('sort_order')
                    ->first();

            if ($division !== null && $wingCampusId !== null && (int) $division->campus_id !== $wingCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected OCS Division belongs to another wing.',
                ], 403);
            }

            if ($division === null) {
                return response()->json([
                    'success' => true,
                    'data' => ['division' => null, 'columns' => [], 'time_rows' => [], 'slots' => []],
                ]);
            }
        }

        $matchingDivisions = OcsDivision::query()
            ->with('campus')
            ->when($division !== null, fn ($q) => $q->where('id', $division->id))
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->when($division === null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($division === null && in_array($streamFilter, ['NEET', 'JEE'], true), fn ($q) => $q->where('stream', $streamFilter))
            ->get();

        $divisionIds = $matchingDivisions->pluck('id')->all();

        $slots = $divisionIds === []
            ? collect()
            : OcsSlot::query()
                ->with(['ocsDivision', 'campus', 'building.campus', 'room', 'batch', 'faculty', 'executionCampus', 'dprTask'])
                ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
                ->whereIn('ocs_division_id', $divisionIds)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->orderBy('start_time')
                ->orderBy('slot_order')
                ->get();

        // Discover matching campus buildings for the division/campus/stream scope (always include buildings present in date slots)
        $slotBuildingIds = $slots->pluck('building_id')->filter()->unique()->values()->all();
        $buildings = Building::query()
            ->with('campus')
            ->where(function ($q) use ($slotBuildingIds): void {
                $q->where('is_active', true);
                if ($slotBuildingIds !== []) {
                    $q->orWhereIn('id', $slotBuildingIds);
                }
            })
            ->when($division !== null, function ($q) use ($division): void {
                $q->where('campus_id', $division->campus_id)
                    ->where(function ($sub) use ($division): void {
                        $sub->where('stream', $division->stream)
                            ->orWhere('stream', 'ALL')
                            ->orWhere('stream', 'MIXED');
                    });
            })
            ->when($division === null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($division === null && in_array($streamFilter, ['NEET', 'JEE'], true), function ($q) use ($streamFilter): void {
                $q->where(function ($sub) use ($streamFilter): void {
                    $sub->where('stream', $streamFilter)
                        ->orWhere('stream', 'ALL')
                        ->orWhere('stream', 'MIXED');
                });
            })
            ->orderBy('sort_order')
            ->get();

        $rooms = Room::query()
            ->with('building.campus')
            ->whereIn('building_id', $buildings->pluck('id'))
            ->where('is_active', true)
            ->orderBy('building_id')
            ->orderBy('room_no')
            ->get();

        $slotsByRoomId = $slots->whereNotNull('room_id')->groupBy('room_id');
        $roomMeta = function (int $roomId) use ($slotsByRoomId, $division): array {
            /** @var Collection<int, OcsSlot> $rSlots */
            $rSlots = $slotsByRoomId->get($roomId, collect());
            $firstSlot = $rSlots->first();
            $hasChanges = $rSlots->contains(
                fn (OcsSlot $s): bool => (bool) $s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT,
            );

            return [
                'ocs_division_id' => $firstSlot?->ocs_division_id ?? $division?->id,
                'ocs_division_code' => $firstSlot?->ocsDivision?->code ?? $division?->code,
                'ocs_division_name' => $firstSlot?->ocsDivision?->name ?? $division?->name,
                'primary_batch' => $firstSlot?->batch_display,
                'primary_class' => $firstSlot?->short_class_label ?: $firstSlot?->batch?->short_class_label,
                'has_unpublished_changes' => $hasChanges,
            ];
        };

        $columns = $rooms->map(function (Room $room) use ($roomMeta): array {
            $floorInfo = $room->floor_label !== null
                ? ['floor_number' => (int) ($room->floor_number ?? 99), 'floor_label' => $room->floor_label]
                : RoomFloorResolver::resolve($room->building?->code, $room->room_no);

            return array_merge([
                'room_id' => $room->id,
                'campus_id' => $room->campus_id,
                'campus_code' => $room->building?->campus?->code,
                'building_id' => $room->building_id,
                'building_code' => $room->building?->code,
                'building_name' => $room->building?->name,
                'room_no' => $room->room_no,
                'room_type' => $room->room_type,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'label' => trim(($room->building?->code ?? '').' '.$room->room_no),
            ], $roomMeta($room->id));
        })->values()->all();

        // Include any room present in slots even if outside the stream filter (e.g. auxiliary / studio)
        $colKeys = array_flip(array_map(fn (array $c): string => (string) $c['room_id'], $columns));
        foreach ($slots as $slot) {
            if ($slot->room !== null && ! isset($colKeys[(string) $slot->room_id])) {
                $floorInfo = $slot->room->floor_label !== null
                    ? ['floor_number' => (int) ($slot->room->floor_number ?? 99), 'floor_label' => $slot->room->floor_label]
                    : RoomFloorResolver::resolve($slot->building?->code, $slot->room->room_no);

                $columns[] = array_merge([
                    'room_id' => $slot->room_id,
                    'campus_id' => $slot->campus_id,
                    'campus_code' => $slot->campus?->code ?? $slot->building?->campus?->code,
                    'building_id' => $slot->building_id,
                    'building_code' => $slot->building?->code,
                    'building_name' => $slot->building?->name,
                    'room_no' => $slot->room->room_no,
                    'room_type' => $slot->room->room_type,
                    'floor_number' => $floorInfo['floor_number'],
                    'floor_label' => $floorInfo['floor_label'],
                    'label' => trim(($slot->building?->code ?? '').' '.$slot->room->room_no),
                ], $roomMeta($slot->room_id));
                $colKeys[(string) $slot->room_id] = true;
            }
        }

        $timeRows = $slots
            ->map(fn (OcsSlot $s): string => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $serializedSlots = $slots->map(function (OcsSlot $s): array {
            $floorInfo = $s->room?->floor_label !== null
                ? ['floor_number' => (int) ($s->room->floor_number ?? 99), 'floor_label' => $s->room->floor_label]
                : RoomFloorResolver::resolve($s->building?->code, $s->room?->room_no);

            return [
                'id' => $s->id,
                'ocs_division_id' => $s->ocs_division_id,
                'ocs_division_code' => $s->ocsDivision?->code,
                'ocs_division_name' => $s->ocsDivision?->name,
                'schedule_date' => $s->schedule_date->toDateString(),
                'campus_id' => $s->campus_id,
                'campus_code' => $s->campus?->code,
                'building_id' => $s->building_id,
                'building_code' => $s->building?->code,
                'room_id' => $s->room_id,
                'room_no' => $s->room?->room_no,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'batch_id' => $s->batch_id,
                'batch_display' => $s->batch_display,
                'short_class_label' => $s->short_class_label ?: $s->batch?->short_class_label,
                'faculty_id' => $s->faculty_id,
                'faculty_code' => $s->faculty?->faculty_code,
                'faculty_name' => $s->faculty?->name,
                'emp_code' => $s->faculty?->emp_code,
                'subject' => $s->subject,
                'task_type' => $s->task_type,
                'task_label' => TaskTypeOption::labelFor($s->task_type),
                'task_color' => TaskTypeOption::colorFor($s->task_type),
                'execution_campus_id' => $s->execution_campus_id,
                'execution_campus_code' => $s->executionCampus?->code,
                'start_time' => substr((string) $s->start_time, 0, 5),
                'end_time' => substr((string) $s->end_time, 0, 5),
                'time_key' => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5),
                'duration_minutes' => $s->duration_minutes,
                'status' => $s->status->value,
                'has_unpublished_changes' => (bool) $s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT,
                'last_change_note' => $s->last_change_note,
                'has_fac_clash' => (bool) ($s->dprTask?->has_fac_clash ?? ($s->clash_summary['has_fac_clash'] ?? false)),
                'has_room_clash' => (bool) ($s->dprTask?->has_room_clash ?? ($s->clash_summary['has_room_clash'] ?? false)),
                'has_batch_clash' => (bool) ($s->dprTask?->has_batch_clash ?? ($s->clash_summary['has_batch_clash'] ?? false)),
                'clash_details' => $s->dprTask?->clash_details ?? $s->clash_summary,
            ];
        })->values()->all();

        $mode = strtolower(trim((string) $request->query('mode', 'full')));
        $publicationCampusId = $division?->campus_id ?? ($campusId > 0 ? $campusId : null);
        $publicationMeta = $this->publicationService->recommendedStageForDate($date, $publicationCampusId);
        $pdfDivisions = $mode === 'compact' ? [] : $this->buildPdfDivisions($matchingDivisions, $slots);
        $buildingsFloorView = $this->buildBuildingsFloorView($buildings, $rooms, $slots);
        $auxiliaryDuties = $this->buildAuxiliaryAndSsmDuties($date, $matchingDivisions, $campusId);

        return response()->json([
            'success' => true,
            'data' => [
                'division' => $division,
                'schedule_date' => $date,
                'columns' => $columns,
                'time_rows' => $timeRows,
                'slots' => $serializedSlots,
                'publication_meta' => $publicationMeta,
                'pdf_divisions' => $pdfDivisions,
                'buildings_floor_view' => $buildingsFloorView,
                'auxiliary_and_ssm_duties' => $auxiliaryDuties,
            ],
        ]);
    }

    public function checkClash(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:128'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'task_type' => ['nullable', 'string'],
            'ignore_ocs_slot_id' => ['nullable', 'integer'],
        ]);

        $taskType = isset($validated['task_type']) && trim((string) $validated['task_type']) !== ''
            ? TaskTypeOption::normalizeCode($validated['task_type'])
            : 'OFFLINE_CLASS';

        if ($denied = $this->enforceWingScope($request->user(), (int) $validated['campus_id'])) {
            return $denied;
        }

        $resolvedBatchId = isset($validated['batch_id']) ? (int) $validated['batch_id'] : null;
        $resolvedBatchDisplay = isset($validated['batch_display']) && trim((string) $validated['batch_display']) !== ''
            ? trim((string) $validated['batch_display'])
            : null;
        if ($resolvedBatchDisplay === null && $resolvedBatchId !== null) {
            $resolvedBatchDisplay = Batch::query()->whereKey($resolvedBatchId)->value('name');
        }

        $result = $this->clashService->detectForCandidate(
            scheduleDate: $validated['schedule_date'],
            facultyId: isset($validated['faculty_id']) ? (int) $validated['faculty_id'] : null,
            campusId: (int) $validated['campus_id'],
            buildingId: isset($validated['building_id']) ? (int) $validated['building_id'] : null,
            roomId: isset($validated['room_id']) ? (int) $validated['room_id'] : null,
            startTime: $validated['start_time'].':00',
            endTime: $validated['end_time'].':00',
            taskType: $taskType,
            ignoreOcsSlotId: isset($validated['ignore_ocs_slot_id']) ? (int) $validated['ignore_ocs_slot_id'] : null,
            batchId: $resolvedBatchId,
            batchDisplay: $resolvedBatchDisplay,
        );

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    public function store(StoreOcsSlotRequest $request): JsonResponse
    {
        $data = $request->validated();
        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $data['campus_id'],
            isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null,
        )) {
            return $denied;
        }

        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        if (! empty($data['faculty_id'])) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($facultyErr = $this->validateFacultyAssignmentEligibility((int) $data['faculty_id'], (int) $data['campus_id'], $execCampusId)) {
                return $facultyErr;
            }
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $dateObj = Carbon::createFromFormat('Y-m-d', $data['schedule_date']);
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
        $resolvedMeta = $this->resolveBatchAndSubject($data);

        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $data['campus_id'],
            isset($resolvedMeta['ocs_division_id']) ? (int) $resolvedMeta['ocs_division_id'] : null,
        )) {
            return $denied;
        }

        $clash = $this->clashService->detectForCandidate(
            scheduleDate: $data['schedule_date'],
            facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
            campusId: (int) $data['campus_id'],
            buildingId: (int) $data['building_id'],
            roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
            startTime: $startTime,
            endTime: $endTime,
            taskType: $taskType,
            batchId: $resolvedMeta['batch_id'],
            batchDisplay: $resolvedMeta['batch_display'],
        );

        $allowClash = (bool) ($data['allow_clash'] ?? false);
        if ($clash['has_clash'] && ! $allowClash) {
            return response()->json([
                'success' => false,
                'message' => 'Schedule clash detected across faculty, room, or batch.',
                'data' => $clash,
            ], 409);
        }

        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $resolvedMeta['ocs_division_id'],
            'schedule_date' => $data['schedule_date'],
            'weekday' => $dateObj->dayOfWeekIso,
            'campus_id' => (int) $data['campus_id'],
            'building_id' => (int) $data['building_id'],
            'room_id' => $data['room_id'] ?? null,
            'batch_id' => $resolvedMeta['batch_id'],
            'batch_display' => $resolvedMeta['batch_display'],
            'short_class_label' => $resolvedMeta['short_class_label'],
            'faculty_id' => $data['faculty_id'] ?? null,
            'subject' => $resolvedMeta['subject'],
            'task_type' => $taskType,
            'execution_campus_id' => $data['execution_campus_id'] ?? (int) $data['campus_id'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'day_rule' => $data['day_rule'] ?? 'DAILY',
            'status' => ScheduleStatus::DRAFT->value,
            'has_unpublished_changes' => true,
            'last_change_note' => 'Added slot',
            'source' => 'OCS_GRID',
            'is_clash_ignored' => $clash['has_clash'] && $allowClash,
            'clash_summary' => $clash['has_clash'] ? $clash : null,
        ]);

        $dprTask = $this->syncService->syncSlot($slot);
        $freshSlot = $slot->fresh(['faculty.user', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'OcsSlot',
            'entity_id' => $slot->id,
            'action' => 'CREATE_SLOT',
            'new_values' => $slot->toArray(),
            'reason' => $allowClash && $clash['has_clash'] ? 'Admin override on clash' : null,
        ]);

        $locationLabel = trim(($freshSlot?->campus?->code ?? '').' '.($freshSlot?->building?->code ?? '').' '.($freshSlot?->room?->room_no ?? 'COMMON'));
        $timeRange = substr((string) $slot->start_time, 0, 5).'–'.substr((string) $slot->end_time, 0, 5);
        $taskTypeLabel = TaskTypeOption::labelFor($taskType);
        $createChanges = [
            ['field' => 'Time', 'old' => '—', 'new' => $timeRange],
            ['field' => 'Room / Location', 'old' => '—', 'new' => $locationLabel],
            ['field' => 'Batch & Subject', 'old' => '—', 'new' => trim(($slot->batch_display ?: '—').' · '.($slot->subject ?: $taskTypeLabel))],
            ['field' => 'Task Type', 'old' => '—', 'new' => $taskTypeLabel],
        ];
        if ($allowClash && $clash['has_clash']) {
            $createChanges[] = ['field' => 'Clash Override', 'old' => 'None', 'new' => 'Allowed by Academic Head'];
        }

        $this->notificationService->notifyChange(
            faculty: $freshSlot?->faculty,
            targetUser: $freshSlot?->faculty?->user,
            scheduleDate: $slot->schedule_date->toDateString(),
            eventType: 'SLOT_CREATED',
            eventLabel: 'Slot Added',
            title: "New OCS Slot Added ({$slot->schedule_date->toDateString()})",
            reason: $allowClash && $clash['has_clash']
                ? 'New OCS timetable slot added with clash override'
                : 'New OCS timetable slot added to your schedule',
            changes: $createChanges,
            actor: $request->user(),
            targetUrl: '/teacher?date='.$slot->schedule_date->toDateString(),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'slot' => $freshSlot,
                'dpr_task' => $dprTask,
                'clash_check' => $clash,
            ],
        ], 201);
    }

    public function update(StoreOcsSlotRequest $request, OcsSlot $ocsSlot): JsonResponse
    {
        if ($denied = $this->enforceWingScope($request->user(), (int) $ocsSlot->campus_id, $ocsSlot->ocs_division_id)) {
            return $denied;
        }

        $data = $request->validated();
        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $data['campus_id'],
            isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null,
        )) {
            return $denied;
        }

        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        $incomingFacId = isset($data['faculty_id']) ? (int) $data['faculty_id'] : null;
        if ($incomingFacId !== null) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($facultyErr = $this->validateFacultyAssignmentEligibility($incomingFacId, (int) $data['campus_id'], $execCampusId)) {
                return $facultyErr;
            }
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $oldSlot = $ocsSlot->loadMissing(['faculty.user', 'campus', 'building', 'room', 'executionCampus']);
        $dateObj = Carbon::createFromFormat('Y-m-d', $data['schedule_date']);
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
        $resolvedMeta = $this->resolveBatchAndSubject($data, $oldSlot);

        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $data['campus_id'],
            $resolvedMeta['ocs_division_id'] ?? $ocsSlot->ocs_division_id,
        )) {
            return $denied;
        }

        $clash = $this->clashService->detectForCandidate(
            scheduleDate: $data['schedule_date'],
            facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
            campusId: (int) $data['campus_id'],
            buildingId: (int) $data['building_id'],
            roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
            startTime: $startTime,
            endTime: $endTime,
            taskType: $taskType,
            ignoreOcsSlotId: $ocsSlot->id,
            batchId: $resolvedMeta['batch_id'],
            batchDisplay: $resolvedMeta['batch_display'],
        );

        $allowClash = (bool) ($data['allow_clash'] ?? false);
        if ($clash['has_clash'] && ! $allowClash) {
            return response()->json([
                'success' => false,
                'message' => 'Schedule clash detected across faculty, room, or batch.',
                'data' => $clash,
            ], 409);
        }

        $oldValues = $oldSlot->toArray();
        $oldFaculty = $oldSlot->faculty;
        $oldLocation = trim(($oldSlot->campus?->code ?? '').' '.($oldSlot->building?->code ?? '').' '.($oldSlot->room?->room_no ?? 'COMMON'));
        $oldTime = substr((string) $oldSlot->start_time, 0, 5).'–'.substr((string) $oldSlot->end_time, 0, 5);
        $oldTaskLabel = TaskTypeOption::labelFor($oldSlot->task_type);
        $oldBatch = (string) ($oldSlot->batch_display ?: '—');
        $oldSubject = (string) ($oldSlot->subject ?: '—');
        $oldExecCampus = (string) ($oldSlot->executionCampus?->code ?? $oldSlot->campus?->code ?? '—');

        $ocsSlot->update([
            'ocs_division_id' => $resolvedMeta['ocs_division_id'] ?? $ocsSlot->ocs_division_id,
            'schedule_date' => $data['schedule_date'],
            'weekday' => $dateObj->dayOfWeekIso,
            'campus_id' => (int) $data['campus_id'],
            'building_id' => (int) $data['building_id'],
            'room_id' => $data['room_id'] ?? null,
            'batch_id' => $resolvedMeta['batch_id'],
            'batch_display' => $resolvedMeta['batch_display'],
            'short_class_label' => $resolvedMeta['short_class_label'],
            'faculty_id' => $data['faculty_id'] ?? null,
            'subject' => $resolvedMeta['subject'],
            'task_type' => $taskType,
            'execution_campus_id' => $data['execution_campus_id'] ?? (int) $data['campus_id'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'day_rule' => $data['day_rule'] ?? $ocsSlot->day_rule,
            'has_unpublished_changes' => true,
            'last_change_note' => 'Schedule slot edited',
            'is_clash_ignored' => $clash['has_clash'] && $allowClash,
            'clash_summary' => $clash['has_clash'] ? $clash : null,
        ]);

        $dprTask = $this->syncService->syncSlot($ocsSlot->fresh());
        $freshSlot = $ocsSlot->fresh(['faculty.user', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'OcsSlot',
            'entity_id' => $ocsSlot->id,
            'action' => 'UPDATE_SLOT',
            'old_values' => $oldValues,
            'new_values' => $freshSlot?->toArray(),
            'reason' => $allowClash && $clash['has_clash'] ? 'Admin override on clash' : null,
        ]);

        $newLocation = trim(($freshSlot?->campus?->code ?? '').' '.($freshSlot?->building?->code ?? '').' '.($freshSlot?->room?->room_no ?? 'COMMON'));
        $newTime = substr((string) $freshSlot?->start_time, 0, 5).'–'.substr((string) $freshSlot?->end_time, 0, 5);
        $newFaculty = $freshSlot?->faculty;
        $newExecCampus = (string) ($freshSlot?->executionCampus?->code ?? $freshSlot?->campus?->code ?? '—');

        $changes = [];
        if ($oldTime !== $newTime) {
            $changes[] = ['field' => 'Time', 'old' => $oldTime, 'new' => $newTime];
        }
        if ($oldLocation !== $newLocation) {
            $changes[] = ['field' => 'Room / Location', 'old' => $oldLocation, 'new' => $newLocation];
        }
        if ($oldFaculty?->id !== $newFaculty?->id) {
            $changes[] = ['field' => 'Faculty', 'old' => $oldFaculty?->faculty_code ?? 'Unassigned', 'new' => $newFaculty?->faculty_code ?? 'Unassigned'];
        }
        $newTaskLabel = TaskTypeOption::labelFor($taskType);
        if ($oldTaskLabel !== $newTaskLabel) {
            $changes[] = ['field' => 'Task Type', 'old' => $oldTaskLabel, 'new' => $newTaskLabel];
        }
        if ($oldBatch !== (string) ($freshSlot?->batch_display ?: '—')) {
            $changes[] = ['field' => 'Batch', 'old' => $oldBatch, 'new' => (string) ($freshSlot?->batch_display ?: '—')];
        }
        if ($oldSubject !== (string) ($freshSlot?->subject ?: '—')) {
            $changes[] = ['field' => 'Subject', 'old' => $oldSubject, 'new' => (string) ($freshSlot?->subject ?: '—')];
        }
        if ($oldExecCampus !== $newExecCampus) {
            $changes[] = ['field' => 'Execution Campus', 'old' => $oldExecCampus, 'new' => $newExecCampus];
        }
        if ($changes === []) {
            $changes[] = ['field' => 'Slot Details', 'old' => "{$oldTime} @ {$oldLocation}", 'new' => "{$newTime} @ {$newLocation} (Verified)"];
        }
        if ($freshSlot !== null) {
            $freshSlot->update([
                'has_unpublished_changes' => true,
                'last_change_note' => mb_substr('Edited: '.implode(', ', array_column($changes, 'field')), 0, 180),
            ]);
        }

        $targetDate = $freshSlot?->schedule_date->toDateString() ?? $data['schedule_date'];
        if ($oldFaculty !== null && $oldFaculty->id !== $newFaculty?->id) {
            $this->notificationService->notifyChange(
                faculty: $oldFaculty,
                targetUser: $oldFaculty->user,
                scheduleDate: $targetDate,
                eventType: 'SLOT_REASSIGNED',
                eventLabel: 'Slot Reassigned',
                title: "OCS Slot Reassigned ({$targetDate})",
                reason: "Your {$oldTime} slot at {$oldLocation} was reassigned",
                changes: $changes,
                actor: $request->user(),
                targetUrl: '/teacher?date='.$targetDate,
            );
        }

        $this->notificationService->notifyChange(
            faculty: $newFaculty,
            targetUser: $newFaculty?->user,
            scheduleDate: $targetDate,
            eventType: 'SLOT_UPDATED',
            eventLabel: 'Slot Updated',
            title: "OCS Slot Updated ({$targetDate})",
            reason: $oldFaculty?->id !== $newFaculty?->id
                ? "OCS slot assigned to you at {$newLocation} ({$newTime})"
                : 'OCS timetable slot updated',
            changes: $changes,
            actor: $request->user(),
            targetUrl: '/teacher?date='.$targetDate,
        );

        return response()->json([
            'success' => true,
            'data' => [
                'slot' => $freshSlot,
                'dpr_task' => $dprTask,
                'clash_check' => $clash,
            ],
        ]);
    }

    public function destroy(Request $request, OcsSlot $ocsSlot): JsonResponse
    {
        if ($denied = $this->enforceWingScope($request->user(), (int) $ocsSlot->campus_id, $ocsSlot->ocs_division_id)) {
            return $denied;
        }

        $ocsSlot->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'building', 'room', 'dprTask']);
        $linkedTask = $ocsSlot->dprTask;
        if (
            $linkedTask !== null
            && (
                $linkedTask->monitoringLog()->exists()
                || $linkedTask->eodTeachingLog()->exists()
                || $linkedTask->objection()->exists()
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete this slot because historical Floor Monitoring, EOD Teaching, or Resolution records are linked to it. Historical records must stay saved.',
            ], 422);
        }

        $oldValues = $ocsSlot->toArray();
        $slotId = $ocsSlot->id;
        $faculty = $ocsSlot->faculty;
        $targetDate = $ocsSlot->schedule_date->toDateString();
        $oldTime = substr((string) $ocsSlot->start_time, 0, 5).'–'.substr((string) $ocsSlot->end_time, 0, 5);
        $oldLocation = trim(($ocsSlot->campus?->code ?? '').' '.($ocsSlot->building?->code ?? '').' '.($ocsSlot->room?->room_no ?? 'COMMON'));
        $oldBatch = (string) ($ocsSlot->batch_display ?: '—');

        $this->syncService->deleteSlotAndResync($ocsSlot);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'OcsSlot',
            'entity_id' => $slotId,
            'action' => 'DELETE_SLOT',
            'old_values' => $oldValues,
        ]);

        $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty?->user,
            scheduleDate: $targetDate,
            eventType: 'SLOT_REMOVED',
            eventLabel: 'Slot Removed',
            title: "OCS Slot Removed ({$targetDate})",
            reason: 'OCS timetable slot cancelled/removed from schedule',
            changes: [
                ['field' => 'Time', 'old' => $oldTime, 'new' => 'Removed'],
                ['field' => 'Room / Location', 'old' => $oldLocation, 'new' => 'Removed'],
                ['field' => 'Batch', 'old' => $oldBatch, 'new' => 'Removed'],
            ],
            actor: $request->user(),
            targetUrl: '/teacher?date='.$targetDate,
        );

        return response()->json([
            'success' => true,
            'message' => 'Slot deleted and Faculty DPR synced.',
        ]);
    }

    public function publish(PublishScheduleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $requestedCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;

        if ($denied = $this->enforceWingScope($request->user(), $requestedCampusId)) {
            return $denied;
        }

        $publication = $this->publicationService->publishForDate(
            scheduleDate: $data['schedule_date'],
            stage: PublicationStage::from($data['stage']),
            actorUserId: (int) $request->user()->id,
            campusId: $wingCampusId ?? $requestedCampusId,
            notes: $data['notes'] ?? null,
        );

        return response()->json([
            'success' => true,
            'data' => $publication->load(['campus', 'publisher']),
        ]);
    }

    public function textSet(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'division_id' => ['nullable', 'string', 'max:32'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_code' => ['nullable', 'string', 'max:32'],
        ]);

        $rawDiv = trim((string) ($validated['division_id'] ?? ''));
        $divisionId = (is_numeric($rawDiv) && (int) $rawDiv > 0) ? (int) $rawDiv : null;
        $campusId = isset($validated['campus_id']) ? (int) $validated['campus_id'] : null;
        $buildingCode = isset($validated['building_code']) ? (string) $validated['building_code'] : null;

        if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode)) {
            return $denied;
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $export = $this->textSetService->exportAsText(
            scheduleDate: $validated['schedule_date'],
            divisionId: $divisionId,
            campusId: $wingCampusId ?? $campusId,
            buildingCode: $buildingCode,
        );

        return response()->json([
            'success' => true,
            'data' => $export,
        ]);
    }

    public function cloneSet(CloneOcsSetRequest $request): JsonResponse
    {
        $data = $request->validated();
        $divisionId = isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null;
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        $buildingCode = $data['building_code'] ?? null;

        if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode)) {
            return $denied;
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $summary = $this->textSetService->cloneSet(
            sourceDate: $data['source_date'],
            targetDate: $data['target_date'],
            actorUserId: (int) $request->user()->id,
            divisionId: $divisionId,
            campusId: $wingCampusId ?? $campusId,
            buildingCode: $buildingCode,
            mode: $data['mode'] ?? 'REPLACE_SCOPE',
            forceReplaceLogged: (bool) ($data['force_replace_logged'] ?? false),
        );

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    public function applyTextSet(ApplyOcsTextSetRequest $request): JsonResponse
    {
        $data = $request->validated();
        $divisionId = isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null;
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        $buildingCode = $data['building_code'] ?? null;

        if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode)) {
            return $denied;
        }

        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $publishStage = isset($data['publish_stage'])
            ? PublicationStage::from($data['publish_stage'])
            : null;

        $result = $this->textSetService->applyTextSet(
            targetDate: $data['target_date'],
            rawText: $data['raw_text'],
            actorUserId: (int) $request->user()->id,
            divisionId: $divisionId,
            campusId: $wingCampusId ?? $campusId,
            buildingCode: $buildingCode,
            mode: $data['mode'] ?? 'REPLACE_SCOPE',
            dryRun: (bool) ($data['dry_run'] ?? false),
            forceReplaceLogged: (bool) ($data['force_replace_logged'] ?? false),
            publishStage: $publishStage,
        );

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    private function enforceWingScope(
        User $user,
        ?int $campusId,
        ?int $divisionId = null,
        ?string $buildingCode = null,
    ): ?JsonResponse {
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId === null) {
            return null;
        }

        if ($campusId !== null && $campusId > 0 && $campusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        if ($divisionId !== null && $divisionId > 0) {
            $divCampusId = OcsDivision::query()->whereKey($divisionId)->value('campus_id');
            if ($divCampusId !== null && (int) $divCampusId !== $wingCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected OCS Division belongs to another wing.',
                ], 403);
            }
        }

        if ($buildingCode !== null && trim($buildingCode) !== '' && strtoupper(trim($buildingCode)) !== 'ALL') {
            $bldCampusId = Building::query()->where('code', trim($buildingCode))->value('campus_id');
            if ($bldCampusId !== null && (int) $bldCampusId !== $wingCampusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected Building belongs to another wing.',
                ], 403);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateLocationHierarchy(array $data): bool
    {
        $campusId = (int) $data['campus_id'];
        $building = Building::query()->find((int) $data['building_id']);
        if ($building === null || $building->campus_id !== $campusId) {
            return false;
        }

        if (isset($data['room_id']) && $data['room_id'] !== null) {
            $room = Room::query()->find((int) $data['room_id']);
            if ($room === null || $room->building_id !== $building->id || $room->campus_id !== $campusId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve Batch entity metadata and enforce Faculty -> Subject synchronization on create/teacher swap.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *   ocs_division_id: ?int,
     *   batch_id: ?int,
     *   batch_display: ?string,
     *   short_class_label: ?string,
     *   subject: ?string
     * }
     */
    private function resolveBatchAndSubject(array $data, ?OcsSlot $oldSlot = null): array
    {
        $divisionId = isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null;
        $batchId = isset($data['batch_id']) ? (int) $data['batch_id'] : null;
        $batchDisplay = isset($data['batch_display']) && trim((string) $data['batch_display']) !== ''
            ? trim((string) $data['batch_display'])
            : null;
        $shortLabel = isset($data['short_class_label']) && trim((string) $data['short_class_label']) !== ''
            ? trim((string) $data['short_class_label'])
            : null;

        if ($batchId !== null) {
            $batch = Batch::query()->find($batchId);
            if ($batch !== null) {
                $divisionId ??= $batch->ocs_division_id;
                $batchDisplay ??= $batch->name;
                $shortLabel ??= $batch->short_class_label;
            }
        }

        $newFacultyId = isset($data['faculty_id']) ? (int) $data['faculty_id'] : null;
        $newFaculty = $newFacultyId !== null ? Faculty::query()->find($newFacultyId) : null;
        $submittedSubject = isset($data['subject']) && trim((string) $data['subject']) !== ''
            ? trim((string) $data['subject'])
            : null;

        if ($oldSlot === null) {
            $resolvedSubject = $submittedSubject ?? ($newFaculty?->subject ? trim($newFaculty->subject) : null);
        } else {
            $oldFaculty = $oldSlot->faculty;
            if ($oldFaculty?->id !== $newFaculty?->id) {
                $matchesOld = $submittedSubject === null
                    || strcasecmp($submittedSubject, trim((string) ($oldSlot->subject ?? ''))) === 0
                    || strcasecmp($submittedSubject, trim((string) ($oldFaculty?->subject ?? ''))) === 0;
                $resolvedSubject = $matchesOld
                    ? ($newFaculty?->subject ? trim($newFaculty->subject) : null)
                    : $submittedSubject;
            } else {
                $resolvedSubject = $submittedSubject ?? ($newFaculty?->subject ? trim($newFaculty->subject) : null);
            }
        }

        return [
            'ocs_division_id' => $divisionId,
            'batch_id' => $batchId,
            'batch_display' => $batchDisplay,
            'short_class_label' => $shortLabel,
            'subject' => $resolvedSubject,
        ];
    }

    /**
     * Group OCS matrix into Morning Shift & Second/Evening Shift per Division matching the official PDF layout.
     *
     * @param  Collection<int, OcsDivision>  $matchingDivisions
     * @param  Collection<int, OcsSlot>  $slots
     * @return list<array<string, mixed>>
     */
    private function buildPdfDivisions(Collection $matchingDivisions, Collection $slots): array
    {
        $slotsByDiv = $slots->groupBy('ocs_division_id');
        $result = [];

        foreach ($matchingDivisions as $div) {
            /** @var Collection<int, OcsSlot> $divSlots */
            $divSlots = $slotsByDiv->get($div->id, collect());
            if ($divSlots->isEmpty()) {
                continue;
            }

            // Determine morning vs evening shift cleanly per (room_id + batch_display)
            $batchProfiles = [];
            foreach ($divSlots as $s) {
                $profileKey = ($s->room_id ?? 0).'::'.strtoupper(trim((string) ($s->batch_display ?: 'COMMON')));
                $start = substr((string) $s->start_time, 0, 5);
                if (! isset($batchProfiles[$profileKey])) {
                    $batchProfiles[$profileKey] = ['has_morning' => false, 'has_late_afternoon' => false];
                }
                if ($start < '12:30') {
                    $batchProfiles[$profileKey]['has_morning'] = true;
                }
                if ($start >= '13:30') {
                    $batchProfiles[$profileKey]['has_late_afternoon'] = true;
                }
            }

            $morningSlots = collect();
            $eveningSlots = collect();

            foreach ($divSlots as $s) {
                $start = substr((string) $s->start_time, 0, 5);
                $profileKey = ($s->room_id ?? 0).'::'.strtoupper(trim((string) ($s->batch_display ?: 'COMMON')));
                $prof = $batchProfiles[$profileKey] ?? ['has_morning' => false, 'has_late_afternoon' => false];

                $isMorning = match (true) {
                    $start < '12:30' => true,
                    $start >= '13:00' => false,
                    $prof['has_morning'] && ! $prof['has_late_afternoon'] => true,
                    default => false,
                };

                if ($isMorning) {
                    $morningSlots->push($s);
                } else {
                    $eveningSlots->push($s);
                }
            }

            $serializeShift = function (Collection $shiftSlots): ?array {
                if ($shiftSlots->isEmpty()) {
                    return null;
                }

                $colGroups = [];
                foreach ($shiftSlots as $s) {
                    $batchKey = strtoupper(trim((string) ($s->batch_display ?: $s->subject ?: 'BATCH')));
                    $colKey = ($s->room_id ?? 0).'::'.$batchKey;
                    if (! isset($colGroups[$colKey])) {
                        $floorInfo = $s->room?->floor_label !== null
                            ? ['floor_number' => (int) ($s->room->floor_number ?? 99), 'floor_label' => $s->room->floor_label]
                            : RoomFloorResolver::resolve($s->building?->code, $s->room?->room_no);
                        $colGroups[$colKey] = [
                            'col_key' => $colKey,
                            'campus_code' => $s->campus?->code,
                            'building_code' => $s->building?->code,
                            'building_name' => $s->building?->name,
                            'room_id' => $s->room_id,
                            'room_no' => $s->room?->room_no ?: 'COMMON',
                            'floor_number' => $floorInfo['floor_number'],
                            'floor_label' => $floorInfo['floor_label'],
                            'batch_display' => $s->batch_display ?: '—',
                            'short_class_label' => $s->short_class_label ?: $s->batch?->short_class_label ?: '—',
                            'has_unpublished_changes' => false,
                            'slots_count' => 0,
                        ];
                    }
                    $colGroups[$colKey]['slots_count']++;
                    if ($s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT) {
                        $colGroups[$colKey]['has_unpublished_changes'] = true;
                    }
                }

                $columns = array_values($colGroups);
                usort($columns, function (array $a, array $b): int {
                    $cmpB = strcmp((string) $a['building_code'], (string) $b['building_code']);
                    if ($cmpB !== 0) {
                        return $cmpB;
                    }
                    $cmpR = strcmp((string) $a['room_no'], (string) $b['room_no']);

                    return $cmpR !== 0 ? $cmpR : strcmp((string) $a['batch_display'], (string) $b['batch_display']);
                });

                $timeRows = $shiftSlots
                    ->map(fn (OcsSlot $s): string => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5))
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $cells = [];
                foreach ($shiftSlots as $s) {
                    $batchKey = strtoupper(trim((string) ($s->batch_display ?: $s->subject ?: 'BATCH')));
                    $colKey = ($s->room_id ?? 0).'::'.$batchKey;
                    $timeKey = substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5);
                    $cellKey = "{$timeKey}::{$colKey}";

                    $cells[$cellKey][] = [
                        'id' => $s->id,
                        'faculty_code' => $s->faculty?->faculty_code,
                        'faculty_name' => $s->faculty?->name,
                        'subject' => $s->subject,
                        'task_type' => $s->task_type,
                        'task_label' => TaskTypeOption::labelFor($s->task_type),
                        'task_color' => TaskTypeOption::colorFor($s->task_type),
                        'batch_display' => $s->batch_display,
                        'short_class_label' => $s->short_class_label ?: $s->batch?->short_class_label,
                        'status' => $s->status->value,
                        'has_unpublished_changes' => (bool) $s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT,
                        'last_change_note' => $s->last_change_note,
                        'has_fac_clash' => (bool) ($s->dprTask?->has_fac_clash ?? ($s->clash_summary['has_fac_clash'] ?? false)),
                        'has_room_clash' => (bool) ($s->dprTask?->has_room_clash ?? ($s->clash_summary['has_room_clash'] ?? false)),
                        'has_batch_clash' => (bool) ($s->dprTask?->has_batch_clash ?? ($s->clash_summary['has_batch_clash'] ?? false)),
                    ];
                }

                return [
                    'time_rows' => $timeRows,
                    'columns' => $columns,
                    'cells' => $cells,
                    'slots_count' => $shiftSlots->count(),
                ];
            };

            $result[] = [
                'division_id' => $div->id,
                'division_code' => $div->code,
                'division_name' => $div->name,
                'campus_id' => $div->campus_id,
                'campus_code' => $div->campus?->code,
                'stream' => $div->stream,
                'slots_count' => $divSlots->count(),
                'changed_slots_count' => $divSlots->filter(
                    fn (OcsSlot $s): bool => (bool) $s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT,
                )->count(),
                'morning' => $serializeShift($morningSlots),
                'evening' => $serializeShift($eveningSlots),
            ];
        }

        return $result;
    }

    /**
     * Build official PDF "Buildings View" grouping Campus -> Building -> Floor -> Rooms (Class vs Self Study)
     * paired with assigned Floor Incharges stationed on that floor.
     *
     * @param  Collection<int, Building>  $buildings
     * @param  Collection<int, Room>  $rooms
     * @param  Collection<int, OcsSlot>  $slots
     * @return list<array<string, mixed>>
     */
    private function buildBuildingsFloorView(Collection $buildings, Collection $rooms, Collection $slots): array
    {
        $campusIds = $buildings->pluck('campus_id')->unique()->values()->all();
        $floorIncharges = $campusIds === []
            ? collect()
            : User::query()
                ->with('assignedBuildings:id,campus_id')
                ->where('role', UserRole::FLOOR_INCHARGE->value)
                ->where('is_active', true)
                ->get(['id', 'name', 'campus_id', 'assigned_building_id', 'assigned_floor', 'visibility_mode', 'visible_campus_ids']);

        $slotsByRoom = $slots->whereNotNull('room_id')->groupBy('room_id');
        $roomsByBld = $rooms->groupBy('building_id');

        $out = [];
        foreach ($buildings as $bld) {
            /** @var Collection<int, Room> $bldRooms */
            $bldRooms = $roomsByBld->get($bld->id, collect());
            if ($bldRooms->isEmpty()) {
                continue;
            }

            $floorsMap = [];
            foreach ($bldRooms as $room) {
                $floorInfo = $room->floor_label !== null
                    ? ['floor_number' => (int) ($room->floor_number ?? 99), 'floor_label' => $room->floor_label]
                    : RoomFloorResolver::resolve($bld->code, $room->room_no);

                $fNum = $floorInfo['floor_number'];
                $fLabel = $floorInfo['floor_label'];

                /** @var Collection<int, OcsSlot> $rSlots */
                $rSlots = $slotsByRoom->get($room->id, collect());
                $mSlot = $rSlots->first(fn (OcsSlot $s): bool => substr((string) $s->start_time, 0, 5) < '12:30');
                $eSlot = $rSlots->first(fn (OcsSlot $s): bool => substr((string) $s->start_time, 0, 5) >= '12:30');

                if (! isset($floorsMap[$fLabel])) {
                    $matchingIncharges = $floorIncharges
                        ->filter(function (User $u) use ($bld, $fLabel): bool {
                            if (! $u->isVisibleInCampus((int) $bld->campus_id)) {
                                return false;
                            }
                            if ((int) $u->campus_id === (int) $bld->campus_id && $u->assigned_building_id !== null && (int) $u->assigned_building_id !== (int) $bld->id) {
                                return false;
                            }
                            if ($u->assigned_floor !== null && trim($u->assigned_floor) !== '' && trim($u->assigned_floor) !== $fLabel) {
                                return false;
                            }

                            return true;
                        })
                        ->map(fn (User $u): array => [
                            'id' => $u->id,
                            'name' => $u->name,
                            'scope_type' => ($u->assigned_floor !== null && trim($u->assigned_floor) !== '')
                                ? 'FLOOR'
                                : ($u->assigned_building_id !== null ? 'BUILDING' : 'CAMPUS'),
                        ])
                        ->values()
                        ->all();

                    $floorsMap[$fLabel] = [
                        'floor_number' => $fNum,
                        'floor_label' => $fLabel,
                        'floor_incharges' => $matchingIncharges,
                        'rooms' => [],
                    ];
                }

                $floorsMap[$fLabel]['rooms'][] = [
                    'room_id' => $room->id,
                    'room_no' => $room->room_no,
                    'room_type' => $room->room_type,
                    'morning_status' => $mSlot ? ($mSlot->task_type === 'VIDEO_RECORDING' ? 'RECORDING' : TaskTypeOption::labelFor($mSlot->task_type)) : 'SELF_STUDY',
                    'morning_batch' => $mSlot?->batch_display,
                    'morning_faculty' => $mSlot?->faculty?->faculty_code,
                    'evening_status' => $eSlot ? ($eSlot->task_type === 'VIDEO_RECORDING' ? 'RECORDING' : TaskTypeOption::labelFor($eSlot->task_type)) : 'SELF_STUDY',
                    'evening_batch' => $eSlot?->batch_display,
                    'evening_faculty' => $eSlot?->faculty?->faculty_code,
                ];
            }

            $floors = array_values($floorsMap);
            usort($floors, fn (array $a, array $b): int => $a['floor_number'] <=> $b['floor_number']);

            $out[] = [
                'building_id' => $bld->id,
                'building_code' => $bld->code,
                'building_name' => $bld->name,
                'campus_id' => $bld->campus_id,
                'campus_code' => $bld->campus?->code,
                'floors' => $floors,
            ];
        }

        return $out;
    }

    /**
     * Include SSM (Self Study Duty), Auxiliary classes, Doubt Clearing & SMDP rows visible in PDF sheets.
     *
     * @param  Collection<int, OcsDivision>  $matchingDivisions
     * @return list<array<string, mixed>>
     */
    private function buildAuxiliaryAndSsmDuties(string $date, Collection $matchingDivisions, int $campusId): array
    {
        $campusIds = $campusId > 0
            ? [$campusId]
            : $matchingDivisions->pluck('campus_id')->unique()->values()->all();

        $tasks = FacultyDprTask::query()
            ->with(['faculty', 'campus', 'building', 'room'])
            ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'SELF_REPORTING'])
            ->where(function ($q): void {
                $q->whereNotIn('task_type', ['OFFLINE_CLASS', 'VIDEO_RECORDING'])
                    ->orWhereNull('ocs_slot_id');
            })
            ->when($campusIds !== [], fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderBy('start_time')
            ->limit(180)
            ->get();

        return $tasks->map(function (FacultyDprTask $t): array {
            $floorInfo = $t->room?->floor_label !== null
                ? ['floor_label' => $t->room->floor_label]
                : RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no);

            return [
                'id' => $t->id,
                'faculty_code' => $t->faculty?->faculty_code,
                'faculty_name' => $t->faculty?->name,
                'subject' => $t->subject,
                'campus_code' => $t->campus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'floor_label' => $floorInfo['floor_label'],
                'batch_display' => $t->batch_display ?: $t->raw_task_label,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'start_time' => substr((string) $t->start_time, 0, 5),
                'end_time' => substr((string) $t->end_time, 0, 5),
            ];
        })->values()->all();
    }

    private function validateFacultyAssignmentEligibility(int $facultyId, int $campusId, int $execCampusId): ?JsonResponse
    {
        $assignedFac = Faculty::query()
            ->with(['user:id,is_active', 'campusAssignments'])
            ->find($facultyId);

        if ($assignedFac === null) {
            return null;
        }

        if ($assignedFac->user !== null && ! $assignedFac->user->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$assignedFac->faculty_code} ({$assignedFac->name}) is deactivated and cannot be assigned new slots. Reactivate them in Users & Access first.",
            ], 422);
        }

        if (! $assignedFac->isVisibleInCampus($campusId) || ($execCampusId !== $campusId && ! $assignedFac->isVisibleInCampus($execCampusId))) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$assignedFac->faculty_code} ({$assignedFac->name}) is wing-scoped and not enabled for this campus. Set Wing Visibility to Global or enable this wing first.",
            ], 422);
        }

        return null;
    }
}
