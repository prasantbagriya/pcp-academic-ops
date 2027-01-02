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
use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Models\WingTimeSlot;
use App\Services\ClashDetectionService;
use App\Services\LeaveAndCoverageService;
use App\Services\OcsToDprSyncService;
use App\Services\RoomBreakSlotService;
use App\Services\SchedulePublicationService;
use App\Services\ScheduleTextSetService;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OcsMatrixController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly OcsToDprSyncService $syncService,
        private readonly SchedulePublicationService $publicationService,
        private readonly ScheduleTextSetService $textSetService,
        private readonly LeaveAndCoverageService $leaveService,
        private readonly RoomBreakSlotService $roomBreakService,
    ) {}

    public function matrix(Request $request): JsonResponse
    {
        $payload = $this->buildMatrixPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Build unified OCS Matrix, PDF Divisions, Per-Wing Lunch Windows, Buildings Floor View, and Auxiliary Duties.
     *
     * @return array<string, mixed>|JsonResponse
     */
    public function buildMatrixPayload(Request $request): array|JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $rawDiv = trim((string) $request->query('division_id', '0'));
        $campusId = (int) $request->query('campus_id', 0);
        $streamFilter = strtoupper(trim((string) $request->query('stream', '')));
        $date = (string) $request->query('date', now('Asia/Kolkata')->toDateString());
        if (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid schedule date format. Use YYYY-MM-DD.',
            ], 422);
        }
        $coveringCampusIds = $wingCampusIds !== null ? $this->leaveService->coveringCampusIdsForScheduler($user, $date) : [];
        $allowedWingIds = $wingCampusIds !== null
            ? array_values(array_unique(array_merge(
                array_filter($wingCampusIds, static fn (int $id): bool => $id > 0),
                $coveringCampusIds,
            )))
            : null;
        if ($allowedWingIds !== null && $allowedWingIds === []) {
            $allowedWingIds = [-1];
        }
        $isAllDivisions = strtoupper($rawDiv) === 'ALL' || $request->boolean('all');
        $divisionId = is_numeric($rawDiv) ? (int) $rawDiv : 0;

        if ($allowedWingIds !== null && $campusId > 0 && ! in_array($campusId, $allowedWingIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        if ($allowedWingIds !== null && count($allowedWingIds) === 1) {
            $campusId = $allowedWingIds[0];
        }

        $division = null;
        if (! $isAllDivisions) {
            $division = $divisionId > 0
                ? OcsDivision::query()->with('campus')->findOrFail($divisionId)
                : OcsDivision::query()
                    ->with('campus')
                    ->when($allowedWingIds !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                    ->when($allowedWingIds !== null && $campusId === 0, fn ($q) => $q->whereIn('campus_id', $allowedWingIds))
                    ->orderBy('sort_order')
                    ->first();

            if ($division !== null && $allowedWingIds !== null && ! in_array((int) $division->campus_id, $allowedWingIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected OCS Division belongs to another wing.',
                ], 403);
            }

            if ($division === null) {
                $emptyCampusId = ($allowedWingIds !== null && $campusId === 0)
                    ? $allowedWingIds[0]
                    : ($campusId > 0 ? $campusId : ($allowedWingIds[0] ?? null));
                $emptyWingTimeSlots = $this->loadWingTimeSlotsForCampus($emptyCampusId, $date);
                $globalPolicy = OperationalPolicy::forDate($date);
                $emptyLunchPolicies = $emptyCampusId !== null
                    ? Campus::query()->whereKey($emptyCampusId)->get()->map(function (Campus $c) use ($globalPolicy, $date): array {
                        $eff = $c->effectiveBreakPolicy($globalPolicy, $date);

                        return [
                            'campus_id' => $c->id,
                            'campus_code' => $c->code,
                            'campus_name' => $c->name,
                            'short_name' => $c->short_name ?: $c->code,
                            'lunch_window_start' => $eff['lunch_window_start'],
                            'lunch_window_end' => $eff['lunch_window_end'],
                            'lunch_break_enabled' => $eff['lunch_break_enabled'],
                            'lunch_window' => $eff['lunch_break_enabled'] ? "{$eff['lunch_window_start']}–{$eff['lunch_window_end']}" : 'Off',
                            'mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                            'cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                            'is_wing_override' => $eff['is_wing_override'],
                        ];
                    })->values()->all()
                    : [];

                return [
                    'division' => null,
                    'schedule_date' => $date,
                    'columns' => [],
                    'time_rows' => collect($emptyWingTimeSlots)->pluck('time_key')->unique()->sort()->values()->all(),
                    'wing_time_slots' => $emptyWingTimeSlots,
                    'slots' => [],
                    'wing_lunch_policies' => $emptyLunchPolicies,
                    'lunch_breaks' => [],
                    'leave_alerts' => [
                        'uncovered_teacher_slots' => [],
                        'covered_teacher_slots' => [],
                        'teachers_on_leave_count' => 0,
                        'uncovered_floor_leaves' => [],
                        'uncovered_staff_leaves' => [],
                        'covering_campus_ids' => $coveringCampusIds,
                    ],
                ];
            }
        }

        $matchingDivisions = OcsDivision::query()
            ->with('campus')
            ->when($division !== null, fn ($q) => $q->where('id', $division->id))
            ->when($allowedWingIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedWingIds))
            ->when($division === null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($division === null && $campusId === 0 && $allowedWingIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedWingIds !== [] ? $allowedWingIds : [-1]))
            ->when($division === null && in_array($streamFilter, ['NEET', 'JEE'], true), fn ($q) => $q->where('stream', $streamFilter))
            ->get();

        $divisionIds = $matchingDivisions->pluck('id')->all();

        $nowIst = now('Asia/Kolkata');
        $hasDspSessionsTable = \Illuminate\Support\Facades\Schema::hasTable('dsp_lecture_sessions');
        $slots = ($divisionIds === [] && ! $isAllDivisions)
            ? collect()
            : OcsSlot::query()
                ->with([
                    'ocsDivision',
                    'campus',
                    'building.campus',
                    'room',
                    'batch',
                    'faculty',
                    'substituteFaculty',
                    'executionCampus',
                    'dprTask' => static function ($q) use ($hasDspSessionsTable): void {
                        $q->with(['monitoringLog:id,dpr_task_id', 'eodTeachingLog:id,dpr_task_id'])
                            ->withExists('objections');
                        if ($hasDspSessionsTable) {
                            $q->withExists('dspSessions');
                        }
                    },
                ])
                ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->when($division !== null, fn ($q) => $q->where('ocs_division_id', $division->id))
                ->when($division === null && $divisionIds !== [], function ($q) use ($divisionIds, $allowedWingIds, $campusId): void {
                    $q->where(function ($sub) use ($divisionIds, $allowedWingIds, $campusId): void {
                        $sub->whereIn('ocs_division_id', $divisionIds)
                            ->orWhere(function ($unassigned) use ($allowedWingIds, $campusId): void {
                                $unassigned->whereNull('ocs_division_id')
                                    ->when($allowedWingIds !== null, fn ($wq) => $wq->whereIn('campus_id', $allowedWingIds))
                                    ->when($campusId > 0, fn ($cq) => $cq->where('campus_id', $campusId));
                            });
                    });
                })
                ->when($allowedWingIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedWingIds))
                ->when($division === null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
            ->when($division === null && $campusId === 0 && $allowedWingIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedWingIds !== [] ? $allowedWingIds : [-1]))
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
            ->when($division === null && $campusId === 0 && $allowedWingIds !== null, fn ($q) => $q->whereIn('campus_id', $allowedWingIds !== [] ? $allowedWingIds : [-1]))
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

        // Include virtual COMMON room column when slots have room_id === null so no scheduled duty is hidden in Compact Matrix
        $hasCommonSlots = $slots->contains(fn (OcsSlot $s): bool => $s->room_id === null);
        if ($hasCommonSlots && ! isset($colKeys['0'])) {
            $firstCommon = $slots->first(fn (OcsSlot $s): bool => $s->room_id === null);
            $columns[] = [
                'room_id' => 0,
                'campus_id' => $firstCommon?->campus_id,
                'campus_code' => $firstCommon?->campus?->code,
                'building_id' => $firstCommon?->building_id ?? 0,
                'building_code' => $firstCommon?->building?->code ?? 'GEN',
                'building_name' => $firstCommon?->building?->name ?? 'Common Area',
                'room_no' => 'COMMON',
                'room_type' => 'COMMON',
                'floor_number' => 98,
                'floor_label' => 'Common Area',
                'label' => trim(($firstCommon?->building?->code ?? 'GEN').' COMMON'),
                'ocs_division_id' => $firstCommon?->ocs_division_id ?? $division?->id,
                'ocs_division_code' => $firstCommon?->ocsDivision?->code ?? $division?->code,
                'ocs_division_name' => $firstCommon?->ocsDivision?->name ?? $division?->name,
                'primary_batch' => $firstCommon?->batch_display,
                'primary_class' => $firstCommon?->short_class_label ?: $firstCommon?->batch?->short_class_label,
                'has_unpublished_changes' => $slots->whereNull('room_id')->contains(
                    fn (OcsSlot $s): bool => (bool) $s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT,
                ),
            ];
            $colKeys['0'] = true;
        }

        usort($columns, fn (array $a, array $b): int => [
            (int) ($a['campus_id'] ?? 999),
            (string) ($a['building_code'] ?? ''),
            (int) ($a['floor_number'] ?? 99),
            (string) ($a['room_no'] ?? ''),
        ] <=> [
            (int) ($b['campus_id'] ?? 999),
            (string) ($b['building_code'] ?? ''),
            (int) ($b['floor_number'] ?? 99),
            (string) ($b['room_no'] ?? ''),
        ]);

        $columnRoomIds = array_values(array_filter(array_map(
            static fn (array $c): int => (int) ($c['room_id'] ?? 0),
            $columns,
        ), static fn (int $id): bool => $id > 0));
        $roomBreaksMap = $this->roomBreakService->effectiveBreaksByRoomIds($columnRoomIds, $date);
        $flatRoomBreakSlots = [];
        foreach ($columns as &$col) {
            $rid = (int) ($col['room_id'] ?? 0);
            $rBreaks = $rid > 0 ? ($roomBreaksMap[$rid] ?? []) : [];
            $col['break_slots'] = $rBreaks;
            $rLunch = collect($rBreaks)->firstWhere('break_kind', 'LUNCH_BREAK');
            $col['lunch_break_window'] = is_array($rLunch) ? ($rLunch['window'] ?? null) : null;
            foreach ($rBreaks as $rb) {
                $flatRoomBreakSlots[] = $rb;
            }
        }
        unset($col);

        $singleAllowedWingId = ($allowedWingIds !== null && count($allowedWingIds) === 1) ? $allowedWingIds[0] : null;
        $scopedWingCampusId = $singleAllowedWingId ?? ($division?->campus_id ?? ($campusId > 0 ? $campusId : null));
        $wingTimeSlots = $this->loadWingTimeSlotsForCampus($scopedWingCampusId, $date);

        $timeRows = collect($slots->all())
            ->map(fn (OcsSlot $s): string => substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5))
            ->concat(collect($wingTimeSlots)->pluck('time_key'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $activeLeaveMap = $this->leaveService->activeLeavesMapForDate($date);
        $serializedSlots = $slots->map(function (OcsSlot $s) use ($allowedWingIds, $activeLeaveMap, $date, $nowIst): array {
            $floorInfo = $s->room?->floor_label !== null
                ? ['floor_number' => (int) ($s->room->floor_number ?? 99), 'floor_label' => $s->room->floor_label]
                : RoomFloorResolver::resolve($s->building?->code, $s->room?->room_no);

            $rawClashDetails = $s->dprTask?->clash_details ?? $s->clash_summary;
            $safeClashDetails = is_array($rawClashDetails)
                ? $this->redactClashForWing($rawClashDetails, $allowedWingIds)
                : $rawClashDetails;

            $slotLeave = $s->faculty_id !== null && ! in_array($s->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
                ? $this->leaveService->matchLeaveFromMap($activeLeaveMap, (int) $s->faculty_id, null, $date, (string) $s->start_time, (string) $s->end_time)
                : null;
            $hasSub = $s->substitute_faculty_id !== null;
            $coverageStatus = $slotLeave === null
                ? 'ON_SCHEDULE'
                : ($hasSub ? 'COVERED' : 'NEEDS_SUBSTITUTE');

            $linkedDpr = $s->dprTask;
            $hasHistorical = $linkedDpr !== null && (
                $linkedDpr->monitoringLog !== null
                || $linkedDpr->eodTeachingLog !== null
                || (bool) ($linkedDpr->objections_exists ?? false)
                || (bool) ($linkedDpr->dsp_sessions_exists ?? false)
            );
            $hasStarted = $s->hasStartedInIst($nowIst);

            return [
                'id' => $s->id,
                'dpr_task_id' => $linkedDpr?->id,
                'has_mid_lecture_shift' => (bool) ($linkedDpr?->has_mid_lecture_shift ?? false),
                'shift_segments' => $linkedDpr ? \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($linkedDpr) : [],
                'has_started' => $hasStarted,
                'has_historical_records' => $hasHistorical,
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
                'substitute_faculty_id' => $s->substitute_faculty_id,
                'substitute_faculty_code' => $s->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $s->substituteFaculty?->name,
                'faculty_on_leave' => $slotLeave !== null,
                'leave_type' => $slotLeave?->leave_type,
                'leave_scope' => $slotLeave?->leave_scope,
                'coverage_status' => $coverageStatus,
                'emp_code' => $s->faculty?->emp_code,
                'subject' => $s->subject,
                'topic_name' => $s->topic_name,
                'planned_dsp_lecture_id' => $s->planned_dsp_lecture_id,
                'task_type' => $s->task_type,
                'is_self_study' => (bool) $s->is_self_study,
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
                'last_published_changed_at' => $s->last_published_changed_at?->toIso8601String(),
                'last_published_changed_at_ist' => $s->last_published_changed_at?->copy()->setTimezone('Asia/Kolkata')->format('h:i A').($s->last_published_changed_at ? ' IST' : ''),
                'has_fac_clash' => (bool) ($s->dprTask?->has_fac_clash ?? ($s->clash_summary['has_fac_clash'] ?? false)),
                'has_room_clash' => (bool) ($s->dprTask?->has_room_clash ?? ($s->clash_summary['has_room_clash'] ?? false)),
                'has_batch_clash' => (bool) ($s->dprTask?->has_batch_clash ?? ($s->clash_summary['has_batch_clash'] ?? false)),
                'clash_details' => $safeClashDetails,
            ];
        })->values()->all();

        $mode = strtolower(trim((string) $request->query('mode', 'full')));
        $publicationCampusId = $division?->campus_id ?? ($campusId > 0 ? $campusId : null);
        $publicationMeta = $this->publicationService->recommendedStageForDate($date, $publicationCampusId);
        $globalPolicy = OperationalPolicy::forDate($date);

        $activeCampusIds = $scopedWingCampusId !== null
            ? [$scopedWingCampusId]
            : collect([
                $publicationCampusId,
                ...$matchingDivisions->pluck('campus_id')->all(),
                ...$slots->pluck('campus_id')->all(),
            ])->filter(static fn ($id): bool => (int) $id > 0)->map(static fn ($id): int => (int) $id)->unique()->values()->all();

        $wingCampuses = $activeCampusIds !== []
            ? Campus::query()->whereIn('id', $activeCampusIds)->orderBy('sort_order')->get()
            : Campus::query()->where('is_active', true)->when($allowedWingIds !== null, fn ($q) => $q->whereIn('id', $allowedWingIds))->orderBy('sort_order')->get();

        $wingLunchPolicies = $wingCampuses->map(function (Campus $c) use ($globalPolicy, $date): array {
            $eff = $c->effectiveBreakPolicy($globalPolicy, $date);

            return [
                'campus_id' => $c->id,
                'campus_code' => $c->code,
                'campus_name' => $c->name,
                'short_name' => $c->short_name ?: $c->code,
                'lunch_window_start' => $eff['lunch_window_start'],
                'lunch_window_end' => $eff['lunch_window_end'],
                'lunch_break_enabled' => $eff['lunch_break_enabled'],
                'lunch_window' => $eff['lunch_break_enabled'] ? "{$eff['lunch_window_start']}–{$eff['lunch_window_end']}" : 'Off',
                'mid_break_max_minutes' => $eff['mid_break_max_minutes'],
                'cross_wing_transit_max_minutes' => $eff['cross_wing_transit_max_minutes'],
                'is_wing_override' => $eff['is_wing_override'],
            ];
        })->values()->all();

        $lunchGrouped = [];
        foreach ($wingLunchPolicies as $wp) {
            if (! ($wp['lunch_break_enabled'] ?? true)) {
                continue;
            }
            $wKey = "{$wp['lunch_window_start']}-{$wp['lunch_window_end']}";
            if (! isset($lunchGrouped[$wKey])) {
                $lunchGrouped[$wKey] = [
                    'key' => "LUNCH::{$wKey}",
                    'start_time' => $wp['lunch_window_start'],
                    'end_time' => $wp['lunch_window_end'],
                    'window' => "{$wp['lunch_window_start']}-{$wp['lunch_window_end']}",
                    'campus_codes' => [],
                    'is_wing_override' => false,
                ];
            }
            $lunchGrouped[$wKey]['campus_codes'][] = $wp['campus_code'];
            if ($wp['is_wing_override']) {
                $lunchGrouped[$wKey]['is_wing_override'] = true;
            }
        }
        $customLunchByCampus = [];
        foreach ($slots as $slot) {
            if ($slot->task_type !== 'LUNCH_BREAK' || $slot->faculty_id === null) {
                continue;
            }
            $sTime = substr((string) $slot->start_time, 0, 5);
            $eTime = substr((string) $slot->end_time, 0, 5);
            $customLunchByCampus[(int) $slot->campus_id][] = [
                'slot_id' => $slot->id,
                'faculty_id' => $slot->faculty_id,
                'faculty_code' => $slot->faculty?->faculty_code,
                'faculty_name' => $slot->faculty?->name,
                'campus_code' => $slot->campus?->code,
                'start_time' => $sTime,
                'end_time' => $eTime,
                'window' => "{$sTime}–{$eTime}",
            ];
        }

        $lunchBreaks = array_values($lunchGrouped);
        foreach ($lunchBreaks as &$lb) {
            $codes = array_values(array_unique($lb['campus_codes']));
            $lb['campus_codes'] = $codes;
            $overrides = [];
            foreach ($wingLunchPolicies as $wp) {
                if (in_array($wp['campus_code'], $codes, true) && ! empty($customLunchByCampus[(int) $wp['campus_id']])) {
                    foreach ($customLunchByCampus[(int) $wp['campus_id']] as $ovItem) {
                        $overrides[] = $ovItem;
                    }
                }
            }
            $lb['custom_lunch_overrides'] = $overrides;
            $lb['label'] = count($codes) === 1
                ? "{$codes[0]} LUNCH BREAK ({$lb['start_time']}–{$lb['end_time']})"
                : 'LUNCH BREAK ('.implode(', ', $codes)." · {$lb['start_time']}–{$lb['end_time']})";
        }
        unset($lb);

        // When automatic wing lunch banner is disabled, still surface explicit per-teacher LUNCH_BREAK slots.
        $explicitOnlyGrouped = [];
        foreach ($wingLunchPolicies as $wp) {
            if ($wp['lunch_break_enabled'] ?? true) {
                continue;
            }
            $cid = (int) $wp['campus_id'];
            foreach ($customLunchByCampus[$cid] ?? [] as $ovItem) {
                $wKey = "{$ovItem['start_time']}-{$ovItem['end_time']}";
                if (! isset($explicitOnlyGrouped[$wKey])) {
                    $explicitOnlyGrouped[$wKey] = [
                        'key' => "LUNCH_SLOT::{$wKey}",
                        'start_time' => $ovItem['start_time'],
                        'end_time' => $ovItem['end_time'],
                        'window' => $ovItem['window'],
                        'campus_codes' => [],
                        'is_wing_override' => true,
                        'custom_lunch_overrides' => [],
                    ];
                }
                if (! in_array($wp['campus_code'], $explicitOnlyGrouped[$wKey]['campus_codes'], true)) {
                    $explicitOnlyGrouped[$wKey]['campus_codes'][] = $wp['campus_code'];
                }
                $explicitOnlyGrouped[$wKey]['custom_lunch_overrides'][] = $ovItem;
            }
        }
        foreach ($explicitOnlyGrouped as $expLb) {
            $codes = $expLb['campus_codes'];
            $count = count($expLb['custom_lunch_overrides']);
            $expLb['label'] = (count($codes) === 1 ? "{$codes[0]} " : implode(', ', $codes).' ')
                ."TEACHER LUNCH BREAK ({$expLb['window']} · {$count})";
            $lunchBreaks[] = $expLb;
        }
        usort($lunchBreaks, fn (array $a, array $b): int => strcmp((string) $a['start_time'], (string) $b['start_time']));

        $pdfDivisions = $mode === 'compact' ? [] : $this->buildPdfDivisions($matchingDivisions, $slots, $globalPolicy, $date);
        $buildingsFloorView = $this->buildBuildingsFloorView($buildings, $rooms, $date, $globalPolicy);
        $auxiliaryDuties = $this->buildAuxiliaryAndSsmDuties($date, $matchingDivisions, $campusId, $allowedWingIds);
        $leaveScopeCampus = $publicationCampusId ?? ($allowedWingIds !== null && count($allowedWingIds) === 1 ? $allowedWingIds[0] : null);
        $slotLeaveSummary = $this->leaveService->uncoveredSlotsOnDate($date, $leaveScopeCampus);
        $leaveAlerts = [
            'uncovered_teacher_slots' => $slotLeaveSummary['uncovered_slots'],
            'covered_teacher_slots' => $slotLeaveSummary['covered_slots'],
            'teachers_on_leave_count' => $slotLeaveSummary['teachers_on_leave_count'],
            'uncovered_floor_leaves' => $this->leaveService->uncoveredFloorLeaves($date, $leaveScopeCampus),
            'uncovered_staff_leaves' => $this->leaveService->uncoveredStaffLeaves($date, $leaveScopeCampus),
            'covering_campus_ids' => $coveringCampusIds,
        ];

        $calService = app(\App\Services\AcademicCalendarService::class);
        $activeCalDay = $calService->activeDayOnDate($date, $leaveScopeCampus);
        $serializedCalDay = $activeCalDay !== null ? $calService->serializeDay($activeCalDay) : null;

        return [
            'division' => $division,
            'schedule_date' => $date,
            'calendar_day' => $serializedCalDay,
            'columns' => $columns,
            'time_rows' => $timeRows,
            'wing_time_slots' => $wingTimeSlots,
            'room_break_slots' => $flatRoomBreakSlots,
            'slots' => $serializedSlots,
            'publication_meta' => $publicationMeta,
            'wing_lunch_policies' => $wingLunchPolicies,
            'lunch_breaks' => $lunchBreaks,
            'pdf_divisions' => $pdfDivisions,
            'buildings_floor_view' => $buildingsFloorView,
            'auxiliary_and_ssm_duties' => $auxiliaryDuties,
            'leave_alerts' => $leaveAlerts,
        ];
    }

    public function show(Request $request, OcsSlot $ocsSlot): JsonResponse
    {
        $slotDate = $ocsSlot->schedule_date->toDateString();
        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $ocsSlot->campus_id,
            $ocsSlot->ocs_division_id ? (int) $ocsSlot->ocs_division_id : null,
            null,
            $slotDate,
        )) {
            return $denied;
        }

        $hasDspSessionsTable = Schema::hasTable('dsp_lecture_sessions');
        $ocsSlot->load([
            'ocsDivision',
            'campus',
            'building.campus',
            'room',
            'batch',
            'faculty',
            'substituteFaculty',
            'executionCampus',
            'dprTask' => static function ($q) use ($hasDspSessionsTable): void {
                $q->with(['monitoringLog:id,dpr_task_id', 'eodTeachingLog:id,dpr_task_id'])
                    ->withExists('objections');
                if ($hasDspSessionsTable) {
                    $q->withExists('dspSessions');
                }
            },
        ]);

        $nowIst = now('Asia/Kolkata');
        $allowedWingIds = $request->user()->wingRestrictedCampusIds();
        $floorInfo = $ocsSlot->room?->floor_label !== null
            ? ['floor_number' => (int) ($ocsSlot->room->floor_number ?? 99), 'floor_label' => $ocsSlot->room->floor_label]
            : RoomFloorResolver::resolve($ocsSlot->building?->code, $ocsSlot->room?->room_no);

        $rawClashDetails = $ocsSlot->dprTask?->clash_details ?? $ocsSlot->clash_summary;
        $safeClashDetails = is_array($rawClashDetails)
            ? $this->redactClashForWing($rawClashDetails, $allowedWingIds)
            : $rawClashDetails;

        $slotLeave = $ocsSlot->faculty_id !== null && ! in_array($ocsSlot->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
            ? $this->leaveService->activeFacultyLeave((int) $ocsSlot->faculty_id, $slotDate, (string) $ocsSlot->start_time, (string) $ocsSlot->end_time)
            : null;
        $linkedDpr = $ocsSlot->dprTask;
        $hasHistorical = $linkedDpr !== null && (
            $linkedDpr->monitoringLog !== null
            || $linkedDpr->eodTeachingLog !== null
            || (bool) ($linkedDpr->objections_exists ?? false)
            || (bool) ($linkedDpr->dsp_sessions_exists ?? false)
        );

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $ocsSlot->id,
                'dpr_task_id' => $linkedDpr?->id,
                'has_mid_lecture_shift' => (bool) ($linkedDpr?->has_mid_lecture_shift ?? false),
                'shift_segments' => $linkedDpr ? \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($linkedDpr) : [],
                'has_started' => $ocsSlot->hasStartedInIst($nowIst),
                'has_historical_records' => $hasHistorical,
                'ocs_division_id' => $ocsSlot->ocs_division_id,
                'ocs_division_code' => $ocsSlot->ocsDivision?->code,
                'ocs_division_name' => $ocsSlot->ocsDivision?->name,
                'schedule_date' => $slotDate,
                'campus_id' => $ocsSlot->campus_id,
                'campus_code' => $ocsSlot->campus?->code,
                'building_id' => $ocsSlot->building_id,
                'building_code' => $ocsSlot->building?->code,
                'room_id' => $ocsSlot->room_id,
                'room_no' => $ocsSlot->room?->room_no,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'batch_id' => $ocsSlot->batch_id,
                'batch_display' => $ocsSlot->batch_display,
                'short_class_label' => $ocsSlot->short_class_label ?: $ocsSlot->batch?->short_class_label,
                'faculty_id' => $ocsSlot->faculty_id,
                'faculty_code' => $ocsSlot->faculty?->faculty_code,
                'faculty_name' => $ocsSlot->faculty?->name,
                'substitute_faculty_id' => $ocsSlot->substitute_faculty_id,
                'substitute_faculty_code' => $ocsSlot->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $ocsSlot->substituteFaculty?->name,
                'faculty_on_leave' => $slotLeave !== null,
                'leave_type' => $slotLeave?->leave_type,
                'leave_scope' => $slotLeave?->leave_scope,
                'coverage_status' => $slotLeave === null
                    ? 'ON_SCHEDULE'
                    : ($ocsSlot->substitute_faculty_id !== null ? 'COVERED' : 'NEEDS_SUBSTITUTE'),
                'emp_code' => $ocsSlot->faculty?->emp_code,
                'subject' => $ocsSlot->subject,
                'topic_name' => $ocsSlot->topic_name,
                'planned_dsp_lecture_id' => $ocsSlot->planned_dsp_lecture_id,
                'task_type' => $ocsSlot->task_type,
                'is_self_study' => (bool) $ocsSlot->is_self_study,
                'task_label' => TaskTypeOption::labelFor($ocsSlot->task_type),
                'task_color' => TaskTypeOption::colorFor($ocsSlot->task_type),
                'execution_campus_id' => $ocsSlot->execution_campus_id,
                'execution_campus_code' => $ocsSlot->executionCampus?->code,
                'start_time' => substr((string) $ocsSlot->start_time, 0, 5),
                'end_time' => substr((string) $ocsSlot->end_time, 0, 5),
                'time_key' => substr((string) $ocsSlot->start_time, 0, 5).'-'.substr((string) $ocsSlot->end_time, 0, 5),
                'duration_minutes' => $ocsSlot->duration_minutes,
                'status' => $ocsSlot->status->value,
                'has_unpublished_changes' => (bool) $ocsSlot->has_unpublished_changes || $ocsSlot->status === ScheduleStatus::DRAFT,
                'last_change_note' => $ocsSlot->last_change_note,
                'last_published_changed_at' => $ocsSlot->last_published_changed_at?->toIso8601String(),
                'last_published_changed_at_ist' => $ocsSlot->last_published_changed_at?->copy()->setTimezone('Asia/Kolkata')->format('h:i A').($ocsSlot->last_published_changed_at ? ' IST' : ''),
                'has_fac_clash' => (bool) ($linkedDpr?->has_fac_clash ?? ($ocsSlot->clash_summary['has_fac_clash'] ?? false)),
                'has_room_clash' => (bool) ($linkedDpr?->has_room_clash ?? ($ocsSlot->clash_summary['has_room_clash'] ?? false)),
                'has_batch_clash' => (bool) ($linkedDpr?->has_batch_clash ?? ($ocsSlot->clash_summary['has_batch_clash'] ?? false)),
                'clash_details' => $safeClashDetails,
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
            'ignore_dpr_task_id' => ['nullable', 'integer'],
        ]);

        $taskType = isset($validated['task_type']) && trim((string) $validated['task_type']) !== ''
            ? TaskTypeOption::normalizeCode($validated['task_type'])
            : 'OFFLINE_CLASS';

        if ($denied = $this->enforceWingScope($request->user(), (int) $validated['campus_id'])) {
            return $denied;
        }

        if (! empty($validated['building_id'])) {
            $chkBuilding = Building::query()->find((int) $validated['building_id']);
            if ($chkBuilding === null || (int) $chkBuilding->campus_id !== (int) $validated['campus_id']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Building does not belong to the specified Campus.',
                ], 422);
            }
        }

        if (! empty($validated['room_id'])) {
            $chkRoom = Room::query()->find((int) $validated['room_id']);
            if (
                $chkRoom === null
                || (int) $chkRoom->campus_id !== (int) $validated['campus_id']
                || (! empty($validated['building_id']) && (int) $chkRoom->building_id !== (int) $validated['building_id'])
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Room does not belong to the specified Building/Campus.',
                ], 422);
            }
        }

        if (! empty($validated['batch_id'])) {
            $chkBatch = Batch::query()->find((int) $validated['batch_id']);
            if ($chkBatch === null || (int) $chkBatch->campus_id !== (int) $validated['campus_id']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Batch does not belong to the specified Campus.',
                ], 422);
            }
        }

        if (! empty($validated['faculty_id'])) {
            if ($facultyErr = $this->validateFacultyAssignmentEligibility((int) $validated['faculty_id'], (int) $validated['campus_id'], (int) $validated['campus_id'])) {
                return $facultyErr;
            }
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
            ignoreDprTaskId: isset($validated['ignore_dpr_task_id']) ? (int) $validated['ignore_dpr_task_id'] : null,
            batchId: $resolvedBatchId,
            batchDisplay: $resolvedBatchDisplay,
        );

        $result = $this->redactClashForWing(
            $result,
            $request->user()->wingRestrictedCampusIds(),
        );

        if (! empty($validated['faculty_id']) && $taskType !== 'LUNCH_BREAK') {
            $activeLeave = $this->leaveService->activeFacultyLeave(
                (int) $validated['faculty_id'],
                $validated['schedule_date'],
                $validated['start_time'].':00',
                $validated['end_time'].':00',
            );
            if ($activeLeave !== null) {
                $result['on_leave'] = true;
                $result['leave_details'] = [
                    'leave_id' => $activeLeave->id,
                    'leave_date' => $activeLeave->leave_date->toDateString(),
                    'leave_type' => $activeLeave->leave_type,
                    'leave_scope' => $activeLeave->leave_scope ?: 'FULL_DAY',
                    'reason' => $activeLeave->reason,
                ];
                $result['has_clash'] = true;
            }
        }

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
            null,
            $data['schedule_date'],
        )) {
            return $denied;
        }
        $requestedExecCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
        if ($requestedExecCampusId !== (int) $data['campus_id']) {
            if ($deniedExec = $this->enforceWingScope($request->user(), $requestedExecCampusId, null, null, $data['schedule_date'])) {
                return $deniedExec;
            }
        }

        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        $holidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($data['schedule_date'], (int) $data['campus_id']);
        if ($holidayCheck !== null && $holidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$data['schedule_date']} is marked as {$holidayCheck->day_type} ({$holidayCheck->title}). Schedule changes are locked while existing schedules remain safely preserved. Turn off Lock Schedule or add a Working Override in Academic Calendar to proceed.",
            ], 422);
        }

        if (! empty($data['faculty_id'])) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($facultyErr = $this->validateFacultyAssignmentEligibility((int) $data['faculty_id'], (int) $data['campus_id'], $execCampusId)) {
                return $facultyErr;
            }
        }
        if (! empty($data['substitute_faculty_id'])) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($subErr = $this->validateFacultyAssignmentEligibility((int) $data['substitute_faculty_id'], (int) $data['campus_id'], $execCampusId)) {
                return $subErr;
            }
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $hasValidSubOverride = ! empty($data['substitute_faculty_id'])
            && ! empty($data['faculty_id'])
            && (int) $data['substitute_faculty_id'] !== (int) $data['faculty_id'];
        if (! empty($data['faculty_id']) && ! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true) && ! $hasValidSubOverride) {
            $activeLeave = $this->leaveService->activeFacultyLeave((int) $data['faculty_id'], $data['schedule_date'], $startTime, $endTime);
            if ($activeLeave !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'FACULTY_ON_LEAVE',
                    'message' => "Teacher is on approved leave ({$activeLeave->leave_type}) on {$data['schedule_date']} and cannot be assigned classes/duties. Reassign to another faculty or assign a substitute.",
                    'data' => [
                        'leave_id' => $activeLeave->id,
                        'leave_type' => $activeLeave->leave_type,
                        'leave_date' => $activeLeave->leave_date->toDateString(),
                    ],
                ], 422);
            }
        }

        if (! empty($data['substitute_faculty_id']) && ! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)) {
            if (! empty($data['faculty_id']) && (int) $data['substitute_faculty_id'] === (int) $data['faculty_id']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Substitute faculty must be different from the assigned faculty.',
                ], 422);
            }
            $subLeave = $this->leaveService->activeFacultyLeave((int) $data['substitute_faculty_id'], $data['schedule_date'], $startTime, $endTime);
            if ($subLeave !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSTITUTE_ON_LEAVE',
                    'message' => "Selected substitute teacher is on approved leave ({$subLeave->leave_type}) on {$data['schedule_date']}.",
                ], 422);
            }
        }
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

        $viewerWingId = $request->user()->wingRestrictedCampusIds();
        $allowClash = (bool) ($data['allow_clash'] ?? false);

        $resolvedPlanned = in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
            ? ['id' => null, 'topic_label' => null]
            : $this->resolveValidatedPlannedLecture(
                isset($data['planned_dsp_lecture_id']) ? (int) $data['planned_dsp_lecture_id'] : null,
                (int) $data['campus_id'],
            );
        if (isset($resolvedPlanned['error'])) {
            return $resolvedPlanned['error'];
        }
        $plannedLectureId = $resolvedPlanned['id'];
        $resolvedTopicName = isset($data['topic_name']) && trim((string) $data['topic_name']) !== ''
            ? trim((string) $data['topic_name'])
            : ($resolvedPlanned['topic_label'] ?? null);

        $writeOutcome = Cache::lock("ocs_slot_write_{$data['schedule_date']}", 10)->block(5, function () use (
            $request,
            $data,
            $startTime,
            $endTime,
            $taskType,
            $resolvedMeta,
            $dateObj,
            $duration,
            $viewerWingId,
            $allowClash,
            $plannedLectureId,
            $resolvedTopicName,
        ): array {
            $clash = $this->clashService->detectForCandidate(
                scheduleDate: $data['schedule_date'],
                facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
                campusId: (int) $data['campus_id'],
                buildingId: (int) $data['building_id'],
                roomId: $taskType === 'LUNCH_BREAK' ? null : (isset($data['room_id']) ? (int) $data['room_id'] : null),
                startTime: $startTime,
                endTime: $endTime,
                taskType: $taskType,
                batchId: $resolvedMeta['batch_id'],
                batchDisplay: $resolvedMeta['batch_display'],
            );

            $redactedClash = $this->redactClashForWing($clash, $viewerWingId);

            if (! empty($clash['faculty_clashes'])) {
                return [
                    'response' => response()->json([
                        'success' => false,
                        'message' => 'Teacher time overlap blocked: a faculty member cannot be assigned to two places at the same time.',
                        'data' => $redactedClash,
                    ], 409),
                ];
            }

            if ($clash['has_clash'] && ! $allowClash) {
                return [
                    'response' => response()->json([
                        'success' => false,
                        'message' => 'Schedule clash detected across faculty, room, or batch.',
                        'data' => $redactedClash,
                    ], 409),
                ];
            }

            return DB::transaction(function () use (
                $request,
                $data,
                $startTime,
                $endTime,
                $taskType,
                $resolvedMeta,
                $dateObj,
                $duration,
                $allowClash,
                $clash,
                $redactedClash,
                $plannedLectureId,
                $resolvedTopicName,
            ): array {
                $slot = OcsSlot::query()->create([
                    'ocs_division_id' => $resolvedMeta['ocs_division_id'],
                    'schedule_date' => $data['schedule_date'],
                    'weekday' => $dateObj->dayOfWeekIso,
                    'campus_id' => (int) $data['campus_id'],
                    'building_id' => (int) $data['building_id'],
                    'room_id' => $taskType === 'LUNCH_BREAK' ? null : ($data['room_id'] ?? null),
                    'batch_id' => $resolvedMeta['batch_id'],
                    'batch_display' => $resolvedMeta['batch_display'],
                    'short_class_label' => $resolvedMeta['short_class_label'],
                    'faculty_id' => $data['faculty_id'] ?? null,
                    'substitute_faculty_id' => $data['substitute_faculty_id'] ?? null,
                    'subject' => $resolvedMeta['subject'],
                    'topic_name' => $resolvedTopicName,
                    'planned_dsp_lecture_id' => $plannedLectureId,
                    'task_type' => $taskType,
                    'is_self_study' => filter_var($data['is_self_study'] ?? false, FILTER_VALIDATE_BOOLEAN),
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
                $freshSlot = $slot->fresh(['faculty.user', 'substituteFaculty', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

                AuditTrail::query()->create([
                    'actor_user_id' => $request->user()->id,
                    'entity_type' => 'OcsSlot',
                    'entity_id' => $slot->id,
                    'action' => 'CREATE_SLOT',
                    'new_values' => $slot->toArray(),
                    'reason' => $allowClash && $clash['has_clash'] ? 'Admin override on clash' : null,
                ]);

                return [
                    'response' => response()->json([
                        'success' => true,
                        'data' => [
                            'slot' => $freshSlot,
                            'dpr_task' => $dprTask,
                            'clash_check' => $redactedClash,
                        ],
                    ], 201),
                ];
            });
        });

        // Individual slot creation never auto-notifies teachers. Alerts fire either
        // together on scheduled Publish (Settings daily_publish_time) or manually
        // from the teacher's profile/DPR page via POST /faculty/{faculty}/notify-schedule.

        return $writeOutcome['response'];
    }

    public function update(StoreOcsSlotRequest $request, OcsSlot $ocsSlot): JsonResponse
    {
        $data = $request->validated();
        $slotDate = $ocsSlot->schedule_date->toDateString();
        if ($denied = $this->enforceWingScope($request->user(), (int) $ocsSlot->campus_id, $ocsSlot->ocs_division_id, null, $slotDate)) {
            return $denied;
        }

        if ($denied = $this->enforceWingScope(
            $request->user(),
            (int) $data['campus_id'],
            isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null,
            null,
            $data['schedule_date'],
        )) {
            return $denied;
        }
        $requestedExecCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
        if ($requestedExecCampusId !== (int) $data['campus_id']) {
            if ($deniedExec = $this->enforceWingScope($request->user(), $requestedExecCampusId, null, null, $data['schedule_date'])) {
                return $deniedExec;
            }
        }

        if (! $this->validateLocationHierarchy($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Building/Room does not belong to the specified Campus.',
            ], 422);
        }

        $existingHolidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($slotDate, (int) $ocsSlot->campus_id);
        if ($existingHolidayCheck !== null && $existingHolidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$slotDate} is marked as {$existingHolidayCheck->day_type} ({$existingHolidayCheck->title}). Existing slots on this holiday cannot be changed while Lock Schedule is ON.",
            ], 422);
        }

        $holidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($data['schedule_date'], (int) $data['campus_id']);
        if ($holidayCheck !== null && $holidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$data['schedule_date']} is marked as {$holidayCheck->day_type} ({$holidayCheck->title}). Schedule changes are locked while existing schedules remain safely preserved. Turn off Lock Schedule or add a Working Override in Academic Calendar to proceed.",
            ], 422);
        }

        $authUser = $request->user();
        $canEditStarted = $authUser->isAdminHead() || $authUser->isAcademicHead() || $authUser->isSuperAdmin();
        $isStartedEdit = $ocsSlot->hasStartedInIst();
        $changeReason = trim((string) ($data['change_reason'] ?? ''));

        if ($isStartedEdit && ! $canEditStarted) {
            $startLabel = $ocsSlot->startAtIst()?->format('d M Y, H:i') ?? ($slotDate.' '.substr((string) $ocsSlot->start_time, 0, 5));

            return response()->json([
                'success' => false,
                'code' => 'SLOT_ALREADY_STARTED',
                'message' => "Cannot edit this slot because the class has already started ({$startLabel} IST). Only Admin or Academic Head can edit a started class with a reason.",
            ], 422);
        }

        if ($isStartedEdit && $canEditStarted && mb_strlen($changeReason) < 5) {
            return response()->json([
                'success' => false,
                'code' => 'CHANGE_REASON_REQUIRED',
                'message' => 'Change reason (min 5 characters) is required when editing a started class.',
                'errors' => ['change_reason' => ['Change reason (min 5 characters) is required.']],
            ], 422);
        }

        $incomingFacId = isset($data['faculty_id']) ? (int) $data['faculty_id'] : null;
        $incomingSubId = isset($data['substitute_faculty_id']) ? (int) $data['substitute_faculty_id'] : null;
        if ($incomingFacId !== null) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($facultyErr = $this->validateFacultyAssignmentEligibility($incomingFacId, (int) $data['campus_id'], $execCampusId)) {
                return $facultyErr;
            }
        }
        if ($incomingSubId !== null) {
            $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
            if ($subErr = $this->validateFacultyAssignmentEligibility($incomingSubId, (int) $data['campus_id'], $execCampusId)) {
                return $subErr;
            }
            if ($incomingFacId !== null && $incomingSubId === $incomingFacId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Substitute faculty must be different from the assigned faculty.',
                ], 422);
            }
        }

        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $keepingAbsentOriginal = $incomingFacId !== null
            && $incomingFacId === $ocsSlot->faculty_id
            && $incomingSubId !== null
            && $incomingSubId !== $incomingFacId;
        if ($incomingFacId !== null && ! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true) && ! $keepingAbsentOriginal) {
            $activeLeave = $this->leaveService->activeFacultyLeave($incomingFacId, $data['schedule_date'], $startTime, $endTime);
            if ($activeLeave !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'FACULTY_ON_LEAVE',
                    'message' => "Teacher is on approved leave ({$activeLeave->leave_type}) on {$data['schedule_date']} and cannot be assigned classes/duties. Reassign to another faculty.",
                    'data' => [
                        'leave_id' => $activeLeave->id,
                        'leave_type' => $activeLeave->leave_type,
                        'leave_date' => $activeLeave->leave_date->toDateString(),
                    ],
                ], 422);
            }
        }

        if ($incomingSubId !== null && ! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)) {
            $subLeave = $this->leaveService->activeFacultyLeave($incomingSubId, $data['schedule_date'], $startTime, $endTime);
            if ($subLeave !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUBSTITUTE_ON_LEAVE',
                    'message' => "Selected substitute teacher is on approved leave ({$subLeave->leave_type}) on {$data['schedule_date']}.",
                ], 422);
            }
        }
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

        $viewerWingId = $request->user()->wingRestrictedCampusIds();
        $allowClash = (bool) ($data['allow_clash'] ?? false);
        $lockDates = array_values(array_unique([$slotDate, $data['schedule_date']]));
        sort($lockDates);

        $executeUpdate = function () use (
            $request,
            $ocsSlot,
            $oldSlot,
            $data,
            $startTime,
            $endTime,
            $taskType,
            $resolvedMeta,
            $dateObj,
            $duration,
            $viewerWingId,
            $allowClash,
            $canEditStarted,
            $changeReason,
        ): JsonResponse {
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

            $redactedClash = $this->redactClashForWing($clash, $viewerWingId);

            if (! empty($clash['faculty_clashes'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Teacher time overlap blocked: a faculty member cannot be assigned to two places at the same time.',
                    'data' => $redactedClash,
                ], 409);
            }

            if ($clash['has_clash'] && ! $allowClash) {
                return response()->json([
                    'success' => false,
                    'message' => 'Schedule clash detected across faculty, room, or batch.',
                    'data' => $redactedClash,
                ], 409);
            }

            $notifyJobs = [];
            $response = DB::transaction(function () use (
                $request,
                $ocsSlot,
                $oldSlot,
                $data,
                $startTime,
                $endTime,
                $taskType,
                $resolvedMeta,
                $dateObj,
                $duration,
                $allowClash,
                $clash,
                $redactedClash,
                $canEditStarted,
                $changeReason,
                &$notifyJobs,
            ): JsonResponse {
                $lockedSlot = OcsSlot::query()->whereKey($ocsSlot->id)->lockForUpdate()->firstOrFail();
                $lockedSlot->loadMissing(['faculty.user', 'campus', 'building', 'room', 'executionCampus', 'dprTask']);

                if ($lockedSlot->status === ScheduleStatus::CANCELLED) {
                    return response()->json([
                        'success' => false,
                        'code' => 'SLOT_ALREADY_CANCELLED',
                        'message' => 'Cannot edit a cancelled slot. Add a new slot instead.',
                    ], 422);
                }

                $isStartedLocked = $lockedSlot->hasStartedInIst();
                if ($isStartedLocked && ! $canEditStarted) {
                    $startLabel = $lockedSlot->startAtIst()?->format('d M Y, H:i') ?? ($lockedSlot->schedule_date->toDateString().' '.substr((string) $lockedSlot->start_time, 0, 5));

                    return response()->json([
                        'success' => false,
                        'code' => 'SLOT_ALREADY_STARTED',
                        'message' => "Cannot edit this slot because the class has already started ({$startLabel} IST). Only Admin or Academic Head can edit a started class with a reason.",
                    ], 422);
                }
                if ($isStartedLocked && $canEditStarted && mb_strlen($changeReason) < 5) {
                    return response()->json([
                        'success' => false,
                        'code' => 'CHANGE_REASON_REQUIRED',
                        'message' => 'Change reason (min 5 characters) is required when editing a started class.',
                        'errors' => ['change_reason' => ['Change reason (min 5 characters) is required.']],
                    ], 422);
                }

                $oldValues = $lockedSlot->toArray();
                $oldFaculty = $lockedSlot->faculty;
                $oldLocation = trim(($lockedSlot->campus?->code ?? '').' '.($lockedSlot->building?->code ?? '').' '.($lockedSlot->room?->room_no ?? 'COMMON'));
                $oldTime = substr((string) $lockedSlot->start_time, 0, 5).'–'.substr((string) $lockedSlot->end_time, 0, 5);
                $oldTaskLabel = TaskTypeOption::labelFor($lockedSlot->task_type);
                $oldBatch = (string) ($lockedSlot->batch_display ?: '—');
                $oldSubject = (string) ($lockedSlot->subject ?: '—');
                $oldExecCampus = (string) ($lockedSlot->executionCampus?->code ?? $lockedSlot->campus?->code ?? '—');

                $linkedTask = $lockedSlot->dprTask;
                $nextFacultyId = isset($data['faculty_id']) ? (int) $data['faculty_id'] : null;
                $nextSubFacultyId = array_key_exists('substitute_faculty_id', $data) && $data['substitute_faculty_id'] !== null
                    ? (int) $data['substitute_faculty_id']
                    : null;
                $nextCampusId = (int) $data['campus_id'];

                if ($isStartedLocked && $canEditStarted) {
                    if (
                        $data['schedule_date'] !== $lockedSlot->schedule_date->toDateString()
                        || $nextCampusId !== (int) $lockedSlot->campus_id
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Cannot move a started class to a different date or wing. Cancel this slot with a reason and add a new slot instead.',
                        ], 422);
                    }
                }

                if ($linkedTask !== null && (bool) ($linkedTask->has_mid_lecture_shift ?? false)) {
                    $shiftsLockedTime = substr((string) $data['start_time'], 0, 5) !== substr((string) $lockedSlot->start_time, 0, 5)
                        || substr((string) $data['end_time'], 0, 5) !== substr((string) $lockedSlot->end_time, 0, 5);
                    $shiftsLockedFaculty = $nextFacultyId !== $lockedSlot->faculty_id
                        || $nextSubFacultyId !== ($lockedSlot->substitute_faculty_id !== null ? (int) $lockedSlot->substitute_faculty_id : null);
                    if ($shiftsLockedTime || $shiftsLockedFaculty) {
                        return response()->json([
                            'success' => false,
                            'code' => 'MID_LECTURE_SHIFT_LOCKED',
                            'message' => 'This historical slot has mid-lecture shift segments. Cancel/reverse via shift records before changing its time, teacher, or substitute.',
                        ], 422);
                    }
                }

                if ($linkedTask !== null && $linkedTask->hasHistoricalRecords()) {
                    $nextTaskType = TaskTypeOption::normalizeCode($taskType);
                    $curTaskType = TaskTypeOption::normalizeCode($lockedSlot->task_type);
                    if (! ($isStartedLocked && $canEditStarted) && (
                        $nextFacultyId !== $lockedSlot->faculty_id
                        || $data['schedule_date'] !== $lockedSlot->schedule_date->toDateString()
                        || $nextCampusId !== (int) $lockedSlot->campus_id
                        || $nextTaskType !== $curTaskType
                    )) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Cannot change faculty, date, wing, or task type on a slot with existing floor monitoring, EOD, syllabus tracking, or resolution history.',
                        ], 422);
                    }
                }

                $wasPublished = $oldSlot->status === ScheduleStatus::PUBLISHED || $oldSlot->published_at !== null || $lockedSlot->status === ScheduleStatus::PUBLISHED || $lockedSlot->published_at !== null;
                $isBreakType = in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
                $campusChanged = (int) $data['campus_id'] !== (int) $lockedSlot->campus_id;
                $explicitlyPassedLec = array_key_exists('planned_dsp_lecture_id', $data);
                $updPlannedLectureId = $isBreakType
                    ? null
                    : ($explicitlyPassedLec
                        ? ($data['planned_dsp_lecture_id'] ? (int) $data['planned_dsp_lecture_id'] : null)
                        : ($campusChanged ? null : $lockedSlot->planned_dsp_lecture_id));
                $explicitlyPassedTopic = array_key_exists('topic_name', $data);
                $updTopicName = $isBreakType
                    ? null
                    : ($explicitlyPassedTopic
                        ? (trim((string) ($data['topic_name'] ?? '')) !== '' ? trim((string) $data['topic_name']) : null)
                        : $lockedSlot->topic_name);
                if ($updPlannedLectureId !== null && ($explicitlyPassedLec || $campusChanged || ($updTopicName === null && ! $explicitlyPassedTopic))) {
                    $lecCheck = $this->resolveValidatedPlannedLecture($updPlannedLectureId, (int) $data['campus_id']);
                    if (isset($lecCheck['error'])) {
                        return $lecCheck['error'];
                    }
                    if ($updTopicName === null && ! $explicitlyPassedTopic) {
                        $updTopicName = $lecCheck['topic_label'];
                    } elseif ($updTopicName === null && $explicitlyPassedLec && (int) $updPlannedLectureId !== (int) $lockedSlot->planned_dsp_lecture_id) {
                        $updTopicName = $lecCheck['topic_label'];
                    }
                }
                $previousSlotDate = $lockedSlot->schedule_date->toDateString();
                $lockedSlot->update([
                    'ocs_division_id' => $resolvedMeta['ocs_division_id'] ?? $lockedSlot->ocs_division_id,
                    'schedule_date' => $data['schedule_date'],
                    'weekday' => $dateObj->dayOfWeekIso,
                    'campus_id' => (int) $data['campus_id'],
                    'building_id' => (int) $data['building_id'],
                    'room_id' => $taskType === 'LUNCH_BREAK' ? null : ($data['room_id'] ?? null),
                    'batch_id' => $resolvedMeta['batch_id'],
                    'batch_display' => $resolvedMeta['batch_display'],
                    'short_class_label' => $resolvedMeta['short_class_label'],
                    'faculty_id' => $data['faculty_id'] ?? null,
                    'substitute_faculty_id' => array_key_exists('substitute_faculty_id', $data) ? ($data['substitute_faculty_id'] ?: null) : $lockedSlot->substitute_faculty_id,
                    'subject' => $resolvedMeta['subject'],
                    'topic_name' => $updTopicName,
                    'planned_dsp_lecture_id' => $updPlannedLectureId,
                    'task_type' => $taskType,
                    'is_self_study' => array_key_exists('is_self_study', $data)
                        ? filter_var($data['is_self_study'], FILTER_VALIDATE_BOOLEAN)
                        : (bool) $lockedSlot->is_self_study,
                    'execution_campus_id' => $data['execution_campus_id'] ?? (int) $data['campus_id'],
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'duration_minutes' => $duration,
                    'day_rule' => $data['day_rule'] ?? $lockedSlot->day_rule,
                    'has_unpublished_changes' => true,
                    'last_change_note' => 'Schedule slot edited',
                    'last_published_changed_at' => $wasPublished ? now() : $lockedSlot->last_published_changed_at,
                    'is_clash_ignored' => $clash['has_clash'] && $allowClash,
                    'clash_summary' => $clash['has_clash'] ? $clash : null,
                ]);

                $dprTask = $this->syncService->syncSlot($lockedSlot->fresh());
                if ($isStartedLocked && $dprTask !== null) {
                    $this->syncService->reconcileAfterStartedEdit(
                        task: $dprTask,
                        oldFacultyId: $oldFaculty?->id ? (int) $oldFaculty->id : null,
                        reason: $changeReason,
                        actor: $request->user(),
                    );
                }
                if ($data['schedule_date'] !== $previousSlotDate) {
                    $this->clashService->recomputeForDate($previousSlotDate);
                }
                $freshSlot = $lockedSlot->fresh(['faculty.user', 'substituteFaculty', 'room', 'building', 'campus', 'executionCampus', 'dprTask']);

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
                        'has_unpublished_changes' => $isStartedLocked ? ($lockedSlot->status === ScheduleStatus::DRAFT) : true,
                        'last_change_note' => $isStartedLocked
                            ? mb_substr("Admin Edit: {$changeReason}", 0, 180)
                            : mb_substr('Edited: '.implode(', ', array_column($changes, 'field')), 0, 180),
                    ]);
                    $freshSlot->refresh();
                }

                AuditTrail::query()->create([
                    'actor_user_id' => $request->user()->id,
                    'entity_type' => 'OcsSlot',
                    'entity_id' => $lockedSlot->id,
                    'action' => $isStartedLocked ? 'ADMIN_EDIT_STARTED_SLOT' : 'UPDATE_SLOT',
                    'old_values' => $oldValues,
                    'new_values' => $freshSlot?->toArray(),
                    'reason' => $isStartedLocked
                        ? $changeReason
                        : ($allowClash && $clash['has_clash'] ? 'Admin override on clash' : null),
                ]);

                if ($isStartedLocked && $freshSlot !== null) {
                    $targetFacIds = array_values(array_unique(array_filter([
                        $oldFaculty?->id,
                        $newFaculty?->id,
                        $freshSlot->substitute_faculty_id,
                    ])));
                    foreach ($targetFacIds as $tfid) {
                        $facModel = Faculty::query()->with('user.pushSubscriptions')->find((int) $tfid);
                        if ($facModel !== null) {
                            $notifyJobs[] = [
                                'faculty' => $facModel,
                                'date' => $freshSlot->schedule_date->toDateString(),
                                'changes' => $changes,
                                'reason' => $changeReason,
                            ];
                        }
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => $isStartedLocked ? 'Started class updated and Floor/Teacher notified.' : null,
                    'data' => [
                        'slot' => $freshSlot,
                        'dpr_task' => $dprTask,
                        'clash_check' => $redactedClash,
                    ],
                ]);
            });

            if ($notifyJobs !== []) {
                $notif = app(\App\Services\DualNotificationService::class);
                foreach ($notifyJobs as $nj) {
                    $notif->notifyChange(
                        faculty: $nj['faculty'],
                        targetUser: null,
                        scheduleDate: $nj['date'],
                        eventType: 'STARTED_SLOT_EDITED',
                        eventLabel: 'Live Class Updated',
                        title: "Class Updated ({$nj['date']})",
                        reason: $nj['reason'],
                        changes: $nj['changes'],
                        actor: $request->user(),
                        targetUrl: '/teacher',
                    );
                }
            }

            return $response;
        };

        $runWithLocks = static function (array $dates, callable $callback) use (&$runWithLocks): JsonResponse {
            if ($dates === []) {
                return $callback();
            }
            $date = array_shift($dates);

            return Cache::lock("ocs_slot_write_{$date}", 10)->block(5, static fn (): JsonResponse => $runWithLocks($dates, $callback));
        };

        return $runWithLocks($lockDates, $executeUpdate);
    }

    public function destroy(Request $request, OcsSlot $ocsSlot): JsonResponse
    {
        $slotDate = $ocsSlot->schedule_date->toDateString();
        if ($denied = $this->enforceWingScope($request->user(), (int) $ocsSlot->campus_id, $ocsSlot->ocs_division_id, null, $slotDate)) {
            return $denied;
        }
        $holidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($slotDate, (int) $ocsSlot->campus_id);
        if ($holidayCheck !== null && $holidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$slotDate} is marked as {$holidayCheck->day_type} ({$holidayCheck->title}). Existing schedules on this holiday stay preserved and cannot be removed while Lock Schedule is ON.",
            ], 422);
        }

        $user = $request->user();
        $canCancelStarted = $user->isAdminHead() || $user->isAcademicHead() || $user->isSuperAdmin();
        $cancelReason = trim((string) ($request->input('reason') ?? $request->query('reason') ?? ''));

        return \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$slotDate}", 10)->block(5, function () use ($ocsSlot, $user, $canCancelStarted, $cancelReason, $slotDate): JsonResponse {
            $notifyCancel = null;
            $result = DB::transaction(function () use ($ocsSlot, $user, $canCancelStarted, $cancelReason, $slotDate, &$notifyCancel): JsonResponse {
                $lockedSlot = OcsSlot::query()->whereKey($ocsSlot->id)->lockForUpdate()->firstOrFail();
                if ($lockedSlot->status === ScheduleStatus::CANCELLED) {
                    return response()->json([
                        'success' => false,
                        'code' => 'SLOT_ALREADY_CANCELLED',
                        'message' => 'This slot is already cancelled.',
                    ], 422);
                }

                if ($lockedSlot->hasStartedInIst()) {
                    if (! $canCancelStarted) {
                        $startLabel = $lockedSlot->startAtIst()?->format('d M Y, H:i') ?? ($slotDate.' '.substr((string) $lockedSlot->start_time, 0, 5));

                        return response()->json([
                            'success' => false,
                            'code' => 'SLOT_ALREADY_STARTED',
                            'message' => "Cannot delete this slot because the class has already started ({$startLabel} IST). Only Admin or Academic Head can cancel a started class with a reason.",
                        ], 422);
                    }
                    if (mb_strlen($cancelReason) < 5) {
                        return response()->json([
                            'success' => false,
                            'code' => 'CANCELLATION_REASON_REQUIRED',
                            'message' => 'Cancellation reason (min 5 characters) is required when cancelling a started class.',
                            'errors' => ['reason' => ['Cancellation reason (min 5 characters) is required.']],
                        ], 422);
                    }

                    $lockedSlot->loadMissing(['faculty.user.pushSubscriptions', 'substituteFaculty.user.pushSubscriptions', 'campus', 'building', 'room', 'dprTask']);
                    $oldValues = $lockedSlot->toArray();

                    $lockedSlot->update([
                        'status' => ScheduleStatus::CANCELLED->value,
                        'has_unpublished_changes' => false,
                        'last_change_note' => mb_substr("Cancelled: {$cancelReason}", 0, 180),
                        'last_published_changed_at' => now(),
                    ]);
                    if ($lockedSlot->dprTask !== null) {
                        $lockedSlot->dprTask->update([
                            'status' => ScheduleStatus::CANCELLED->value,
                            'last_published_changed_at' => now(),
                        ]);
                        $this->syncService->reconcileAfterStartedCancel(
                            task: $lockedSlot->dprTask->fresh(),
                            reason: $cancelReason,
                            actor: $user,
                        );
                    }
                    $this->clashService->recomputeForDate($slotDate);

                    AuditTrail::query()->create([
                        'actor_user_id' => $user->id,
                        'entity_type' => 'OcsSlot',
                        'entity_id' => $lockedSlot->id,
                        'action' => 'CANCEL_STARTED_SLOT',
                        'old_values' => $oldValues,
                        'new_values' => $lockedSlot->fresh()?->toArray(),
                        'reason' => $cancelReason,
                    ]);

                    $notifyCancel = $lockedSlot;

                    return response()->json([
                        'success' => true,
                        'action' => 'CANCELLED',
                        'message' => 'Started slot cancelled (archived with reason; historical records preserved).',
                    ]);
                }

                $lockedSlot->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'building', 'room', 'dprTask']);
                $linkedTask = $lockedSlot->dprTask;
                if ($linkedTask !== null && $linkedTask->hasHistoricalRecords()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot delete this slot because historical Floor Monitoring, EOD Teaching, Syllabus Tracking, or Resolution records are linked to it. Historical records must stay saved.',
                    ], 422);
                }

                $oldValues = $lockedSlot->toArray();
                if ($linkedTask !== null) {
                    $linkedTask->delete();
                }
                $lockedSlot->delete();
                $this->clashService->recomputeForDate($slotDate);

                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'OcsSlot',
                    'entity_id' => $ocsSlot->id,
                    'action' => 'DELETE_SLOT',
                    'old_values' => $oldValues,
                    'new_values' => null,
                    'reason' => 'Deleted unstarted OCS slot.',
                ]);

                return response()->json([
                    'success' => true,
                    'action' => 'DELETED',
                    'message' => 'Slot deleted successfully.',
                ]);
            });

            if ($notifyCancel !== null) {
                $notif = app(\App\Services\DualNotificationService::class);
                $timeLabel = substr((string) $notifyCancel->start_time, 0, 5).'–'.substr((string) $notifyCancel->end_time, 0, 5);
                foreach (array_filter([$notifyCancel->faculty, $notifyCancel->substituteFaculty]) as $facModel) {
                    $notif->notifyChange(
                        faculty: $facModel,
                        targetUser: null,
                        scheduleDate: $slotDate,
                        eventType: 'STARTED_SLOT_CANCELLED',
                        eventLabel: 'Class Cancelled',
                        title: "Class Cancelled ({$timeLabel})",
                        reason: $cancelReason,
                        changes: [['field' => 'Status', 'old' => 'SCHEDULED', 'new' => 'CANCELLED']],
                        actor: $user,
                        targetUrl: '/teacher',
                    );
                }
            }

            return $result;
        });
    }

    public function assignSubstitute(Request $request, OcsSlot $ocsSlot): JsonResponse
    {
        $slotDate = $ocsSlot->schedule_date->toDateString();
        if ($denied = $this->enforceWingScope($request->user(), (int) $ocsSlot->campus_id, $ocsSlot->ocs_division_id, null, $slotDate)) {
            return $denied;
        }

        $data = $request->validate([
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'allow_clash' => ['sometimes', 'boolean'],
        ]);

        $substitute = ! empty($data['substitute_faculty_id'])
            ? Faculty::query()->findOrFail((int) $data['substitute_faculty_id'])
            : null;

        $res = $this->leaveService->assignSlotSubstitute(
            slot: $ocsSlot,
            substituteFaculty: $substitute,
            actor: $request->user(),
            allowClash: (bool) ($data['allow_clash'] ?? false),
        );

        $responseData = $res['data'] ?? null;
        if (($res['code'] ?? null) === 'SUBSTITUTE_CLASH' && is_array($responseData)) {
            $responseData = $this->redactClashForWing($responseData, $request->user()->wingRestrictedCampusIds());
        }

        return response()->json([
            'success' => $res['ok'],
            'code' => $res['code'] ?? null,
            'message' => $res['message'],
            'data' => $responseData,
        ], $res['status']);
    }

    public function publish(PublishScheduleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;

        if ($denied = $this->enforceWingScope($request->user(), $requestedCampusId, null, null, $data['schedule_date'])) {
            return $denied;
        }

        $effectiveCampusId = ($wingCampusIds !== null && $requestedCampusId !== null && $this->leaveService->canSchedulerOperateCampus($request->user(), $requestedCampusId, $data['schedule_date']))
            ? $requestedCampusId
            : ($requestedCampusId ?? ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null));

        $calHoliday = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($data['schedule_date'], $effectiveCampusId);
        if ($calHoliday !== null && $calHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$data['schedule_date']} is marked as {$calHoliday->day_type} ({$calHoliday->title}). Schedule publishing & teacher notifications are paused during this holiday and resume automatically next working day.",
            ], 422);
        }

        $publication = $this->publicationService->publishForDate(
            scheduleDate: $data['schedule_date'],
            stage: isset($data['stage']) ? PublicationStage::from($data['stage']) : null,
            actorUserId: (int) $request->user()->id,
            campusId: $effectiveCampusId,
            notes: $data['notes'] ?? null,
            dispatchMode: (string) ($data['dispatch_mode'] ?? 'AUTO'),
        );

        $publication->load(['campus', 'publisher']);
        $pubIst = $publication->published_at?->copy()->setTimezone('Asia/Kolkata')?->format('h:i A').' IST';
        $wingLabel = $publication->campus?->code ?: 'All Wings';

        if (! $publication->notifications_dispatched) {
            $schedIst = $publication->scheduled_dispatch_at?->copy()->setTimezone('Asia/Kolkata')?->format('H:i').' IST';
            $message = "{$wingLabel} published at {$pubIst}. Teacher alerts queued for Super Admin dispatch time ({$schedIst}).";
        } elseif ($publication->publish_kind === 'EDIT_DELTA') {
            $message = "{$wingLabel} updates published at {$pubIst}. Alerts sent to {$publication->notified_teachers_count} edited teacher(s).";
        } else {
            $message = "{$wingLabel} published at {$pubIst}. Alerts dispatched to {$publication->notified_teachers_count} teacher(s).";
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $publication,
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

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $singleWingId = ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null;
        $export = $this->textSetService->exportAsText(
            scheduleDate: $validated['schedule_date'],
            divisionId: $divisionId,
            campusId: $campusId ?? $singleWingId,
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

        if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode, $data['target_date'])) {
            return $denied;
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $singleWingId = ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null;
        $summary = $this->textSetService->cloneSet(
            sourceDate: $data['source_date'],
            targetDate: $data['target_date'],
            actorUserId: (int) $request->user()->id,
            divisionId: $divisionId,
            campusId: $campusId ?? $singleWingId,
            buildingCode: $buildingCode,
            mode: $data['mode'] ?? 'REPLACE_SCOPE',
            forceReplaceLogged: (bool) ($data['force_replace_logged'] ?? false),
        );

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    public function cloneWeek(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_week_start' => ['required', 'date_format:Y-m-d'],
            'target_week_start' => ['required', 'date_format:Y-m-d', 'different:source_week_start'],
            'ocs_division_id' => ['nullable', 'integer', 'exists:ocs_divisions,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_code' => ['nullable', 'string', 'max:32'],
            'mode' => ['nullable', 'string', 'in:REPLACE_SCOPE,APPEND_ONLY'],
            'days' => ['nullable', 'integer', 'min:1', 'max:7'],
            'force_replace_logged' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['force_replace_logged']) && ! $request->user()->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Super Admin can force-replace logged days.',
            ], 403);
        }

        $divisionId = isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null;
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        $buildingCode = $data['building_code'] ?? null;
        $dayCount = (int) ($data['days'] ?? 7);

        $srcBaseCheck = Carbon::createFromFormat('Y-m-d', $data['source_week_start']);
        $tgtBaseCheck = Carbon::createFromFormat('Y-m-d', $data['target_week_start']);
        if (! $srcBaseCheck || ! $tgtBaseCheck || (int) abs($srcBaseCheck->diffInDays($tgtBaseCheck, false)) < $dayCount) {
            return response()->json([
                'success' => false,
                'message' => 'Source and target week ranges cannot overlap. Choose a non-overlapping target week.',
            ], 422);
        }

        for ($offset = 0; $offset < $dayCount; $offset++) {
            $tDateCheck = $tgtBaseCheck->copy()->addDays($offset)->toDateString();
            if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode, $tDateCheck)) {
                return $denied;
            }
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $singleWingId = ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null;
        $summary = $this->textSetService->cloneWeek(
            sourceWeekStart: $data['source_week_start'],
            targetWeekStart: $data['target_week_start'],
            actorUserId: (int) $request->user()->id,
            divisionId: $divisionId,
            campusId: $campusId ?? $singleWingId,
            buildingCode: $buildingCode,
            mode: $data['mode'] ?? 'REPLACE_SCOPE',
            forceReplaceLogged: (bool) ($data['force_replace_logged'] ?? false),
            days: $dayCount,
        );

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    /**
     * Plan & create future OCS slots across multiple dates (skipping locked holidays,
     * approved leaves, and clashes; saving all valid dates cleanly as DRAFT).
     */
    public function storeBulkDates(Request $request): JsonResponse
    {
        if ($request->has('task_type')) {
            $raw = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('task_type')))) ?: '';
            $request->merge(['task_type' => trim($raw, '_')]);
        }
        TaskTypeOption::ensureDefaults();

        $taskTypeNorm = TaskTypeOption::normalizeCode((string) $request->input('task_type', ''));
        $isBreakBulk = in_array($taskTypeNorm, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
        $data = $request->validate([
            'dates' => ['nullable', 'array', 'min:1', 'max:31'],
            'dates.*' => ['date_format:Y-m-d'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'min:1', 'max:7'],
            'ocs_division_id' => ['nullable', 'integer', 'exists:ocs_divisions,id'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'building_id' => [$taskTypeNorm === 'LUNCH_BREAK' ? 'nullable' : 'required', 'integer', 'exists:buildings,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:128'],
            'short_class_label' => ['nullable', 'string', 'max:64'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'subject' => ['nullable', 'string', 'max:64'],
            'topic_name' => ['nullable', 'string', 'max:200'],
            'planned_lecture_ids' => ['nullable', 'array', 'max:31'],
            'planned_lecture_ids.*' => ['nullable', 'integer', 'exists:dsp_lectures,id'],
            'task_type' => ['required', 'string', 'max:32', \Illuminate\Validation\Rule::in(TaskTypeOption::activeCodes())],
            'is_self_study' => ['nullable', 'boolean'],
            'execution_campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'allow_clash' => ['nullable', 'boolean'],
        ]);

        if ($taskTypeNorm === 'ROOM_BREAK') {
            return response()->json([
                'success' => false,
                'message' => 'Use Room Breaks manager to configure classroom breaks.',
            ], 422);
        }

        $targetPairs = $this->expandPlanningDates($data);
        if (isset($targetPairs['error'])) {
            return $targetPairs['error'];
        }
        $dateLecturePairs = $targetPairs['pairs'];
        $dates = array_column($dateLecturePairs, 'date');

        $execCampusId = (int) ($data['execution_campus_id'] ?? $data['campus_id']);
        foreach ($dates as $checkDate) {
            if ($denied = $this->enforceWingScope($request->user(), (int) $data['campus_id'], isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null, null, $checkDate)) {
                return $denied;
            }
            if ($execCampusId !== (int) $data['campus_id']) {
                if ($deniedExec = $this->enforceWingScope($request->user(), $execCampusId, null, null, $checkDate)) {
                    return $deniedExec;
                }
            }
        }
        if ($taskTypeNorm !== 'LUNCH_BREAK' || ! empty($data['building_id'])) {
            if (! $this->validateLocationHierarchy($data)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Building/Room does not belong to the specified Campus.',
                ], 422);
            }
        }
        if (! empty($data['faculty_id'])) {
            if ($facultyErr = $this->validateFacultyAssignmentEligibility((int) $data['faculty_id'], (int) $data['campus_id'], $execCampusId)) {
                return $facultyErr;
            }
        }
        if (! empty($data['substitute_faculty_id'])) {
            if ($subErr = $this->validateFacultyAssignmentEligibility((int) $data['substitute_faculty_id'], (int) $data['campus_id'], $execCampusId)) {
                return $subErr;
            }
            if (! empty($data['faculty_id']) && (int) $data['substitute_faculty_id'] === (int) $data['faculty_id']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Substitute faculty must be different from the assigned faculty.',
                ], 422);
            }
        }

        $plannedLookup = [];
        if (! $isBreakBulk) {
            foreach ($dateLecturePairs as $pair) {
                $lid = $pair['lecture_id'];
                if ($lid === null || isset($plannedLookup[$lid])) {
                    continue;
                }
                $check = $this->resolveValidatedPlannedLecture($lid, (int) $data['campus_id']);
                if (isset($check['error'])) {
                    return $check['error'];
                }
                $plannedLookup[$lid] = $check;
            }
        }
        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $taskType = $taskTypeNorm;
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
        $resolvedMeta = $this->resolveBatchAndSubject($data);
        $allowClash = (bool) ($data['allow_clash'] ?? false);
        $calendarService = app(\App\Services\AcademicCalendarService::class);
        $defaultBldId = ! empty($data['building_id'])
            ? (int) $data['building_id']
            : (int) (Building::query()->where('campus_id', (int) $data['campus_id'])->orderBy('id')->value('id') ?? 0);

        $created = [];
        $skipped = [];
        $lecIdx = 0;
        $todayIst = now('Asia/Kolkata')->toDateString();
        $orderedLecIds = array_values(array_map(static fn ($v): ?int => $v ? (int) $v : null, $data['planned_lecture_ids'] ?? []));
        $isExplicitDatesMode = ! empty($data['dates']) && is_array($data['dates']);
        $derivedDayRule = \App\Services\WeeklySlotFrequencyService::dayRuleFromDates(array_column($dateLecturePairs, 'date'));

        foreach ($dateLecturePairs as $pair) {
            $targetDate = $pair['date'];
            if ($targetDate < $todayIst) {
                $skipped[] = ['date' => $targetDate, 'reason_code' => 'PAST_DATE', 'reason' => 'Past date skipped (planning only assigns today or upcoming dates)'];

                continue;
            }
            $holiday = $calendarService->activeDayOnDate($targetDate, (int) $data['campus_id']);
            if ($holiday !== null && $holiday->blocksSchedule()) {
                $skipped[] = ['date' => $targetDate, 'reason_code' => 'HOLIDAY_LOCKED', 'reason' => "{$holiday->day_type}: {$holiday->title}"];

                continue;
            }

            $outcome = Cache::lock("ocs_slot_write_{$targetDate}", 10)->block(5, function () use (
                $request,
                $data,
                $targetDate,
                $pair,
                $isExplicitDatesMode,
                $orderedLecIds,
                &$lecIdx,
                $isBreakBulk,
                $plannedLookup,
                $startTime,
                $endTime,
                $duration,
                $taskType,
                $resolvedMeta,
                $allowClash,
                $defaultBldId,
                $execCampusId,
                $derivedDayRule,
            ): array {
                $hasBulkSub = ! empty($data['substitute_faculty_id'])
                    && ! empty($data['faculty_id'])
                    && (int) $data['substitute_faculty_id'] !== (int) $data['faculty_id'];
                if (! empty($data['faculty_id']) && ! $isBreakBulk && ! $hasBulkSub) {
                    $activeLeave = $this->leaveService->activeFacultyLeave((int) $data['faculty_id'], $targetDate, $startTime, $endTime);
                    if ($activeLeave !== null) {
                        return ['skip' => ['date' => $targetDate, 'reason_code' => 'FACULTY_ON_LEAVE', 'reason' => "Teacher on {$activeLeave->leave_type} leave"]];
                    }
                }
                if (! empty($data['substitute_faculty_id']) && ! $isBreakBulk) {
                    $subLeave = $this->leaveService->activeFacultyLeave((int) $data['substitute_faculty_id'], $targetDate, $startTime, $endTime);
                    if ($subLeave !== null) {
                        return ['skip' => ['date' => $targetDate, 'reason_code' => 'SUBSTITUTE_ON_LEAVE', 'reason' => "Substitute on {$subLeave->leave_type} leave"]];
                    }
                }

                $clash = $this->clashService->detectForCandidate(
                    scheduleDate: $targetDate,
                    facultyId: isset($data['faculty_id']) ? (int) $data['faculty_id'] : null,
                    campusId: (int) $data['campus_id'],
                    buildingId: $defaultBldId > 0 ? $defaultBldId : null,
                    roomId: $taskType === 'LUNCH_BREAK' ? null : (isset($data['room_id']) ? (int) $data['room_id'] : null),
                    startTime: $startTime,
                    endTime: $endTime,
                    taskType: $taskType,
                    batchId: $resolvedMeta['batch_id'],
                    batchDisplay: $resolvedMeta['batch_display'],
                );
                if (! empty($clash['faculty_clashes'])) {
                    return ['skip' => ['date' => $targetDate, 'reason_code' => 'FACULTY_CLASH', 'reason' => 'Teacher time overlap']];
                }
                if ($clash['has_clash'] && ! $allowClash) {
                    return ['skip' => ['date' => $targetDate, 'reason_code' => 'CLASH', 'reason' => 'Room or batch clash']];
                }

                $rawLecId = $isBreakBulk
                    ? null
                    : ($isExplicitDatesMode ? ($orderedLecIds[$lecIdx] ?? null) : $pair['lecture_id']);
                $resolvedPlanned = $rawLecId !== null ? ($plannedLookup[$rawLecId] ?? ['id' => null, 'topic_label' => null]) : ['id' => null, 'topic_label' => null];
                $topicName = $isBreakBulk
                    ? null
                    : (isset($data['topic_name']) && trim((string) $data['topic_name']) !== ''
                        ? trim((string) $data['topic_name'])
                        : ($resolvedPlanned['topic_label'] ?? null));
                $dateObj = Carbon::createFromFormat('Y-m-d', $targetDate);

                $slot = DB::transaction(function () use ($request, $data, $targetDate, $dateObj, $resolvedMeta, $startTime, $endTime, $duration, $taskType, $resolvedPlanned, $topicName, $clash, $allowClash, $defaultBldId, $execCampusId, $derivedDayRule): OcsSlot {
                    $createdSlot = OcsSlot::query()->create([
                        'ocs_division_id' => $resolvedMeta['ocs_division_id'],
                        'schedule_date' => $targetDate,
                        'weekday' => $dateObj ? $dateObj->dayOfWeekIso : 1,
                        'campus_id' => (int) $data['campus_id'],
                        'building_id' => $defaultBldId > 0 ? $defaultBldId : null,
                        'room_id' => $taskType === 'LUNCH_BREAK' ? null : ($data['room_id'] ?? null),
                        'batch_id' => $resolvedMeta['batch_id'],
                        'batch_display' => $resolvedMeta['batch_display'],
                        'short_class_label' => $resolvedMeta['short_class_label'],
                        'faculty_id' => $data['faculty_id'] ?? null,
                        'substitute_faculty_id' => $data['substitute_faculty_id'] ?? null,
                        'subject' => $resolvedMeta['subject'],
                        'topic_name' => $topicName,
                        'planned_dsp_lecture_id' => $resolvedPlanned['id'],
                        'task_type' => $taskType,
                        'is_self_study' => filter_var($data['is_self_study'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'execution_campus_id' => $execCampusId,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'duration_minutes' => $duration,
                        'day_rule' => $derivedDayRule,
                        'status' => ScheduleStatus::DRAFT->value,
                        'has_unpublished_changes' => true,
                        'last_change_note' => 'Planned future slot',
                        'source' => 'OCS_GRID',
                        'is_clash_ignored' => $clash['has_clash'] && $allowClash,
                        'clash_summary' => $clash['has_clash'] ? $clash : null,
                    ]);
                    $this->syncService->syncSlot($createdSlot);

                    AuditTrail::query()->create([
                        'actor_user_id' => $request->user()->id,
                        'entity_type' => 'OcsSlot',
                        'entity_id' => $createdSlot->id,
                        'action' => 'CREATE_BULK_PLANNED_SLOT',
                        'new_values' => [
                            'schedule_date' => $targetDate,
                            'campus_id' => (int) $data['campus_id'],
                            'execution_campus_id' => $execCampusId,
                            'faculty_id' => $data['faculty_id'] ?? null,
                            'substitute_faculty_id' => $data['substitute_faculty_id'] ?? null,
                            'room_id' => $taskType === 'LUNCH_BREAK' ? null : ($data['room_id'] ?? null),
                            'batch_display' => $resolvedMeta['batch_display'],
                            'task_type' => $taskType,
                            'start_time' => $startTime,
                            'end_time' => $endTime,
                            'allow_clash' => $allowClash,
                            'planned_dsp_lecture_id' => $resolvedPlanned['id'],
                        ],
                    ]);

                    return $createdSlot;
                });

                $lecIdx++;

                return ['created' => [
                    'date' => $targetDate,
                    'slot_id' => $slot->id,
                    'planned_dsp_lecture_id' => $resolvedPlanned['id'],
                    'topic_name' => $topicName,
                ]];
            });

            if (isset($outcome['skip'])) {
                $skipped[] = $outcome['skip'];
            } else {
                $created[] = $outcome['created'];
            }
        }

        if ($created !== []) {
            $actualDayRule = \App\Services\WeeklySlotFrequencyService::dayRuleFromDates(array_column($created, 'date'));
            if ($actualDayRule !== $derivedDayRule) {
                $createdIds = array_column($created, 'slot_id');
                OcsSlot::query()->whereIn('id', $createdIds)->update(['day_rule' => $actualDayRule]);
                FacultyDprTask::query()->whereIn('ocs_slot_id', $createdIds)->update(['day_rule' => $actualDayRule]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => count($created).' slot(s) created (DRAFT)'.(count($skipped) > 0 ? ', '.count($skipped).' date(s) skipped.' : '.'),
            'data' => [
                'created_count' => count($created),
                'skipped_count' => count($skipped),
                'created' => $created,
                'skipped' => $skipped,
            ],
        ], count($created) > 0 ? 201 : 200);
    }

    public function dspPlanLectures(Request $request, DspPlan $plan): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $plan->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: lecture plan outside your assigned wing(s).',
            ], 403);
        }

        if (! Schema::hasTable('dsp_lectures')) {
            return response()->json(['success' => true, 'data' => ['plan_id' => $plan->id, 'lectures' => []]]);
        }

        $hasStatusCol = Schema::hasColumn('dsp_lectures', 'status');
        $lectures = DspLecture::query()
            ->where('dsp_plan_id', $plan->id)
            ->orderBy('week_no')
            ->orderBy('lecture_no')
            ->get()
            ->map(static fn (DspLecture $l): array => [
                'id' => (int) $l->id,
                'week_no' => $hasStatusCol ? (int) ($l->week_no ?: 1) : 1,
                'lecture_no' => (int) $l->lecture_no,
                'lecture_name' => $l->lecture_name ?: $l->topic_name,
                'topic_name' => $l->topic_name,
                'status' => $hasStatusCol ? (string) ($l->status ?: 'PENDING') : 'PENDING',
                'completion_pct' => $hasStatusCol ? (int) ($l->completion_pct ?? 0) : 0,
                'planned_minutes' => (int) ($l->planned_minutes ?: 80),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'plan_id' => (int) $plan->id,
                'plan_title' => $plan->title,
                'lectures' => $lectures,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{pairs?: list<array{date: string, lecture_id: ?int}>, error?: JsonResponse}
     */
    private function expandPlanningDates(array $data): array
    {
        $rawLecIds = array_values($data['planned_lecture_ids'] ?? []);
        if (! empty($data['dates']) && is_array($data['dates'])) {
            $pairsByDate = [];
            foreach (array_values($data['dates']) as $idx => $rawDate) {
                $d = trim((string) $rawDate);
                if ($d === '' || isset($pairsByDate[$d])) {
                    continue;
                }
                $pairsByDate[$d] = [
                    'date' => $d,
                    'lecture_id' => isset($rawLecIds[$idx]) && $rawLecIds[$idx] ? (int) $rawLecIds[$idx] : null,
                ];
            }
            ksort($pairsByDate);

            return ['pairs' => array_slice(array_values($pairsByDate), 0, 31)];
        }

        if (empty($data['date_from']) || empty($data['date_to'])) {
            return ['error' => response()->json(['success' => false, 'message' => 'Provide either dates[] or date_from + date_to.'], 422)];
        }

        $from = Carbon::createFromFormat('Y-m-d', (string) $data['date_from']);
        $to = Carbon::createFromFormat('Y-m-d', (string) $data['date_to']);
        if (! $from || ! $to || $from->diffInDays($to) > 60) {
            return ['error' => response()->json(['success' => false, 'message' => 'Date range must be 60 days or fewer.'], 422)];
        }

        $weekdays = ! empty($data['weekdays']) && is_array($data['weekdays'])
            ? array_values(array_unique(array_map('intval', $data['weekdays'])))
            : [1, 2, 3, 4, 5, 6];

        $out = [];
        $i = 0;
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            if (in_array($d->dayOfWeekIso, $weekdays, true)) {
                $out[] = [
                    'date' => $d->toDateString(),
                    'lecture_id' => isset($rawLecIds[$i]) && $rawLecIds[$i] ? (int) $rawLecIds[$i] : null,
                ];
                $i++;
            }
            if (count($out) >= 31) {
                break;
            }
        }

        if ($out === []) {
            return ['error' => response()->json(['success' => false, 'message' => 'No dates match the selected range and weekdays.'], 422)];
        }

        return ['pairs' => $out];
    }

    /**
     * @return array{id: ?int, topic_label: ?string, error?: JsonResponse}
     */
    private function resolveValidatedPlannedLecture(?int $lectureId, int $campusId): array
    {
        if ($lectureId === null || $lectureId <= 0 || ! Schema::hasTable('dsp_lectures')) {
            return ['id' => null, 'topic_label' => null];
        }

        $lecture = DspLecture::query()->with('plan:id,campus_id,status,is_master_plan')->find($lectureId);
        if ($lecture === null || $lecture->plan === null) {
            return ['error' => response()->json(['success' => false, 'message' => 'Selected lecture plan entry was not found.'], 422)];
        }
        if ((int) $lecture->plan->campus_id !== $campusId) {
            return ['error' => response()->json(['success' => false, 'message' => 'Forbidden: selected lecture belongs to a different wing.'], 403)];
        }
        if ((string) ($lecture->plan->status ?? 'ACTIVE') !== 'ACTIVE' || ! empty($lecture->plan->is_master_plan)) {
            return ['error' => response()->json(['success' => false, 'message' => 'Selected lecture must belong to an active batch DSP plan.'], 422)];
        }

        $label = trim((string) ($lecture->lecture_name ?: $lecture->topic_name));
        $topicLabel = $label !== '' ? "L{$lecture->lecture_no}: {$label}" : "Lecture {$lecture->lecture_no}";

        return ['id' => (int) $lecture->id, 'topic_label' => mb_substr($topicLabel, 0, 200)];
    }

    public function applyTextSet(ApplyOcsTextSetRequest $request): JsonResponse
    {
        $data = $request->validated();
        $divisionId = isset($data['ocs_division_id']) ? (int) $data['ocs_division_id'] : null;
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        $buildingCode = $data['building_code'] ?? null;

        if ($denied = $this->enforceWingScope($request->user(), $campusId, $divisionId, $buildingCode, $data['target_date'])) {
            return $denied;
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $singleWingId = ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null;
        $publishStage = isset($data['publish_stage'])
            ? PublicationStage::from($data['publish_stage'])
            : null;

        $result = $this->textSetService->applyTextSet(
            targetDate: $data['target_date'],
            rawText: $data['raw_text'],
            actorUserId: (int) $request->user()->id,
            divisionId: $divisionId,
            campusId: $campusId ?? $singleWingId,
            buildingCode: $buildingCode,
            mode: $data['mode'] ?? 'REPLACE_SCOPE',
            dryRun: (bool) ($data['dry_run'] ?? false),
            forceReplaceLogged: (bool) ($data['force_replace_logged'] ?? false),
            publishStage: $publishStage,
        );

        $result = $this->redactClashForWing(
            $result,
            $request->user()->wingRestrictedCampusIds(),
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
        ?string $scheduleDate = null,
    ): ?JsonResponse {
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds === null) {
            return null;
        }

        $dateStr = $scheduleDate ?: now('Asia/Kolkata')->toDateString();
        $coveringIds = $this->leaveService->coveringCampusIdsForScheduler($user, $dateStr);
        $allowedIds = array_values(array_unique(array_merge(
            array_filter($wingCampusIds, static fn (int $id): bool => $id > 0),
            $coveringIds,
        )));
        if ($allowedIds === []) {
            $allowedIds = [-1];
        }

        if ($campusId !== null && $campusId > 0 && ! in_array($campusId, $allowedIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }

        if ($divisionId !== null && $divisionId > 0) {
            $divCampusId = OcsDivision::query()->whereKey($divisionId)->value('campus_id');
            if ($divCampusId !== null && ! in_array((int) $divCampusId, $allowedIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected OCS Division belongs to another wing.',
                ], 403);
            }
        }

        if ($buildingCode !== null && trim($buildingCode) !== '' && strtoupper(trim($buildingCode)) !== 'ALL') {
            $bldCampusIds = Building::query()
                ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('campus_id', $campusId))
                ->whereRaw('UPPER(code) = ?', [strtoupper(trim($buildingCode))])
                ->pluck('campus_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            if ($bldCampusIds !== [] && array_intersect($bldCampusIds, $allowedIds) === []) {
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

        if (! empty($data['ocs_division_id'])) {
            $division = OcsDivision::query()->find((int) $data['ocs_division_id']);
            if ($division === null || (int) $division->campus_id !== $campusId) {
                return false;
            }
        }

        if (! empty($data['batch_id'])) {
            $batch = Batch::query()->find((int) $data['batch_id']);
            if ($batch === null || (int) $batch->campus_id !== $campusId) {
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

        $normalizedTaskType = TaskTypeOption::normalizeCode($data['task_type'] ?? '');
        if (in_array($normalizedTaskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)) {
            $submittedSubject = isset($data['subject']) && trim((string) $data['subject']) !== ''
                ? trim((string) $data['subject'])
                : null;
            $isRoomBreak = $normalizedTaskType === 'ROOM_BREAK';

            return [
                'ocs_division_id' => $divisionId,
                'batch_id' => null,
                'batch_display' => $batchDisplay ?? ($isRoomBreak ? 'ROOM BREAK' : 'LUNCH BREAK'),
                'short_class_label' => $shortLabel ?? ($isRoomBreak ? 'BREAK' : 'LUNCH'),
                'subject' => $submittedSubject,
            ];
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
     * Group OCS matrix into Morning Shift & Second/Evening Shift per Division matching the official PDF layout,
     * splitting dynamically at each wing's configured Lunch Start window.
     *
     * @param  Collection<int, OcsDivision>  $matchingDivisions
     * @param  Collection<int, OcsSlot>  $slots
     * @return list<array<string, mixed>>
     */
    private function buildPdfDivisions(
        Collection $matchingDivisions,
        Collection $slots,
        ?OperationalPolicy $globalPolicy = null,
        ?string $dateYmd = null,
    ): array {
        $resolvedDate = $dateYmd ?? $slots->first()?->schedule_date?->toDateString();
        $globalPolicy ??= ($resolvedDate !== null ? OperationalPolicy::forDate($resolvedDate) : OperationalPolicy::current());
        $pdfRoomIds = $slots->pluck('room_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $pdfRoomBreaksMap = ($resolvedDate !== null && $pdfRoomIds !== [])
            ? $this->roomBreakService->effectiveBreaksByRoomIds($pdfRoomIds, $resolvedDate)
            : [];
        $pdfSlotDates = $slots->map(static fn (OcsSlot $s): string => $s->schedule_date->toDateString())->filter()->unique()->values();
        $pdfLeaveMap = $pdfSlotDates->isNotEmpty()
            ? $this->leaveService->activeLeavesMapForRange((string) $pdfSlotDates->min(), (string) $pdfSlotDates->max())
            : ['by_faculty_date' => [], 'by_user_date' => []];
        $grouped = [];

        foreach ($matchingDivisions as $div) {
            $grouped[$div->id] = [
                'division' => $div,
                'campus' => $div->campus,
                'slots' => collect(),
            ];
        }

        foreach ($slots as $s) {
            $divKey = $s->ocs_division_id ?? $s->batch?->ocs_division_id;
            if ($divKey !== null && isset($grouped[$divKey])) {
                $grouped[$divKey]['slots']->push($s);

                continue;
            }
            $unKey = 'GENERAL_'.($s->campus_id ?? 0);
            if (! isset($grouped[$unKey])) {
                $campus = $s->campus;
                $pseudoDiv = new OcsDivision([
                    'campus_id' => $s->campus_id,
                    'code' => ($campus?->code ?? 'GEN').'_SHARED',
                    'name' => ($campus?->short_name ?? $campus?->code ?? 'Campus').' Shared / Unassigned Division',
                    'stream' => 'ALL',
                ]);
                $pseudoDiv->id = 0;
                $pseudoDiv->setRelation('campus', $campus);
                $grouped[$unKey] = [
                    'division' => $pseudoDiv,
                    'campus' => $campus,
                    'slots' => collect(),
                ];
            }
            $grouped[$unKey]['slots']->push($s);
        }

        $result = [];

        foreach ($grouped as $entry) {
            /** @var OcsDivision $div */
            $div = $entry['division'];
            /** @var Collection<int, OcsSlot> $divSlots */
            $divSlots = $entry['slots'];
            if ($divSlots->isEmpty()) {
                continue;
            }

            $campusModel = $entry['campus'] ?? $divSlots->first()?->campus;
            $effPolicy = $campusModel !== null
                ? $campusModel->effectiveBreakPolicy($globalPolicy, $resolvedDate)
                : [
                    'lunch_break_enabled' => (bool) $globalPolicy->lunch_break_enabled,
                    'lunch_window_start' => $globalPolicy->lunch_window_start,
                    'lunch_window_end' => $globalPolicy->lunch_window_end,
                    'mid_break_max_minutes' => (int) $globalPolicy->mid_break_max_minutes,
                    'cross_wing_transit_max_minutes' => (int) ($globalPolicy->cross_wing_transit_max_minutes ?? 20),
                    'is_wing_override' => false,
                ];
            $lunchEnabled = (bool) ($effPolicy['lunch_break_enabled'] ?? true);
            $lunchStart = $effPolicy['lunch_window_start'];
            $lunchEnd = $effPolicy['lunch_window_end'];

            $morningSlots = collect();
            $eveningSlots = collect();

            foreach ($divSlots as $s) {
                $start = substr((string) $s->start_time, 0, 5);
                if (! $lunchEnabled || $start < $lunchStart) {
                    $morningSlots->push($s);
                } else {
                    $eveningSlots->push($s);
                }
            }

            $resolveColKey = static function (OcsSlot $s): string {
                if ($s->room_id !== null) {
                    return 'R'.$s->room_id;
                }
                $batchKey = strtoupper(trim((string) ($s->batch_display ?: $s->subject ?: 'COMMON')));

                return 'C'.($s->campus_id ?? 0).'::'.($s->building_id ?? 0).'::'.$batchKey;
            };

            $serializeShift = function (Collection $shiftSlots) use ($resolveColKey, $pdfRoomBreaksMap, $pdfLeaveMap): ?array {
                if ($shiftSlots->isEmpty()) {
                    return null;
                }

                $colGroups = [];
                foreach ($shiftSlots as $s) {
                    $colKey = $resolveColKey($s);
                    if (! isset($colGroups[$colKey])) {
                        $floorInfo = $s->room?->floor_label !== null
                            ? ['floor_number' => (int) ($s->room->floor_number ?? 99), 'floor_label' => $s->room->floor_label]
                            : RoomFloorResolver::resolve($s->building?->code, $s->room?->room_no);
                        $colGroups[$colKey] = [
                            'col_key' => $colKey,
                            'campus_code' => $s->campus?->code,
                            'building_id' => $s->building_id,
                            'building_code' => $s->building?->code,
                            'building_name' => $s->building?->name,
                            'room_id' => $s->room_id,
                            'room_no' => $s->room?->room_no ?: 'COMMON',
                            'floor_number' => $floorInfo['floor_number'],
                            'floor_label' => $floorInfo['floor_label'],
                            '_batches' => [],
                            '_classes' => [],
                            'batch_display' => '—',
                            'short_class_label' => '—',
                            'has_unpublished_changes' => false,
                            'slots_count' => 0,
                        ];
                    }
                    $bName = trim((string) ($s->batch_display ?? ''));
                    if ($bName !== '' && ! in_array($bName, $colGroups[$colKey]['_batches'], true)) {
                        $colGroups[$colKey]['_batches'][] = $bName;
                    }
                    $cLabel = trim((string) ($s->short_class_label ?: $s->batch?->short_class_label ?: ''));
                    if ($cLabel !== '' && ! in_array($cLabel, $colGroups[$colKey]['_classes'], true)) {
                        $colGroups[$colKey]['_classes'][] = $cLabel;
                    }
                    $colGroups[$colKey]['slots_count']++;
                    if ($s->has_unpublished_changes || $s->status === ScheduleStatus::DRAFT) {
                        $colGroups[$colKey]['has_unpublished_changes'] = true;
                    }
                }

                $columns = array_map(function (array $c) use ($pdfRoomBreaksMap): array {
                    $c['batch_display'] = $c['_batches'] !== [] ? implode(' / ', $c['_batches']) : '—';
                    $c['short_class_label'] = $c['_classes'] !== [] ? implode(' / ', $c['_classes']) : '—';
                    $rid = (int) ($c['room_id'] ?? 0);
                    $rBreaks = $rid > 0 ? ($pdfRoomBreaksMap[$rid] ?? []) : [];
                    $c['break_slots'] = $rBreaks;
                    $rLunch = collect($rBreaks)->firstWhere('break_kind', 'LUNCH_BREAK');
                    $c['lunch_break_window'] = is_array($rLunch) ? ($rLunch['window'] ?? null) : null;
                    unset($c['_batches'], $c['_classes']);

                    return $c;
                }, array_values($colGroups));

                usort($columns, function (array $a, array $b): int {
                    $cmpB = strcmp((string) $a['building_code'], (string) $b['building_code']);
                    if ($cmpB !== 0) {
                        return $cmpB;
                    }
                    $cmpF = (int) $a['floor_number'] <=> (int) $b['floor_number'];
                    if ($cmpF !== 0) {
                        return $cmpF;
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
                    $colKey = $resolveColKey($s);
                    $timeKey = substr((string) $s->start_time, 0, 5).'-'.substr((string) $s->end_time, 0, 5);
                    $cellKey = "{$timeKey}::{$colKey}";
                    $sDate = $s->schedule_date->toDateString();
                    $cellLeave = $s->faculty_id !== null && ! in_array($s->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
                        ? $this->leaveService->matchLeaveFromMap($pdfLeaveMap, (int) $s->faculty_id, null, $sDate, (string) $s->start_time, (string) $s->end_time)
                        : null;

                    $cells[$cellKey][] = [
                        'id' => $s->id,
                        'faculty_id' => $s->faculty_id,
                        'faculty_code' => $s->faculty?->faculty_code,
                        'faculty_name' => $s->faculty?->name,
                        'substitute_faculty_id' => $s->substitute_faculty_id,
                        'substitute_faculty_code' => $s->substituteFaculty?->faculty_code,
                        'substitute_faculty_name' => $s->substituteFaculty?->name,
                        'faculty_on_leave' => $cellLeave !== null,
                        'leave_type' => $cellLeave?->leave_type,
                        'coverage_status' => $cellLeave === null ? 'ON_SCHEDULE' : ($s->substitute_faculty_id !== null ? 'COVERED' : 'NEEDS_SUBSTITUTE'),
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

            $lunchEnabled = (bool) ($effPolicy['lunch_break_enabled'] ?? true);
            $result[] = [
                'division_id' => $div->id,
                'division_code' => $div->code,
                'division_name' => $div->name,
                'campus_id' => $div->campus_id,
                'campus_code' => $campusModel?->code,
                'stream' => $div->stream,
                'lunch_break_enabled' => $lunchEnabled,
                'lunch_window_start' => $lunchStart,
                'lunch_window_end' => $lunchEnd,
                'lunch_label' => $lunchEnabled
                    ? "LUNCH BREAK · {$lunchStart}–{$lunchEnd} (".($campusModel?->code ?? 'WING').')'
                    : null,
                'is_wing_lunch_override' => (bool) $effPolicy['is_wing_override'],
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
     * Build official PDF "Buildings View" grouping Campus -> Building -> Floor -> Rooms (Scheduled vs Free Room)
     * paired with assigned Floor Incharges stationed on that floor.
     *
     * @param  Collection<int, Building>  $buildings
     * @param  Collection<int, Room>  $rooms
     * @param  Collection<int, OcsSlot>  $slots
     * @return list<array<string, mixed>>
     */
    private function buildBuildingsFloorView(
        Collection $buildings,
        Collection $rooms,
        string $date,
        ?OperationalPolicy $globalPolicy = null,
    ): array {
        $globalPolicy ??= OperationalPolicy::forDate($date);
        $campusIds = $buildings->pluck('campus_id')->unique()->values()->all();
        $buildingIds = $buildings->pluck('id')->unique()->values()->all();
        $floorIncharges = $campusIds === []
            ? collect()
            : User::query()
                ->with('assignedBuildings:id,campus_id')
                ->where('role', UserRole::FLOOR_INCHARGE->value)
                ->where('is_active', true)
                ->get(['id', 'name', 'campus_id', 'assigned_building_id', 'assigned_floor', 'visibility_mode', 'visible_campus_ids']);

        // Load ALL non-cancelled slots inside these buildings on $date across all streams so rooms are never mislabeled SELF_STUDY
        $allBldSlots = $buildingIds === []
            ? collect()
            : OcsSlot::query()
                ->with(['faculty:id,faculty_code', 'ocsDivision:id,code'])
                ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
                ->whereIn('building_id', $buildingIds)
                ->whereNotNull('room_id')
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->orderBy('start_time')
                ->get();

        $slotsByRoom = $allBldSlots->groupBy('room_id');
        $allBldRoomIds = $rooms->pluck('id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $bldRoomBreaksMap = $this->roomBreakService->effectiveBreaksByRoomIds($allBldRoomIds, $date);
        $roomsByBld = $rooms->groupBy('building_id');

        $out = [];
        foreach ($buildings as $bld) {
            /** @var Collection<int, Room> $bldRooms */
            $bldRooms = $roomsByBld->get($bld->id, collect());
            if ($bldRooms->isEmpty()) {
                continue;
            }

            $effPolicy = $bld->campus?->effectiveBreakPolicy($globalPolicy, $date);
            $wingLunchStart = $effPolicy['lunch_window_start'] ?? $globalPolicy->lunch_window_start;

            $floorsMap = [];
            foreach ($bldRooms as $room) {
                $floorInfo = $room->floor_label !== null
                    ? ['floor_number' => (int) ($room->floor_number ?? 99), 'floor_label' => $room->floor_label]
                    : RoomFloorResolver::resolve($bld->code, $room->room_no);

                $fNum = $floorInfo['floor_number'];
                $fLabel = $floorInfo['floor_label'];

                $rBreaks = $bldRoomBreaksMap[$room->id] ?? [];
                $rLunchBreak = collect($rBreaks)->firstWhere('break_kind', 'LUNCH_BREAK');
                $wingLunchEnabled = (bool) ($effPolicy['lunch_break_enabled'] ?? $globalPolicy->lunch_break_enabled ?? true);
                $hasRoomLunch = is_array($rLunchBreak) && ! empty($rLunchBreak['start_time']);
                $lunchStart = $hasRoomLunch
                    ? (string) $rLunchBreak['start_time']
                    : $wingLunchStart;

                /** @var Collection<int, OcsSlot> $rSlots */
                $rSlots = $slotsByRoom->get($room->id, collect())
                    ->filter(fn (OcsSlot $s): bool => ! in_array($s->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true));
                $mSlots = ($hasRoomLunch || $wingLunchEnabled)
                    ? $rSlots->filter(fn (OcsSlot $s): bool => substr((string) $s->start_time, 0, 5) < $lunchStart)
                    : $rSlots;
                $eSlots = ($hasRoomLunch || $wingLunchEnabled)
                    ? $rSlots->filter(fn (OcsSlot $s): bool => substr((string) $s->start_time, 0, 5) >= $lunchStart)
                    : collect();
                $mSlot = $mSlots->first();
                $eSlot = $eSlots->first();

                if (! isset($floorsMap[$fLabel])) {
                    $matchingIncharges = $floorIncharges
                        ->filter(function (User $u) use ($bld, $fLabel): bool {
                            if (! $u->isVisibleInCampus((int) $bld->campus_id)) {
                                return false;
                            }
                            $assignedIds = $u->assignedBuildingIds();
                            if ((int) $u->campus_id === (int) $bld->campus_id && $assignedIds !== [] && ! in_array((int) $bld->id, $assignedIds, true)) {
                                return false;
                            }
                            if ($u->assigned_floor !== null && trim($u->assigned_floor) !== '' && strcasecmp(trim($u->assigned_floor), trim($fLabel)) !== 0) {
                                return false;
                            }

                            return true;
                        })
                        ->map(fn (User $u): array => [
                            'id' => $u->id,
                            'name' => $u->name,
                            'scope_type' => ($u->assigned_floor !== null && trim($u->assigned_floor) !== '')
                                ? 'FLOOR'
                                : ($u->assignedBuildingIds() !== [] ? 'BUILDING' : 'CAMPUS'),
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

                $summarizeBatches = static fn (Collection $list): ?string => $list->pluck('batch_display')->filter()->unique()->implode(' / ') ?: null;
                $summarizeFac = static fn (Collection $list): ?string => $list->map(fn (OcsSlot $s): ?string => $s->faculty?->faculty_code)->filter()->unique()->implode(' / ') ?: null;

                $floorsMap[$fLabel]['rooms'][] = [
                    'room_id' => $room->id,
                    'room_no' => $room->room_no,
                    'room_type' => $room->room_type,
                    'morning_status' => $mSlot ? ($mSlot->task_type === 'VIDEO_RECORDING' ? 'RECORDING' : TaskTypeOption::labelFor($mSlot->task_type)) : 'FREE',
                    'morning_batch' => $summarizeBatches($mSlots),
                    'morning_faculty' => $summarizeFac($mSlots),
                    'morning_slots_count' => $mSlots->count(),
                    'evening_status' => $eSlot ? ($eSlot->task_type === 'VIDEO_RECORDING' ? 'RECORDING' : TaskTypeOption::labelFor($eSlot->task_type)) : 'FREE',
                    'evening_batch' => $summarizeBatches($eSlots),
                    'evening_faculty' => $summarizeFac($eSlots),
                    'evening_slots_count' => $eSlots->count(),
                    'break_slots' => $rBreaks,
                    'lunch_break_window' => is_array($rLunchBreak) ? ($rLunchBreak['window'] ?? null) : null,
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
    private function buildAuxiliaryAndSsmDuties(
        string $date,
        Collection $matchingDivisions,
        int $campusId,
        int|array|null $wingCampusId = null,
    ): array {
        $allowedIds = is_array($wingCampusId)
            ? array_values(array_unique(array_map('intval', $wingCampusId)))
            : ($wingCampusId !== null ? [(int) $wingCampusId] : null);
        $campusIds = $campusId > 0
            ? ($allowedIds !== null && ! in_array($campusId, $allowedIds, true) ? [-1] : [$campusId])
            : ($allowedIds !== null
                ? ($allowedIds !== [] ? $allowedIds : [-1])
                : $matchingDivisions->pluck('campus_id')->unique()->values()->all());

        $tasks = FacultyDprTask::query()
            ->with(['faculty', 'campus', 'building', 'room'])
            ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK', 'SELF_REPORTING'])
            ->whereNull('ocs_slot_id')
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
            ->with(['user:id,is_active,role,is_super_admin', 'campusAssignments'])
            ->find($facultyId);

        if ($assignedFac === null) {
            return null;
        }

        if ($assignedFac->user !== null && (
            $assignedFac->user->is_super_admin
            || in_array($assignedFac->user->role?->value, ['ADMIN_HEAD', 'PLATFORM_OWNER'], true)
        )) {
            return response()->json([
                'success' => false,
                'message' => "Account {$assignedFac->name} is a Super Admin / Platform Owner and cannot be assigned as a teaching faculty slot.",
            ], 422);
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

    public function masterPdf(Request $request): Response|JsonResponse
    {
        $request->merge(['mode' => 'full']);
        $payload = $this->buildMatrixPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $filtered = $this->filterMatrixPayloadForExport($payload, $request);

        $pdf = Pdf::loadView('pdf.ocs_master_sheet', $filtered)
            ->setPaper('a4', 'portrait');

        $dateStr = (string) ($filtered['schedule_date'] ?? now('Asia/Kolkata')->toDateString());
        $filename = "PCP_OCS_Master_Sheet_{$dateStr}.pdf";

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function exportExcel(Request $request): StreamedResponse|JsonResponse
    {
        $request->merge(['mode' => 'full']);
        $payload = $this->buildMatrixPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $filtered = $this->filterMatrixPayloadForExport($payload, $request);
        $dateStr = (string) ($filtered['schedule_date'] ?? now('Asia/Kolkata')->toDateString());
        $sanitize = static function (mixed $v): mixed {
            if (! is_string($v)) {
                return $v;
            }
            $trimmed = ltrim($v, " \t\r\n");
            if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
                return "'".$v;
            }
            if ($v !== '' && in_array($v[0], ["\t", "\r", "\n"], true)) {
                return "'".$v;
            }

            return $v;
        };

        $spreadsheet = new Spreadsheet;
        $sheetIdx = 0;
        $usedTitles = [];
        $uniqueTitle = static function (string $raw) use (&$usedTitles): string {
            $base = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', trim($raw)) ?: 'SHEET';
            $cand = substr($base, 0, 28);
            $n = 1;
            while (isset($usedTitles[strtoupper($cand)])) {
                $cand = substr($base, 0, 25)."_{$n}";
                $n++;
            }
            $usedTitles[strtoupper($cand)] = true;

            return $cand;
        };

        foreach ($filtered['pdf_divisions'] as $divBlock) {
            $sheet = $sheetIdx === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheetIdx++;
            $sheet->setTitle($uniqueTitle((string) $divBlock['division_code']));

            $sheet->setCellValue('A1', $sanitize("{$divBlock['division_code']} — {$divBlock['division_name']} ({$dateStr})"));
            $sheet->setCellValue('B1', $sanitize((string) ($divBlock['lunch_label'] ?? '')));
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(11);
            $sheet->getStyle('B1')->getFont()->setBold(true)->getColor()->setARGB('FF78350F');

            $row = 3;
            foreach ([['label' => 'Morning / Pre-Lunch Shift', 'shift' => $divBlock['morning']], ['label' => 'Second / Post-Lunch Shift', 'shift' => $divBlock['evening']]] as $sIdx => $wrap) {
                if ($sIdx === 1 && ! empty($divBlock['lunch_label']) && ! empty($divBlock['evening']['columns'])) {
                    $lunchColCount = max(3, count($divBlock['morning']['columns'] ?? []) + 1, count($divBlock['evening']['columns'] ?? []) + 1);
                    $lastCol = Coordinate::stringFromColumnIndex($lunchColCount);
                    $sheet->setCellValue("A{$row}", $sanitize((string) $divBlock['lunch_label']));
                    $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
                    $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['argb' => 'FF78350F']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFEF9C3']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFD97706']]],
                    ]);
                    $row += 2;
                }

                $shift = $wrap['shift'];
                if (empty($shift)) {
                    continue;
                }

                $colCount = count($shift['columns']) + 1;
                $lastCol = Coordinate::stringFromColumnIndex($colCount);
                $sheet->setCellValue("A{$row}", $sanitize("{$wrap['label']} ({$shift['slots_count']} slots)"));
                $sheet->getStyle("A{$row}")->getFont()->setBold(true)->getColor()->setARGB('FF3B4FBF');
                $row++;

                $h1 = ['DIV / BLDG'];
                $h2 = ['Room No.'];
                $h3 = ['Batch'];
                $h4 = ['Time / Class'];
                foreach ($shift['columns'] as $col) {
                    $h1[] = $sanitize("{$divBlock['division_code']} · {$col['building_code']} ({$col['floor_label']})");
                    $h2[] = $sanitize($col['room_no']);
                    $h3[] = $sanitize($col['batch_display']);
                    $h4[] = $sanitize($col['short_class_label']);
                }
                $sheet->fromArray([$h1, $h2, $h3, $h4], null, "A{$row}");
                $sheet->getStyle("A{$row}:{$lastCol}".($row + 1))->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF010440']],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF94A3B8']]],
                ]);
                $sheet->getStyle('A'.($row + 2).":{$lastCol}".($row + 3))->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => 'FF010440']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFEEF3D3']],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFCBD5E1']]],
                ]);
                $row += 4;

                foreach ($shift['time_rows'] as $timeKey) {
                    $dataRow = [$timeKey];
                    foreach ($shift['columns'] as $col) {
                        $items = $shift['cells']["{$timeKey}::{$col['col_key']}"] ?? [];
                        $lines = [];
                        foreach ($items as $cell) {
                            $fac = $cell['faculty_code'] ?: 'UNASSIGNED';
                            $subj = $cell['subject'] ?: ($cell['task_label'] ?? 'Class');
                            $tag = (! empty($cell['has_fac_clash']) || ! empty($cell['has_room_clash']) || ! empty($cell['has_batch_clash']))
                                ? ' [CLASH]'
                                : ((! empty($cell['has_unpublished_changes']) || ($cell['status'] ?? '') === 'DRAFT') ? ' [DRAFT]' : '');
                            $lines[] = trim("{$fac} · {$subj}{$tag}".(! empty($cell['batch_display']) ? " ({$cell['batch_display']})" : ''));
                        }
                        $dataRow[] = $sanitize(implode("\n", $lines));
                    }
                    $sheet->fromArray([$dataRow], null, "A{$row}");
                    $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                        'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFCBD5E1']]],
                    ]);
                    $sheet->getStyle("A{$row}")->getFont()->setBold(true);
                    $row++;
                }
                $row++;
            }

            $sheet->getColumnDimension('A')->setWidth(15);
            $maxSheetCols = max(2, count($divBlock['morning']['columns'] ?? []), count($divBlock['evening']['columns'] ?? [])) + 1;
            for ($ci = 2; $ci <= $maxSheetCols; $ci++) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($ci))->setWidth(24);
            }
        }

        if ($sheetIdx === 0) {
            $emptySheet = $spreadsheet->getActiveSheet();
            $emptySheet->setTitle('OCS_EMPTY');
            $emptySheet->fromArray([['Message'], ["No OCS slots found for {$dateStr}."]], null, 'A1');
        } elseif (! empty($filtered['buildings_floor_view'])) {
            $bSheet = $spreadsheet->createSheet();
            $bSheet->setTitle($uniqueTitle('BUILDINGS_FLOOR_VIEW'));
            $bSheet->fromArray([['Campus', 'Building', 'Floor', 'Floor Incharges', 'Room', 'Type', 'Morning Status', 'Morning Faculty', 'Morning Batch', 'Post-Lunch Status', 'Post-Lunch Faculty', 'Post-Lunch Batch']], null, 'A1');
            $r = 2;
            foreach ($filtered['buildings_floor_view'] as $bld) {
                foreach ($bld['floors'] as $fl) {
                    $fiNames = implode(', ', array_column($fl['floor_incharges'] ?? [], 'name'));
                    foreach ($fl['rooms'] as $rm) {
                        $bSheet->fromArray([[
                            $sanitize($bld['campus_code']),
                            $sanitize($bld['building_code']),
                            $sanitize($fl['floor_label']),
                            $sanitize($fiNames),
                            $sanitize($rm['room_no']),
                            $sanitize($rm['room_type']),
                            $sanitize($rm['morning_status']),
                            $sanitize($rm['morning_faculty'] ?? ''),
                            $sanitize($rm['morning_batch'] ?? ''),
                            $sanitize($rm['evening_status']),
                            $sanitize($rm['evening_faculty'] ?? ''),
                            $sanitize($rm['evening_batch'] ?? ''),
                        ]], null, "A{$r}");
                        $r++;
                    }
                }
            }
        }

        $filename = "PCP_OCS_Master_{$dateStr}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Apply optional building_code / floor_label display filters cleanly for PDF / Excel exports.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function filterMatrixPayloadForExport(array $payload, Request $request): array
    {
        $bldCode = trim((string) $request->query('building_code', ''));
        $floorLabel = trim((string) $request->query('floor_label', ''));
        $hasBldFilter = $bldCode !== '' && strtoupper($bldCode) !== 'ALL';
        $hasFloorFilter = $floorLabel !== '' && strtoupper($floorLabel) !== 'ALL';

        $pdfDivisions = $payload['pdf_divisions'] ?? [];
        if ($hasBldFilter || $hasFloorFilter) {
            $filteredDivisions = [];
            foreach ($pdfDivisions as $divBlock) {
                foreach (['morning', 'evening'] as $sk) {
                    if (empty($divBlock[$sk])) {
                        continue;
                    }
                    $cols = array_values(array_filter(
                        $divBlock[$sk]['columns'] ?? [],
                        static fn (array $c): bool => (! $hasBldFilter || strcasecmp((string) ($c['building_code'] ?? ''), $bldCode) === 0)
                            && (! $hasFloorFilter || strcasecmp((string) ($c['floor_label'] ?? ''), $floorLabel) === 0),
                    ));
                    if ($cols === []) {
                        $divBlock[$sk] = null;
                    } else {
                        $divBlock[$sk]['columns'] = $cols;
                    }
                }
                if (! empty($divBlock['morning']) || ! empty($divBlock['evening'])) {
                    $filteredDivisions[] = $divBlock;
                }
            }
            $pdfDivisions = $filteredDivisions;
        }

        $bldView = $payload['buildings_floor_view'] ?? [];
        if ($hasBldFilter || $hasFloorFilter) {
            $filteredBlds = [];
            foreach ($bldView as $b) {
                if ($hasBldFilter && strcasecmp((string) ($b['building_code'] ?? ''), $bldCode) !== 0) {
                    continue;
                }
                if ($hasFloorFilter) {
                    $b['floors'] = array_values(array_filter(
                        $b['floors'] ?? [],
                        static fn (array $fl): bool => strcasecmp((string) ($fl['floor_label'] ?? ''), $floorLabel) === 0,
                    ));
                }
                if (! empty($b['floors'])) {
                    $filteredBlds[] = $b;
                }
            }
            $bldView = $filteredBlds;
        }

        $scopeParts = [];
        $scopeParts[] = ! empty($payload['division']) ? ($payload['division']->name ?? $payload['division']['name'] ?? 'Division') : 'All Divisions';
        if ($hasBldFilter) {
            $scopeParts[] = "Block {$bldCode}";
        }
        if ($hasFloorFilter) {
            $scopeParts[] = $floorLabel;
        }

        $filteredSlotsCount = count($payload['slots'] ?? []);
        if ($hasBldFilter || $hasFloorFilter) {
            $filteredSlotsCount = 0;
            foreach ($pdfDivisions as $db) {
                foreach (['morning', 'evening'] as $sk) {
                    if (empty($db[$sk]) || ! is_array($db[$sk])) {
                        continue;
                    }
                    $allowedCols = array_flip(array_column($db[$sk]['columns'] ?? [], 'key'));
                    foreach (($db[$sk]['cells'] ?? []) as $cellKey => $cellItems) {
                        $parts = explode('::', (string) $cellKey, 2);
                        $colKey = $parts[1] ?? '';
                        if ($allowedCols === [] || isset($allowedCols[$colKey])) {
                            $filteredSlotsCount += is_array($cellItems) ? count($cellItems) : 0;
                        }
                    }
                }
            }
        }

        return [
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'schedule_date' => $payload['schedule_date'] ?? now('Asia/Kolkata')->toDateString(),
            'scope_label' => implode(' · ', $scopeParts),
            'slots_count' => $filteredSlotsCount,
            'lunch_breaks' => $payload['lunch_breaks'] ?? [],
            'wing_lunch_policies' => $payload['wing_lunch_policies'] ?? [],
            'pdf_divisions' => $pdfDivisions,
            'buildings_floor_view' => $bldView,
            'auxiliary_and_ssm_duties' => $payload['auxiliary_and_ssm_duties'] ?? [],
        ];
    }

    /**
     * Load active per-wing time slot definitions strictly for the resolved campus/wing (never global).
     *
     * @return list<array<string, mixed>>
     */
    private function loadWingTimeSlotsForCampus(?int $campusId, ?string $forDate = null): array
    {
        if ($campusId === null || $campusId <= 0 || ! Schema::hasTable('wing_time_slots')) {
            return [];
        }

        $hasEffCols = Schema::hasColumn('wing_time_slots', 'effective_from');
        $effectiveDate = $forDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $forDate) === 1
            ? $forDate
            : now('Asia/Kolkata')->toDateString();

        return WingTimeSlot::query()
            ->where('campus_id', $campusId)
            ->when(! $hasEffCols, static fn ($q) => $q->where('is_active', true))
            ->when($hasEffCols, static function ($q) use ($effectiveDate): void {
                $q->where(static function ($fq) use ($effectiveDate): void {
                    $fq->where(static function ($activeNoBound): void {
                        $activeNoBound->where('is_active', true)->whereNull('effective_from')->whereNull('effective_to');
                    })->orWhere(static function ($dated) use ($effectiveDate): void {
                        $dated->where('is_active', true)
                            ->where(static fn ($x) => $x->whereNull('effective_from')->orWhereDate('effective_from', '<=', $effectiveDate))
                            ->where(static fn ($x) => $x->whereNull('effective_to')->orWhereDate('effective_to', '>=', $effectiveDate));
                    });
                });
            })
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->orderBy('end_time')
            ->get()
            ->map(static function (WingTimeSlot $wts) use ($hasEffCols): array {
                $start = substr((string) $wts->start_time, 0, 5);
                $end = substr((string) $wts->end_time, 0, 5);
                $sMins = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
                $eMins = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);

                return [
                    'id' => $wts->id,
                    'campus_id' => $wts->campus_id,
                    'label' => $wts->label,
                    'start_time' => $start,
                    'end_time' => $end,
                    'time_key' => "{$start}-{$end}",
                    'duration_minutes' => max(0, $eMins - $sMins),
                    'sort_order' => $wts->sort_order,
                    'effective_from' => $hasEffCols ? $wts->effective_from?->toDateString() : null,
                    'effective_to' => $hasEffCols ? $wts->effective_to?->toDateString() : null,
                    'is_active' => (bool) $wts->is_active,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Hide cross-wing venue/batch details from Wing Admins while keeping clash timings & non-overridable block intact.
     *
     * @param  array<string, mixed>  $clash
     * @return array<string, mixed>
     */
    private function redactClashForWing(array $clash, int|array|null $wingCampusId): array
    {
        return $this->clashService->redactForWing($clash, $wingCampusId);
    }
}
