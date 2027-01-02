<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Campus;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Services\DspTrackingEngineService;
use App\Services\LeaveAndCoverageService;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LiveClassesController extends Controller
{
    public function __construct(
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();

        $rawDate = trim((string) $request->query('date', ''));
        if ($rawDate !== '' && ! Carbon::canBeCreatedFromFormat($rawDate, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Use YYYY-MM-DD.',
            ], 422);
        }
        $date = $rawDate !== '' ? $rawDate : $todayIst;

        $rawTime = trim((string) $request->query('time', ''));
        if ($rawTime !== '' && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $rawTime) !== 1) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid time format. Use HH:MM (24-hour).',
            ], 422);
        }
        $isCustomTime = $rawTime !== '';
        $checkTimeHhmm = $isCustomTime ? $rawTime : $nowIst->format('H:i');
        $checkMins = self::toMinutes($checkTimeHhmm);

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: access is restricted to your assigned wing(s).',
            ], 403);
        }

        $effectiveCampusId = ($requestedCampusId !== null && $requestedCampusId > 0)
            ? $requestedCampusId
            : ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);

        $isFloorViewer = $user->isFloorIncharge() && ! $user->isAdminHead() && ! $user->isSuperAdmin();
        $isBuildingViewer = $user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->isSuperAdmin();
        $canSeeDrafts = $user->isAdminHead() || $user->isSuperAdmin() || $user->hasPermission('ocs_scheduler');
        if ($isFloorViewer || $isBuildingViewer) {
            $user->loadMissing(['assignedBuildings', 'assignedRooms']);
        }
        $coveringIds = $isBuildingViewer
            ? $this->leaveService->coveringBuildingIdsForIncharge($user, $date)
            : [];
        $allowedBuildingIds = ($isBuildingViewer || $isFloorViewer)
            ? array_values(array_unique(array_merge($user->effectiveAccessibleBuildingIds(), $coveringIds)))
            : [];
        if ($isBuildingViewer && $allowedBuildingIds === []) {
            // Fail closed when a Building Incharge has no assigned/covered buildings or rooms.
            $allowedBuildingIds = [-1];
        }
        if ($isFloorViewer && $allowedBuildingIds === [] && $user->campus_id === null) {
            // Fail closed when a Floor Incharge has neither assigned buildings, rooms, nor a campus scope.
            $allowedBuildingIds = [-1];
        }
        $isScopedInchargeViewer = $isFloorViewer || $isBuildingViewer;

        $campuses = Campus::query()
            ->where('is_active', true)
            ->when($wingCampusIds !== null && ! $isBuildingViewer, fn ($q) => $q->whereIn('id', $wingCampusIds))
            ->when($isBuildingViewer, function ($q) use ($allowedBuildingIds): void {
                $bldCampusIds = Building::query()
                    ->whereIn('id', $allowedBuildingIds)
                    ->pluck('campus_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $q->whereIn('id', $bldCampusIds !== [] ? $bldCampusIds : [-1]);
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'short_name']);

        $allowedCampusIds = $campuses->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $roomsQuery = Room::query()
            ->with(['campus:id,code,name', 'building:id,code,name'])
            ->where('is_active', true)
            ->whereIn('campus_id', $allowedCampusIds)
            ->when($allowedBuildingIds !== [], fn ($q) => $q->whereIn('building_id', $allowedBuildingIds))
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('room_no');
        $allRooms = $roomsQuery->get()->filter(static function (Room $r) use ($isScopedInchargeViewer, $user, $coveringIds): bool {
            if (! $isScopedInchargeViewer) {
                return true;
            }
            if (in_array((int) $r->building_id, $coveringIds, true)) {
                return true;
            }
            $fl = RoomFloorResolver::resolve($r->building?->code, $r->room_no)['floor_label'];

            return $user->matchesAssignedScope($r->building_id, $fl, $r->id, $r->campus_id);
        })->values();

        $tasksQuery = FacultyDprTask::query()
            ->with([
                'campus:id,code,name',
                'building:id,code,name',
                'room:id,room_no,building_id,campus_id',
                'faculty:id,faculty_code,name,subject',
                'substituteFaculty:id,faculty_code,name',
                'ocsSlot:id,ocs_division_id',
                'ocsSlot.ocsDivision:id,code,name',
                'monitoringLog.substituteFaculty:id,faculty_code,name',
            ])
            ->whereIn('campus_id', $allowedCampusIds)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when(! $canSeeDrafts, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK', 'BREAK', 'FREE'])
            ->when($allowedBuildingIds !== [], fn ($q) => $q->whereIn('building_id', $allowedBuildingIds))
            ->orderBy('campus_id')
            ->orderBy('start_time')
            ->orderBy('room_id');
        $allDayTasks = DateFilter::eq($tasksQuery, 'schedule_date', $date)->get();
        \App\Services\EffectiveSegmentResolver::preloadActiveSegments($allDayTasks);

        $leaveMap = $this->leaveService->activeLeavesMapForDate($date);
        $dspByTask = DspTrackingEngineService::resolveActiveLectureMapForTasks($allDayTasks);
        $upcomingWindowMins = 30;

        $serializedAll = [];
        $batchesStats = [];
        $wingStats = [];
        foreach ($campuses as $c) {
            $wingStats[(int) $c->id] = [
                'campus_id' => (int) $c->id,
                'campus_code' => $c->code,
                'campus_name' => $c->name,
                'live_count' => 0,
                'upcoming_count' => 0,
                'total_day_slots' => 0,
                'total_rooms_count' => $allRooms->where('campus_id', $c->id)->count(),
                'occupied_room_ids' => [],
            ];
        }

        foreach ($allDayTasks as $t) {
            $bldCode = $t->building?->code;
            $roomNo = $t->room?->room_no;
            $floorInfo = RoomFloorResolver::resolve($bldCode, $roomNo);
            if ($isScopedInchargeViewer && ! in_array((int) $t->building_id, $coveringIds, true)) {
                if (! $user->matchesAssignedScope($t->building_id, $floorInfo['floor_label'], $t->room_id, $t->campus_id)) {
                    continue;
                }
            }

            $cid = (int) $t->campus_id;
            $startHhmm = substr((string) $t->start_time, 0, 5);
            $endHhmm = substr((string) $t->end_time, 0, 5);
            $sMin = self::toMinutes($startHhmm);
            $eMin = self::toMinutes($endHhmm);

            $isLiveNow = $checkMins >= $sMin && $checkMins < $eMin;
            $isUpcoming = $sMin > $checkMins && ($sMin - $checkMins) <= $upcomingWindowMins;
            $isCompletedTime = $checkMins >= $eMin;
            $remainingMins = $isLiveNow ? max(0, $eMin - $checkMins) : null;
            $startsInMins = $isUpcoming ? max(1, $sMin - $checkMins) : null;

            $log = $t->monitoringLog;
            $subFac = $log?->substituteFaculty ?: $t->substituteFaculty;
            $rowLeave = $t->faculty_id !== null
                ? $this->leaveService->matchLeaveFromMap($leaveMap, (int) $t->faculty_id, null, $date, (string) $t->start_time, (string) $t->end_time)
                : null;

            $item = [
                'id' => (int) $t->id,
                'ocs_slot_id' => $t->ocs_slot_id ? (int) $t->ocs_slot_id : null,
                'admin_change_note' => $t->ocsSlot?->last_change_note,
                'campus_id' => $cid,
                'campus_code' => $t->campus?->code,
                'campus_name' => $t->campus?->name,
                'building_id' => $t->building_id ? (int) $t->building_id : null,
                'building_code' => $bldCode,
                'building_name' => $t->building?->name,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'room_id' => $t->room_id ? (int) $t->room_id : null,
                'room_no' => $roomNo ?: 'COMMON',
                'division_code' => $t->ocsSlot?->ocsDivision?->code,
                'division_name' => $t->ocsSlot?->ocsDivision?->name,
                'batch_display' => $t->batch_display ?: ($t->short_class_label ?: TaskTypeOption::labelFor($t->task_type)),
                'short_class_label' => $t->short_class_label,
                'subject' => $t->subject,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'status' => $t->status->value,
                'start_time' => $startHhmm,
                'end_time' => $endHhmm,
                'remaining_minutes' => $remainingMins,
                'starts_in_minutes' => $startsInMins,
                'is_live_now' => $isLiveNow,
                'is_upcoming' => $isUpcoming,
                'is_completed_time' => $isCompletedTime,
                'faculty_id' => $t->faculty_id ? (int) $t->faculty_id : null,
                'faculty_code' => $t->faculty?->faculty_code,
                'faculty_name' => $t->faculty?->name,
                'substitute_faculty_code' => $subFac?->faculty_code,
                'substitute_faculty_name' => $subFac?->name,
                'teacher_on_leave' => $rowLeave !== null,
                'leave_type' => $rowLeave?->leave_type,
                'floor_status' => $log?->status?->value,
                'actual_in_time' => $log?->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : null,
                'actual_out_time' => $log?->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null,
                'dsp_lecture' => $dspByTask[(int) $t->id] ?? null,
                'dpr_task_id' => (int) $t->id,
                'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($t),
            ];

            if (isset($wingStats[$cid])) {
                $wingStats[$cid]['total_day_slots']++;
                if ($isLiveNow) {
                    $wingStats[$cid]['live_count']++;
                    if ($item['room_id'] !== null) {
                        $wingStats[$cid]['occupied_room_ids'][$item['room_id']] = true;
                    }
                } elseif ($isUpcoming) {
                    $wingStats[$cid]['upcoming_count']++;
                }
            }

            if ($effectiveCampusId === null || $cid === $effectiveCampusId) {
                $serializedAll[] = $item;
                $bKey = ($item['campus_code'] ?: 'W').'|'.strtolower(trim((string) $item['batch_display']));
                if (! isset($batchesStats[$bKey])) {
                    $batchesStats[$bKey] = [
                        'campus_id' => $cid,
                        'campus_code' => $item['campus_code'],
                        'batch_display' => $item['batch_display'],
                        'live_count' => 0,
                        'upcoming_count' => 0,
                        'total_day_slots' => 0,
                        'planned_slots_count' => 0,
                        'total_minutes' => 0,
                        'subjects' => [],
                    ];
                }
                $batchesStats[$bKey]['total_day_slots']++;
                $batchesStats[$bKey]['total_minutes'] += max(0, $eMin - $sMin);
                if ($isLiveNow) {
                    $batchesStats[$bKey]['live_count']++;
                } elseif ($isUpcoming) {
                    $batchesStats[$bKey]['upcoming_count']++;
                }
                if ($item['dsp_lecture'] !== null) {
                    $batchesStats[$bKey]['planned_slots_count']++;
                }
                $subLabel = trim((string) ($item['subject'] ?? ''));
                if ($subLabel !== '') {
                    $batchesStats[$bKey]['subjects'][$subLabel] = true;
                }
            }
        }

        $wingsSummary = array_values(array_map(static function (array $ws): array {
            $occupied = count($ws['occupied_room_ids']);

            return [
                'campus_id' => $ws['campus_id'],
                'campus_code' => $ws['campus_code'],
                'campus_name' => $ws['campus_name'],
                'live_count' => $ws['live_count'],
                'upcoming_count' => $ws['upcoming_count'],
                'total_day_slots' => $ws['total_day_slots'],
                'occupied_rooms_count' => $occupied,
                'free_rooms_count' => max(0, $ws['total_rooms_count'] - $occupied),
                'total_rooms_count' => $ws['total_rooms_count'],
            ];
        }, $wingStats));

        $liveSlots = array_values(array_filter($serializedAll, static fn (array $r): bool => $r['is_live_now']));
        $upcomingSlots = array_values(array_filter($serializedAll, static fn (array $r): bool => $r['is_upcoming']));

        $occupiedRoomMap = [];
        foreach ($liveSlots as $ls) {
            if ($ls['room_id'] !== null) {
                $occupiedRoomMap[$ls['room_id']] = true;
            }
        }

        $scopedRooms = $effectiveCampusId === null
            ? $allRooms
            : $allRooms->where('campus_id', $effectiveCampusId)->values();

        $freeRooms = $scopedRooms
            ->filter(static fn (Room $r): bool => ! isset($occupiedRoomMap[(int) $r->id]))
            ->map(static function (Room $r): array {
                $fl = RoomFloorResolver::resolve($r->building?->code, $r->room_no);

                return [
                    'room_id' => (int) $r->id,
                    'room_no' => $r->room_no,
                    'campus_id' => (int) $r->campus_id,
                    'campus_code' => $r->campus?->code,
                    'building_id' => $r->building_id ? (int) $r->building_id : null,
                    'building_code' => $r->building?->code,
                    'building_name' => $r->building?->name,
                    'floor_number' => $fl['floor_number'],
                    'floor_label' => $fl['floor_label'],
                ];
            })
            ->values()
            ->all();

        $buildings = Building::query()
            ->where('is_active', true)
            ->when($effectiveCampusId !== null, fn ($q) => $q->where('campus_id', $effectiveCampusId))
            ->when($effectiveCampusId === null, fn ($q) => $q->whereIn('campus_id', $allowedCampusIds))
            ->when($allowedBuildingIds !== [], fn ($q) => $q->whereIn('id', $allowedBuildingIds))
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get(['id', 'campus_id', 'code', 'name']);

        $latestScheduledDate = null;
        if (count($serializedAll) === 0) {
            $latestQuery = FacultyDprTask::query()
                ->whereIn('campus_id', $effectiveCampusId !== null ? [$effectiveCampusId] : $allowedCampusIds)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->when(! $canSeeDrafts, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK', 'BREAK', 'FREE']);
            $latestRow = $latestQuery->orderByDesc('schedule_date')->first(['schedule_date']);
            $latestScheduledDate = $latestRow?->schedule_date?->toDateString();
        }

        $batchesSummary = array_values(array_map(static function (array $bs): array {
            return [
                'campus_id' => $bs['campus_id'],
                'campus_code' => $bs['campus_code'],
                'batch_display' => $bs['batch_display'],
                'live_count' => $bs['live_count'],
                'upcoming_count' => $bs['upcoming_count'],
                'total_day_slots' => $bs['total_day_slots'],
                'planned_slots_count' => $bs['planned_slots_count'],
                'total_minutes' => $bs['total_minutes'],
                'subjects' => array_values(array_keys($bs['subjects'])),
            ];
        }, $batchesStats));
        usort($batchesSummary, static fn (array $a, array $b): int => ($b['live_count'] <=> $a['live_count']) ?: ($b['total_day_slots'] <=> $a['total_day_slots']) ?: strcmp($a['batch_display'], $b['batch_display']));

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'is_today' => $date === $todayIst,
                'live_time_ist' => $nowIst->format('H:i'),
                'checked_time_ist' => $checkTimeHhmm,
                'is_custom_time' => $isCustomTime,
                'selected_campus_id' => $effectiveCampusId,
                'wing_restricted_campus_id' => ($wingCampusIds !== null && count($wingCampusIds) === 1) ? $wingCampusIds[0] : null,
                'wing_restricted_campus_ids' => $wingCampusIds,
                'floor_label_lock' => ($isScopedInchargeViewer && $user->assignedFloorLabels() !== [])
                    ? implode(', ', $user->assignedFloorLabels())
                    : null,
                'latest_scheduled_date' => $latestScheduledDate,
                'wings' => $wingsSummary,
                'batches_summary' => $batchesSummary,
                'buildings' => $buildings,
                'summary' => [
                    'live_classes_count' => count($liveSlots),
                    'upcoming_classes_count' => count($upcomingSlots),
                    'total_day_slots' => count($serializedAll),
                    'occupied_rooms_count' => count($occupiedRoomMap),
                    'free_rooms_count' => count($freeRooms),
                    'total_rooms_count' => $scopedRooms->count(),
                ],
                'live_slots' => $liveSlots,
                'upcoming_slots' => $upcomingSlots,
                'free_rooms' => $freeRooms,
                'all_day_slots' => $serializedAll,
            ],
        ]);
    }

    private static function toMinutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }
}
