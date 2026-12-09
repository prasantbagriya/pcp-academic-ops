<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApplyOcsTextSetRequest;
use App\Http\Requests\CloneOcsSetRequest;
use App\Http\Requests\PublishScheduleRequest;
use App\Http\Requests\StoreOcsSlotRequest;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Services\ClashDetectionService;
use App\Services\DualNotificationService;
use App\Services\OcsToDprSyncService;
use App\Services\SchedulePublicationService;
use App\Services\ScheduleTextSetService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $rawDiv = trim((string) $request->query('division_id', '0'));
        $campusId = (int) $request->query('campus_id', 0);
        $streamFilter = strtoupper(trim((string) $request->query('stream', '')));
        $date = (string) $request->query('date', '2026-12-08');
        $isAllDivisions = strtoupper($rawDiv) === 'ALL' || $request->boolean('all');
        $divisionId = is_numeric($rawDiv) ? (int) $rawDiv : 0;

        $division = null;
        if (! $isAllDivisions) {
            $division = $divisionId > 0
                ? OcsDivision::query()->with('campus')->findOrFail($divisionId)
                : OcsDivision::query()->with('campus')->orderBy('sort_order')->first();

            if ($division === null) {
                return response()->json([
                    'success' => true,
                    'data' => ['division' => null, 'columns' => [], 'time_rows' => [], 'slots' => []],
                ]);
            }
        }

        $matchingDivisions = OcsDivision::query()
            ->when($division !== null, fn ($q) => $q->where('id', $division->id))
            ->when($division === null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($division === null && in_array($streamFilter, ['NEET', 'JEE'], true), fn ($q) => $q->where('stream', $streamFilter))
            ->get();

        $divisionIds = $matchingDivisions->pluck('id')->all();

        $slots = $divisionIds === []
            ? collect()
            : OcsSlot::query()
                ->with(['campus', 'building.campus', 'room', 'batch', 'faculty', 'executionCampus', 'dprTask'])
                ->whereDate('schedule_date', $date)
                ->whereIn('ocs_division_id', $divisionIds)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->orderBy('start_time')
                ->orderBy('slot_order')
                ->get();

        // Discover matching campus buildings for the division/campus/stream scope
        $buildings = Building::query()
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

        $columns = $rooms->map(fn (Room $room): array => [
            'room_id' => $room->id,
            'campus_id' => $room->campus_id,
            'campus_code' => $room->building?->campus?->code,
            'building_id' => $room->building_id,
            'building_code' => $room->building?->code,
            'building_name' => $room->building?->name,
            'room_no' => $room->room_no,
            'room_type' => $room->room_type,
            'label' => trim(($room->building?->code ?? '').' '.$room->room_no),
        ])->values()->all();

        // Include any room present in slots even if outside the stream filter (e.g. auxiliary / studio)
        $colKeys = array_flip(array_map(fn (array $c): string => (string) $c['room_id'], $columns));
        foreach ($slots as $slot) {
            if ($slot->room !== null && ! isset($colKeys[(string) $slot->room_id])) {
                $columns[] = [
                    'room_id' => $slot->room_id,
                    'campus_id' => $slot->campus_id,
                    'campus_code' => $slot->campus?->code ?? $slot->building?->campus?->code,
                    'building_id' => $slot->building_id,
                    'building_code' => $slot->building?->code,
                    'building_name' => $slot->building?->name,
                    'room_no' => $slot->room->room_no,
                    'room_type' => $slot->room->room_type,
                    'label' => trim(($slot->building?->code ?? '').' '.$slot->room->room_no),
                ];
                $colKeys[(string) $slot->room_id] = true;
            }
        }

        $timeRows = $slots
            ->map(fn (OcsSlot $s): string => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $serializedSlots = $slots->map(fn (OcsSlot $s): array => [
            'id' => $s->id,
            'ocs_division_id' => $s->ocs_division_id,
            'schedule_date' => $s->schedule_date->toDateString(),
            'campus_id' => $s->campus_id,
            'campus_code' => $s->campus?->code,
            'building_id' => $s->building_id,
            'building_code' => $s->building?->code,
            'room_id' => $s->room_id,
            'room_no' => $s->room?->room_no,
            'batch_id' => $s->batch_id,
            'batch_display' => $s->batch_display,
            'short_class_label' => $s->short_class_label ?: $s->batch?->short_class_label,
            'faculty_id' => $s->faculty_id,
            'faculty_code' => $s->faculty?->faculty_code,
            'faculty_name' => $s->faculty?->name,
            'emp_code' => $s->faculty?->emp_code,
            'subject' => $s->subject,
            'task_type' => $s->task_type->value,
            'execution_campus_id' => $s->execution_campus_id,
            'execution_campus_code' => $s->executionCampus?->code,
            'start_time' => substr((string) $s->start_time, 0, 5),
            'end_time' => substr((string) $s->end_time, 0, 5),
            'time_key' => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5),
            'duration_minutes' => $s->duration_minutes,
            'status' => $s->status->value,
            'has_fac_clash' => (bool) ($s->dprTask?->has_fac_clash ?? false),
            'has_room_clash' => (bool) ($s->dprTask?->has_room_clash ?? false),
            'clash_details' => $s->dprTask?->clash_details,
        ])->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'division' => $division,
                'schedule_date' => $date,
                'columns' => $columns,
                'time_rows' => $timeRows,
                'slots' => $serializedSlots,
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
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'task_type' => ['nullable', 'string'],
            'ignore_ocs_slot_id' => ['nullable', 'integer'],
        ]);

        $taskType = isset($validated['task_type'])
            ? TaskType::tryFrom($validated['task_type'])
            : TaskType::OFFLINE_CLASS;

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
        );

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    public function store(StoreOcsSlotRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskType::from($data['task_type']);

        $clash = $this->clashService->detectForCandidate(
            scheduleDate: $data['schedule_date'],
            facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
            campusId: (int) $data['campus_id'],
            buildingId: (int) $data['building_id'],
            roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
            startTime: $startTime,
            endTime: $endTime,
            taskType: $taskType,
        );

        $allowClash = (bool) ($data['allow_clash'] ?? false);
        if ($clash['has_clash'] && ! $allowClash) {
            return response()->json([
                'success' => false,
                'message' => 'Schedule clash detected across faculty or room.',
                'data' => $clash,
            ], 409);
        }

        $dateObj = Carbon::createFromFormat('Y-m-d', $data['schedule_date']);
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);

        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $data['ocs_division_id'] ?? null,
            'schedule_date' => $data['schedule_date'],
            'weekday' => $dateObj->dayOfWeekIso,
            'campus_id' => (int) $data['campus_id'],
            'building_id' => (int) $data['building_id'],
            'room_id' => $data['room_id'] ?? null,
            'batch_id' => $data['batch_id'] ?? null,
            'batch_display' => $data['batch_display'] ?? null,
            'short_class_label' => $data['short_class_label'] ?? null,
            'faculty_id' => $data['faculty_id'] ?? null,
            'subject' => $data['subject'] ?? null,
            'task_type' => $taskType->value,
            'execution_campus_id' => $data['execution_campus_id'] ?? (int) $data['campus_id'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'day_rule' => $data['day_rule'] ?? 'DAILY',
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'OCS_GRID',
            'is_clash_ignored' => $clash['has_clash'] && $allowClash,
            'clash_summary' => $clash['has_clash'] ? $clash : null,
        ]);

        $dprTask = $this->syncService->syncSlot($slot);
        $freshSlot = $slot->fresh(['faculty.user.pushSubscriptions', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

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
        $createChanges = [
            ['field' => 'Time', 'old' => '—', 'new' => $timeRange],
            ['field' => 'Room / Location', 'old' => '—', 'new' => $locationLabel],
            ['field' => 'Batch & Subject', 'old' => '—', 'new' => trim(($slot->batch_display ?: '—').' · '.($slot->subject ?: $taskType->label()))],
            ['field' => 'Task Type', 'old' => '—', 'new' => $taskType->label()],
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
        $data = $request->validated();
        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskType::from($data['task_type']);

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
        );

        $allowClash = (bool) ($data['allow_clash'] ?? false);
        if ($clash['has_clash'] && ! $allowClash) {
            return response()->json([
                'success' => false,
                'message' => 'Schedule clash detected across faculty or room.',
                'data' => $clash,
            ], 409);
        }

        $oldSlot = $ocsSlot->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'building', 'room', 'executionCampus']);
        $oldValues = $oldSlot->toArray();
        $oldFaculty = $oldSlot->faculty;
        $oldLocation = trim(($oldSlot->campus?->code ?? '').' '.($oldSlot->building?->code ?? '').' '.($oldSlot->room?->room_no ?? 'COMMON'));
        $oldTime = substr((string) $oldSlot->start_time, 0, 5).'–'.substr((string) $oldSlot->end_time, 0, 5);
        $oldTaskLabel = $oldSlot->task_type->label();
        $oldBatch = (string) ($oldSlot->batch_display ?: '—');
        $oldSubject = (string) ($oldSlot->subject ?: '—');
        $oldExecCampus = (string) ($oldSlot->executionCampus?->code ?? $oldSlot->campus?->code ?? '—');

        $dateObj = Carbon::createFromFormat('Y-m-d', $data['schedule_date']);
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);

        $ocsSlot->update([
            'ocs_division_id' => $data['ocs_division_id'] ?? $ocsSlot->ocs_division_id,
            'schedule_date' => $data['schedule_date'],
            'weekday' => $dateObj->dayOfWeekIso,
            'campus_id' => (int) $data['campus_id'],
            'building_id' => (int) $data['building_id'],
            'room_id' => $data['room_id'] ?? null,
            'batch_id' => $data['batch_id'] ?? null,
            'batch_display' => $data['batch_display'] ?? null,
            'short_class_label' => $data['short_class_label'] ?? null,
            'faculty_id' => $data['faculty_id'] ?? null,
            'subject' => $data['subject'] ?? null,
            'task_type' => $taskType->value,
            'execution_campus_id' => $data['execution_campus_id'] ?? (int) $data['campus_id'],
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'day_rule' => $data['day_rule'] ?? $ocsSlot->day_rule,
            'is_clash_ignored' => $clash['has_clash'] && $allowClash,
            'clash_summary' => $clash['has_clash'] ? $clash : null,
        ]);

        $dprTask = $this->syncService->syncSlot($ocsSlot->fresh());
        $freshSlot = $ocsSlot->fresh(['faculty.user.pushSubscriptions', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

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
        if ($oldTaskLabel !== $taskType->label()) {
            $changes[] = ['field' => 'Task Type', 'old' => $oldTaskLabel, 'new' => $taskType->label()];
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
        $ocsSlot->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'building', 'room']);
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

        $publication = $this->publicationService->publishForDate(
            scheduleDate: $data['schedule_date'],
            stage: PublicationStage::from($data['stage']),
            actorUserId: (int) $request->user()->id,
            campusId: isset($data['campus_id']) ? (int) $data['campus_id'] : null,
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

        $export = $this->textSetService->exportAsText(
            scheduleDate: $validated['schedule_date'],
            divisionId: $divisionId,
            campusId: $campusId,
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

        $summary = $this->textSetService->cloneSet(
            sourceDate: $data['source_date'],
            targetDate: $data['target_date'],
            actorUserId: (int) $request->user()->id,
            divisionId: isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null,
            campusId: isset($data['campus_id']) ? (int) $data['campus_id'] : null,
            buildingCode: $data['building_code'] ?? null,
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
        $publishStage = isset($data['publish_stage'])
            ? PublicationStage::from($data['publish_stage'])
            : null;

        $result = $this->textSetService->applyTextSet(
            targetDate: $data['target_date'],
            rawText: $data['raw_text'],
            actorUserId: (int) $request->user()->id,
            divisionId: isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null,
            campusId: isset($data['campus_id']) ? (int) $data['campus_id'] : null,
            buildingCode: $data['building_code'] ?? null,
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
}
