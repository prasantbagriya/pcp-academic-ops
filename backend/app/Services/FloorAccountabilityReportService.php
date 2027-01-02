<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FloorCoverageOverride;
use App\Models\FacultyNormSnapshot;
use App\Models\FloorInchargeWarning;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\StaffScopeSnapshot;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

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
        ?int $campusFilterId = null,
        ?int $buildingInchargeUserId = null,
        bool $fullLedger = false,
    ): array {
        $viewer->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms']);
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
            if ($periodStart->diffInDays($periodEnd) > 92) {
                $periodStart = $periodEnd->copy()->subDays(92)->startOfDay();
            }
        } else {
            $anchorCarbon = Carbon::createFromFormat('Y-m-d', $anchorDate, self::TIMEZONE)
                ?: Carbon::parse($anchorDate, self::TIMEZONE);
            $periodStart = $anchorCarbon->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $periodEnd = $periodStart->copy()->addDays(6)->startOfDay();
        }

        $isAdminViewer = $viewer->isSuperAdmin() || $viewer->hasPermission('reports_all_faculty', 'audit_alerts');
        $wingCampusIds = $viewer->wingRestrictedCampusIds();
        $isBuildingViewer = ! $isAdminViewer && ($viewer->isBuildingIncharge() || $viewer->hasPermission('building_incharge'));
        $isFloorViewer = ! $isAdminViewer && ! $isBuildingViewer;
        $requestedCampusId = ($campusFilterId !== null && $campusFilterId > 0) ? $campusFilterId : null;
        if (! $isBuildingViewer && $wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            $effectiveCampusIds = [-1];
        } elseif ($isBuildingViewer && $viewer->isBuildingIncharge() && $viewer->effectiveAccessibleBuildingIds() !== []) {
            $effectiveCampusIds = $requestedCampusId !== null ? [$requestedCampusId] : null;
        } else {
            $effectiveCampusIds = $requestedCampusId !== null ? [$requestedCampusId] : $wingCampusIds;
        }

        $floorUsers = User::query()
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms'])
            ->where('role', UserRole::FLOOR_INCHARGE->value)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $u): bool => $effectiveCampusIds === null || collect($effectiveCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $u->isVisibleInCampus($cid)))
            ->values();

        $buildingIncharges = User::query()
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms'])
            ->where('role', UserRole::BUILDING_INCHARGE->value)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $u): bool => $effectiveCampusIds === null || collect($effectiveCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $u->isVisibleInCampus($cid)))
            ->values();

        $allowedBuildingIds = null;
        $biCoveringIds = [];
        if ($isBuildingViewer) {
            $assignedIds = $viewer->effectiveAccessibleBuildingIds();
            $biCoveringIds = $viewer->isBuildingIncharge()
                ? app(LeaveAndCoverageService::class)->coveringBuildingIdsForIncharge($viewer, $periodEnd->toDateString())
                : [];
            $scopedIds = array_values(array_unique(array_merge($assignedIds, $biCoveringIds)));
            if ($scopedIds !== []) {
                $allowedBuildingIds = $scopedIds;
                if ($buildingFilterId !== null && $buildingFilterId > 0) {
                    $allowedBuildingIds = in_array($buildingFilterId, $allowedBuildingIds, true)
                        ? [$buildingFilterId]
                        : [-1];
                }
            } elseif ($wingCampusIds !== null && $viewer->role !== UserRole::BUILDING_INCHARGE) {
                $allowedBuildingIds = ($buildingFilterId !== null && $buildingFilterId > 0) ? [$buildingFilterId] : null;
            } else {
                $allowedBuildingIds = [-1];
            }
        } elseif ($buildingFilterId !== null && $buildingFilterId > 0) {
            $allowedBuildingIds = [$buildingFilterId];
        }

        $queryEndDate = (! $isAdminViewer && $periodEnd->toDateString() > $nowIst->toDateString())
            ? $nowIst->toDateString()
            : $periodEnd->toDateString();

        $tasksQuery = FacultyDprTask::query()
            ->with(['campus', 'building', 'room', 'faculty', 'monitoringLog.logger', 'monitoringLog.corrector'])
            ->where('status', ScheduleStatus::PUBLISHED->value)
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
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
        $calendarService = app(AcademicCalendarService::class);
        $holidayBlockCache = [];
        $periodTasks = $periodTasks->filter(function (FacultyDprTask $t) use ($calendarService, &$holidayBlockCache): bool {
            $dStr = $t->schedule_date->toDateString();
            $cid = $t->campus_id ? (int) $t->campus_id : 0;
            $key = "{$dStr}|{$cid}";
            if (! array_key_exists($key, $holidayBlockCache)) {
                $day = $calendarService->activeDayOnDate($dStr, $cid > 0 ? $cid : null);
                $holidayBlockCache[$key] = $day !== null && $day->blocksOperations();
            }

            return ! $holidayBlockCache[$key];
        })->values();

        $taskFacIds = $periodTasks->pluck('faculty_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        FacultyNormSnapshot::preloadForFacultyIds($taskFacIds);
        $staffSnapIds = $floorUsers->pluck('id')->merge($buildingIncharges->pluck('id'))->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        StaffScopeSnapshot::preloadForUserIds($staffSnapIds);

        $periodTasks = $periodTasks->filter(function (FacultyDprTask $t): bool {
            if ($t->faculty === null) {
                return false;
            }

            return FacultyNormSnapshot::effectiveForFacultyOnDate($t->faculty, $t->schedule_date->toDateString())['monitoring_enabled'];
        })->values();

        if ($isBuildingViewer) {
            $periodTasks = $periodTasks->filter(function (FacultyDprTask $t) use ($viewer, $biCoveringIds): bool {
                if (in_array((int) $t->building_id, $biCoveringIds, true)) {
                    return true;
                }
                $tFloor = $t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

                return $viewer->matchesAssignedScope($t->building_id, $tFloor, $t->room_id, $t->campus_id);
            })->values();
        }

        $taskIds = $periodTasks->pluck('id')->all();
        $objectionsByTaskId = $taskIds === []
            ? collect()
            : PunctualityObjection::query()
                ->whereIn('dpr_task_id', $taskIds)
                ->get()
                ->groupBy('dpr_task_id');

        $warningsQuery = FloorInchargeWarning::query()
            ->with(['floorUser:id,name,campus_id,assigned_building_id,assigned_floor', 'issuedBy:id,name', 'building:id,code,name,campus_id', 'dprTask:id,schedule_date,start_time,end_time,batch_display'])
            ->orderByDesc('created_at');
        DateFilter::range($warningsQuery, 'warning_date', $periodStart->toDateString(), $periodEnd->toDateString());

        if ($isFloorViewer) {
            $warningsQuery->where('floor_user_id', $viewer->id);
        } else {
            if ($allowedBuildingIds !== null) {
                $warningsQuery->whereIn('building_id', $allowedBuildingIds);
            } elseif ($effectiveCampusIds !== null) {
                $warningsQuery->where(function ($wq) use ($effectiveCampusIds): void {
                    $wq->whereHas('building', fn ($bq) => $bq->whereIn('campus_id', $effectiveCampusIds))
                        ->orWhereHas('floorUser', fn ($fq) => $fq->whereIn('campus_id', $effectiveCampusIds));
                });
            }
            if ($targetFloorUserId !== null && $targetFloorUserId > 0) {
                $warningsQuery->where('floor_user_id', $targetFloorUserId);
            }
        }

        $allScopedWarnings = $warningsQuery->get();
        $scopedWarnings = $fullLedger ? $allScopedWarnings : $allScopedWarnings->take(150);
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

        $policy = OperationalPolicy::forDate($periodEnd->toDateString());
        $windowByDate = [];
        $cursorWin = $periodStart->copy();
        while ($cursorWin->lessThanOrEqualTo($periodEnd)) {
            $wd = $cursorWin->toDateString();
            $windowByDate[$wd] = (int) (OperationalPolicy::forDate($wd)->floor_submission_window_minutes ?? 30);
            $cursorWin->addDay();
        }
        $uniqueWindows = array_values(array_unique($windowByDate));
        $windowChangedInRange = count($uniqueWindows) > 1;
        $windowRangeLabel = $windowChangedInRange
            ? min($uniqueWindows).'–'.max($uniqueWindows).'m (date-effective)'
            : (($uniqueWindows[0] ?? (int) ($policy->floor_submission_window_minutes ?? 30)).'m');

        $userLeavesMap = Schema::hasTable('faculty_leaves')
            ? DateFilter::range(
                FacultyLeave::query()
                    ->with(['replacementUser:id,name'])
                    ->where('status', 'APPROVED')
                    ->whereNotNull('user_id'),
                'leave_date',
                $periodStart->toDateString(),
                $periodEnd->toDateString(),
            )->get()->groupBy(fn (FacultyLeave $l): string => "{$l->user_id}|{$l->leave_date->toDateString()}")
            : collect();

        $floorCovByOrig = Schema::hasTable('floor_coverage_overrides')
            ? DateFilter::range(
                FloorCoverageOverride::query()->with(['replacementFloorUser:id,name', 'originalFloorUser:id,name', 'building:id,code']),
                'coverage_date',
                $periodStart->toDateString(),
                $periodEnd->toDateString(),
            )->get()
            : collect();
        $covByOrigDate = $floorCovByOrig->groupBy(fn (FloorCoverageOverride $o): string => "{$o->original_floor_user_id}|{$o->coverage_date->toDateString()}");
        $covByReplDate = $floorCovByOrig->groupBy(fn (FloorCoverageOverride $o): string => "{$o->replacement_floor_user_id}|{$o->coverage_date->toDateString()}");

        $userLeaveContext = function (int $uid) use ($userLeavesMap, $covByOrigDate, $covByReplDate): array {
            return [
                'user_id' => $uid,
                'leaves' => $userLeavesMap,
                'cov_by_orig' => $covByOrigDate,
                'cov_by_repl' => $covByReplDate,
            ];
        };

        if ($isFloorViewer) {
            $summary = $this->summarizeTasks(
                scopedTasks: $periodTasks->filter(fn (FacultyDprTask $t): bool => $this->taskMatchesFloorUser($t, $viewer))->values(),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                objectionsByTaskId: $objectionsByTaskId,
                nowIst: $nowIst,
                floorWarningsCount: $allScopedWarnings->count(),
                leaveCtx: $userLeaveContext($viewer->id),
            );

            $anonWarnings = array_map(static fn (array $w): array => [
                ...$w,
                'floor_user_name' => 'Self',
                'issued_by_name' => 'Building Oversight',
            ], $serializedWarnings);
            $anonDefaults = array_map(static fn (array $d): array => [
                ...$d,
                'batch_display' => 'Redacted',
                'logged_by_user_id' => null,
                'logged_by_name' => 'Self',
                'corrected_by_name' => $d['corrected_by_name'] !== null ? 'Oversight' : null,
            ], $summary['floor_default_events']);
            $anonRoomDelays = array_map(static fn (array $r): array => [
                ...$r,
                'batch_display' => 'Redacted',
            ], $summary['room_delay_events']);

            return [
                'viewer_mode' => 'FLOOR_INCHARGE_ANONYMOUS',
                'teacher_identities_redacted' => true,
                'floor_submission_window_minutes' => (int) ($policy->floor_submission_window_minutes ?? 30),
                'floor_window_changed_in_range' => $windowChangedInRange,
                'floor_submission_window_range' => $windowRangeLabel,
                'floor_submission_window_by_date' => $windowByDate,
                'week_start' => $periodStart->toDateString(),
                'week_end' => $periodEnd->toDateString(),
                'week_label' => $periodStart->format('d M').' – '.$periodEnd->format('d M Y'),
                'assigned_buildings' => [],
                'selected_incharge' => $this->serializeUserBadge($viewer),
                'selected_building_incharge' => null,
                'kpis' => $summary['kpis'],
                'daily_rows' => $summary['daily_rows'],
                'room_delay_events' => $anonRoomDelays,
                'floor_default_events' => $anonDefaults,
                'floor_warnings' => $anonWarnings,
                'floor_incharges_comparison' => [],
                'building_incharges_comparison' => [],
                'building_summary' => [],
                'floor_logs_ledger' => [],
                'visual_series' => [
                    'daily_trend' => $this->buildOversightDailyTrend($summary['daily_rows']),
                    'building_bars' => [],
                    'floor_manager_bars' => [],
                    'building_manager_bars' => [],
                    'status_split' => $this->buildOversightStatusSplit($summary['kpis']),
                ],
            ];
        }

        // Relevant buildings in scope
        $buildingsQuery = Building::query()
            ->with('campus:id,code')
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
            ->orderBy('sort_order')
            ->orderBy('code');
        if ($allowedBuildingIds !== null) {
            $buildingsQuery->whereIn('id', $allowedBuildingIds);
        }
        $buildings = $buildingsQuery->get();

        // Filter Floor Incharges relevant to allowed buildings
        $relevantFloorUsers = $isBuildingViewer
            ? $floorUsers->filter(function (User $fi) use ($allowedBuildingIds, $buildings, $periodTasks): bool {
                $fiBuildingIds = $fi->effectiveAccessibleBuildingIds();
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

        $floorComparison = $relevantFloorUsers->map(function (User $fi) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $isBuildingViewer, $allowedBuildingIds, $allScopedWarnings, $userLeaveContext): array {
            $scoped = $periodTasks->filter(function (FacultyDprTask $t) use ($fi, $isBuildingViewer, $allowedBuildingIds): bool {
                if ($isBuildingViewer && $allowedBuildingIds !== null && ! in_array((int) $t->building_id, $allowedBuildingIds, true)) {
                    return false;
                }

                return $this->taskMatchesFloorUser($t, $fi);
            })->values();
            $fiWarningsCount = $allScopedWarnings->where('floor_user_id', $fi->id)->count();
            $res = $this->summarizeTasks($scoped, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $fiWarningsCount, $userLeaveContext($fi->id));

            return [
                'incharge' => $this->serializeUserBadge($fi),
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        // Building-wise summary
        $buildingSummary = $buildings->map(function (Building $bld) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $floorUsers, $allScopedWarnings): array {
            $bTasks = $periodTasks->where('building_id', $bld->id)->values();
            $bWarningsCount = $allScopedWarnings->where('building_id', $bld->id)->count();
            $res = $this->summarizeTasks($bTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $bWarningsCount);
            $fiCount = $floorUsers->filter(function (User $fi) use ($bld): bool {
                $fiBuildings = $fi->effectiveAccessibleBuildingIds();
                if ($fiBuildings !== []) {
                    return in_array($bld->id, $fiBuildings, true);
                }

                return $fi->campus_id === $bld->campus_id;
            })->count();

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

        $buildingInchargesComparison = $relevantBuildingIncharges->map(function (User $bi) use ($periodTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $floorUsers, $allScopedWarnings, $userLeaveContext): array {
            $biBuildingIds = $bi->effectiveAccessibleBuildingIds();
            $scoped = $periodTasks->filter(function (FacultyDprTask $t) use ($bi): bool {
                $tFloor = $t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

                return StaffScopeSnapshot::matchesScopeOnDate($bi, $t->schedule_date->toDateString(), $t->building_id, $tFloor, $t->room_id, $t->campus_id);
            })->values();
            $biWarningsIssued = $allScopedWarnings->where('issued_by_user_id', $bi->id)->count();
            $biUncoveredFaults = $allScopedWarnings
                ->where('floor_user_id', $bi->id)
                ->where('category', 'UNCOVERED_FLOOR')
                ->count();
            $biBuildingsWarnings = $biBuildingIds === []
                ? 0
                : $allScopedWarnings->whereIn('building_id', $biBuildingIds)->count();
            $res = $this->summarizeTasks($scoped, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $biWarningsIssued, $userLeaveContext($bi->id));
            $coveredFloorInchargesCount = $floorUsers->filter(function (User $fi) use ($biBuildingIds, $scoped): bool {
                $fiBuildings = $fi->effectiveAccessibleBuildingIds();
                if ($fiBuildings !== [] && array_intersect($fiBuildings, $biBuildingIds) !== []) {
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
                'warnings_received_count' => $biBuildingsWarnings,
                'uncovered_floor_faults_count' => $biUncoveredFaults,
                'kpis' => $res['kpis'],
            ];
        })->values()->all();

        // Target Floor Incharge OR Building Incharge drilldown
        $selectedBuildingIncharge = (! $isBuildingViewer && $buildingInchargeUserId !== null && $buildingInchargeUserId > 0)
            ? $buildingIncharges->firstWhere('id', $buildingInchargeUserId)
            : null;
        $selectedUser = ($targetFloorUserId !== null && $targetFloorUserId > 0)
            ? $relevantFloorUsers->firstWhere('id', $targetFloorUserId)
            : null;

        $detailTasks = $periodTasks;
        $detailWarningsCount = $allScopedWarnings->count();
        $detailLeaveCtx = null;
        if ($selectedBuildingIncharge !== null) {
            $biBuildings = $selectedBuildingIncharge->effectiveAccessibleBuildingIds();
            $detailTasks = $detailTasks->filter(function (FacultyDprTask $t) use ($selectedBuildingIncharge): bool {
                $tFloor = $t->room?->floor_label
                    ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

                return StaffScopeSnapshot::matchesScopeOnDate($selectedBuildingIncharge, $t->schedule_date->toDateString(), $t->building_id, $tFloor, $t->room_id, $t->campus_id);
            })->values();
            $detailWarningsCount = $biBuildings === []
                ? 0
                : $allScopedWarnings->whereIn('building_id', $biBuildings)->count();
            $detailLeaveCtx = $userLeaveContext($selectedBuildingIncharge->id);
        }
        if ($selectedUser !== null) {
            $detailTasks = $detailTasks->filter(fn (FacultyDprTask $t): bool => $this->taskMatchesFloorUser($t, $selectedUser))->values();
            $detailWarningsCount = $allScopedWarnings->where('floor_user_id', $selectedUser->id)->count();
            $detailLeaveCtx = $userLeaveContext($selectedUser->id);
        }

        $detailSummary = $this->summarizeTasks($detailTasks, $periodStart, $periodEnd, $objectionsByTaskId, $nowIst, $detailWarningsCount, $detailLeaveCtx);

        // Floor Submissions Ledger (strictly for Admin Head & Building Incharge inside their assigned buildings)
        $sortedLedger = $detailTasks->sortByDesc(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString().' '.$t->start_time);
        $floorLogsLedger = ($fullLedger ? $sortedLedger : $sortedLedger->take(120))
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
                    'batch_display' => $t->batch_display ?: $t->short_class_label ?: $t->task_type,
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
            'floor_window_changed_in_range' => $windowChangedInRange,
            'floor_submission_window_range' => $windowRangeLabel,
            'floor_submission_window_by_date' => $windowByDate,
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
            'selected_building_incharge' => $selectedBuildingIncharge ? $this->serializeUserBadge($selectedBuildingIncharge) : null,
            'kpis' => $detailSummary['kpis'],
            'daily_rows' => $detailSummary['daily_rows'],
            'room_delay_events' => $detailSummary['room_delay_events'],
            'floor_default_events' => $detailSummary['floor_default_events'],
            'floor_warnings' => $serializedWarnings,
            'floor_incharges_comparison' => $floorComparison,
            'building_incharges_comparison' => $buildingInchargesComparison,
            'building_summary' => $buildingSummary,
            'floor_logs_ledger' => $floorLogsLedger,
            'visual_series' => [
                'daily_trend' => $this->buildOversightDailyTrend($detailSummary['daily_rows']),
                'building_bars' => array_map(fn (array $b): array => [
                    'building_id' => $b['building_id'],
                    'label' => ($b['campus_code'] ? "{$b['campus_code']}·" : '').$b['building_code'],
                    'assigned' => $b['kpis']['total_assigned_slots'],
                    'completed' => $b['kpis']['completed_submissions_count'],
                    'defaults' => $b['kpis']['floor_defaults_count'] ?? 0,
                    'compliance_pct' => $b['kpis']['compliance_rate_pct'],
                ], $buildingSummary),
                'floor_manager_bars' => array_map(fn (array $fi): array => [
                    'id' => $fi['incharge']['id'],
                    'name' => $fi['incharge']['name'],
                    'assigned' => $fi['kpis']['total_assigned_slots'],
                    'completed' => $fi['kpis']['completed_submissions_count'],
                    'defaults' => $fi['kpis']['floor_defaults_count'] ?? 0,
                    'resolutions' => $fi['kpis']['resolutions_raised_count'],
                    'compliance_pct' => $fi['kpis']['compliance_rate_pct'],
                    'accuracy_pct' => $fi['kpis']['accuracy_rate_pct'],
                ], $floorComparison),
                'building_manager_bars' => array_map(fn (array $bi): array => [
                    'id' => $bi['incharge']['id'],
                    'name' => $bi['incharge']['name'],
                    'buildings' => implode(', ', array_column($bi['assigned_buildings'], 'code')) ?: 'None',
                    'assigned' => $bi['kpis']['total_assigned_slots'],
                    'completed' => $bi['kpis']['completed_submissions_count'],
                    'defaults' => $bi['kpis']['floor_defaults_count'] ?? 0,
                    'warnings_issued' => $bi['kpis']['warnings_issued_count'] ?? 0,
                    'compliance_pct' => $bi['kpis']['compliance_rate_pct'],
                ], $buildingInchargesComparison),
                'status_split' => $this->buildOversightStatusSplit($detailSummary['kpis']),
            ],
        ];
    }

    private function taskMatchesFloorUser(FacultyDprTask $t, User $floorUser): bool
    {
        $log = $t->monitoringLog;
        if ($log !== null && $log->logged_by_user_id === $floorUser->id) {
            return true;
        }
        $taskFloor = $t->room?->floor_label
            ?? RoomFloorResolver::resolve($t->building?->code, $t->room?->room_no)['floor_label'];

        return StaffScopeSnapshot::matchesScopeOnDate($floorUser, $t->schedule_date->toDateString(), $t->building_id, $taskFloor, $t->room_id, $t->campus_id);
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
            'floor_label' => $u->assignedFloorSummary(),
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
        ?array $leaveCtx = null,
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
        $approvedLeaveDays = 0;
        $coverageDaysCount = 0;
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

        $ctxUserId = $leaveCtx['user_id'] ?? null;
        $ctxLeaves = $leaveCtx['leaves'] ?? collect();
        $ctxCovOrig = $leaveCtx['cov_by_orig'] ?? collect();
        $ctxCovRepl = $leaveCtx['cov_by_repl'] ?? collect();

        $cursor = $periodStart->copy();
        while ($cursor->lessThanOrEqualTo($periodEnd)) {
            $dStr = $cursor->toDateString();
            /** @var Collection<int, FacultyDprTask> $dayTasks */
            $dayTasks = $tasksByDate->get($dStr, collect());

            $dayLeave = $ctxUserId !== null
                ? ($ctxLeaves->get("{$ctxUserId}|{$dStr}")?->first())
                : null;
            $dayOrigCov = $ctxUserId !== null ? $ctxCovOrig->get("{$ctxUserId}|{$dStr}", collect()) : collect();
            $dayReplCov = $ctxUserId !== null ? $ctxCovRepl->get("{$ctxUserId}|{$dStr}", collect()) : collect();
            $isUserOnApprovedLeave = $dayLeave !== null;
            if ($isUserOnApprovedLeave) {
                $approvedLeaveDays++;
            }
            if ($dayReplCov->isNotEmpty()) {
                $coverageDaysCount++;
            }
            $coveredByName = $dayOrigCov->isNotEmpty()
                ? $dayOrigCov->pluck('replacementFloorUser.name')->filter()->unique()->implode(', ')
                : $dayLeave?->replacementUser?->name;
            $coveringForNames = $dayReplCov->isNotEmpty()
                ? $dayReplCov->map(fn ($ov): string => trim(($ov->originalFloorUser?->name ?? 'FI').' ('.($ov->building?->code ?? '').' '.$ov->floor_label.')'))->implode(', ')
                : null;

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

            $latestStartedByBld = [];
            foreach ($dayTasks as $dt) {
                $dtStartAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $dt->start_time, 0, 8), self::TIMEZONE);
                if ($dtStartAt !== false && $nowIst->greaterThanOrEqualTo($dtStartAt)) {
                    $bldKey = (int) ($dt->building_id ?? 0);
                    $sVal = (string) $dt->start_time;
                    if (! isset($latestStartedByBld[$bldKey]) || $sVal > $latestStartedByBld[$bldKey]) {
                        $latestStartedByBld[$bldKey] = $sVal;
                    }
                }
            }

            foreach ($dayTasks as $t) {
                $log = $t->monitoringLog;
                if ($isUserOnApprovedLeave && $ctxUserId !== null && $log?->logged_by_user_id !== $ctxUserId) {
                    continue;
                }
                $totalAssigned++;
                $taskEndAt = Carbon::createFromFormat('Y-m-d H:i:s', $dStr.' '.substr((string) $t->end_time, 0, 8), self::TIMEZONE);
                $hasEnded = $taskEndAt !== false && $nowIst->greaterThan($taskEndAt);
                if ($hasEnded) {
                    $elapsedCount++;
                }

                $bldKey = (int) ($t->building_id ?? 0);
                $subsequentStartedInBld = isset($latestStartedByBld[$bldKey]) && $latestStartedByBld[$bldKey] >= $t->end_time;

                if ($log === null) {
                    if ($hasEnded) {
                        $notSubmitted++;
                        $dayNotSubmitted++;
                        $effectiveMissesForCompliance++;
                        if ($subsequentStartedInBld) {
                            $missedBeforeNextClass++;
                            $dayMissedBeforeNext++;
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
                            'batch_display' => $t->batch_display ?: ($t->short_class_label ?: $t->task_type),
                            'floor_default_type' => $log->floor_default_type ?: 'MISSED_WINDOW',
                            'floor_miss_reason' => $log->floor_miss_reason,
                            'logged_by_user_id' => $log->logged_by_user_id,
                            'logged_by_name' => $log->logger?->name ?? 'Floor Incharge',
                            'corrected_by_name' => $log->corrector?->name,
                            'corrected_at' => $log->corrected_at?->toIso8601String(),
                        ];
                    }

                    if ($log->missed_before_next_class || ($isExitMissing && $hasEnded && $subsequentStartedInBld)) {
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
                            'batch_display' => $t->batch_display ?: ($t->short_class_label ?: $t->task_type),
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
                'window_minutes' => $windowByDate[$dStr] ?? (int) (OperationalPolicy::forDate($dStr)->floor_submission_window_minutes ?? 30),
                'assigned_slots' => $isUserOnApprovedLeave ? 0 : $dayAssigned,
                'submitted_complete' => $daySubmittedComplete,
                'not_submitted' => $isUserOnApprovedLeave ? 0 : $dayNotSubmitted,
                'missing_exit' => $isUserOnApprovedLeave ? 0 : $dayMissingExit,
                'missed_before_next_class' => $isUserOnApprovedLeave ? 0 : $dayMissedBeforeNext,
                'floor_defaults_count' => $isUserOnApprovedLeave ? 0 : $dayFloorDefaults,
                'delayed_room_joins' => $dayDelayedRoomJoins,
                'delayed_room_join_minutes' => $dayDelayedRoomMinutes,
                'resolutions_count' => $dayResolutions,
                'timing_objections_count' => $dayTimingObj,
                'on_leave' => $isUserOnApprovedLeave,
                'leave_type' => $dayLeave?->leave_type,
                'covered_by_name' => $coveredByName,
                'covering_for_names' => $coveringForNames,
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
                'approved_leave_days' => $approvedLeaveDays,
                'coverage_days_count' => $coverageDaysCount,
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
     * @param  list<array<string, mixed>>  $dailyRows
     * @return list<array<string, mixed>>
     */
    private function buildOversightDailyTrend(array $dailyRows): array
    {
        return array_map(static function (array $d): array {
            $assigned = (int) ($d['assigned_slots'] ?? 0);
            $completed = (int) ($d['submitted_complete'] ?? 0);
            $notSub = (int) ($d['not_submitted'] ?? 0);
            $missingExit = (int) ($d['missing_exit'] ?? 0);

            return [
                'date' => $d['date'],
                'day_name' => $d['day_name'],
                'assigned' => $assigned,
                'completed' => $completed,
                'missed' => $notSub + $missingExit,
                'defaults' => (int) ($d['floor_defaults_count'] ?? 0),
                'resolutions' => (int) ($d['resolutions_count'] ?? 0),
                'compliance_pct' => $assigned > 0 ? round(($completed / $assigned) * 100, 1) : 100.0,
            ];
        }, $dailyRows);
    }

    /**
     * @param  array<string, mixed>  $kpis
     * @return list<array<string, mixed>>
     */
    private function buildOversightStatusSplit(array $kpis): array
    {
        $completed = (int) ($kpis['completed_submissions_count'] ?? 0);
        $missingExit = (int) ($kpis['missing_exit_count'] ?? 0);
        $notSub = (int) ($kpis['not_submitted_count'] ?? 0);
        $pendingNow = max(0, (int) ($kpis['total_assigned_slots'] ?? 0) - ($completed + $missingExit + $notSub));
        $total = max(1, $completed + $missingExit + $notSub + $pendingNow);

        return [
            ['label' => 'Completed', 'count' => $completed, 'pct' => round(($completed / $total) * 100, 1)],
            ['label' => 'Out-Time Pending', 'count' => $missingExit, 'pct' => round(($missingExit / $total) * 100, 1)],
            ['label' => 'Not Submitted', 'count' => $notSub, 'pct' => round(($notSub / $total) * 100, 1)],
            ['label' => 'Upcoming / In-Progress', 'count' => $pendingNow, 'pct' => round(($pendingNow / $total) * 100, 1)],
        ];
    }
}
