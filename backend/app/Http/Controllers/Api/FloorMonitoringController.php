<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFloorLogRequest;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\Room;
use App\Models\User;
use App\Services\ClashDetectionService;
use App\Services\DualNotificationService;
use App\Services\FloorAccountabilityReportService;
use App\Services\PunctualityGovernanceService;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class FloorMonitoringController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DualNotificationService $notificationService,
        private readonly FloorAccountabilityReportService $floorReportService,
        private readonly PunctualityGovernanceService $governanceService,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings']);
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $date = (string) $request->query('date', $todayIst);
        $search = strtoupper(trim((string) $request->query('search', '')));
        $requestedBuildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $requestedFloor = trim((string) $request->query('floor_label', ''));
        $roomId = $request->filled('room_id') ? (int) $request->query('room_id') : null;
        $timeWindow = trim((string) $request->query('time_window', ''));
        $onlyLive = filter_var($request->query('only_live', false), FILTER_VALIDATE_BOOLEAN);
        $includeCompleted = filter_var($request->query('include_completed', false), FILTER_VALIDATE_BOOLEAN);
        $isFloorViewer = $user->isFloorIncharge() && ! $user->isAdminHead();
        $isBuildingViewer = $user->isBuildingIncharge() && ! $user->isAdminHead();
        $allowedBuildingIds = $isBuildingViewer ? $user->assignedBuildingIds() : null;

        if ($isBuildingViewer && $requestedBuildingId !== null && ! in_array($requestedBuildingId, $allowedBuildingIds ?? [], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Building Incharge can access only their assigned building(s).',
            ], 403);
        }

        $campusId = $isFloorViewer
            ? $user->campus_id
            : ($request->filled('campus_id') ? (int) $request->query('campus_id') : null);

        $lockedBuildingId = $isFloorViewer ? $user->assigned_building_id : null;
        $lockedFloorLabel = ($isFloorViewer && $user->assigned_floor !== null && trim($user->assigned_floor) !== '')
            ? trim($user->assigned_floor)
            : null;

        $effectiveBuildingId = $lockedBuildingId ?? $requestedBuildingId;
        $effectiveFloorLabel = $lockedFloorLabel
            ?? ($requestedFloor !== '' && strtoupper($requestedFloor) !== 'ALL' ? $requestedFloor : null);

        $baseQuery = FacultyDprTask::query()
            ->with(['faculty', 'campus', 'building', 'room', 'monitoringLog.substituteFaculty'])
            ->whereDate('schedule_date', $date)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->whereHas('faculty', fn ($q) => $q->where('monitoring_enabled', true))
            ->where('task_type', '!=', TaskType::LUNCH_BREAK->value)
            ->orderBy('start_time');

        if ($campusId !== null) {
            $baseQuery->where('campus_id', $campusId);
        }

        if ($allowedBuildingIds !== null) {
            $baseQuery->whereIn('building_id', $allowedBuildingIds !== [] ? $allowedBuildingIds : [-1]);
        }

        if ($effectiveBuildingId !== null && $effectiveBuildingId > 0) {
            $baseQuery->where('building_id', $effectiveBuildingId);
        }

        if ($effectiveFloorLabel !== null) {
            $baseQuery->whereHas('room', fn ($rq) => $rq->where('floor_label', $effectiveFloorLabel));
        }

        $allScopedTasks = (clone $baseQuery)->get();
        $nowHis = $nowIst->format('H:i:s');
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');

        // Summary counters across the floor's day before live-window trimming
        $completedTodayCount = 0;
        $pendingExitCount = 0;
        $unsubmittedOverdueCount = 0;
        foreach ($allScopedTasks as $st) {
            $sLog = $st->monitoringLog;
            $hasLog = $sLog !== null;
            $isExitPending = $hasLog && $sLog->status === MonitoringStatus::HELD && $sLog->actual_out_time === null;
            if ($hasLog && ! $isExitPending) {
                $completedTodayCount++;
            } elseif ($isExitPending) {
                $pendingExitCount++;
            } elseif ($date < $todayIst || ($date === $todayIst && (string) $st->end_time < $nowHis)) {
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
        $floorPoolRooms = (clone $roomsFilterQuery)->get(['floor_number', 'floor_label']);
        $floorOptions = $floorPoolRooms
            ->filter(fn (Room $r): bool => $r->floor_label !== null && $r->floor_label !== '')
            ->sortBy('floor_number')
            ->pluck('floor_label')
            ->unique()
            ->values()
            ->all();

        if ($effectiveFloorLabel !== null) {
            $roomsFilterQuery->where('floor_label', $effectiveFloorLabel);
        }
        $rooms = $roomsFilterQuery->get(['id', 'campus_id', 'building_id', 'room_no', 'room_type', 'floor_number', 'floor_label']);

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_date' => $date,
                'campus_id' => $campusId,
                'live_time_ist' => $nowIst->format('H:i'),
                'live_window_mode' => $isFloorViewer ? 'STRICT_10M_PRESTART_AND_PENDING_EXITS' : ($onlyLive ? 'LIVE_AND_10M' : 'FULL_DAY'),
                'queue_summary' => [
                    'total_day_slots' => $allScopedTasks->count(),
                    'completed_count' => $completedTodayCount,
                    'pending_exit_count' => $pendingExitCount,
                    'unsubmitted_overdue_count' => $unsubmittedOverdueCount,
                    'visible_active_count' => $filteredTasks->count(),
                ],
                'stationed_scope' => [
                    'campus_code' => $user->campus?->code,
                    'building_id' => $lockedBuildingId,
                    'building_code' => $user->assignedBuilding?->code,
                    'building_name' => $user->assignedBuilding?->name,
                    'floor_label' => $lockedFloorLabel,
                    'is_locked_to_building' => $lockedBuildingId !== null,
                    'is_locked_to_floor' => $lockedFloorLabel !== null,
                    'is_building_incharge' => $isBuildingViewer,
                    'assigned_buildings' => $isBuildingViewer ? $buildings->values() : [],
                ],
                'buildings' => $buildings,
                'floor_options' => $floorOptions,
                'rooms' => $rooms,
                'time_windows' => $timeWindows,
                'tasks' => $filteredTasks->map(function (FacultyDprTask $t) use ($date, $user, $nowIst, $allScopedTasks): array {
                    $startAt = Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $date.' '.substr((string) $t->start_time, 0, 8),
                        'Asia/Kolkata'
                    );
                    $endAt = Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $date.' '.substr((string) $t->end_time, 0, 8),
                        'Asia/Kolkata'
                    );
                    $floorInfo = $t->room?->floor_label
                        ? ['floor_number' => $t->room->floor_number ?? 99, 'floor_label' => $t->room->floor_label]
                        : RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no);

                    $blockingPrior = $this->findBlockingPriorTask($t, $allScopedTasks, $floorInfo['floor_label'], $nowIst);
                    $log = $t->monitoringLog;
                    $exitPending = $log !== null && $log->status === MonitoringStatus::HELD && $log->actual_out_time === null;
                    $hasEnded = $endAt !== false && $nowIst->greaterThanOrEqualTo($endAt);
                    $inPrestart = $startAt !== false && $nowIst->greaterThanOrEqualTo($startAt->copy()->subMinutes(10)) && $nowIst->lessThan($startAt);
                    $isLiveNow = $startAt !== false && $endAt !== false && $nowIst->greaterThanOrEqualTo($startAt) && $nowIst->lessThanOrEqualTo($endAt);
                    $exitRequiredNow = $hasEnded && ($log === null || $exitPending);

                    return [
                        'id' => $t->id,
                        'faculty_id' => $t->faculty_id,
                        'faculty_code' => $t->faculty?->faculty_code,
                        'faculty_name' => $t->faculty?->name,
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
                        'task_type' => $t->task_type->value,
                        'start_time' => substr((string) $t->start_time, 0, 5),
                        'end_time' => substr((string) $t->end_time, 0, 5),
                        'duration_minutes' => $t->duration_minutes,
                        'can_log_now' => true,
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
                        'monitoring_log' => $log ? [
                            'id' => $log->id,
                            'status' => $log->status->value,
                            'hui_activity' => $log->hui_activity->value,
                            'actual_in_time' => $log->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : null,
                            'actual_out_time' => $log->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null,
                            'substitute_faculty_id' => $log->substitute_faculty_id,
                            'substitute_faculty_code' => $log->substituteFaculty?->faculty_code,
                            'credit_minutes' => $log->credit_minutes,
                            'student_count' => $log->student_count,
                            'remark' => $log->remark,
                            'entry_submitted_at' => $log->entry_submitted_at?->toIso8601String(),
                            'exit_submitted_at' => $log->exit_submitted_at?->toIso8601String(),
                            'missed_before_next_class' => (bool) $log->missed_before_next_class,
                            'teacher_arrived_on_time' => (bool) $log->teacher_arrived_on_time,
                            'teacher_arrived_at' => $log->teacher_arrived_at ? substr((string) $log->teacher_arrived_at, 0, 5) : null,
                            'delay_reason' => $log->delay_reason,
                            'late_room_join_minutes' => (int) $log->late_room_join_minutes,
                            'is_locked' => $log->is_locked || ($log->lock_at !== null && now()->greaterThan($log->lock_at) && ! $exitPending),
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
            if ($buildingFilterId !== null && ! in_array($buildingFilterId, $user->assignedBuildingIds(), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can inspect only their assigned building(s).',
                ], 403);
            }
        }

        $report = $this->floorReportService->buildWeeklyReport(
            viewer: $user,
            referenceDate: $date,
            targetFloorUserId: $targetFloorUserId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            buildingFilterId: $buildingFilterId,
        );

        return response()->json([
            'success' => true,
            'data' => $report,
        ]);
    }

    public function markWaiting(Request $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        if (! $user->isFloorIncharge() && ! $user->isBuildingIncharge() && ! $user->isAdminHead()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Floor Incharge, Building Incharge, or Academic Head can mark waiting state.',
            ], 403);
        }

        $task->loadMissing(['building', 'room', 'monitoringLog']);
        if ($denied = $this->authorizeTaskScope($user, $task)) {
            return $denied;
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');
        $taskDate = $task->schedule_date->toDateString();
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

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $plus10His = $nowIst->copy()->addMinutes(10)->format('H:i:s');
        $taskDate = $task->schedule_date->toDateString();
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

        // Enforce mandatory prior Class Exit completion BEFORE starting/logging the next class
        if (! $user->isAdminHead()) {
            $taskFloor = $task->room?->floor_label
                ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label'];

            $dayFloorQuery = FacultyDprTask::query()
                ->with(['building', 'room', 'monitoringLog'])
                ->where('campus_id', $task->campus_id)
                ->where('status', '!=', ScheduleStatus::CANCELLED->value)
                ->where('task_type', '!=', TaskType::LUNCH_BREAK->value)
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

        $existing = MonitoringLog::query()->where('dpr_task_id', $task->id)->first();
        $existingNeedsExit = $existing !== null && $existing->status === MonitoringStatus::HELD && $existing->actual_out_time === null;
        if ($existing !== null && ! $user->isAdminHead() && ! $existingNeedsExit) {
            $expiredLock = $existing->is_locked || ($existing->lock_at !== null && now()->greaterThan($existing->lock_at));
            if ($expiredLock) {
                return response()->json([
                    'success' => false,
                    'message' => 'Entry locked after the 5-10 minute post-class window. Contact Academic Head for CCTV review override.',
                ], 423);
            }
        }

        $data = $request->validated();
        $status = MonitoringStatus::from($data['status']);
        $activity = HuiActivity::from($data['hui_activity']);

        $inTime = isset($data['actual_in_time']) ? $data['actual_in_time'].':00' : null;
        $outTime = isset($data['actual_out_time']) ? $data['actual_out_time'].':00' : null;

        if ($existingNeedsExit && ! $user->isAdminHead()) {
            $expiredGrace = $existing->lock_at !== null && now()->greaterThan($existing->lock_at);
            if ($expiredGrace) {
                $existingIn = $existing->actual_in_time ? substr((string) $existing->actual_in_time, 0, 8) : null;
                if ($status !== $existing->status || $activity !== $existing->hui_activity || ($existingIn !== null && $inTime !== null && $inTime !== $existingIn)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Entry fields are locked after grace window; only Class Exit Out-Time may be completed.',
                    ], 423);
                }
            }
        }

        $teacherArrivedOnTime = array_key_exists('teacher_arrived_on_time', $data)
            ? filter_var($data['teacher_arrived_on_time'], FILTER_VALIDATE_BOOLEAN)
            : ($task->waiting_arrived_at !== null || (bool) ($existing?->teacher_arrived_on_time ?? false));

        $lateRoomJoinMinutes = ($inTime !== null && $inTime > $schedStartHis)
            ? max(0, $this->clashService->toMinutes($inTime) - $this->clashService->toMinutes($schedStartHis))
            : 0;

        $delayReason = trim((string) (array_key_exists('delay_reason', $data)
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

        $substituteId = isset($data['substitute_faculty_id']) ? (int) $data['substitute_faculty_id'] : null;

        $noCredit = in_array($status, [MonitoringStatus::NAHI_HUA, MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)
            || $activity === HuiActivity::SELF_STUDY;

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
                $creditMinutes = $user->isAdminHead() ? $task->duration_minutes : 0;
            } elseif ($effectiveCreditStartHis !== null && $outTime !== null) {
                if ($outTime <= $effectiveCreditStartHis) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Class Exit (Out Time) must be after effective start time.',
                    ], 422);
                }
                $creditMinutes = $this->clashService->toMinutes($outTime) - $this->clashService->toMinutes($effectiveCreditStartHis);
            } else {
                $creditMinutes = $task->duration_minutes;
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
        $shouldAutoLockAfterExit = ! $user->isAdminHead()
            && $isCompleteExit
            && $existingNeedsExit
            && $effectiveLockAt !== null
            && now()->greaterThan($effectiveLockAt);

        $log = MonitoringLog::query()->updateOrCreate(
            ['dpr_task_id' => $task->id],
            [
                'logged_by_user_id' => $user->id,
                'status' => $status->value,
                'hui_activity' => $activity->value,
                'actual_in_time' => $inTime,
                'actual_out_time' => $outTime,
                'substitute_faculty_id' => $substituteId,
                'credit_faculty_id' => $creditFacultyId,
                'credit_minutes' => $creditMinutes,
                'student_count' => $data['student_count'] ?? null,
                'remark' => $data['remark'] ?? null,
                'entry_submitted_at' => $entrySubmittedAt,
                'exit_submitted_at' => $exitSubmittedAt,
                'missed_before_next_class' => $missedBeforeNext,
                'teacher_arrived_on_time' => $teacherArrivedOnTime,
                'teacher_arrived_at' => $teacherArrivedAtHis,
                'delay_reason' => $delayReason !== '' ? $delayReason : null,
                'late_room_join_minutes' => $lateRoomJoinMinutes,
                'lock_at' => $effectiveLockAt,
                'is_locked' => $shouldAutoLockAfterExit,
            ],
        );

        if ($existing !== null && $user->isAdminHead()) {
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'MonitoringLog',
                'entity_id' => $log->id,
                'action' => 'ADMIN_OVERRIDE_MONITORING',
                'old_values' => $existing->toArray(),
                'new_values' => $log->fresh()->toArray(),
                'reason' => $data['remark'] ?? 'Admin override',
            ]);
        }

        $freshLog = $log->fresh(['substituteFaculty.user.pushSubscriptions', 'creditFaculty.user.pushSubscriptions']);
        if ($freshLog !== null) {
            $this->governanceService->syncAndAlertForMonitoringLog($task, $freshLog, $user);
        }
        $task->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'room']);
        $targetDate = $task->schedule_date->toDateString();

        $oldStatus = $existing ? $existing->status->value : 'Pending';
        $oldCredit = $existing ? "{$existing->credit_minutes} min" : '0 min';
        $actualInForTeacher = $freshLog?->effectiveTeacherInTime((string) $task->start_time) ?? ($inTime ? substr($inTime, 0, 5) : '—');
        $actualOut = $outTime ? substr($outTime, 0, 5) : '—';
        $floorChanges = [
            ['field' => 'Monitoring Status', 'old' => $oldStatus, 'new' => "{$status->value} ({$activity->value})"],
            ['field' => 'Duty Credit', 'old' => $oldCredit, 'new' => "{$creditMinutes} min"],
        ];
        if ($inTime !== null || $outTime !== null) {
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
        $reason = "Floor Monitoring {$status->value} (Directly Applied) for {$slotTime} ({$roomLabel})";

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
            'approval_mode' => 'DIRECT_APPLIED',
            'requires_admin_approval' => false,
            'exit_completed' => $isCompleteExit,
            'message' => $isCompleteExit
                ? 'Class monitoring & Exit applied directly without extra approval.'
                : 'Class Entry saved! Remember to submit Class Exit (Out Time) before the next class starts.',
            'data' => $freshLog,
        ]);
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
        $nowHis = ($nowIst ?? now('Asia/Kolkata'))->format('H:i:s');

        foreach ($sameDayTasks as $candidate) {
            if ($candidate->id === $task->id) {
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
            if (! $sameRoom && (string) $candidate->end_time > $nowHis) {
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
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->where('task_type', '!=', TaskType::LUNCH_BREAK->value)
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
        if ($user->isBuildingIncharge() && ! $user->isAdminHead()) {
            $allowedBuildings = $user->assignedBuildingIds();
            if (! in_array((int) $task->building_id, $allowedBuildings, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can monitor only their assigned building(s).',
                ], 403);
            }
        }
        if ($user->isFloorIncharge() && $user->campus_id !== $task->campus_id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor Incharge can monitor only their assigned campus.',
            ], 403);
        }
        if ($user->isFloorIncharge() && $user->assigned_building_id !== null && $user->assigned_building_id !== $task->building_id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor Incharge can monitor only their assigned building.',
            ], 403);
        }
        if ($user->isFloorIncharge() && $user->assigned_floor !== null && trim($user->assigned_floor) !== '') {
            $taskFloor = $task->room?->floor_label
                ?? RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no)['floor_label'];
            if ($taskFloor !== trim($user->assigned_floor)) {
                return response()->json([
                    'success' => false,
                    'message' => "Forbidden: Floor Incharge is assigned specifically to {$user->assigned_floor}.",
                ], 403);
            }
        }

        return null;
    }
}
