<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\FacultyDprTask;
use App\Models\FloorInchargeWarning;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class FloorAccountabilityReportService
{
    private const TIMEZONE = 'Asia/Kolkata';

    /**
     * Build Floor Incharge & Building Incharge accountability reports.
     *
     * - FLOOR_INCHARGE: Strictly own anonymous metrics (zero teacher identity/remark fields, zero peer floor incharges).
     * - BUILDING_INCHARGE: Strictly scoped to assigned building(s); sees all Floor Incharges & logs in those buildings.
     * - ADMIN_HEAD / reports_all_faculty / audit_alerts: Sees all Building Incharges, Buildings, Floor Incharges & logs.
     *
     * @return array<string, mixed>
     */
    public function buildWeeklyReport(
        User $viewer,
        ?string $referenceDate = null,
        ?int $targetFloorUserId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?int $buildingFilterId = null,
    ): array {
        $viewer->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings.campus']);
        $nowIst = now(self::TIMEZONE);
        $anchorDate = $referenceDate ?: $nowIst->toDateString();

        if ($dateFrom !== null && $dateTo !== null && $dateFrom !== '' && $dateTo !== '') {
            $periodStart = (Carbon::createFromFormat('Y-m-d', $dateFrom, self::TIMEZONE)
                ?: Carbon::parse($dateFrom, self::TIMEZONE))->startOfDay();
            $periodEnd = (Carbon::createFromFormat('Y-m-d', $dateTo, self::TIMEZONE)
                ?: Carbon::parse($dateTo, self::TIMEZONE))->startOfDay();
            if ($periodEnd->lessThan($periodStart)) {
                [$periodStart, $periodEnd] = [$periodEnd, $periodStart];
            }
        } else {
            $anchorCarbon = Carbon::createFromFormat('Y-m-d', $anchorDate, self::TIMEZONE)
                ?: Carbon::parse($anchorDate, self::TIMEZONE);
            $periodStart = $anchorCarbon->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $periodEnd = $periodStart->copy()->addDays(6)->startOfDay();
        }

        $isAdminViewer = $viewer->isSuperAdmin() || $viewer->hasPermission('reports_all_faculty', 'audit_alerts');
        $wingCampusId = $isAdminViewer ? $viewer->wingRestrictedCampusId() : null;
        $isBuildingViewer = ! $isAdminViewer && ($viewer->isBuildingIncharge() || $viewer->hasPermission('building_incharge'));
        $isFloorViewer = ! $isAdminViewer && ! $isBuildingViewer;

        $floorUsers = User::query()
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus'])
            ->where('role', UserRole::FLOOR_INCHARGE->value)
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $buildingIncharges = User::query()
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus'])
            ->where('role', UserRole::BUILDING_INCHARGE->value)
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $allowedBuildingIds = null;
        if ($isBuildingViewer) {
            $allowedBuildingIds = $viewer->assignedBuildingIds();
            if ($buildingFilterId !== null && $buildingFilterId > 0) {
                $allowedBuildingIds = in_array($buildingFilterId, $allowedBuildingIds, true)
                    ? [$buildingFilterId]
                    : [-1];
            } elseif ($allowedBuildingIds === []) {
                $allowedBuildingIds = [-1];
            }
        } elseif ($buildingFilterId !== null && $buildingFilterId > 0) {
            $allowedBuildingIds = [$buildingFilterId];
        }

        $queryEndDate = (! $isAdminViewer && $periodEnd->toDateString() > $nowIst->toDateString())
            ? $nowIst->toDateString()
            : $periodEnd->toDateString();

        $tasksQuery = FacultyDprTask::query()
            ->with(['campus', 'building', 'room', 'monitoringLog.logger', 'monitoringLog.corrector'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->where('task_type', '!=', TaskType::LUNCH_BREAK->value)
            ->whereHas('faculty', fn ($q) => $q->where('monitoring_enabled', true))
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        if ($periodStart->toDateString() <= $queryEndDate) {
            DateFilter::range($tasksQuery, 'schedule_date', $periodStart->toDateString(), $queryEndDate);
        } else {
            $tasksQuery->whereRaw('1 = 0');
        }

        if ($allowedBuildingIds !== null) {
            $tasksQuery->whereIn('building_id', $allowedBuildingIds);
        }

        $periodTasks = $tasksQuery->get();

        $taskIds = $periodTasks->pluck('id')->all();
        $objectionsByTaskId = $taskIds === []
            ? collect()
            : PunctualityObjection::query()
                ->whereIn('dpr_task_id', $taskIds)
                ->get()
                ->groupBy('dpr_task_id');

        $warningsQuery = FloorInchargeWarning::query()
            ->with(['floorUser:id,name,campus_id,assigned_building_id,assigned_floor', 'issuedBy:id,name', 'building:id,code,name', 'dprTask:id,schedule_date,start_time,end_time,batch_display'])
            ->orderByDesc('created_at');
        DateFilter::range($warningsQuery, 'warning_date', $periodStart->toDateString(), $periodEnd->toDateString());

        if ($isFloorViewer) {
            $warningsQuery->where('floor_user_id', $viewer->id);
        } elseif ($allowedBuildingIds !== null) {
            $warningsQuery->whereIn('building_id', $allowedBuildingIds);
        }
        if ($targetFloorUserId !== null && $targetFloorUserId > 0 && ! $isFloorViewer) {
            $warningsQuery->where('floor_user_id', $targetFloorUserId);
        }

        $scopedWarnings = $warningsQuery->limit(80)->get();
        $serializedWarnings = $scopedWarnings->map(fn (FloorInchargeWarning $w): array => [
            'id' => $w->id,
            'floor_user_id' => $w->floor_user_id,
            'floor_user_name' => $w->floorUser?->name,
            'issued_by_user_id' => $w->issued_by_user_id,
            'issued_by_name' => $w->issuedBy?->name,
            'building_id' => $w->building_id,
            'building_code' => $w->building?->code,
            'dpr_task_id' => $w->dpr_task_id,
            'warning_date' => $w->warning_date->toDateString(),
            'category' => $w->category,
            'reason' => $w->reason,
            'status' => $w->status,
            'acknowledged_at' => $w->acknowledged_at?->toIso8601String(),
            'created_at' => $w->created_at?->toIso8601String(),
        ])->values()->all();

        $policy = OperationalPolicy::current();

        if ($isFloorViewer) {
            $summary = $this->summarizeTasks(
                scopedTasks: $periodTasks->filter(fn (FacultyDprTask $t): bool => $this->taskMatchesFloorUser($t, $viewer))->values(),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                objectionsByTaskId: $objectionsByTaskId,
                nowIst: $nowIst,
                floorWarningsCount: $scopedWarnings->count(),
            );

            return [
                'viewer_mode' => 'FLOOR_INCHARGE_ANONYMOUS',
                'teacher_identities_redacted' => true,
                'floor_submission_window_minutes' => (int) ($policy->floor_submission_window_minutes ?? 30),
                'week_start' => $periodStart->toDateString(),
                'week_end' => $periodEnd->toDateString(),
                'week_label' => $periodStart->format('d M').' – '.$periodEnd->format('d M Y'),
                'assigned_buildings' => [],
                'selected_incharge' => $this->serializeUserBadge($viewer),
                'kpis' => $summary['kpis'],
                'daily_rows' => $summary['daily_rows'],
                'room_delay_events' => $summary['room_delay_events'],
                'floor_default_events' => $summary['floor_default_events'],
                'floor_warnings' => $serializedWarnings,
                'floor_incharges_comparison' => [],
                'building_incharges_comparison' => [],
                'building_summary' => [],
                'floor_logs_ledger' => [],
            ];
        }

        // Relevant buildings in scope
        $buildingsQuery = Building::query()
            ->with('campus:id,code')
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->orderBy('sort_order')
            ->orderBy('code');
        if ($allowedBuildingIds !== null) {
            $buildingsQuery->whereIn('id', $allowedBuildingIds);
        }
        $buildings = $buildingsQuery->get();

        // Filter Floor Incharges relevant to allowed buildings
        $relevantFloorUsers = $isBuildingViewer
            ? $floorUsers->filter(function (User $fi) use ($allowedBuildingIds, $buildings, $periodTasks): bool {
                $fiBuildingIds = $fi->assignedBuildingIds();
                if ($fiBuildingIds !== []) {
                    return array_intersect($fiBuildingIds, $allowedBuildingIds ?? []) !== [];
                }
                if ($periodTasks->contains(fn (FacultyDprTask $t): bool => $t->monitoringLog?->logged_by_user_id === $fi->id)) {
                    return true;
                }
                $buildingCampusIds = $buildings->pluck('campus_id')->unique()->all();

                return $fi->campus_id !== null && in_array($fi->campus_id, $buildingCampusIds, true);
            })->values()
            : $floorUsers;

        $floorComparison = $relevantFloorUsers->map(function (User $fi) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $isBuildingViewer, $allowedBuildingIds, $scopedWarnings): array {
            $scoped = $periodTasks->filter(function (FacultyDprTask $t) use ($fi, $isBuildingViewer, $allowedBuildingIds): bool {
                if ($isBuildingViewer && $allowedBuildingIds !== null && ! in_array((int) $t->building_id, $allowedBuildingIds, true)) {
                    return false;
                }

                return $this->taskMatchesFloorUser($t, $fi);
            })->values();
            $fiWarningsCount = $scopedWarnings->where('floor_user_id', $fi->id)->count();
            $res = $this->summarizeTasks($scoped, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $fiWarningsCount);

            return [
                'incharge' => $this->serializeUserBadge($fi),
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        // Building-wise summary
        $buildingSummary = $buildings->map(function (Building $bld) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $floorUsers, $scopedWarnings): array {
            $bTasks = $periodTasks->where('building_id', $bld->id)->values();
            $bWarningsCount = $scopedWarnings->where('building_id', $bld->id)->count();
            $res = $this->summarizeTasks($bTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $bWarningsCount);
            $fiCount = $floorUsers->filter(fn (User $fi): bool => $fi->assigned_building_id === $bld->id
                || ($fi->assigned_building_id === null && $fi->campus_id === $bld->campus_id))->count();

            return [
                'building_id' => $bld->id,
                'building_code' => $bld->code,
                'building_name' => $bld->name,
                'campus_code' => $bld->campus?->code,
                'floor_incharges_count' => $fiCount,
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        // Building Incharges summary (visible cleanly to Admin Head, and self badge for Building Incharge)
        $relevantBuildingIncharges = $isBuildingViewer
            ? collect([$viewer])
            : $buildingIncharges;

        $buildingInchargesComparison = $relevantBuildingIncharges->map(function (User $bi) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $floorUsers): array {
            $biBuildingIds = $bi->assignedBuildingIds();
            $scoped = $biBuildingIds === []
                ? collect()
                : $periodTasks->filter(fn (FacultyDprTask $t): bool => in_array((int) $t->building_id, $biBuildingIds, true))->values();
            $res = $this->summarizeTasks($scoped, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst);
            $coveredFloorInchargesCount = $floorUsers->filter(function (User $fi) use ($biBuildingIds, $scoped): bool {
                if ($fi->assigned_building_id !== null && in_array($fi->assigned_building_id, $biBuildingIds, true)) {
                    return true;
                }

                return $scoped->contains(fn (FacultyDprTask $t): bool => $t->monitoringLog?->logged_by_user_id === $fi->id);
            })->count();

            return [
                'incharge' => $this->serializeUserBadge($bi),
                'assigned_buildings' => $bi->assignedBuildings->map(fn (Building $b): array => [
                    'id' => $b->id,
                    'code' => $b->code,
                    'name' => $b->name,
                    'campus_code' => $b->campus?->code,
                ])->values()->all(),
                'floor_incharges_count' => $coveredFloorInchargesCount,
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        // Target Floor Incharge drilldown (for Building Incharge / Admin inspecting a specific Floor Incharge OR all building scope)
        $selectedUser = ($targetFloorUserId !== null && $targetFloorUserId > 0)
            ? $relevantFloorUsers->firstWhere('id', $targetFloorUserId)
            : null;

        $detailTasks = $selectedUser !== null
            ? $periodTasks->filter(fn (FacultyDprTask $t): bool => $this->taskMatchesFloorUser($t, $selectedUser))->values()
            : $periodTasks;

        $detailSummary = $this->summarizeTasks($detailTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $scopedWarnings->count());

        // Floor Submissions Ledger (strictly for Admin Head & Building Incharge inside their assigned buildings)
        $floorLogsLedger = $detailTasks->sortByDesc(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString().' '.$t->start_time)
            ->take(120)
            ->map(function (FacultyDprTask $t) use ($objectionsByTaskId): array {
                $log = $t->monitoringLog;
                $floorInfo = $t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];
                /** @var Collection<int, PunctualityObjection> $taskObjs */
                $taskObjs = $objectionsByTaskId->get($t->id, collect());
                $timingCount = $taskObjs->where('resolution_type', 'TIMING_ERROR')->count();

                return [
                    'task_id' => $t->id,
                    'date' => $t->schedule_date->toDateString(),
                    'time' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                    'building_id' => $t->building_id,
                    'building_code' => $t->building?->code,
                    'floor_label' => $floorInfo,
                    'room_no' => $t->room?->room_no ?: 'COMMON',
                    'batch_display' => $t->batch_display ?: $t->short_class_label ?: $t->task_type->value,
                    'logged_by_user_id' => $log?->logged_by_user_id,
                    'logged_by_name' => $log?->logger?->name ?? 'Pending / Unlogged',
                    'status' => $log ? $log->status->value : 'UNLOGGED',
                    'actual_in_time' => $log?->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : null,
                    'actual_out_time' => $log?->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null,
                    'exit_pending' => $log !== null && $log->status === MonitoringStatus::HELD && $log->actual_out_time === null,
                    'missed_before_next_class' => (bool) ($log?->missed_before_next_class ?? false),
                    'floor_defaulted' => (bool) ($log?->floor_defaulted ?? false),
                    'floor_default_type' => $log?->floor_default_type,
                    'floor_miss_reason' => $log?->floor_miss_reason,
                    'corrected_by_name' => $log?->corrector?->name,
                    'corrected_at' => $log?->corrected_at?->toIso8601String(),
                    'teacher_arrived_on_time' => (bool) ($log?->teacher_arrived_on_time ?? false),
                    'teacher_arrived_at' => $log?->teacher_arrived_at ? substr((string) $log->teacher_arrived_at, 0, 5) : null,
                    'late_room_join_minutes' => (int) ($log?->late_room_join_minutes ?? 0),
                    'delay_reason' => $log?->delay_reason,
                    'objections_count' => $taskObjs->count(),
                    'timing_objections_count' => $timingCount,
                ];
            })
            ->values()
            ->all();

        return [
            'viewer_mode' => $isBuildingViewer ? 'BUILDING_INCHARGE_OVERSIGHT' : 'ADMIN_ALL_FLOORS',
            'teacher_identities_redacted' => true,
            'floor_submission_window_minutes' => (int) ($policy->floor_submission_window_minutes ?? 30),
            'week_start' => $periodStart->toDateString(),
            'week_end' => $periodEnd->toDateString(),
            'week_label' => $periodStart->format('d M').' – '.$periodEnd->format('d M Y'),
            'assigned_buildings' => $buildings->map(fn (Building $b): array => [
                'id' => $b->id,
                'campus_id' => $b->campus_id,
                'campus_code' => $b->campus?->code,
                'code' => $b->code,
                'name' => $b->name,
            ])->values()->all(),
            'selected_incharge' => $selectedUser ? $this->serializeUserBadge($selectedUser) : null,
            'kpis' => $detailSummary['kpis'],
            'daily_rows' => $detailSummary['daily_rows'],
            'room_delay_events' => $detailSummary['room_delay_events'],
            'floor_default_events' => $detailSummary['floor_default_events'],
            'floor_warnings' => $serializedWarnings,
            'floor_incharges_comparison' => $floorComparison,
            'building_incharges_comparison' => $buildingInchargesComparison,
            'building_summary' => $buildingSummary,
            'floor_logs_ledger' => $floorLogsLedger,
        ];
    }

    private function taskMatchesFloorUser(FacultyDprTask $t, User $floorUser): bool
    {
        $log = $t->monitoringLog;
        if ($log !== null && $log->logged_by_user_id === $floorUser->id) {
            return true;
        }
        if ($floorUser->campus_id !== null && $t->campus_id !== $floorUser->campus_id) {
            return false;
        }
        if ($floorUser->assigned_building_id !== null && $t->building_id !== $floorUser->assigned_building_id) {
            return false;
        }
        if ($floorUser->assigned_floor !== null && trim($floorUser->assigned_floor) !== '') {
            $taskFloor = $t->room?->floor_label
                ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

            return $taskFloor === trim($floorUser->assigned_floor);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUserBadge(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'role' => $u->role->value,
            'campus_code' => $u->campus?->code,
            'building_code' => $u->assignedBuilding?->code,
            'floor_label' => $u->assigned_floor ?: ($u->isBuildingIncharge() ? 'All Floors in Assigned Building(s)' : 'All Floors'),
            'is_active' => (bool) $u->is_active,
        ];
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $scopedTasks
     * @param  Collection<int, Collection<int, PunctualityObjection>>  $objectionsByTaskId
     * @return array{kpis: array<string, mixed>, daily_rows: list<array<string, mixed>>}
     */
    private function summarizeTasks(
        Collection $scopedTasks,
        Carbon $periodStart,
        Carbon $periodEnd,
        Collection $objectionsByTaskId,
        Carbon $nowIst,
        int $floorWarningsCount = 0,
    ): array {
        $totalAssigned = 0;
        $elapsedCount = 0;
        $submittedComplete = 0;
        $notSubmitted = 0;
        $missingExit = 0;
        $missedBeforeNextClass = 0;
        $floorDefaultsCount = 0;
        $missedEntryDefaultsCount = 0;
        $missedExitDefaultsCount = 0;
        $effectiveMissesForCompliance = 0;
        $delayedRoomJoinsCount = 0;
        $delayedRoomJoinMinutesTotal = 0;
        $resolutionsTotal = 0;
        $timingObjections = 0;
        $statusObjections = 0;
        $scheduleObjections = 0;
        $creditDisputes = 0;
        $approvedCorrections = 0;
        $pendingObjections = 0;
        $rejectedObjections = 0;
        $roomDelayEvents = [];
        $floorDefaultEvents = [];

        $tasksByDate = $scopedTasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString());
        $dailyRows = [];

        $cursor = $periodStart->copy();
        while ($cursor->lessThanOrEqualTo($periodEnd)) {
            $dStr = $cursor->toDateString();
            /** @var Collection<int, FacultyDprTask> $dayTasks */
            $dayTasks = $tasksByDate->get($dStr, collect());

            $dayAssigned = $dayTasks->count();
            $daySubmittedComplete = 0;
            $dayNotSubmitted = 0;
            $dayMissingExit = 0;
            $dayMissedBeforeNext = 0;
            $dayFloorDefaults = 0;
            $dayDelayedRoomJoins = 0;
            $dayDelayedRoomMinutes = 0;
            $dayResolutions = 0;
            $dayTimingObj = 0;

            $latestScheduledStartOnDay = $dayTasks->max('start_time');

            foreach ($dayTasks as $t) {
                $totalAssigned++;
                $taskEndAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $t->end_time, 0, 8), self::TIMEZONE);
                $hasEnded = $taskEndAt !== false && $nowIst->greaterThan($taskEndAt);
                if ($hasEnded) {
                    $elapsedCount++;
                }

                $log = $t->monitoringLog;
                if ($log === null) {
                    if ($hasEnded) {
                        $notSubmitted++;
                        $dayNotSubmitted++;
                        $effectiveMissesForCompliance++;
                        if ($latestScheduledStartOnDay !== null && $t->end_time <= $latestScheduledStartOnDay) {
                            $nextTaskStarted = $this->hasSubsequentSlotStarted($dayTasks, $t, $dStr, $nowIst);
                            if ($nextTaskStarted) {
                                $missedBeforeNextClass++;
                                $dayMissedBeforeNext++;
                            }
                        }
                    }
                } else {
                    $isExitMissing = $log->status === MonitoringStatus::HELD && $log->actual_out_time === null;
                    if ($isExitMissing) {
                        if ($hasEnded) {
                            $missingExit++;
                            $dayMissingExit++;
                            $effectiveMissesForCompliance++;
                        }
                    } else {
                        $submittedComplete++;
                        $daySubmittedComplete++;
                        if ($hasEnded && $log->floor_defaulted) {
                            $effectiveMissesForCompliance++;
                        }
                    }

                    if ($log->floor_defaulted) {
                        $floorDefaultsCount++;
                        $dayFloorDefaults++;
                        if ($log->floor_default_type === 'MISSED_ENTRY') {
                            $missedEntryDefaultsCount++;
                        } else {
                            $missedExitDefaultsCount++;
                        }
                        $floorInfo = $t->room?->floor_label
                            ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];
                        $floorDefaultEvents[] = [
                            'task_id' => $t->id,
                            'date' => $dStr,
                            'scheduled_slot' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                            'building_id' => $t->building_id,
                            'building_code' => $t->building?->code,
                            'floor_label' => $floorInfo,
                            'room_no' => $t->room?->room_no ?: 'COMMON',
                            'batch_display' => $t->batch_display ?: ($t->short_class_label ?: $t->task_type->value),
                            'floor_default_type' => $log->floor_default_type ?: 'MISSED_WINDOW',
                            'floor_miss_reason' => $log->floor_miss_reason,
                            'logged_by_user_id' => $log->logged_by_user_id,
                            'logged_by_name' => $log->logger?->name ?? 'Floor Incharge',
                            'corrected_by_name' => $log->corrector?->name,
                            'corrected_at' => $log->corrected_at?->toIso8601String(),
                        ];
                    }

                    if ($log->missed_before_next_class) {
                        $missedBeforeNextClass++;
                        $dayMissedBeforeNext++;
                    } elseif ($isExitMissing && $hasEnded && $this->hasSubsequentSlotStarted($dayTasks, $t, $dStr, $nowIst)) {
                        $missedBeforeNextClass++;
                        $dayMissedBeforeNext++;
                    }

                    if ($log->teacher_arrived_on_time && (int) $log->late_room_join_minutes > 0) {
                        $delayMins = (int) $log->late_room_join_minutes;
                        $delayedRoomJoinsCount++;
                        $delayedRoomJoinMinutesTotal += $delayMins;
                        $dayDelayedRoomJoins++;
                        $dayDelayedRoomMinutes += $delayMins;

                        $floorInfo = $t->room?->floor_label
                            ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];
                        $roomDelayEvents[] = [
                            'task_id' => $t->id,
                            'date' => $dStr,
                            'scheduled_slot' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                            'scheduled_start' => substr((string) $t->start_time, 0, 5),
                            'actual_in_time' => $log->actual_in_time ? substr((string) $log->actual_in_time, 0, 5) : null,
                            'teacher_arrived_at' => $log->teacher_arrived_at ? substr((string) $log->teacher_arrived_at, 0, 5) : null,
                            'late_room_join_minutes' => $delayMins,
                            'delay_reason' => $log->delay_reason,
                            'building_code' => $t->building?->code,
                            'floor_label' => $floorInfo,
                            'room_no' => $t->room?->room_no ?: 'COMMON',
                            'batch_display' => $t->batch_display ?: ($t->short_class_label ?: $t->task_type->value),
                        ];
                    }
                }

                /** @var Collection<int, PunctualityObjection> $taskObjs */
                $taskObjs = $objectionsByTaskId->get($t->id, collect());
                foreach ($taskObjs as $obj) {
                    $resolutionsTotal++;
                    $dayResolutions++;
                    if ($obj->resolution_type === 'TIMING_ERROR') {
                        $timingObjections++;
                        $dayTimingObj++;
                    } elseif ($obj->resolution_type === 'STATUS_ERROR') {
                        $statusObjections++;
                    } elseif ($obj->resolution_type === 'SCHEDULE_ERROR') {
                        $scheduleObjections++;
                    } elseif ($obj->resolution_type === 'CREDIT_DISPUTE') {
                        $creditDisputes++;
                    }

                    if ($obj->status === ObjectionStatus::CCTV_VERIFIED_APPROVED) {
                        $approvedCorrections++;
                    } elseif ($obj->status === ObjectionStatus::CCTV_VERIFIED_REJECTED) {
                        $rejectedObjections++;
                    } else {
                        $pendingObjections++;
                    }
                }
            }

            $dailyRows[] = [
                'date' => $dStr,
                'day_name' => $cursor->format('D'),
                'assigned_slots' => $dayAssigned,
                'submitted_complete' => $daySubmittedComplete,
                'not_submitted' => $dayNotSubmitted,
                'missing_exit' => $dayMissingExit,
                'missed_before_next_class' => $dayMissedBeforeNext,
                'floor_defaults_count' => $dayFloorDefaults,
                'delayed_room_joins' => $dayDelayedRoomJoins,
                'delayed_room_join_minutes' => $dayDelayedRoomMinutes,
                'resolutions_count' => $dayResolutions,
                'timing_objections_count' => $dayTimingObj,
            ];

            $cursor->addDay();
        }

        $missedDenominator = max(1, $elapsedCount);
        $compliancePct = $elapsedCount > 0
            ? round((max(0, $elapsedCount - $effectiveMissesForCompliance) / $missedDenominator) * 100, 1)
            : 100.0;

        $loggedDenominator = max(1, $submittedComplete + $missingExit);
        $accuracyPct = ($submittedComplete + $missingExit) > 0
            ? round((max(0, ($submittedComplete + $missingExit) - $approvedCorrections) / $loggedDenominator) * 100, 1)
            : 100.0;

        return [
            'kpis' => [
                'total_assigned_slots' => $totalAssigned,
                'elapsed_slots' => $elapsedCount,
                'completed_submissions_count' => $submittedComplete,
                'not_submitted_count' => $notSubmitted,
                'missing_exit_count' => $missingExit,
                'missed_before_next_class_count' => $missedBeforeNextClass,
                'floor_defaults_count' => $floorDefaultsCount,
                'missed_entry_defaults_count' => $missedEntryDefaultsCount,
                'missed_exit_defaults_count' => $missedExitDefaultsCount,
                'warnings_issued_count' => $floorWarningsCount,
                'delayed_room_joins_count' => $delayedRoomJoinsCount,
                'delayed_room_join_minutes_total' => $delayedRoomJoinMinutesTotal,
                'resolutions_raised_count' => $resolutionsTotal,
                'timing_objections_count' => $timingObjections,
                'status_objections_count' => $statusObjections,
                'schedule_objections_count' => $scheduleObjections,
                'credit_disputes_count' => $creditDisputes,
                'approved_corrections_count' => $approvedCorrections,
                'pending_objections_count' => $pendingObjections,
                'rejected_objections_count' => $rejectedObjections,
                'compliance_rate_pct' => $compliancePct,
                'accuracy_rate_pct' => $accuracyPct,
            ],
            'daily_rows' => $dailyRows,
            'room_delay_events' => array_reverse($roomDelayEvents),
            'floor_default_events' => array_reverse($floorDefaultEvents),
        ];
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $dayTasks
     */
    private function hasSubsequentSlotStarted(
        Collection $dayTasks,
        FacultyDprTask $task,
        string $dateStr,
        Carbon $nowIst,
    ): bool {
        return $dayTasks->contains(function (FacultyDprTask $other) use ($task, $dateStr, $nowIst): bool {
            if ($other->id === $task->id || $other->start_time < $task->end_time) {
                return false;
            }
            if ($task->building_id !== null && $other->building_id !== $task->building_id) {
                return false;
            }
            $otherStartAt = Carbon::createFromFormat('Y-m-d H:i:s', $dateStr.' '.substr((string) $other->start_time, 0, 8), self::TIMEZONE);

            return $otherStartAt !== false && $nowIst->greaterThanOrEqualTo($otherStartAt);
        });
    }
}
