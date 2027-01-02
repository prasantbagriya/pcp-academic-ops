<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFloorLogRequest;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FloorCoverageOverride;
use App\Models\FloorInchargeWarning;
use App\Models\FloorMissedEscalation;
use App\Models\MonitoringLog;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\User;
use App\Services\AcademicCalendarService;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DualNotificationService;
use App\Services\FloorAccountabilityReportService;
use App\Services\LeaveAndCoverageService;
use App\Services\PunctualityGovernanceService;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FloorMonitoringController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DualNotificationService $notificationService,
        private readonly FloorAccountabilityReportService $floorReportService,
        private readonly PunctualityGovernanceService $governanceService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings', 'assignedRooms.building']);
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $rawDate = trim((string) $request->query('date', ''));
        if ($rawDate !== '' && ! Carbon::canBeCreatedFromFormat($rawDate, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid schedule date format. Use YYYY-MM-DD.',
            ], 422);
        }
        $date = $rawDate !== '' ? $rawDate : $todayIst;
        $search = strtoupper(trim((string) $request->query('search', '')));
        $requestedBuildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $requestedFloor = trim((string) $request->query('floor_label', ''));
        $roomId = $request->filled('room_id') ? (int) $request->query('room_id') : null;
        $timeWindow = trim((string) $request->query('time_window', ''));
        $onlyLive = filter_var($request->query('only_live', false), FILTER_VALIDATE_BOOLEAN);
        $includeCompleted = filter_var($request->query('include_completed', false), FILTER_VALIDATE_BOOLEAN);
        $isFloorViewer = $user->isFloorIncharge() && ! $user->isAdminHead();
        $isBuildingViewer = $user->isBuildingIncharge() && ! $user->isAdminHead();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $coveringBiBuildingIds = $isBuildingViewer ? $this->leaveService->coveringBuildingIdsForIncharge($user, $date) : [];
        $allowedBuildingIds = $isBuildingViewer
            ? array_values(array_unique(array_merge($user->effectiveAccessibleBuildingIds(), $coveringBiBuildingIds)))
            : null;
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;

        if ($wingCampusIds !== null && ! $isBuildingViewer && $requestedCampusId !== null && ! $user->isVisibleInCampus($requestedCampusId)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing(s).',
            ], 403);
        }

        if ($isBuildingViewer && $requestedBuildingId !== null && ! in_array($requestedBuildingId, $allowedBuildingIds ?? [], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Building Incharge can access only their assigned building(s).',
            ], 403);
        }

        $fiBuildingIds = $isFloorViewer ? $user->effectiveAccessibleBuildingIds() : [];
        $fiExplicitRooms = $isFloorViewer ? $user->assignedRoomIds() : [];
        $isScopedInchargeViewer = $isFloorViewer || $isBuildingViewer;
        $campusId = ($isFloorViewer && $fiBuildingIds === [])
            ? $user->campus_id
            : ($isScopedInchargeViewer ? $requestedCampusId : ($requestedCampusId ?? ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null)));

        $lockedBuildingId = $isFloorViewer && count($fiBuildingIds) === 1 && $fiExplicitRooms === [] ? $fiBuildingIds[0] : null;
        if ($isFloorViewer) {
            if (count($fiBuildingIds) === 0) {
                // Fail closed only when a Floor Incharge has neither assigned buildings, rooms, nor a campus scope.
                // Campus-wide Floor Incharges (e.g. floor.parc@pcp.edu) monitor all buildings in their campus.
                if ($campusId === null) {
                    $allowedBuildingIds = [-1];
                }
            } else {
                $allowedBuildingIds = $allowedBuildingIds !== null
                    ? array_values(array_unique(array_merge($allowedBuildingIds, $fiBuildingIds)))
                    : $fiBuildingIds;
            }
        }
        if ($isFloorViewer && $fiBuildingIds !== [] && $requestedBuildingId !== null && ! in_array($requestedBuildingId, $allowedBuildingIds ?? [], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor Incharge can access only their assigned building(s) or room(s).',
            ], 403);
        }
        $userAssignedFloors = ($isFloorViewer || $isBuildingViewer) ? $user->assignedFloorLabels() : [];
        $lockedFloorLabel = ($isFloorViewer && count($userAssignedFloors) === 1 && $fiExplicitRooms === [])
            ? $userAssignedFloors[0]
            : null;

        $selfLeave = ($isFloorViewer || $isBuildingViewer)
            ? $this->leaveService->activeUserLeave($user->id, $date)
            : null;
        $activeLeaveMap = $this->leaveService->activeLeavesMapForDate($date);

        $coverageOverrides = ($isFloorViewer && Schema::hasTable('floor_coverage_overrides'))
            ? DateFilter::eq(
                FloorCoverageOverride::query()
                    ->with(['building:id,code,name', 'originalFloorUser:id,name'])
                    ->where('replacement_floor_user_id', $user->id),
                'coverage_date',
                $date,
            )->get()
            : collect();

        $effectiveBuildingId = $lockedBuildingId ?? $requestedBuildingId;
        $effectiveFloorLabel = $lockedFloorLabel
            ?? ($requestedFloor !== '' && strtoupper($requestedFloor) !== 'ALL' ? $requestedFloor : null);

        $baseQuery = FacultyDprTask::query()
            ->with([
                'faculty',
                'substituteFaculty:id,faculty_code,name',
                'campus',
                'building',
                'room',
                'ocsSlot:id,last_change_note',
                'monitoringLog.substituteFaculty',
                'monitoringLog.corrector',
                'missedEscalation.floorUser:id,name',
            ])
            ->where(function ($q) use ($isFloorViewer, $isBuildingViewer): void {
                if ($isFloorViewer || $isBuildingViewer) {
                    $q->where('status', ScheduleStatus::PUBLISHED->value);
                } else {
                    $q->where('status', '!=', ScheduleStatus::CANCELLED->value);
                }
                $q->orWhere(function ($cq): void {
                    $cq->where('status', ScheduleStatus::CANCELLED->value)
                        ->where(function ($srcQ): void {
                            $srcQ->whereNull('source')
                                ->orWhere('source', '!=', 'SHIFT_EXTENSION');
                        })
                        ->where(function ($sq): void {
                            $sq->whereHas('ocsSlot', fn ($oq) => $oq->where('last_change_note', 'like', 'Cancelled:%'))
                                ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('status', MonitoringStatus::CANCELLED->value));
                        });
                });
            })
            ->whereHas('faculty', fn ($q) => $q->where('monitoring_enabled', true))
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
            ->orderBy('start_time');
        DateFilter::eq($baseQuery, 'schedule_date', $date);

        if ($coverageOverrides->isNotEmpty()) {
            $baseQuery->where(function ($sq) use ($campusId, $allowedBuildingIds, $effectiveBuildingId, $coverageOverrides): void {
                $sq->where(function ($ownQ) use ($campusId, $allowedBuildingIds, $effectiveBuildingId): void {
                    if ($campusId !== null) {
                        $ownQ->where('campus_id', $campusId);
                    }
                    if ($allowedBuildingIds !== null) {
                        $ownQ->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
                    }
                    if ($effectiveBuildingId !== null && $effectiveBuildingId > 0) {
                        $ownQ->where('building_id', $effectiveBuildingId);
                    }
                });
                $sq->orWhereIn('building_id', $coverageOverrides->pluck('building_id')->unique()->values()->all());
            });
        } else {
            if ($campusId !== null) {
                $baseQuery->where('campus_id', $campusId);
            }

            if ($allowedBuildingIds !== null) {
                $baseQuery->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
            }

            if ($effectiveBuildingId !== null && $effectiveBuildingId > 0) {
                $baseQuery->where('building_id', $effectiveBuildingId);
            }
        }

        $isFutureHiddenForViewer = ($isFloorViewer || $isBuildingViewer) && $date > $todayIst;
        $allScopedTasks = $isFutureHiddenForViewer
            ? collect()
            : $baseQuery->get()->filter(function (FacultyDprTask $t) use ($user, $isScopedInchargeViewer, $effectiveFloorLabel, $effectiveBuildingId, $coverageOverrides, $coveringBiBuildingIds): bool {
                $resolvedFloor = trim((string) ($t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label']));

                if (! $isScopedInchargeViewer) {
                    return $effectiveFloorLabel === null || strcasecmp($resolvedFloor, $effectiveFloorLabel) === 0;
                }

                $matchesOwn = $user->matchesAssignedScope($t->building_id, $resolvedFloor, $t->room_id, $t->campus_id)
                    || in_array((int) $t->building_id, $coveringBiBuildingIds, true);
                if ($matchesOwn) {
                    return ($effectiveBuildingId === null || $effectiveBuildingId <= 0 || (int) $t->building_id === (int) $effectiveBuildingId)
                        && ($effectiveFloorLabel === null || strcasecmp($resolvedFloor, $effectiveFloorLabel) === 0);
                }

                if ($coverageOverrides->isEmpty()) {
                    return false;
                }

                return $coverageOverrides->contains(function (FloorCoverageOverride $ov) use ($t, $resolvedFloor): bool {
                    if ((int) $ov->building_id !== (int) $t->building_id) {
                        return false;
                    }
                    $ovFloor = trim((string) $ov->floor_label);

                    return $ovFloor === '' || strcasecmp($ovFloor, 'ALL') === 0 || strcasecmp($ovFloor, $resolvedFloor) === 0;
                });
            })->values();
        $nowHis = $nowIst->format('H:i:s');
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');

        $calService = app(AcademicCalendarService::class);
        $activeCalDay = $calService->activeDayOnDate($date, $campusId);
        $serializedCalDay = $activeCalDay !== null ? $calService->serializeDay($activeCalDay) : null;
        $isStaffHoliday = $activeCalDay !== null && $activeCalDay->blocksOperations();

        // Summary counters across the floor's day before live-window trimming
        $completedTodayCount = 0;
        $pendingExitCount = 0;
        $unsubmittedOverdueCount = 0;
        foreach ($allScopedTasks as $st) {
            if ($st->status === ScheduleStatus::CANCELLED) {
                continue;
            }
            $sLog = $st->monitoringLog;
            $hasLog = $sLog !== null;
            $isExitPending = $hasLog && $sLog->status === MonitoringStatus::HELD && $sLog->actual_out_time === null;
            if ($hasLog && ! $isExitPending) {
                $completedTodayCount++;
            } elseif ($isExitPending) {
                $pendingExitCount++;
            } elseif (! $isStaffHoliday && ($date < $todayIst || ($date === $todayIst && (string) $st->end_time < $nowHis))) {
                $unsubmittedOverdueCount++;
            }
        }

        // Strict 10-minute pre-start visibility for Floor Incharge:
        // Show ONLY batches starting within next 10m / live right now + any incomplete/exit-pending slots from earlier today.
        $eligibleWindowTasks = $allScopedTasks->filter(function (FacultyDprTask $t) use ($isFloorViewer, $isBuildingViewer, $onlyLive, $includeCompleted, $timeWindow, $date, $todayIst, $nowHis, $plus10His): bool {
            if (($isFloorViewer || $isBuildingViewer) && $date > $todayIst) {
                return false;
            }
            if ($isFloorViewer) {
                if ($date === $todayIst) {
                    if ((string) $t->start_time > $plus10His) {
                        return false;
                    }
                    $log = $t->monitoringLog;
                    $isIncomplete = $log === null || ($log->status === MonitoringStatus::HELD && $log->actual_out_time === null);
                    $inLiveOrPrestart = (string) $t->start_time <= $plus10His && (string) $t->end_time >= $nowHis;
                    if (! $includeCompleted && $timeWindow === '' && ! $inLiveOrPrestart && ! $isIncomplete) {
                        return false;
                    }
                } elseif (! $includeCompleted && $timeWindow === '') {
                    $log = $t->monitoringLog;
                    $isIncomplete = $log === null || ($log->status === MonitoringStatus::HELD && $log->actual_out_time === null);
                    if (! $isIncomplete) {
                        return false;
                    }
                }
            } elseif ($onlyLive) {
                if ($date > $todayIst) {
                    return false;
                }
                if ($date === $todayIst) {
                    $log = $t->monitoringLog;
                    $isIncomplete = $log === null || ($log->status === MonitoringStatus::HELD && $log->actual_out_time === null);
                    $inLiveOrPrestart = (string) $t->start_time <= $plus10His && (string) $t->end_time >= $nowHis;

                    return $inLiveOrPrestart || ((string) $t->end_time < $nowHis && $isIncomplete);
                }
            }

            return true;
        });

        $timeWindows = $eligibleWindowTasks
            ->map(fn (FacultyDprTask $t): string => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $filteredTasks = $eligibleWindowTasks->filter(function (FacultyDprTask $t) use ($roomId, $timeWindow, $search): bool {
            if ($roomId !== null && $roomId > 0 && $t->room_id !== $roomId) {
                return false;
            }
            if ($timeWindow !== '' && str_contains($timeWindow, '-')) {
                $slotTw = substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5);
                if ($slotTw !== trim($timeWindow)) {
                    return false;
                }
            }
            if ($search !== '') {
                $haystack = strtoupper(implode(' ', array_filter([
                    $t->faculty?->faculty_code ?? '',
                    $t->faculty?->name ?? '',
                    $t->room?->room_no ?? '',
                    $t->room?->floor_label ?? '',
                    $t->building?->code ?? '',
                    $t->batch_display ?? '',
                    $t->short_class_label ?? '',
                ])));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        })->values();

        $buildingsQuery = Building::query()->orderBy('sort_order');
        if ($campusId !== null) {
            $buildingsQuery->where('campus_id', $campusId);
        }
        if ($allowedBuildingIds !== null) {
            $buildingsQuery->whereIn('id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
        }
        if ($lockedBuildingId !== null) {
            $buildingsQuery->where('id', $lockedBuildingId);
        }
        $buildings = $buildingsQuery->get(['id', 'campus_id', 'code', 'name']);

        $roomsFilterQuery = Room::query()->where('is_active', true)->orderBy('floor_number')->orderBy('room_no');
        if ($campusId !== null) {
            $roomsFilterQuery->where('campus_id', $campusId);
        }
        if ($allowedBuildingIds !== null) {
            $roomsFilterQuery->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
        }
        if ($effectiveBuildingId !== null && $effectiveBuildingId > 0) {
            $roomsFilterQuery->where('building_id', $effectiveBuildingId);
        }
        $poolRoomsAll = $roomsFilterQuery->get(['id', 'campus_id', 'building_id', 'room_no', 'room_type', 'floor_number', 'floor_label']);
        if ($isScopedInchargeViewer) {
            $poolRoomsAll = $poolRoomsAll->filter(function (Room $r) use ($user, $coveringBiBuildingIds, $coverageOverrides): bool {
                $rFloor = trim((string) ($r->floor_label ?? ''));
                if ($user->matchesAssignedScope($r->building_id, $rFloor, $r->id, $r->campus_id)) {
                    return true;
                }
                if (in_array((int) $r->building_id, $coveringBiBuildingIds, true)) {
                    return true;
                }

                return $coverageOverrides->contains(function (FloorCoverageOverride $ov) use ($r, $rFloor): bool {
                    if ((int) $ov->building_id !== (int) $r->building_id) {
                        return false;
                    }
                    $ovFloor = trim((string) $ov->floor_label);

                    return $ovFloor === '' || strcasecmp($ovFloor, 'ALL') === 0 || strcasecmp($ovFloor, $rFloor) === 0;
                });
            })->values();
        }
        $floorOptions = $poolRoomsAll
            ->filter(fn (Room $r): bool => $r->floor_label !== null && $r->floor_label !== '')
            ->sortBy('floor_number')
            ->pluck('floor_label')
            ->unique()
            ->values()
            ->all();

        $rooms = ($effectiveFloorLabel !== null
            ? $poolRoomsAll->filter(fn (Room $r): bool => strcasecmp(trim((string) $r->floor_label), $effectiveFloorLabel) === 0)
            : $poolRoomsAll)->values();

        $policy = OperationalPolicy::forDate($date);
        $windowMinutes = max(5, (int) ($policy->floor_submission_window_minutes ?? 30));

        $warningsQuery = FloorInchargeWarning::query()
            ->with(['floorUser:id,name,assigned_building_id,assigned_floor', 'issuedBy:id,name', 'building:id,code,name'])
            ->orderByDesc('created_at')
            ->limit(25);
        if ($isFloorViewer) {
            $warningsQuery->where('floor_user_id', $user->id);
        } elseif ($allowedBuildingIds !== null) {
            $warningsQuery->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
        }
        $activeWarnings = $warningsQuery->get()->map(fn (FloorInchargeWarning $w): array => [
            'id' => $w->id,
            'floor_user_id' => $w->floor_user_id,
            'floor_user_name' => $w->floorUser?->name,
            'issued_by_name' => $w->issuedBy?->name,
            'building_code' => $w->building?->code,
            'dpr_task_id' => $w->dpr_task_id,
            'warning_date' => $w->warning_date->toDateString(),
            'category' => $w->category,
            'reason' => $w->reason,
            'status' => $w->status,
            'acknowledged_at' => $w->acknowledged_at?->toIso8601String(),
        ])->values()->all();

        $pendingEscalationsCount = $allScopedTasks->filter(fn (FacultyDprTask $t): bool => $t->status !== ScheduleStatus::CANCELLED && $t->missedEscalation?->status === 'PENDING')->count();
        $activeDaySlotsCount = $allScopedTasks->filter(fn (FacultyDprTask $t): bool => $t->status !== ScheduleStatus::CANCELLED)->count();
        $activeVisibleCount = $filteredTasks->filter(fn (FacultyDprTask $t): bool => $t->status !== ScheduleStatus::CANCELLED)->count();

        $tasksByBuildingFloor = [];
        foreach ($allScopedTasks as $st) {
            $stFloor = $st->room?->floor_label
                ?? RoomFloorResolver::resolve($st->building?->code, $st->room?->room_no)['floor_label'];
            $tasksByBuildingFloor[((int) ($st->building_id ?? 0)).'|'.$stFloor][] = $st;
        }
        \App\Services\EffectiveSegmentResolver::preloadActiveSegments($filteredTasks);

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_date' => $date,
                'calendar_day' => $serializedCalDay,
                'campus_id' => $campusId,
                'live_time_ist' => $nowIst->format('H:i'),
                'live_window_mode' => $isFloorViewer ? 'STRICT_10M_PRESTART_AND_PENDING_EXITS' : ($onlyLive ? 'LIVE_AND_10M' : 'FULL_DAY'),
                'floor_submission_window_minutes' => $windowMinutes,
                'warnings' => $activeWarnings,
                'queue_summary' => [
                    'total_day_slots' => $activeDaySlotsCount,
                    'completed_count' => $completedTodayCount,
                    'pending_exit_count' => $pendingExitCount,
                    'unsubmitted_overdue_count' => $unsubmittedOverdueCount,
                    'visible_active_count' => $activeVisibleCount,
                    'pending_escalations_count' => $pendingEscalationsCount,
                ],
                'stationed_scope' => [
                    'campus_code' => $user->campus?->code,
                    'building_id' => $lockedBuildingId,
                    'building_code' => $user->assignedBuilding?->code,
                    'building_name' => $user->assignedBuilding?->name,
                    'floor_label' => $lockedFloorLabel,
                    'assigned_floors' => $userAssignedFloors,
                    'assigned_room_ids' => $isScopedInchargeViewer ? $user->assignedRoomIds() : [],
                    'assigned_rooms' => $isScopedInchargeViewer && $user->relationLoaded('assignedRooms')
                        ? $user->assignedRooms->map(fn (Room $r): array => [
                            'id' => $r->id,
                            'building_id' => $r->building_id,
                            'building_code' => $r->building?->code,
                            'room_no' => $r->room_no,
                            'room_type' => $r->room_type,
                            'floor_label' => $r->floor_label,
                        ])->values()->all()
                        : [],
                    'is_locked_to_building' => $lockedBuildingId !== null,
                    'is_locked_to_floor' => $lockedFloorLabel !== null,
                    'is_building_incharge' => $isBuildingViewer,
                    'is_floor_incharge' => $isFloorViewer,
                    'can_fix_missed_slots' => $user->isAdminHead() || $user->isAcademicHead() || $isBuildingViewer,
                    'assigned_buildings' => $isScopedInchargeViewer ? $buildings->values() : [],
                    'self_leave' => $selfLeave ? [
                        'id' => $selfLeave->id,
                        'leave_date' => $selfLeave->leave_date->toDateString(),
                        'leave_type' => $selfLeave->leave_type,
                        'leave_scope' => $selfLeave->leave_scope ?: 'FULL_DAY',
                        'scope_label' => $selfLeave->scopeLabel(),
                        'replacement_user_name' => $selfLeave->replacementUser?->name,
                    ] : null,
                    'covered_scopes' => $coverageOverrides->map(fn (FloorCoverageOverride $ov): array => [
                        'id' => $ov->id,
                        'building_id' => $ov->building_id,
                        'building_code' => $ov->building?->code,
                        'floor_label' => $ov->floor_label,
                        'covering_for_name' => $ov->originalFloorUser?->name,
                    ])->values()->all(),
                ],
                'buildings' => $buildings,
                'floor_options' => $floorOptions,
                'rooms' => $rooms,
                'time_windows' => $timeWindows,
                'tasks' => $filteredTasks->map(function (FacultyDprTask $t) use ($user, $nowIst, $tasksByBuildingFloor, $policy, $isFloorViewer, $activeLeaveMap, $date, $isStaffHoliday): array {
                    $log = $t->monitoringLog;
                    $win = $this->evaluateTaskWindow($t, $log, $policy, $nowIst);
                    $floorInfo = $t->room?->floor_label
                        ? ['floor_number' => $t->room->floor_number ?? 99, 'floor_label' => $t->room->floor_label]
                        : RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no);

                    $bucketTasks = collect($tasksByBuildingFloor[((int) ($t->building_id ?? 0)).'|'.$floorInfo['floor_label']] ?? []);
                    $blockingPrior = $this->findBlockingPriorTask($t, $bucketTasks, $floorInfo['floor_label'], $nowIst);
                    $exitPending = $win['exit_pending'];
                    $hasEnded = $win['has_ended'];
                    $inPrestart = $win['in_prestart'];
                    $isLiveNow = $win['is_live_now'];
                    $exitRequiredNow = ! $isStaffHoliday && $hasEnded && ($log === null || $exitPending);
                    $entryExpired = ! $isStaffHoliday && $win['entry_window_expired'];
                    $exitExpired = ! $isStaffHoliday && $win['exit_window_expired'];
                    $isCompleted = $win['is_completed'];

                    $isAdminLeaveOrCancelled = $t->status === ScheduleStatus::CANCELLED
                        || ($log !== null && in_array($log->status, [MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true));
                    $canFloorLog = ! $isAdminLeaveOrCancelled && ! ($isFloorViewer && $isCompleted);
                    $canFloorEscalate = $isFloorViewer && ! $isCompleted && ! $isAdminLeaveOrCancelled && ($entryExpired || $exitExpired);
                    $canBuildingFix = ($user->isAdminHead() || $user->isAcademicHead() || $user->isBuildingIncharge())
                        && ! $isAdminLeaveOrCancelled
                        && ($entryExpired || $exitExpired || ! $isCompleted);

                    $escalation = $t->missedEscalation;
                    $teacherLeave = $t->faculty_id !== null
                        ? $this->leaveService->matchLeaveFromMap($activeLeaveMap, (int) $t->faculty_id, null, $date, (string) $t->start_time, (string) $t->end_time)
                        : null;

                    return [
                        'id' => $t->id,
                        'task_status' => $t->status->value,
                        'faculty_id' => $t->faculty_id,
                        'faculty_code' => $t->faculty?->faculty_code,
                        'faculty_name' => $t->faculty?->name,
                        'teacher_on_leave' => $teacherLeave !== null,
                        'leave_type' => $teacherLeave?->leave_type,
                        'is_admin_leave_or_cancelled' => $isAdminLeaveOrCancelled,
                        'admin_change_note' => $t->ocsSlot?->last_change_note
                            ?? ($t->status === ScheduleStatus::CANCELLED ? 'Cancelled by Admin' : null),
                        'scheduled_substitute_faculty_id' => $t->substitute_faculty_id,
                        'scheduled_substitute_code' => $t->substituteFaculty?->faculty_code,
                        'scheduled_substitute_name' => $t->substituteFaculty?->name,
                        'campus_code' => $t->campus?->code,
                        'building_id' => $t->building_id,
                        'building_code' => $t->building?->code,
                        'room_id' => $t->room_id,
                        'room_no' => $t->room?->room_no,
                        'floor_number' => $floorInfo['floor_number'],
                        'floor_label' => $floorInfo['floor_label'],
                        'batch_display' => $t->batch_display,
                        'short_class_label' => $t->short_class_label,
                        'subject' => $t->subject,
                        'task_type' => $t->task_type,
                        'start_time' => substr((string) $t->start_time, 0, 5),
                        'end_time' => substr((string) $t->end_time, 0, 5),
                        'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                        'can_log_now' => $canFloorLog,
                        'can_floor_log' => $canFloorLog,
                        'requires_miss_reason' => $isFloorViewer && ! $isCompleted && ! $isAdminLeaveOrCancelled && ($entryExpired || $exitExpired),
                        'can_floor_escalate' => $canFloorEscalate,
                        'can_building_fix' => $canBuildingFix,
                        'entry_deadline' => $win['entry_deadline']?->format('H:i'),
                        'exit_deadline' => $win['exit_deadline']?->format('H:i'),
                        'entry_window_expired' => $entryExpired,
                        'exit_window_expired' => $exitExpired,
                        'floor_window_expired' => $entryExpired || $exitExpired,
                        'is_prestart_window' => $inPrestart,
                        'is_early_entry_window' => false,
                        'is_live_now' => $isLiveNow,
                        'has_ended' => $hasEnded,
                        'exit_pending' => $exitPending,
                        'exit_required_now' => $exitRequiredNow,
                        'teacher_waiting_on_time' => $t->waiting_arrived_at !== null,
                        'waiting_arrived_at' => $t->waiting_arrived_at ? substr((string) $t->waiting_arrived_at, 0, 5) : null,
                        'waiting_reason' => $t->waiting_reason,
                        'blocked_by_prior_task' => (! $user->isAdminHead() && $blockingPrior !== null)
                            ? [
                                'id' => $blockingPrior->id,
                                'room_no' => $blockingPrior->room?->room_no,
                                'time' => substr((string) $blockingPrior->start_time, 0, 5).'–'.substr((string) $blockingPrior->end_time, 0, 5),
                                'label' => trim(($blockingPrior->room?->room_no ?? '').' ('.substr((string) $blockingPrior->start_time, 0, 5).'–'.substr((string) $blockingPrior->end_time, 0, 5).')'),
                            ]
                            : null,
                        'missed_escalation' => $escalation ? [
                            'id' => $escalation->id,
                            'status' => $escalation->status,
                            'miss_type' => $escalation->miss_type,
                            'floor_miss_reason' => $escalation->floor_miss_reason,
                            'proposed_payload' => $escalation->proposed_payload,
                            'floor_user_name' => $escalation->floorUser?->name,
                            'created_at' => $escalation->created_at?->toIso8601String(),
                        ] : null,
                        'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                        'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($t),
                        'monitoring_log' => $log ? [
                            'id' => $log->id,
                            'status' => $log->status->value,
                            'hui_activity' => $log->hui_activity->value,
                            'actual_in_time' => $log->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : null,
                            'actual_out_time' => $log->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null,
                            'substitute_faculty_id' => $log->substitute_faculty_id,
                            'substitute_faculty_code' => $log->substituteFaculty?->faculty_code,
                            'credit_minutes' => $log->credit_minutes,
                            'segment_credits' => \App\Services\EffectiveSegmentResolver::segmentCreditsForTask($t),
                            'remark' => $log->remark,
                            'entry_submitted_at' => $log->entry_submitted_at?->toIso8601String(),
                            'exit_submitted_at' => $log->exit_submitted_at?->toIso8601String(),
                            'missed_before_next_class' => (bool) $log->missed_before_next_class,
                            'floor_defaulted' => (bool) $log->floor_defaulted,
                            'floor_default_type' => $log->floor_default_type,
                            'floor_miss_reason' => $log->floor_miss_reason,
                            'corrected_by_name' => $log->corrector?->name,
                            'corrected_at' => $log->corrected_at?->toIso8601String(),
                            'teacher_arrived_on_time' => (bool) $log->teacher_arrived_on_time,
                            'teacher_arrived_at' => $log->teacher_arrived_at ? substr((string) $log->teacher_arrived_at, 0, 5) : null,
                            'delay_reason' => $log->delay_reason,
                            'late_room_join_minutes' => (int) $log->late_room_join_minutes,
                            'is_locked' => $isFloorViewer ? $isCompleted : (bool) $log->is_locked,
                            'lock_at' => $log->lock_at?->toIso8601String(),
                        ] : null,
                    ];
                })->values()->all(),
            ],
        ]);
    }

    public function weeklyReport(Request $request): JsonResponse
    {
        $user = $request->user();
        $date = $request->filled('week_start')
            ? (string) $request->query('week_start')
            : ($request->filled('date') ? (string) $request->query('date') : null);
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;
        $buildingFilterId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $targetFloorUserId = $request->filled('floor_user_id')
            ? (int) $request->query('floor_user_id')
            : null;

        if ($user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->hasPermission('reports_all_faculty', 'audit_alerts')) {
            $refDate = $date ?: ($dateTo ?: now('Asia/Kolkata')->toDateString());
            $allowedBuildings = array_values(array_unique(array_merge(
                $user->effectiveAccessibleBuildingIds(),
                $this->leaveService->coveringBuildingIdsForIncharge($user, $refDate),
            )));
            if ($buildingFilterId !== null && ! in_array($buildingFilterId, $allowedBuildings, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can inspect only their assigned or covered building(s).',
                ], 403);
            }
        }

        $campusFilterId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        $buildingInchargeUserId = $request->filled('building_incharge_user_id') ? (int) $request->query('building_incharge_user_id') : null;

        $report = $this->floorReportService->buildWeeklyReport(
            viewer: $user,
            referenceDate: $date,
            targetFloorUserId: $targetFloorUserId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            buildingFilterId: $buildingFilterId,
            campusFilterId: $campusFilterId,
            buildingInchargeUserId: $buildingInchargeUserId,
        );

        return response()->json([
            'success' => true,
            'data' => $report,
        ]);
    }

    public function markWaiting(Request $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        if (! $user->isFloorIncharge() && ! $user->isBuildingIncharge() && ! $user->isAcademicHead() && ! $user->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Floor Incharge, Building Incharge, or Academic Head can mark waiting state.',
            ], 403);
        }

        $task->loadMissing(['building', 'room', 'monitoringLog']);
        if ($task->status === ScheduleStatus::CANCELLED || CrossWingBreakAnalysisService::isBreakSlot($task->task_type)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot mark waiting state on a cancelled or lunch break slot.',
            ], 422);
        }
        if ($task->status === ScheduleStatus::CANCELLED) {
            return response()->json([
                'success' => false,
                'code' => 'READ_ONLY_ADMIN_STATUS',
                'message' => 'This slot was cancelled by Admin/Academic Head and is read-only.',
            ], 422);
        }
        if (! $user->isAdminHead() && $task->status !== ScheduleStatus::PUBLISHED) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: This slot is still in Draft and is hidden until published.',
            ], 422);
        }
        if ($denied = $this->authorizeTaskScope($user, $task)) {
            return $denied;
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');
        $taskDate = $task->schedule_date->toDateString();
        $calHoliday = app(AcademicCalendarService::class)->activeDayOnDate($taskDate, $task->campus_id ? (int) $task->campus_id : null);
        if ($calHoliday !== null && $calHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$taskDate} is marked as {$calHoliday->day_type} ({$calHoliday->title}). Floor monitoring is paused during this holiday and resumes automatically next working day.",
            ], 422);
        }
        $schedStartHis = substr((string) $task->start_time, 0, 8);

        if (! $user->isAdminHead()) {
            if ($taskDate > $todayIst || ($taskDate === $todayIst && $schedStartHis > $plus10His)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Conditional lock: Waiting On Time is enabled only within 10 minutes before scheduled start.',
                ], 422);
            }
            $existingLog = $task->monitoringLog;
            if ($existingLog !== null && ($existingLog->is_locked || ($existingLog->lock_at !== null && now()->greaterThan($existingLog->lock_at)))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Entry is locked after the post-class grace window.',
                ], 423);
            }
        }

        $validated = $request->validate([
            'waiting' => ['sometimes', 'boolean'],
            'arrived_at' => ['nullable', 'date_format:H:i'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $enable = array_key_exists('waiting', $validated)
            ? filter_var($validated['waiting'], FILTER_VALIDATE_BOOLEAN)
            : true;

        if (! $enable) {
            $task->forceFill([
                'waiting_arrived_at' => null,
                'waiting_reason' => null,
                'waiting_marked_by_user_id' => null,
            ])->save();

            return response()->json([
                'success' => true,
                'message' => 'Teacher waiting tick cleared.',
                'data' => [
                    'task_id' => $task->id,
                    'teacher_waiting_on_time' => false,
                    'waiting_arrived_at' => null,
                    'waiting_reason' => null,
                ],
            ]);
        }

        $arrivedHis = isset($validated['arrived_at'])
            ? $validated['arrived_at'].':00'
            : $nowIst->format('H:i').':00';
        $schedStartHis = substr((string) $task->start_time, 0, 8);
        if ($arrivedHis > $schedStartHis) {
            $arrivedHis = $schedStartHis;
        }

        $reason = trim((string) ($validated['reason'] ?? 'Waiting outside for previous class exit'));
        $task->forceFill([
            'waiting_arrived_at' => $arrivedHis,
            'waiting_reason' => $reason !== '' ? $reason : 'Waiting outside for previous class exit',
            'waiting_marked_by_user_id' => $user->id,
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Teacher marked On Time (Waiting for room). No late penalty will apply to the teacher.',
            'data' => [
                'task_id' => $task->id,
                'teacher_waiting_on_time' => true,
                'waiting_arrived_at' => substr($arrivedHis, 0, 5),
                'waiting_reason' => $task->waiting_reason,
            ],
        ]);
    }

    public function logTask(StoreFloorLogRequest $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        $task->loadMissing(['building', 'room']);
        if ($denied = $this->authorizeTaskScope($user, $task)) {
            return $denied;
        }
        if ($task->status === ScheduleStatus::CANCELLED) {
            return response()->json([
                'success' => false,
                'code' => 'READ_ONLY_ADMIN_STATUS',
                'message' => 'This slot was cancelled by Admin/Academic Head and is read-only.',
            ], 422);
        }
        if (! $user->isAdminHead() && $task->status !== ScheduleStatus::PUBLISHED) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: This slot is still in Draft and cannot be monitored until published.',
            ], 422);
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');
        $taskDate = $task->schedule_date->toDateString();
        $calHoliday = app(AcademicCalendarService::class)->activeDayOnDate($taskDate, $task->campus_id ? (int) $task->campus_id : null);
        if ($calHoliday !== null && $calHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$taskDate} is marked as {$calHoliday->day_type} ({$calHoliday->title}). Floor & Building monitoring logs are paused during this holiday and resume automatically next working day.",
            ], 422);
        }
        $schedStartHis = substr((string) $task->start_time, 0, 8);

        if (! $user->isAdminHead() && ($taskDate > $todayIst || ($taskDate === $todayIst && $schedStartHis > $plus10His))) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: Floor monitoring opens strictly within 10 minutes before scheduled class start.',
            ], 422);
        }

        $scheduledEnd = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $task->end_time, 0, 8),
            'Asia/Kolkata'
        );

        $policy = OperationalPolicy::forDate($taskDate);
        $isFloorManagerOnly = $user->isFloorIncharge() && ! $user->isAdminHead() && ! $user->isAcademicHead() && ! $user->isBuildingIncharge();
        $canFixOrOverride = $user->isAdminHead() || $user->isAcademicHead() || $user->isBuildingIncharge();

        $existing = MonitoringLog::query()->where('dpr_task_id', $task->id)->first();
        $win = $this->evaluateTaskWindow($task, $existing, $policy, $nowIst);
        $existingNeedsExit = $win['exit_pending'];
        $entryExpired = $win['entry_window_expired'];
        $exitExpired = $win['exit_window_expired'];

        // Enforce mandatory prior Class Exit completion BEFORE Floor Manager starts/logs next class
        if ($isFloorManagerOnly) {
            $taskFloor = $task->room?->floor_label
                ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label'];

            $dayFloorQuery = FacultyDprTask::query()
                ->with(['building', 'room', 'monitoringLog'])
                ->where('campus_id', $task->campus_id)
                ->where('status', ScheduleStatus::PUBLISHED->value)
                ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
                ->whereHas('faculty', fn ($q) => $q->where('monitoring_enabled', true))
                ->orderBy('start_time');
            $dayFloorTasks = DateFilter::eq($dayFloorQuery, 'schedule_date', $taskDate)->get();

            $blockingPrior = $this->findBlockingPriorTask($task, $dayFloorTasks, $taskFloor, $nowIst);
            if ($blockingPrior !== null) {
                $bTime = substr((string) $blockingPrior->start_time, 0, 5).'–'.substr((string) $blockingPrior->end_time, 0, 5);
                $bRoom = $blockingPrior->room?->room_no ?: ($blockingPrior->building?->code ?? 'Room');

                return response()->json([
                    'success' => false,
                    'message' => "Previous class exit/submission pending: Please submit final Class Exit for {$bRoom} ({$bTime}) before starting the next class.",
                    'blocking_task_id' => $blockingPrior->id,
                ], 422);
            }
        }

        $data = $request->validated();
        $escalation = FloorMissedEscalation::query()->where('dpr_task_id', $task->id)->first();
        $isWindowMissedFix = $entryExpired || $exitExpired;
        $explicitMissReason = $request->exists('floor_miss_reason')
            ? trim((string) ($data['floor_miss_reason'] ?? ''))
            : null;
        $providedMissReason = $explicitMissReason !== null
            ? $explicitMissReason
            : trim((string) ($escalation?->floor_miss_reason ?? $existing?->floor_miss_reason ?? ''));

        // Rule 1: Floor Manager CANNOT edit once a slot submission is completed (Exit logged or non-HELD finalized)
        if ($existing !== null && $isFloorManagerOnly && ! $existingNeedsExit) {
            return response()->json([
                'success' => false,
                'message' => 'Submission locked: Floor Manager cannot edit a completed slot. Building Incharge or Teacher Resolution must handle any corrections.',
            ], 423);
        }

        // Rule 2: Configurable Entry & Exit submission deadline (default 30 min) for Floor Manager.
        // Without a Floor Delay Reason (>=5 chars), direct log is blocked (423).
        // WITH a Floor Delay Reason, attendance auto-applies immediately for Teacher (NO BI approval needed)
        // while permanently marking floor_defaulted=true for Floor/Building accountability reports.
        if ($isFloorManagerOnly && $entryExpired && mb_strlen($providedMissReason) < 5) {
            $deadlineLabel = $win['entry_deadline']?->format('H:i') ?? 'deadline';

            return response()->json([
                'success' => false,
                'miss_type' => 'MISSED_ENTRY',
                'can_escalate' => true,
                'message' => "{$win['window_minutes']}-minute Floor Entry window expired at {$deadlineLabel}. Enter a Floor Delay Reason (min 5 chars) to submit attendance now — Teacher data will apply automatically while recording a Floor Default.",
            ], 423);
        }

        if ($isFloorManagerOnly && $exitExpired && mb_strlen($providedMissReason) < 5) {
            $deadlineLabel = $win['exit_deadline']?->format('H:i') ?? 'deadline';

            return response()->json([
                'success' => false,
                'miss_type' => 'MISSED_EXIT',
                'can_escalate' => true,
                'message' => "{$win['window_minutes']}-minute Class Exit window expired at {$deadlineLabel}. Enter a Floor Delay Reason (min 5 chars) to submit attendance now — Teacher data will apply automatically while recording a Floor Default.",
            ], 423);
        }

        if ($isWindowMissedFix && ($user->isBuildingIncharge() || $user->isAcademicHead()) && ! $user->isAdminHead() && mb_strlen($providedMissReason) < 5) {
            return response()->json([
                'success' => false,
                'message' => 'Floor Delay / Missed Reason (min 5 characters) is required when logging an overdue Floor Manager slot.',
                'errors' => ['floor_miss_reason' => ['Floor Delay / Missed Reason is required.']],
            ], 422);
        }

        $status = MonitoringStatus::from($data['status']);
        $activity = HuiActivity::from($data['hui_activity']);

        $canMarkLeaveOrCancel = $user->isAdminHead() || $user->isAcademicHead() || $user->isSuperAdmin();
        if (! $canMarkLeaveOrCancel) {
            if (
                $existing !== null
                && in_array($existing->status, [MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)
            ) {
                return response()->json([
                    'success' => false,
                    'code' => 'READ_ONLY_ADMIN_STATUS',
                    'message' => 'This slot is marked On Leave or Cancelled by Admin/HR and is read-only for Floor/Building staff.',
                ], 422);
            }
            if (in_array($status, [MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)) {
                return response()->json([
                    'success' => false,
                    'code' => 'FLOOR_STATUS_RESTRICTED',
                    'message' => 'On Leave and Cancelled can only be marked from Leaves/OCS by Admin or Academic Head. Floor monitoring records Held or Not Held only.',
                ], 422);
            }
        }

        $isNotHeld = $status === MonitoringStatus::NAHI_HUA;
        $inTime = $isNotHeld ? null : (isset($data['actual_in_time']) ? $data['actual_in_time'].':00' : null);
        $outTime = $isNotHeld ? null : (isset($data['actual_out_time']) ? $data['actual_out_time'].':00' : null);

        if ($existingNeedsExit && $isFloorManagerOnly) {
            $existingIn = $existing->actual_in_time ? substr((string) $existing->actual_in_time, 0, 8) : null;
            if ($status !== $existing->status || $activity !== $existing->hui_activity || ($existingIn !== null && $inTime !== null && $inTime !== $existingIn)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Entry details are locked once submitted; only Class Exit Out-Time may be completed.',
                ], 423);
            }
            if ($inTime === null && $existingIn !== null) {
                $inTime = $existingIn;
            }
        }

        if ($isNotHeld) {
            $teacherArrivedOnTime = false;
        } elseif ($existingNeedsExit && $isFloorManagerOnly) {
            $teacherArrivedOnTime = (bool) $existing->teacher_arrived_on_time;
        } else {
            $teacherArrivedOnTime = array_key_exists('teacher_arrived_on_time', $data)
                ? filter_var($data['teacher_arrived_on_time'], FILTER_VALIDATE_BOOLEAN)
                : ($task->waiting_arrived_at !== null || (bool) ($existing?->teacher_arrived_on_time ?? false));
        }

        $effectiveLateBaselineHis = $schedStartHis;
        $isShiftExtension = (string) $task->source === 'SHIFT_EXTENSION';
        $isShiftedTask = (bool) ($task->has_mid_lecture_shift ?? false);
        if (! $isShiftExtension && $isShiftedTask && \App\Services\EffectiveSegmentResolver::hasSchema()) {
            $firstActiveSeg = collect(\App\Services\EffectiveSegmentResolver::activeSegmentsForTask($task))
                ->first(static fn (array $seg): bool => $seg['assigned_faculty_id'] !== null && ! in_array($seg['segment_kind'], [
                    \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                    \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                ], true));
            $effectiveLateBaselineHis = is_array($firstActiveSeg) ? $firstActiveSeg['start_time'] : null;
        }
        $lateRoomJoinMinutes = (! $isNotHeld && ! $isShiftExtension && $effectiveLateBaselineHis !== null && $inTime !== null && $inTime > $effectiveLateBaselineHis)
            ? max(0, $this->clashService->toMinutes($inTime) - $this->clashService->toMinutes($effectiveLateBaselineHis))
            : 0;

        $delayReason = $isNotHeld
            ? ''
            : trim((string) (array_key_exists('delay_reason', $data)
                ? ($data['delay_reason'] ?? '')
                : ($task->waiting_reason ?? $existing?->delay_reason ?? '')));
        if (
            $status === MonitoringStatus::HELD
            && $teacherArrivedOnTime
            && $lateRoomJoinMinutes > 0
            && $delayReason === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => "Delay reason is required when the teacher arrived on time but classroom entry opened {$lateRoomJoinMinutes} min after scheduled start.",
            ], 422);
        }

        $teacherArrivedAtHis = null;
        if ($teacherArrivedOnTime) {
            if (isset($data['teacher_arrived_at'])) {
                $teacherArrivedAtHis = $data['teacher_arrived_at'].':00';
            } elseif ($task->waiting_arrived_at !== null) {
                $teacherArrivedAtHis = (string) $task->waiting_arrived_at;
            } elseif ($existing?->teacher_arrived_at !== null) {
                $teacherArrivedAtHis = (string) $existing->teacher_arrived_at;
            } elseif ($inTime !== null && $inTime <= $schedStartHis) {
                $teacherArrivedAtHis = $inTime;
            } else {
                $teacherArrivedAtHis = $schedStartHis;
            }
        }

        if (! $user->isAdminHead() && $taskDate === $todayIst) {
            $maxAllowedHis = $nowIst->copy()->addMinutes(5)->format('H:i:s');
            if ($inTime !== null && $inTime > $maxAllowedHis) {
                return response()->json([
                    'success' => false,
                    'message' => 'Actual In-Time cannot be in the future (more than 5 min ahead of IST).',
                ], 422);
            }
        }

        if (
            $status === MonitoringStatus::HELD
            && $outTime === null
            && ! $user->isAdminHead()
            && $scheduledEnd !== false
            && $nowIst->greaterThanOrEqualTo($scheduledEnd)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Class Exit (Out Time) must be submitted when a HELD class finishes or the teacher exits.',
            ], 422);
        }

        $canAssignSubstitute = $user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD || $user->isAcademicHead();
        $baselineSubstituteId = $existing?->substitute_faculty_id ?? $task->substitute_faculty_id;
        $requestedSubstituteId = array_key_exists('substitute_faculty_id', $data) && $data['substitute_faculty_id'] !== null && $data['substitute_faculty_id'] !== ''
            ? (int) $data['substitute_faculty_id']
            : null;
        if (! $canAssignSubstitute && $requestedSubstituteId !== null && $requestedSubstituteId !== ($baselineSubstituteId !== null ? (int) $baselineSubstituteId : null)) {
            return response()->json([
                'success' => false,
                'code' => 'SHIFT_ACADEMIC_HEAD_ONLY',
                'message' => 'Only Academic Head or Super Admin can assign or shift a substitute teacher. Floor Monitoring records physical class IN/OUT times only.',
            ], 403);
        }

        $substituteId = ! $canAssignSubstitute
            ? $baselineSubstituteId
            : (($existingNeedsExit && $isFloorManagerOnly) ? $existing->substitute_faculty_id : $requestedSubstituteId);

        $noCredit = in_array($status, [MonitoringStatus::NAHI_HUA, MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)
            || $activity === HuiActivity::SELF_STUDY;

        $subClashWarning = null;
        if (! $noCredit && $substituteId !== null && $substituteId !== $task->faculty_id) {
            $subCheckStart = $inTime ?? $schedStartHis;
            $subCheckEnd = $outTime ?? substr((string) $task->end_time, 0, 8);
            if ($subCheckEnd > $subCheckStart) {
                $subClash = $this->clashService->detectForCandidate(
                    scheduleDate: $taskDate,
                    facultyId: $substituteId,
                    campusId: $task->campus_id,
                    buildingId: $task->building_id,
                    roomId: null,
                    startTime: $subCheckStart,
                    endTime: $subCheckEnd,
                    taskType: $task->task_type,
                    ignoreDprTaskId: $task->id,
                );
                if ($subClash['faculty_clashes'] !== []) {
                    $first = $subClash['faculty_clashes'][0];
                    $subFac = Faculty::query()->find($substituteId);
                    $subCode = $subFac?->faculty_code ?? 'Substitute';
                    $subClashWarning = [
                        'has_clash' => true,
                        'message' => "Substitute overlap flagged: {$subCode} also has a slot {$first['start_time']}–{$first['end_time']} at {$first['campus_code']}.",
                        'faculty_clashes' => $subClash['faculty_clashes'],
                    ];
                }
            }
        }

        if ($noCredit) {
            $creditFacultyId = null;
            $creditMinutes = 0;
        } else {
            if ($activity === HuiActivity::ARRANGEMENT || in_array($activity, [HuiActivity::TEST, HuiActivity::OTHER], true)) {
                $creditFacultyId = $substituteId ?? ($activity === HuiActivity::ARRANGEMENT ? null : $task->faculty_id);
            } else {
                $creditFacultyId = $task->faculty_id;
            }

            // When teacher arrived on time and waited outside while the prior class cleared,
            // protect teacher's credit from scheduled start_time rather than penalizing wait minutes.
            $effectiveCreditStartHis = ($teacherArrivedOnTime && $inTime !== null && $inTime > $schedStartHis)
                ? $schedStartHis
                : $inTime;

            if ($inTime !== null && $outTime !== null && $outTime <= $inTime) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class Exit (Out Time) must be strictly after Actual In-Time.',
                ], 422);
            }

            if ($status === MonitoringStatus::HELD && $outTime === null) {
                $creditMinutes = $user->isAdminHead() ? CrossWingBreakAnalysisService::taskDurationMinutes($task) : 0;
            } elseif ($effectiveCreditStartHis !== null && $outTime !== null) {
                if ($outTime <= $effectiveCreditStartHis) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Class Exit (Out Time) must be after effective start time.',
                    ], 422);
                }
                $creditMinutes = $this->clashService->toMinutes($outTime) - $this->clashService->toMinutes($effectiveCreditStartHis);
                $maxSaneCredit = max(240, CrossWingBreakAnalysisService::taskDurationMinutes($task) + 120);
                if (! $user->isAdminHead() && $creditMinutes > $maxSaneCredit) {
                    return response()->json([
                        'success' => false,
                        'message' => "Logged duration ({$creditMinutes} min) looks unusually high for this slot (max {$maxSaneCredit} min). Check In/Out times for a typo.",
                    ], 422);
                }
            } else {
                $creditMinutes = CrossWingBreakAnalysisService::taskDurationMinutes($task);
            }
        }

        $graceMinutes = (int) config('services.monitoring.edit_lock_grace_minutes', 10);
        $lockAt = $scheduledEnd->copy()->addMinutes($graceMinutes)->setTimezone(config('app.timezone', 'UTC'));
        if ($existing === null && now()->greaterThan($lockAt)) {
            $lockAt = now()->addMinutes($graceMinutes);
        }

        $entrySubmittedAt = $existing?->entry_submitted_at ?? now();
        $isCompleteExit = $status !== MonitoringStatus::HELD || $outTime !== null;
        $exitSubmittedAt = $isCompleteExit ? ($existing?->exit_submitted_at ?? now()) : null;
        $missedBeforeNext = (bool) ($existing?->missed_before_next_class ?? false);
        if (! $missedBeforeNext && $isCompleteExit) {
            $missedBeforeNext = $this->wasSubmittedAfterNextClassStarted($task, $taskDate, $nowIst);
        }

        $effectiveLockAt = $existing?->lock_at ?? $lockAt;
        $isFloorDefaulted = (bool) ($existing?->floor_defaulted ?? false) || $isWindowMissedFix;
        $floorDefaultType = $existing?->floor_default_type;
        if ($isWindowMissedFix) {
            $floorDefaultType = $entryExpired ? 'MISSED_ENTRY' : 'MISSED_EXIT';
        }
        $floorMissReasonFinal = $providedMissReason !== '' ? $providedMissReason : $existing?->floor_miss_reason;
        $persistedLoggerId = $existing?->logged_by_user_id ?? $escalation?->floor_user_id ?? $user->id;
        $isCorrectedByOversight = $canFixOrOverride && ($isWindowMissedFix || $existing !== null);

        $log = DB::transaction(function () use (
            $task,
            $persistedLoggerId,
            $status,
            $activity,
            $inTime,
            $outTime,
            $substituteId,
            $creditFacultyId,
            $creditMinutes,
            $existingNeedsExit,
            $isFloorManagerOnly,
            $existing,
            $data,
            $entrySubmittedAt,
            $exitSubmittedAt,
            $missedBeforeNext,
            $isFloorDefaulted,
            $floorDefaultType,
            $floorMissReasonFinal,
            $isCorrectedByOversight,
            $user,
            $teacherArrivedOnTime,
            $teacherArrivedAtHis,
            $delayReason,
            $lateRoomJoinMinutes,
            $effectiveLockAt,
            $isCompleteExit,
            $isWindowMissedFix,
            $canFixOrOverride,
            $canMarkLeaveOrCancel,
        ): MonitoringLog {
            $lockedExisting = MonitoringLog::query()
                ->where('dpr_task_id', $task->id)
                ->lockForUpdate()
                ->first();
            if (
                ! $canMarkLeaveOrCancel
                && $lockedExisting !== null
                && in_array($lockedExisting->status, [MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)
            ) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'success' => false,
                    'code' => 'READ_ONLY_ADMIN_STATUS',
                    'message' => 'This slot is marked On Leave or Cancelled by Admin/HR and is read-only for Floor/Building staff.',
                ], 422));
            }

            $saved = MonitoringLog::query()->updateOrCreate(
                ['dpr_task_id' => $task->id],
                [
                    'logged_by_user_id' => $lockedExisting?->logged_by_user_id ?? $persistedLoggerId,
                    'status' => $status->value,
                    'hui_activity' => $activity->value,
                    'actual_in_time' => $inTime,
                    'actual_out_time' => $outTime,
                    'substitute_faculty_id' => $substituteId,
                    'credit_faculty_id' => $creditFacultyId,
                    'credit_minutes' => $creditMinutes,
                    'remark' => ($existingNeedsExit && $isFloorManagerOnly)
                        ? ($lockedExisting?->remark ?? $existing?->remark ?? ($data['remark'] ?? null))
                        : ($data['remark'] ?? null),
                    'entry_submitted_at' => $entrySubmittedAt,
                    'exit_submitted_at' => $exitSubmittedAt,
                    'missed_before_next_class' => $missedBeforeNext,
                    'floor_defaulted' => $isFloorDefaulted,
                    'floor_default_type' => $floorDefaultType,
                    'floor_miss_reason' => $floorMissReasonFinal,
                    'corrected_by_user_id' => $isCorrectedByOversight ? $user->id : $existing?->corrected_by_user_id,
                    'corrected_at' => $isCorrectedByOversight ? now() : $existing?->corrected_at,
                    'teacher_arrived_on_time' => $teacherArrivedOnTime,
                    'teacher_arrived_at' => $teacherArrivedAtHis,
                    'delay_reason' => $delayReason !== '' ? $delayReason : null,
                    'late_room_join_minutes' => $lateRoomJoinMinutes,
                    'lock_at' => $effectiveLockAt,
                    'is_locked' => $isCompleteExit,
                ],
            );

            if ($isWindowMissedFix) {
                $escStatus = $canFixOrOverride ? 'APPLIED' : 'AUTO_APPLIED';
                FloorMissedEscalation::query()->updateOrCreate(
                    ['dpr_task_id' => $task->id],
                    [
                        'floor_user_id' => $persistedLoggerId,
                        'building_id' => $task->building_id,
                        'miss_type' => $floorDefaultType ?: 'MISSED_ENTRY',
                        'floor_miss_reason' => $floorMissReasonFinal ?: 'Missed 30-min submission window',
                        'proposed_payload' => [
                            'status' => $status->value,
                            'hui_activity' => $activity->value,
                            'actual_in_time' => $inTime !== null ? substr($inTime, 0, 5) : null,
                            'actual_out_time' => $outTime !== null ? substr($outTime, 0, 5) : null,
                        ],
                        'status' => $escStatus,
                        'resolved_by_user_id' => $canFixOrOverride ? $user->id : null,
                        'resolved_at' => $canFixOrOverride ? now() : null,
                    ],
                );
            }

            return $saved;
        });

        if ($isWindowMissedFix && $isFloorManagerOnly) {
            $this->notifyBuildingInchargesOfDefault(
                task: $task,
                floorUser: $user,
                missType: $floorDefaultType ?: 'MISSED_ENTRY',
                missReason: $floorMissReasonFinal ?: 'Missed deadline',
                windowMinutes: $win['window_minutes'],
            );
        }

        if ($isCorrectedByOversight) {
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'MonitoringLog',
                'entity_id' => $log->id,
                'action' => $user->isAdminHead()
                    ? 'ADMIN_OVERRIDE_MONITORING'
                    : ($user->isAcademicHead() ? 'AH_OVERRIDE_MONITORING' : 'BUILDING_FIXED_FLOOR_MISS'),
                'old_values' => $existing?->toArray(),
                'new_values' => $log->fresh()->toArray(),
                'reason' => $floorMissReasonFinal ?: ($data['remark'] ?? 'Oversight correction'),
            ]);
        }

        $freshLog = $log->fresh(['substituteFaculty.user.pushSubscriptions', 'creditFaculty.user.pushSubscriptions']);
        if ($freshLog !== null) {
            $this->governanceService->syncAndAlertForMonitoringLog($task, $freshLog, $user);
        }
        $taskWithFreshLog = $task->fresh('monitoringLog');
        if ($taskWithFreshLog !== null) {
            app(\App\Services\DspTrackingEngineService::class)->syncFromMonitoringLog($taskWithFreshLog);
        }
        $task->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'room']);
        $targetDate = $task->schedule_date->toDateString();

        if ($freshLog?->substitute_faculty_id !== null || $existing?->substitute_faculty_id !== null) {
            $this->clashService->recomputeForDate($targetDate);
        }

        if ($subClashWarning !== null) {
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'MonitoringLog',
                'entity_id' => $log->id,
                'action' => 'FLOOR_SUBSTITUTE_CLASH_FLAGGED',
                'old_values' => null,
                'new_values' => $subClashWarning,
                'reason' => $subClashWarning['message'],
            ]);
        }

        $oldStatus = $existing ? $existing->status->value : 'Pending';
        $oldCredit = $existing ? "{$existing->credit_minutes} min" : '0 min';
        $displayStatus = match ($status) {
            MonitoringStatus::NAHI_HUA => 'Not Attended (Not Held)',
            MonitoringStatus::CHHUTTI => 'On Leave',
            MonitoringStatus::CANCELLED => 'Cancelled',
            default => "{$status->value} ({$activity->value})",
        };
        $actualInForTeacher = $freshLog?->effectiveTeacherInTime((string) $task->start_time) ?? ($inTime ? substr($inTime, 0, 5) : '—');
        $actualOut = $outTime ? substr($outTime, 0, 5) : '—';
        $floorChanges = [
            ['field' => 'Monitoring Status', 'old' => $oldStatus, 'new' => $displayStatus],
            ['field' => 'Duty Credit', 'old' => $oldCredit, 'new' => "{$creditMinutes} min"],
        ];
        if (! $isNotHeld && ($inTime !== null || $outTime !== null)) {
            $floorChanges[] = ['field' => 'Actual Timing', 'old' => '—', 'new' => "{$actualInForTeacher}–{$actualOut}"];
        }
        if ($freshLog?->substituteFaculty !== null) {
            $floorChanges[] = ['field' => 'Substitute / Credit', 'old' => $task->faculty?->faculty_code ?? '—', 'new' => $freshLog->substituteFaculty->faculty_code];
        }
        if (! empty($data['remark'])) {
            $floorChanges[] = ['field' => 'Floor Remark', 'old' => '—', 'new' => (string) $data['remark']];
        }

        $slotTime = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
        $roomLabel = trim(($task->campus?->code ?? '').' '.($task->room?->room_no ?? ''));
        $reason = $isNotHeld
            ? "Marked Not Attended (Not Held) by Floor Monitoring for {$slotTime} ({$roomLabel})"
            : "Floor Monitoring {$status->value} (Directly Applied) for {$slotTime} ({$roomLabel})";

        $this->notificationService->notifyChange(
            faculty: $task->faculty,
            targetUser: $task->faculty?->user,
            scheduleDate: $targetDate,
            eventType: 'FLOOR_LOGGED',
            eventLabel: $existing ? 'Floor Log Override' : 'Floor Monitoring Applied',
            title: "Floor Log Applied ({$targetDate})",
            reason: $reason,
            changes: $floorChanges,
            actor: $user,
            targetUrl: '/teacher?date='.$targetDate,
        );

        if ($freshLog?->creditFaculty !== null && $freshLog->creditFaculty->id !== $task->faculty_id) {
            $this->notificationService->notifyChange(
                faculty: $freshLog->creditFaculty,
                targetUser: $freshLog->creditFaculty->user,
                scheduleDate: $targetDate,
                eventType: 'CREDIT_TRANSFERRED',
                eventLabel: 'Duty Credit Transfer',
                title: "Duty Credit Added ({$targetDate})",
                reason: "Arrangement / duty credit ({$creditMinutes} min) transferred to you for {$slotTime}",
                changes: $floorChanges,
                actor: $user,
                targetUrl: '/teacher?date='.$targetDate,
            );
        }

        return response()->json([
            'success' => true,
            'approval_mode' => $isWindowMissedFix
                ? ($isFloorManagerOnly ? 'AUTO_APPLIED_WITH_DEFAULT' : 'BUILDING_MISS_CORRECTION')
                : 'DIRECT_APPLIED',
            'requires_admin_approval' => false,
            'requires_building_approval' => false,
            'exit_completed' => $isCompleteExit,
            'floor_defaulted' => $isFloorDefaulted,
            'clash_warning' => $subClashWarning,
            'message' => $subClashWarning !== null
                ? ($subClashWarning['message'].' Saved & overlap deducted from duty total.')
                : ($isWindowMissedFix
                    ? ($isFloorManagerOnly
                        ? 'Teacher attendance applied immediately without approval; Floor Manager late-submission default recorded for Building Oversight.'
                        : 'Missed Floor slot recorded cleanly for Teacher records; Floor Manager window default retained for Oversight.')
                    : ($isCompleteExit
                        ? 'Class monitoring & Exit applied and locked cleanly without extra edits.'
                        : 'Class Entry saved! Submit Class Exit within the configured post-class window.')),
            'data' => $freshLog,
        ]);
    }

    public function escalateMissed(StoreFloorLogRequest $request, FacultyDprTask $task): JsonResponse
    {
        $response = $this->logTask($request, $task);
        if ($response->getStatusCode() === 200) {
            return response()->json($response->getData(true), 201);
        }

        return $response;
    }

    private function notifyBuildingInchargesOfDefault(
        FacultyDprTask $task,
        User $floorUser,
        string $missType,
        string $missReason,
        int $windowMinutes,
    ): void {
        if ($task->building_id === null) {
            return;
        }

        $task->loadMissing(['building', 'room']);
        $taskFloor = $task->room?->floor_label
            ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label'];
        $buildingIncharges = User::query()
            ->with(['pushSubscriptions', 'assignedBuildings', 'assignedRooms'])
            ->where('role', UserRole::BUILDING_INCHARGE->value)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $bi): bool => $bi->matchesAssignedScope($task->building_id, $taskFloor, $task->room_id, $task->campus_id))
            ->values();

        $slotTime = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
        $roomLabel = trim(($task->building?->code ?? '').' '.($task->room?->room_no ?? ''));
        $taskDate = $task->schedule_date->toDateString();

        foreach ($buildingIncharges as $bi) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $bi,
                scheduleDate: $taskDate,
                eventType: 'FLOOR_MISSED_DEFAULT',
                eventLabel: 'Floor Missed Window Default (Auto-Applied)',
                title: "Floor Default ({$missType}): {$roomLabel} ({$slotTime})",
                reason: "{$floorUser->name} missed {$windowMinutes}m deadline; Teacher attendance auto-applied. Floor Reason: {$missReason}",
                changes: [
                    ['field' => 'Floor Status', 'old' => 'Timed Out', 'new' => "Default Recorded ({$missType})"],
                    ['field' => 'Teacher Attendance', 'old' => 'Pending', 'new' => 'Applied Automatically'],
                    ['field' => 'Floor Reason', 'old' => '—', 'new' => $missReason],
                ],
                actor: $floorUser,
                targetUrl: '/floor?tab=weekly_report&date='.$taskDate,
            );
        }
    }

    public function warningsIndex(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['assignedBuildings', 'assignedRooms']);
        $isAdmin = $user->isSuperAdmin() || $user->hasPermission('reports_all_faculty', 'audit_alerts');
        $isBuilding = ! $isAdmin && ($user->isBuildingIncharge() || $user->hasPermission('building_incharge'));

        $query = FloorInchargeWarning::query()
            ->with([
                'floorUser:id,name,campus_id,assigned_building_id,assigned_floor',
                'issuedBy:id,name',
                'building:id,code,name',
                'dprTask:id,campus_id,building_id,room_id,schedule_date,start_time,end_time,batch_display',
                'dprTask.room:id,floor_label,room_no',
            ])
            ->orderByDesc('created_at');

        if (! $isAdmin && ! $isBuilding) {
            $query->where('floor_user_id', $user->id);
        } elseif ($isBuilding) {
            $coveringIds = $this->leaveService->coveringBuildingIdsForIncharge($user, now('Asia/Kolkata')->toDateString());
            $allowedBuildings = array_values(array_unique(array_merge($user->effectiveAccessibleBuildingIds(), $coveringIds)));
            $query->whereIn('building_id', $allowedBuildings !== [] ? $allowedBuildings : [-1]);
            if ($request->filled('floor_user_id')) {
                $query->where('floor_user_id', (int) $request->query('floor_user_id'));
            }
        } else {
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null) {
                $query->where(function ($wq) use ($wingCampusIds): void {
                    $wq->whereHas('building', fn ($bq) => $bq->whereIn('campus_id', $wingCampusIds))
                        ->orWhere(function ($sub) use ($wingCampusIds): void {
                            $sub->whereNull('building_id')
                                ->whereHas('floorUser', fn ($uq) => $uq->whereIn('campus_id', $wingCampusIds));
                        });
                });
            }
            if ($request->filled('floor_user_id')) {
                $query->where('floor_user_id', (int) $request->query('floor_user_id'));
            }
            if ($request->filled('building_id')) {
                $query->where('building_id', (int) $request->query('building_id'));
            }
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        $warnings = $query->limit(100)->get();
        if ($isBuilding) {
            $biCoveringIds = $this->leaveService->coveringBuildingIdsForIncharge($user, now('Asia/Kolkata')->toDateString());
            $warnings = $warnings->filter(function (FloorInchargeWarning $w) use ($user, $biCoveringIds): bool {
                if ($w->dprTask === null) {
                    return true;
                }
                if (in_array((int) $w->dprTask->building_id, $biCoveringIds, true)) {
                    return true;
                }
                $fl = $w->dprTask->room?->floor_label
                    ?? RoomFloorResolver::resolve($w->building?->code, $w->dprTask->room?->room_no)['floor_label'];

                return $user->matchesAssignedScope($w->dprTask->building_id, $fl, $w->dprTask->room_id, $w->dprTask->campus_id);
            })->values();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'open_count' => $warnings->where('status', 'OPEN')->count(),
                'warnings' => $warnings->map(fn (FloorInchargeWarning $w): array => [
                    'id' => $w->id,
                    'floor_user_id' => $w->floor_user_id,
                    'floor_user_name' => $w->floorUser?->name,
                    'issued_by_user_id' => $w->issued_by_user_id,
                    'issued_by_name' => $w->issuedBy?->name,
                    'building_id' => $w->building_id,
                    'building_code' => $w->building?->code,
                    'dpr_task_id' => $w->dpr_task_id,
                    'slot_label' => $w->dprTask ? (substr((string) $w->dprTask->start_time, 0, 5).'–'.substr((string) $w->dprTask->end_time, 0, 5)) : null,
                    'warning_date' => $w->warning_date->toDateString(),
                    'week_start_date' => $w->week_start_date->toDateString(),
                    'category' => $w->category,
                    'reason' => $w->reason,
                    'status' => $w->status,
                    'acknowledged_at' => $w->acknowledged_at?->toIso8601String(),
                    'created_at' => $w->created_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }

    public function storeWarning(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing(['assignedBuildings', 'assignedRooms']);
        $validated = $request->validate([
            'floor_user_id' => ['required', 'integer', 'exists:users,id'],
            'dpr_task_id' => ['nullable', 'integer', 'exists:faculty_dpr_tasks,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'warning_date' => ['nullable', 'date'],
            'category' => ['required', 'string', 'in:MISSED_ENTRY,MISSED_EXIT,INCOMPLETE_SLOT,MANUAL'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $targetFloorUser = User::query()->with(['pushSubscriptions', 'assignedBuildings', 'assignedRooms'])->findOrFail((int) $validated['floor_user_id']);
        if (! $targetFloorUser->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot issue warning to a deactivated staff account.',
            ], 422);
        }
        $isActorAhOrSa = $actor->isAdminHead() || $actor->isAcademicHead();
        $isValidTarget = $targetFloorUser->isFloorIncharge()
            || ($isActorAhOrSa && $targetFloorUser->isBuildingIncharge());
        if (! $isValidTarget) {
            return response()->json([
                'success' => false,
                'message' => $isActorAhOrSa
                    ? 'Warnings can be issued only to Floor Incharge or Building Incharge accounts.'
                    : 'Building Incharge can issue floor warnings only to Floor Incharge accounts.',
            ], 422);
        }

        $task = ! empty($validated['dpr_task_id'])
            ? FacultyDprTask::query()->find((int) $validated['dpr_task_id'])
            : null;
        $buildingId = $validated['building_id']
            ?? $task?->building_id
            ?? $targetFloorUser->assigned_building_id
            ?? ($targetFloorUser->effectiveAccessibleBuildingIds()[0] ?? null);
        $warnDate = ! empty($validated['warning_date'])
            ? (string) $validated['warning_date']
            : ($task?->schedule_date?->toDateString() ?? now('Asia/Kolkata')->toDateString());
        $warnCampusId = $task?->campus_id ?? $targetFloorUser->campus_id;

        if ($task !== null && $buildingId !== null && $task->building_id !== null && (int) $task->building_id !== (int) $buildingId) {
            return response()->json([
                'success' => false,
                'message' => 'Selected building does not match the referenced task building.',
            ], 422);
        }

        $warningDate = ! empty($validated['warning_date'])
            ? Carbon::parse((string) $validated['warning_date'], 'Asia/Kolkata')
            : ($task ? $task->schedule_date->copy() : now('Asia/Kolkata'));
        $warningDateStr = $warningDate->toDateString();

        $isBiScoped = ($actor->isBuildingIncharge() || $actor->hasPermission('building_incharge'))
            && ! $actor->isAdminHead()
            && ! $actor->isAcademicHead();

        $wingCampusIds = $actor->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! $isBiScoped) {
            if (! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $targetFloorUser->isVisibleInCampus($cid))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can issue floor warnings only to Floor Incharges inside their assigned wing(s).',
                ], 403);
            }
            if ($buildingId !== null) {
                $bldCampusId = Building::query()->whereKey($buildingId)->value('campus_id');
                if ($bldCampusId !== null && ! in_array((int) $bldCampusId, $wingCampusIds, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: Wing Admin can issue floor warnings only inside their assigned wing(s).',
                    ], 403);
                }
            }
        }

        if ($isBiScoped) {
            $coveringIds = $this->leaveService->coveringBuildingIdsForIncharge($actor, $warningDateStr);
            $allowed = array_values(array_unique(array_merge($actor->effectiveAccessibleBuildingIds(), $coveringIds)));
            if ($allowed === [] || $buildingId === null || ! in_array((int) $buildingId, $allowed, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can issue warnings only for buildings assigned or covered by them.',
                ], 403);
            }
            if ($task !== null && ! in_array((int) $task->building_id, $coveringIds, true)) {
                $task->loadMissing(['building', 'room']);
                $tFloor = $task->room?->floor_label
                    ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label'];
                if (! $actor->matchesAssignedScope($task->building_id, $tFloor, $task->room_id, $task->campus_id)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: referenced room/floor is outside your assigned scope.',
                    ], 403);
                }
            }
            $targetBlds = $targetFloorUser->effectiveAccessibleBuildingIds();
            if ($targetBlds !== [] && array_intersect($targetBlds, $allowed) === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: selected Floor Incharge is not assigned to your building(s).',
                ], 403);
            }
            if ($targetBlds === []) {
                $targetCampusId = (int) (Building::query()->whereKey((int) $buildingId)->value('campus_id') ?? 0);
                if ($targetCampusId > 0 && ! $targetFloorUser->isVisibleInCampus($targetCampusId)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Forbidden: selected Floor Incharge belongs to another wing.',
                    ], 403);
                }
            }
        }

        $warnHoliday = app(AcademicCalendarService::class)->activeDayOnDate($warnDate, $warnCampusId ? (int) $warnCampusId : null);
        if ($warnHoliday !== null && $warnHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$warnDate} is marked as {$warnHoliday->day_type} ({$warnHoliday->title}). Floor warnings are paused during this holiday.",
            ], 422);
        }

        $weekStart = $warningDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();

        $warning = FloorInchargeWarning::query()->create([
            'floor_user_id' => $targetFloorUser->id,
            'issued_by_user_id' => $actor->id,
            'building_id' => $buildingId,
            'dpr_task_id' => $task?->id,
            'warning_date' => $warningDate->toDateString(),
            'week_start_date' => $weekStart,
            'category' => $validated['category'],
            'reason' => trim((string) $validated['reason']),
            'status' => 'OPEN',
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FloorInchargeWarning',
            'entity_id' => $warning->id,
            'action' => 'FLOOR_INCHARGE_WARNING_ISSUED',
            'old_values' => null,
            'new_values' => $warning->toArray(),
            'reason' => $warning->reason,
        ]);

        $targetUrl = $targetFloorUser->isBuildingIncharge() ? '/reports' : '/floor?tab=weekly_report';
        $roleLabelText = $targetFloorUser->isBuildingIncharge() ? 'Building Incharge' : 'Floor Incharge';
        $this->notificationService->notifyChange(
            faculty: null,
            targetUser: $targetFloorUser,
            scheduleDate: $warningDate->toDateString(),
            eventType: 'FLOOR_INCHARGE_WARNING',
            eventLabel: "{$roleLabelText} Warning",
            title: "{$roleLabelText} Warning ({$warning->category})",
            reason: $warning->reason,
            changes: [
                ['field' => 'Category', 'old' => 'Normal', 'new' => $warning->category],
                ['field' => 'Issued By', 'old' => '—', 'new' => $actor->name],
            ],
            actor: $actor,
            targetUrl: $targetUrl,
        );

        return response()->json([
            'success' => true,
            'message' => "Warning issued to {$targetFloorUser->name} and delivered to their panel.",
            'data' => $warning->load(['floorUser:id,name', 'issuedBy:id,name', 'building:id,code,name']),
        ], 201);
    }

    public function acknowledgeWarning(Request $request, FloorInchargeWarning $warning): JsonResponse
    {
        $user = $request->user();
        if ($warning->floor_user_id !== $user->id && ! $user->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only the warned Floor Incharge can acknowledge this warning.',
            ], 403);
        }

        if ($warning->status !== 'ACKNOWLEDGED') {
            $warning->forceFill([
                'status' => 'ACKNOWLEDGED',
                'acknowledged_at' => now(),
            ])->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Floor warning acknowledged.',
            'data' => $warning->fresh(),
        ]);
    }

    /**
     * Compute live & configured deadline states for a scheduled slot.
     *
     * @return array{
     *   window_minutes: int,
     *   start_at: Carbon|false,
     *   end_at: Carbon|false,
     *   entry_deadline: Carbon|null,
     *   exit_deadline: Carbon|null,
     *   in_prestart: bool,
     *   is_live_now: bool,
     *   has_ended: bool,
     *   exit_pending: bool,
     *   is_completed: bool,
     *   entry_window_expired: bool,
     *   exit_window_expired: bool
     * }
     */
    private function evaluateTaskWindow(
        FacultyDprTask $task,
        ?MonitoringLog $log,
        OperationalPolicy $policy,
        Carbon $nowIst,
    ): array {
        $taskDate = $task->schedule_date->toDateString();
        $windowMinutes = max(5, (int) ($policy->floor_submission_window_minutes ?? 30));

        $startAt = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $task->start_time, 0, 8),
            'Asia/Kolkata'
        );
        $endAt = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $task->end_time, 0, 8),
            'Asia/Kolkata'
        );

        $entryDeadline = $startAt !== false ? $startAt->copy()->addMinutes($windowMinutes) : null;
        $exitDeadline = $endAt !== false ? $endAt->copy()->addMinutes($windowMinutes) : null;

        $exitPending = $log !== null && $log->status === MonitoringStatus::HELD && $log->actual_out_time === null;
        $isCompleted = $log !== null && ! $exitPending;
        $hasEnded = $endAt !== false && $nowIst->greaterThanOrEqualTo($endAt);
        $inPrestart = $startAt !== false && $nowIst->greaterThanOrEqualTo($startAt->copy()->subMinutes(10)) && $nowIst->lessThan($startAt);
        $isLiveNow = $startAt !== false && $endAt !== false && $nowIst->greaterThanOrEqualTo($startAt) && $nowIst->lessThanOrEqualTo($endAt);

        $entryWindowExpired = $log === null && $entryDeadline !== null && $nowIst->greaterThan($entryDeadline);
        $exitWindowExpired = $exitPending && $exitDeadline !== null && $nowIst->greaterThan($exitDeadline);

        return [
            'window_minutes' => $windowMinutes,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'entry_deadline' => $entryDeadline,
            'exit_deadline' => $exitDeadline,
            'in_prestart' => $inPrestart,
            'is_live_now' => $isLiveNow,
            'has_ended' => $hasEnded,
            'exit_pending' => $exitPending,
            'is_completed' => $isCompleted,
            'entry_window_expired' => $entryWindowExpired,
            'exit_window_expired' => $exitWindowExpired,
        ];
    }

    /**
     * Find any earlier scheduled slot blocking `$task`:
     * - Same room: ALWAYS blocks until previous class's final Exit/status is submitted (no overlapping class in room).
     * - Other rooms on same building & floor: blocks once their scheduled end_time has elapsed without Exit.
     *
     * @param  Collection<int, FacultyDprTask>  $sameDayTasks
     */
    private function findBlockingPriorTask(
        FacultyDprTask $task,
        Collection $sameDayTasks,
        string $taskFloorLabel,
        ?Carbon $nowIst = null,
    ): ?FacultyDprTask {
        $nowCarbon = $nowIst ?? now('Asia/Kolkata');
        $nowHis = $nowCarbon->format('H:i:s');
        $isTodayIst = $task->schedule_date->toDateString() === $nowCarbon->toDateString();

        foreach ($sameDayTasks as $candidate) {
            if ($candidate->id === $task->id || $candidate->status === ScheduleStatus::CANCELLED) {
                continue;
            }
            if ($task->building_id !== null && $candidate->building_id !== $task->building_id) {
                continue;
            }
            $candFloor = $candidate->room?->floor_label
                ?? RoomFloorResolver::resolve($candidate->building?->code, $candidate->room?->room_no)['floor_label'];
            if ($candFloor !== $taskFloorLabel) {
                continue;
            }
            $sameRoom = $task->room_id !== null && $candidate->room_id !== null && $candidate->room_id === $task->room_id;
            if ($sameRoom) {
                if ((string) $candidate->start_time >= (string) $task->start_time) {
                    continue;
                }
            } elseif ((string) $candidate->end_time > (string) $task->start_time) {
                continue;
            }
            if ($isTodayIst && ! $sameRoom && (string) $candidate->end_time > $nowHis) {
                continue;
            }

            $cLog = $candidate->monitoringLog;
            $missingExit = $cLog !== null && $cLog->status === MonitoringStatus::HELD && $cLog->actual_out_time === null;
            if ($cLog === null || $missingExit) {
                return $candidate;
            }
        }

        return null;
    }

    private function wasSubmittedAfterNextClassStarted(
        FacultyDprTask $task,
        string $taskDate,
        Carbon $nowIst,
    ): bool {
        $laterQuery = FacultyDprTask::query()
            ->where('campus_id', $task->campus_id)
            ->when($task->building_id !== null, fn ($q) => $q->where('building_id', $task->building_id))
            ->where('id', '!=', $task->id)
            ->where('status', ScheduleStatus::PUBLISHED->value)
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
            ->where('start_time', '>=', $task->end_time)
            ->orderBy('start_time');
        $laterTasks = DateFilter::eq($laterQuery, 'schedule_date', $taskDate)
            ->get(['start_time', 'room_id', 'building_id']);

        if ($laterTasks->isEmpty()) {
            return false;
        }

        $earliestNextStart = $laterTasks->min('start_time');
        if ($earliestNextStart === null) {
            return false;
        }

        $nextStartAt = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $earliestNextStart, 0, 8),
            'Asia/Kolkata'
        );

        return $nextStartAt !== false && $nowIst->greaterThan($nextStartAt);
    }

    private function authorizeTaskScope(User $user, FacultyDprTask $task): ?JsonResponse
    {
        $user->loadMissing(['assignedBuildings', 'assignedRooms']);
        $task->loadMissing(['building', 'room']);
        $taskFloorLabel = trim((string) ($task->room?->floor_label
            ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label']));

        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! $user->isAdminHead() && ! $user->isBuildingIncharge() && ! $user->isVisibleInCampus((int) $task->campus_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin access is restricted to your assigned wing.',
            ], 403);
        }
        if ($user->isBuildingIncharge() && ! $user->isAdminHead()) {
            $coveringIds = $this->leaveService->coveringBuildingIdsForIncharge(
                $user,
                $task->schedule_date->toDateString(),
            );
            $inCoveredBuilding = in_array((int) $task->building_id, $coveringIds, true);
            if (! $inCoveredBuilding && ! $user->matchesAssignedScope($task->building_id, $taskFloorLabel, $task->room_id, $task->campus_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can monitor only their assigned rooms, floors, or building(s).',
                ], 403);
            }
        }
        if ($user->isFloorIncharge() && Schema::hasTable('floor_coverage_overrides')) {
            $hasCoverage = DateFilter::eq(
                FloorCoverageOverride::query()
                    ->where('replacement_floor_user_id', $user->id)
                    ->where('building_id', $task->building_id),
                'coverage_date',
                $task->schedule_date->toDateString(),
            )->get()->contains(function (FloorCoverageOverride $ov) use ($taskFloorLabel): bool {
                $ovFloor = trim((string) $ov->floor_label);

                return $ovFloor === '' || strcasecmp($ovFloor, 'ALL') === 0 || strcasecmp($ovFloor, $taskFloorLabel) === 0;
            });

            if ($hasCoverage) {
                return null;
            }
        }
        if ($user->isFloorIncharge() && ! $user->matchesAssignedScope($task->building_id, $taskFloorLabel, $task->room_id, $task->campus_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor Incharge can monitor only their assigned building, floor(s), or room(s).',
            ], 403);
        }

        return null;
    }
}
