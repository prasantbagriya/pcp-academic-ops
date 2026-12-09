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
use App\Services\ClashDetectionService;
use App\Services\DualNotificationService;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FloorMonitoringController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['campus', 'assignedBuilding']);
        $date = (string) $request->query('date', '2026-12-08');
        $search = strtoupper(trim((string) $request->query('search', '')));
        $requestedBuildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $requestedFloor = trim((string) $request->query('floor_label', ''));
        $roomId = $request->filled('room_id') ? (int) $request->query('room_id') : null;
        $timeWindow = trim((string) $request->query('time_window', ''));
        $onlyLive = filter_var($request->query('only_live', false), FILTER_VALIDATE_BOOLEAN);

        $campusId = $user->isFloorIncharge()
            ? $user->campus_id
            : ($request->filled('campus_id') ? (int) $request->query('campus_id') : null);

        $lockedBuildingId = $user->isFloorIncharge() ? $user->assigned_building_id : null;
        $lockedFloorLabel = ($user->isFloorIncharge() && $user->assigned_floor !== null && trim($user->assigned_floor) !== '')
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

        if ($effectiveBuildingId !== null && $effectiveBuildingId > 0) {
            $baseQuery->where('building_id', $effectiveBuildingId);
        }

        if ($effectiveFloorLabel !== null) {
            $baseQuery->whereHas('room', fn ($rq) => $rq->where('floor_label', $effectiveFloorLabel));
        }

        $allScopedTasks = (clone $baseQuery)->get();
        $timeWindows = $allScopedTasks
            ->map(fn (FacultyDprTask $t): string => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($roomId !== null && $roomId > 0) {
            $baseQuery->where('room_id', $roomId);
        }

        if ($timeWindow !== '' && str_contains($timeWindow, '-')) {
            [$wStart, $wEnd] = explode('-', $timeWindow, 2);
            $baseQuery->where('start_time', substr(trim($wStart), 0, 5).':00')
                ->where('end_time', substr(trim($wEnd), 0, 5).':00');
        } elseif ($onlyLive) {
            $nowIst = now('Asia/Kolkata')->format('H:i:s');
            $baseQuery->where('start_time', '<=', $nowIst)
                ->where('end_time', '>=', $nowIst);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $baseQuery->where(function ($q) use ($like): void {
                $q->whereHas('faculty', function ($fq) use ($like): void {
                    $fq->whereRaw("UPPER(faculty_code) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("UPPER(name) LIKE ? ESCAPE '!'", [$like]);
                })
                    ->orWhereHas('room', function ($rq) use ($like): void {
                        $rq->whereRaw("UPPER(room_no) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("UPPER(COALESCE(floor_label, '')) LIKE ? ESCAPE '!'", [$like]);
                    })
                    ->orWhereHas('building', fn ($bq) => $bq->whereRaw("UPPER(code) LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereRaw("UPPER(COALESCE(batch_display, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("UPPER(COALESCE(short_class_label, '')) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        $tasks = $baseQuery->get();

        $buildingsQuery = Building::query()->orderBy('sort_order');
        if ($campusId !== null) {
            $buildingsQuery->where('campus_id', $campusId);
        }
        if ($lockedBuildingId !== null) {
            $buildingsQuery->where('id', $lockedBuildingId);
        }
        $buildings = $buildingsQuery->get(['id', 'campus_id', 'code', 'name']);

        $roomsFilterQuery = Room::query()->where('is_active', true)->orderBy('floor_number')->orderBy('room_no');
        if ($campusId !== null) {
            $roomsFilterQuery->where('campus_id', $campusId);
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
                'live_time_ist' => now('Asia/Kolkata')->format('H:i'),
                'stationed_scope' => [
                    'campus_code' => $user->campus?->code,
                    'building_id' => $lockedBuildingId,
                    'building_code' => $user->assignedBuilding?->code,
                    'building_name' => $user->assignedBuilding?->name,
                    'floor_label' => $lockedFloorLabel,
                    'is_locked_to_building' => $lockedBuildingId !== null,
                    'is_locked_to_floor' => $lockedFloorLabel !== null,
                ],
                'buildings' => $buildings,
                'floor_options' => $floorOptions,
                'rooms' => $rooms,
                'time_windows' => $timeWindows,
                'tasks' => $tasks->map(function (FacultyDprTask $t) use ($date, $user): array {
                    $startAt = Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $date.' '.substr((string) $t->start_time, 0, 8),
                        'Asia/Kolkata'
                    );
                    $floorInfo = $t->room?->floor_label
                        ? ['floor_number' => $t->room->floor_number ?? 99, 'floor_label' => $t->room->floor_label]
                        : RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no);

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
                        'can_log_now' => $user->isAdminHead() || now('Asia/Kolkata')->greaterThanOrEqualTo($startAt),
                        'monitoring_log' => $t->monitoringLog ? [
                            'id' => $t->monitoringLog->id,
                            'status' => $t->monitoringLog->status->value,
                            'hui_activity' => $t->monitoringLog->hui_activity->value,
                            'actual_in_time' => $t->monitoringLog->actual_in_time ? substr((string) $t->monitoringLog->actual_in_time, 0, 5) : null,
                            'actual_out_time' => $t->monitoringLog->actual_out_time ? substr((string) $t->monitoringLog->actual_out_time, 0, 5) : null,
                            'substitute_faculty_code' => $t->monitoringLog->substituteFaculty?->faculty_code,
                            'credit_minutes' => $t->monitoringLog->credit_minutes,
                            'student_count' => $t->monitoringLog->student_count,
                            'remark' => $t->monitoringLog->remark,
                            'is_locked' => $t->monitoringLog->is_locked || ($t->monitoringLog->lock_at !== null && now()->greaterThan($t->monitoringLog->lock_at)),
                            'lock_at' => $t->monitoringLog->lock_at?->toIso8601String(),
                        ] : null,
                    ];
                })->values()->all(),
            ],
        ]);
    }

    public function logTask(StoreFloorLogRequest $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        $task->loadMissing(['building', 'room']);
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

        $taskDate = $task->schedule_date->toDateString();
        $taskStartAt = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $task->start_time, 0, 8),
            'Asia/Kolkata'
        );
        if (! $user->isAdminHead() && now('Asia/Kolkata')->lessThan($taskStartAt)) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: Attendance cannot be logged before the scheduled slot start time ('.substr((string) $task->start_time, 0, 5)." IST on {$taskDate}).",
            ], 422);
        }

        $existing = MonitoringLog::query()->where('dpr_task_id', $task->id)->first();
        if ($existing !== null && ! $user->isAdminHead()) {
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

            if ($inTime !== null && $outTime !== null && $outTime > $inTime) {
                $creditMinutes = $this->clashService->toMinutes($outTime) - $this->clashService->toMinutes($inTime);
            } else {
                $creditMinutes = $task->duration_minutes;
            }
        }

        $graceMinutes = (int) config('services.monitoring.edit_lock_grace_minutes', 10);
        $scheduledEnd = Carbon::createFromFormat('Y-m-d H:i:s', $task->schedule_date->toDateString().' '.substr((string) $task->end_time, 0, 8));
        $lockAt = $scheduledEnd->copy()->addMinutes($graceMinutes);
        if ($existing === null && now()->greaterThan($lockAt)) {
            $lockAt = now()->addMinutes($graceMinutes);
        }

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
                'lock_at' => $existing?->lock_at ?? $lockAt,
                'is_locked' => false,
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
        $task->loadMissing(['faculty.user.pushSubscriptions', 'campus', 'room']);
        $targetDate = $task->schedule_date->toDateString();

        $oldStatus = $existing ? $existing->status->value : 'Pending';
        $oldCredit = $existing ? "{$existing->credit_minutes} min" : '0 min';
        $actualIn = $inTime ? substr($inTime, 0, 5) : '—';
        $actualOut = $outTime ? substr($outTime, 0, 5) : '—';
        $floorChanges = [
            ['field' => 'Monitoring Status', 'old' => $oldStatus, 'new' => "{$status->value} ({$activity->value})"],
            ['field' => 'Duty Credit', 'old' => $oldCredit, 'new' => "{$creditMinutes} min"],
        ];
        if ($inTime !== null || $outTime !== null) {
            $floorChanges[] = ['field' => 'Actual Timing', 'old' => '—', 'new' => "{$actualIn}–{$actualOut}"];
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
            'message' => 'Monitoring entry applied directly without extra approval.',
            'data' => $freshLog,
        ]);
    }
}
