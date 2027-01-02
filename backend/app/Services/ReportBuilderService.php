<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FloorCoverageOverride;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\StaffCoverageOverride;
use App\Models\TaskTypeOption;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Models\User;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ReportBuilderService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly CrossWingBreakAnalysisService $breakAnalysisService,
        private readonly PunctualityGovernanceService $governanceService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    /**
     * Build comprehensive visual series and tabular reports scoped strictly by user role.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildOverview(User $viewer, array $params = []): array
    {
        $viewer->loadMissing(['faculty', 'campus']);

        $requestedScope = strtoupper(trim((string) ($params['scope'] ?? 'ALL')));
        $requestedFacultyId = isset($params['faculty_id']) && (int) $params['faculty_id'] > 0
            ? (int) $params['faculty_id']
            : null;
        $requestedCampusId = isset($params['campus_id']) && (int) $params['campus_id'] > 0
            ? (int) $params['campus_id']
            : null;

        [$effectiveScope, $facultyId, $campusId, $campusIdsFilter] = $this->resolveScopeAndTargets(
            viewer: $viewer,
            requestedScope: $requestedScope,
            requestedFacultyId: $requestedFacultyId,
            requestedCampusId: $requestedCampusId,
        );
        $reportCampusScope = $campusId ?? $campusIdsFilter;

        $canPreviewDrafts = $viewer->isSuperAdmin()
            || $viewer->isAdminHead()
            || $viewer->hasPermission('ocs_scheduler');
        $includeDrafts = $canPreviewDrafts
            && filter_var($params['include_drafts'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $capAtToday = ! $viewer->hasPermission('ocs_scheduler', 'reports_all_faculty');

        [$dateFrom, $dateTo] = $this->resolveDateRange(
            from: isset($params['date_from']) ? trim((string) $params['date_from']) : null,
            to: isset($params['date_to']) ? trim((string) $params['date_to']) : null,
            capAtToday: $capAtToday,
        );

        $tasksQuery = FacultyDprTask::query()
            ->with(['faculty.homeCampus', 'substituteFaculty:id,faculty_code,name', 'campus', 'creditCampus', 'building', 'room', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when(! $includeDrafts, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderByDesc('schedule_date')
            ->orderBy('start_time');
        DateFilter::range($tasksQuery, 'schedule_date', $dateFrom, $dateTo);

        if ($facultyId !== null) {
            $tasksQuery->where(function ($fq) use ($facultyId): void {
                $fq->where('faculty_id', $facultyId)
                    ->orWhere('substitute_faculty_id', $facultyId)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $facultyId));
                if (EffectiveSegmentResolver::hasSchema()) {
                    $fq->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $facultyId));
                }
            });
        }
        if ($campusIdsFilter !== null) {
            $tasksQuery->whereIn('campus_id', $campusIdsFilter);
        }

        $tasks = $tasksQuery->get();
        EffectiveSegmentResolver::preloadActiveSegments($tasks);

        $segmentEodsByTask = collect();
        if (EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions') && $tasks->isNotEmpty()) {
            $shiftedTaskIds = $tasks
                ->filter(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false))
                ->pluck('id')
                ->all();
            if ($shiftedTaskIds !== []) {
                $segmentEodsByTask = \App\Models\SegmentEodSubmission::query()
                    ->with('faculty:id,faculty_code,name')
                    ->whereIn('dpr_task_id', $shiftedTaskIds)
                    ->get()
                    ->groupBy('dpr_task_id');
            }
        }

        $taskFacultyIds = $tasks->pluck('faculty_id')->filter()->unique()->values()->all();
        $facultyQuery = Faculty::query()
            ->excludeAdminAccounts()
            ->with(['homeCampus'])
            ->orderBy('faculty_code');
        if ($facultyId !== null) {
            $facultyQuery->where('id', $facultyId);
        } elseif ($campusIdsFilter !== null) {
            $facultyQuery->where(function ($fq) use ($campusIdsFilter, $taskFacultyIds): void {
                $fq->whereIn('home_campus_id', $campusIdsFilter);
                if ($taskFacultyIds !== []) {
                    $fq->orWhereIn('id', $taskFacultyIds);
                }
            });
        }
        $faculties = $facultyQuery->get()->keyBy('id');

        $allLeavesInRange = Schema::hasTable('faculty_leaves')
            ? DateFilter::range(
                FacultyLeave::query()
                    ->with(['faculty.homeCampus', 'user.campus', 'user.assignedBuilding', 'replacementUser:id,name', 'approvedBy:id,name'])
                    ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
                    ->when($facultyId === null && $campusIdsFilter !== null, function ($q) use ($campusIdsFilter): void {
                        $q->where(function ($wq) use ($campusIdsFilter): void {
                            $wq->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIdsFilter))
                                ->orWhere(fn ($sq) => $sq->whereNull('faculty_id')->whereHas('user', fn ($uq) => $uq->whereIn('campus_id', $campusIdsFilter)));
                        });
                    })
                    ->orderByDesc('leave_date')
                    ->orderByDesc('id'),
                'leave_date',
                $dateFrom,
                $dateTo,
            )->get()
            : collect();
        $approvedLeaves = $allLeavesInRange->where('status', 'APPROVED')->values();
        $approvedLeavesForDaily = $approvedLeaves;
        if ($facultyId !== null && Schema::hasTable('faculty_leaves')) {
            $coveredOriginalFacIds = array_values(array_diff($taskFacultyIds, [$facultyId]));
            if ($coveredOriginalFacIds !== []) {
                $coveredLeaves = DateFilter::range(
                    FacultyLeave::query()
                        ->whereIn('faculty_id', $coveredOriginalFacIds)
                        ->where('status', 'APPROVED'),
                    'leave_date',
                    $dateFrom,
                    $dateTo,
                )->get(['id', 'faculty_id', 'leave_date', 'leave_type', 'leave_scope', 'start_time', 'end_time', 'status']);
                if ($coveredLeaves->isNotEmpty()) {
                    $approvedLeavesForDaily = $approvedLeaves->concat($coveredLeaves)->values();
                }
            }
        }

        $objectionsQuery = PunctualityObjection::query()
            ->with(['faculty.homeCampus', 'reviewer'])
            ->where(function ($q) use ($dateFrom, $dateTo): void {
                $q->where(function ($q2) use ($dateFrom, $dateTo): void {
                    $q2->whereNotNull('task_date');
                    DateFilter::range($q2, 'task_date', $dateFrom, $dateTo);
                })->orWhere(function ($q2) use ($dateFrom, $dateTo): void {
                    $q2->whereNull('task_date');
                    DateFilter::range($q2, 'week_start_date', $dateFrom, $dateTo);
                });
            })
            ->orderByDesc('id');

        $noticesQuery = TeacherNotice::query()
            ->activeForProfileAndReports()
            ->with(['faculty.homeCampus', 'issuer', 'penaltyEntries:id,teacher_notice_id,status,total_points'])
            ->orderByDesc('id');
        DateFilter::range($noticesQuery, 'notice_date', $dateFrom, $dateTo);

        if ($facultyId !== null) {
            $objectionsQuery->where('faculty_id', $facultyId);
            $noticesQuery->where('faculty_id', $facultyId);
        } elseif ($campusIdsFilter !== null) {
            $campusFacultyIds = $faculties->keys()->all();
            if ($campusFacultyIds === []) {
                $campusFacultyIds = [-1];
            }
            $objectionsQuery->whereIn('faculty_id', $campusFacultyIds);
            $noticesQuery->whereIn('faculty_id', $campusFacultyIds);
        }

        if ($campusIdsFilter !== null) {
            $objectionsQuery->where(function ($q) use ($campusIdsFilter): void {
                $q->whereHas('dprTask', fn ($tq) => $tq->whereIn('campus_id', $campusIdsFilter))
                    ->orWhere(function ($oq) use ($campusIdsFilter): void {
                        $oq->whereNull('dpr_task_id')
                            ->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIdsFilter));
                    });
            });
            $noticesQuery->visibleInWings($campusIdsFilter);
        }

        $objections = $objectionsQuery->get();
        $notices = $noticesQuery->get();

        $reportableTasks = $tasks->filter(fn (FacultyDprTask $t): bool => ! in_array($t->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true))->values();

        $allFacultySummary = $this->buildAllFacultySummaryTable(
            faculties: $faculties,
            tasks: $reportableTasks,
            objections: $objections,
            notices: $notices,
            approvedLeaves: $approvedLeaves,
            segmentEodsByTask: $segmentEodsByTask,
        );

        $dailyRows = $this->buildDailyAttendanceRows($reportableTasks, $approvedLeavesForDaily, $faculties, $facultyId);
        $staffLeaveLedger = $this->buildStaffLeaveLedgerRows(
            leaves: $allLeavesInRange,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            viewer: $viewer,
            effectiveScope: $effectiveScope,
            facultyId: $facultyId,
            campusId: $reportCampusScope,
            tasks: $reportableTasks,
        );
        $weeklyRows = $this->buildWeeklySummaryRows($reportableTasks, $objections, $notices, $facultyId);
        $monthlyRows = $this->buildPeriodRollups($reportableTasks, $objections, $notices, 'MONTH', $facultyId);
        $yearlyRows = $this->buildPeriodRollups($reportableTasks, $objections, $notices, 'YEAR', $facultyId);
        $eodDailyReportsMap = collect();
        $eodFacIds = [];
        if (Schema::hasTable('teacher_daily_eod_reports') && $reportableTasks->isNotEmpty()) {
            $eodFacIds = $reportableTasks->flatMap(static function (FacultyDprTask $t): array {
                $ids = [];
                if ($t->faculty_id !== null) {
                    $ids[] = (int) $t->faculty_id;
                }
                $sub = $t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id;
                if ($sub !== null) {
                    $ids[] = (int) $sub;
                }
                if ((bool) ($t->has_mid_lecture_shift ?? false)) {
                    foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                        if ($seg['assigned_faculty_id'] !== null) {
                            $ids[] = (int) $seg['assigned_faculty_id'];
                        }
                    }
                }

                return $ids;
            })->filter()->unique()->values()->all();
            if ($eodFacIds !== []) {
                $eodDailyReportsMap = DateFilter::range(
                    TeacherDailyEodReport::query()->whereIn('faculty_id', $eodFacIds),
                    'schedule_date',
                    $dateFrom,
                    $dateTo,
                )->get()->keyBy(static fn (TeacherDailyEodReport $r): string => "{$r->faculty_id}|{$r->schedule_date->toDateString()}");
            }
        }
        $eodRows = $this->buildEodCoverageRows($reportableTasks, $eodDailyReportsMap, $segmentEodsByTask);
        $eodLateCount = count(array_filter($eodRows, static fn (array $r): bool => ! empty($r['is_late_submission'])));
        $governanceRows = $this->buildGovernanceRows($objections, $notices);
        $subjectRows = $this->buildSubjectSummaryRows($reportableTasks);
        $batchRows = $this->buildBatchSummaryRows($reportableTasks);
        $batchPlannedVsTaken = $this->buildBatchPlannedVsTakenReport($reportableTasks, $reportCampusScope, $dateFrom, $dateTo, $effectiveScope);
        $dailyDprCompliance = $this->buildDailyDprComplianceReport($reportableTasks, $faculties, $approvedLeaves, $dateFrom, $dateTo, $effectiveScope, $facultyId, $reportCampusScope, $segmentEodsByTask, $eodDailyReportsMap, $eodFacIds);
        $holidayLeaveReport = app(AcademicCalendarService::class)->buildHolidayAndLeaveReport(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            campusId: $reportCampusScope,
            facultyId: $facultyId,
            viewer: $viewer,
            effectiveScope: $effectiveScope,
            preloadedLeaves: $allLeavesInRange,
            preloadedFaculties: $faculties,
        );
        $canViewSchedulerCompliance = $viewer->hasPermission('ocs_scheduler', 'reports_all_faculty', 'audit_alerts', 'user_access_management');
        $schedulerSubmissions = $canViewSchedulerCompliance
            ? app(SchedulerSubmissionReportService::class)->buildReport(
                dateFrom: $dateFrom,
                dateTo: $dateTo,
                campusId: $reportCampusScope,
                viewer: $viewer,
            )
            : [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'cutoff_time' => '',
                'cutoff_label' => 'Restricted',
                'no_cap_note' => '',
                'summary' => [
                    'total_expected' => 0,
                    'early_count' => 0,
                    'on_time_count' => 0,
                    'late_count' => 0,
                    'auto_only_count' => 0,
                    'not_submitted_count' => 0,
                    'holiday_exempt_count' => 0,
                    'post_cutoff_edits_count' => 0,
                    'on_time_rate_pct' => 0,
                ],
                'wing_summary' => [],
                'scheduler_summary' => [],
                'daily_rows' => [],
            ];
        $penaltyClLedger = app(PenaltyLedgerService::class)->buildCaOverview(
            billingMonth: substr($dateTo, 0, 7),
            campusId: $reportCampusScope,
            caStatus: null,
            facultyId: $facultyId,
        );
        $questionPapersReport = app(QuestionPaperTaskService::class)->buildReport(
            viewer: $viewer,
            params: [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'campus_id' => $campusId,
                'faculty_id' => $facultyId,
            ],
        );
        $dspTracking = app(DspTrackingEngineService::class)->buildTrackingReport(
            campusId: $reportCampusScope,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            batchDisplay: null,
            facultyId: $facultyId,
        );
        $roomRows = $this->buildRoomUtilizationRows($reportableTasks, $tasks, $dateFrom, $dateTo);
        $roomBreaksReport = $this->buildRoomBreaksDeepDownReport($reportableTasks, $tasks, $reportCampusScope, $dateFrom, $dateTo);
        $punctualityRows = $this->buildPunctualityAndProxyRows($reportableTasks);
        $lateRows = array_values(array_filter($punctualityRows, fn (array $r): bool => $r['late_minutes'] > 0));
        $avgLateMinutes = $lateRows !== []
            ? (int) round(array_sum(array_column($lateRows, 'late_minutes')) / count($lateRows))
            : 0;
        $substituteCount = count(array_filter($punctualityRows, fn (array $r): bool => $r['is_substitute']));

        $totalTasks = $reportableTasks->count();
        $offlineClasses = $reportableTasks->where('task_type', 'OFFLINE_CLASS');
        $heldTasks = $reportableTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
        $eodCount = $reportableTasks->filter(function (FacultyDprTask $t) use ($segmentEodsByTask): bool {
            if ($t->eodTeachingLog !== null) {
                return true;
            }
            $segSubs = $segmentEodsByTask->get($t->id);

            return $segSubs !== null && $segSubs->isNotEmpty();
        })->count();
        $reportableCount = $totalTasks;
        $scheduledMinutes = EffectiveSegmentResolver::scheduledMinutesForTasks($reportableTasks, $facultyId);
        $creditedMinutes = (int) $reportableTasks->sum(
            fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $facultyId)
        );
        $clashCount = $reportableTasks->filter(fn (FacultyDprTask $t): bool => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash)->count();
        $uncoveredLeavesCount = count(array_filter($staffLeaveLedger, fn (array $r): bool => $r['coverage_status'] === 'UNCOVERED'));

        $headlineKpis = [
            'faculty_count' => $facultyId !== null ? 1 : $faculties->count(),
            'total_tasks' => $totalTasks,
            'offline_classes' => $offlineClasses->count(),
            'held_tasks' => $heldTasks,
            'held_rate_pct' => $totalTasks > 0 ? round(($heldTasks / $totalTasks) * 100, 1) : 0.0,
            'scheduled_minutes' => $scheduledMinutes,
            'credited_minutes' => $creditedMinutes,
            'scheduled_hours' => round($scheduledMinutes / 60, 2),
            'credited_hours' => round($creditedMinutes / 60, 2),
            'duty_attainment_pct' => $scheduledMinutes > 0 ? round(($creditedMinutes / $scheduledMinutes) * 100, 1) : 0.0,
            'eod_submitted_count' => $eodCount,
            'eod_late_count' => $eodLateCount,
            'eod_coverage_pct' => $reportableCount > 0 ? min(100.0, round(($eodCount / $reportableCount) * 100, 1)) : 0.0,
            'clash_count' => $clashCount,
            'resolutions_total' => $objections->count(),
            'resolutions_pending' => $objections->filter(fn (PunctualityObjection $o): bool => $o->status->value === 'PENDING_AH')->count(),
            'notices_total' => $notices->count(),
            'notices_acknowledged' => $notices->whereNotNull('acknowledged_at')->count(),
            'late_arrivals_count' => count($lateRows),
            'avg_late_minutes' => $avgLateMinutes,
            'substitute_classes_count' => $substituteCount,
            'staff_leaves_count' => count($staffLeaveLedger),
            'uncovered_leaves_count' => $uncoveredLeavesCount,
        ];

        $visualSeries = [
            'task_type_breakdown' => $this->buildTaskTypeVisual($reportableTasks),
            'status_breakdown' => $this->buildStatusVisual($reportableTasks),
            'campus_comparison' => $this->buildCampusVisual($reportableTasks, $facultyId),
            'subject_breakdown' => array_slice($subjectRows, 0, 12),
            'daily_trend' => $this->buildDailyTrendVisual($reportableTasks, $facultyId),
            'weekly_trend' => array_reverse($weeklyRows),
            'monthly_trend' => array_reverse($monthlyRows),
            'yearly_trend' => array_reverse($yearlyRows),
            'compliance_buckets' => $this->buildComplianceBuckets($allFacultySummary),
        ];

        $selectedFaculty = $facultyId !== null ? $faculties->get($facultyId) : null;
        $canPickFaculty = $viewer->hasPermission('reports_all_faculty', 'notices_dispatch', 'resolutions_approval', 'faculty_dpr');
        $canAdminBreakAndFlags = $viewer->hasPermission('reports_all_faculty');

        // Separate Cross-Wing Transfer & Duty Time Report strictly for Admin / Scheduler panel (NEVER Teachers)
        $wingBreakAnalysis = $canAdminBreakAndFlags
            ? $this->breakAnalysisService->buildPeriodReport($tasks, null, $dateTo)
            : ['policy' => null, 'summary' => null, 'rows' => []];

        // Academic Head Late Flags (5m single / 3d-8m weekly / Xm lunch break alert)
        $punctualityGovernance = $canAdminBreakAndFlags
            ? $this->governanceService->evaluateOverviewFlags($tasks, $dateFrom, $dateTo, $facultyId, $reportCampusScope)
            : null;

        $wingCampusIds = $viewer->wingRestrictedCampusIds();

        return [
            'scope' => $effectiveScope,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'campus_id' => $campusId,
            'selected_faculty' => $selectedFaculty ? [
                'id' => $selectedFaculty->id,
                'faculty_code' => $selectedFaculty->faculty_code,
                'emp_code' => $selectedFaculty->emp_code,
                'name' => $selectedFaculty->name,
                'subject' => $selectedFaculty->subject,
                'department' => $selectedFaculty->department ?: $selectedFaculty->subject,
                'home_campus_code' => $selectedFaculty->homeCampus?->code,
            ] : null,
            'headline_kpis' => $headlineKpis,
            'visual_series' => $visualSeries,
            'punctuality_governance' => $punctualityGovernance,
            'tables' => [
                'all_faculty_summary' => $allFacultySummary,
                'daily_attendance' => $dailyRows,
                'staff_leave_ledger' => $staffLeaveLedger,
                'holiday_leave_report' => $holidayLeaveReport,
                'scheduler_submissions' => $schedulerSubmissions,
                'weekly_summary' => $weeklyRows,
                'monthly_summary' => $monthlyRows,
                'yearly_summary' => $yearlyRows,
                'subject_summary' => $subjectRows,
                'batch_summary' => $batchRows,
                'batch_planned_vs_taken' => $batchPlannedVsTaken,
                'daily_dpr_compliance' => $dailyDprCompliance,
                'penalty_cl_ledger' => $penaltyClLedger,
                'question_papers' => $questionPapersReport,
                'dsp_tracking' => $dspTracking,
                'room_utilization' => $roomRows,
                'room_breaks_report' => $roomBreaksReport,
                'punctuality_proxy' => $punctualityRows,
                'wing_break_analysis' => $wingBreakAnalysis,
                'eod_coverage' => $eodRows,
                'governance_log' => $governanceRows,
            ],
            'campuses' => Campus::query()
                ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('id', $wingCampusIds))
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name', 'short_name']),
            'faculty_options' => ! $canPickFaculty
                ? []
                : Faculty::query()
                    ->excludeAdminAccounts()
                    ->with('homeCampus')
                    ->when($wingCampusIds !== null, function ($fq) use ($wingCampusIds): void {
                        $fq->where(function ($q) use ($wingCampusIds): void {
                            $q->whereIn('home_campus_id', $wingCampusIds)
                                ->orWhereHas('campusAssignments', fn ($ca) => $ca->whereIn('campus_id', $wingCampusIds))
                                ->orWhereRaw("UPPER(COALESCE(visibility_mode, 'WING_SCOPED')) = 'GLOBAL'");
                        });
                    })
                    ->orderBy('faculty_code')
                    ->get()
                    ->map(fn (Faculty $f): array => [
                        'id' => $f->id,
                        'faculty_code' => $f->faculty_code,
                        'name' => $f->name,
                        'home_campus_code' => $f->homeCampus?->code,
                    ])->values()->all(),
        ];
    }

    /**
     * @return array{0: string, 1: ?int, 2: ?int, 3: ?list<int>}
     */
    private function resolveScopeAndTargets(
        User $viewer,
        string $requestedScope,
        ?int $requestedFacultyId,
        ?int $requestedCampusId,
    ): array {
        if (! $viewer->hasPermission('reports_all_faculty')) {
            return ['INDIVIDUAL', $viewer->faculty?->id ?? -1, null, null];
        }

        $wingCampusIds = $viewer->wingRestrictedCampusIds();
        if ($wingCampusIds !== null) {
            if ($requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
                abort(403, 'Wing Admin access is restricted to your assigned wing(s).');
            }
            $effectiveCampusId = $requestedCampusId ?? (count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);
            $effectiveFilterIds = $requestedCampusId !== null ? [$requestedCampusId] : $wingCampusIds;
            if ($requestedScope === 'INDIVIDUAL' && $requestedFacultyId !== null) {
                $targetFac = Faculty::query()->with('campusAssignments')->find($requestedFacultyId);
                if ($targetFac !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $targetFac->isVisibleInCampus($cid))) {
                    abort(403, 'Forbidden: selected faculty profile is scoped outside your assigned wing(s).');
                }

                return ['INDIVIDUAL', $requestedFacultyId, $effectiveCampusId, $effectiveFilterIds];
            }

            return ['ALL', null, $effectiveCampusId, $effectiveFilterIds];
        }

        if ($requestedScope === 'INDIVIDUAL' && $requestedFacultyId !== null) {
            return ['INDIVIDUAL', $requestedFacultyId, $requestedCampusId, $requestedCampusId !== null ? [$requestedCampusId] : null];
        }

        return ['ALL', null, $requestedCampusId, $requestedCampusId !== null ? [$requestedCampusId] : null];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(?string $from, ?string $to, bool $capAtToday = false): array
    {
        $todayIst = now('Asia/Kolkata')->toDateString();
        $latestQuery = FacultyDprTask::query();
        if ($capAtToday) {
            $latestQuery->where('status', ScheduleStatus::PUBLISHED->value);
            DateFilter::lte($latestQuery, 'schedule_date', $todayIst);
        }
        $latestDate = $latestQuery->max('schedule_date');
        $anchor = $latestDate
            ? Carbon::parse((string) $latestDate, 'Asia/Kolkata')
            : now('Asia/Kolkata');

        $resolvedTo = ($to !== null && $to !== '' && Carbon::canBeCreatedFromFormat($to, 'Y-m-d'))
            ? Carbon::createFromFormat('Y-m-d', $to, 'Asia/Kolkata')->toDateString()
            : $anchor->toDateString();

        if ($capAtToday && $resolvedTo > $todayIst) {
            $resolvedTo = $todayIst;
        }

        $resolvedFrom = ($from !== null && $from !== '' && Carbon::canBeCreatedFromFormat($from, 'Y-m-d'))
            ? Carbon::createFromFormat('Y-m-d', $from, 'Asia/Kolkata')->toDateString()
            : Carbon::createFromFormat('Y-m-d', $resolvedTo, 'Asia/Kolkata')->subDays(30)->toDateString();

        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }

        // Guard against unbounded multi-year queries exhausting PHP memory in bulk reports.
        $maxDays = 93;
        $fromCarbon = Carbon::createFromFormat('Y-m-d', $resolvedFrom, 'Asia/Kolkata');
        $toCarbon = Carbon::createFromFormat('Y-m-d', $resolvedTo, 'Asia/Kolkata');
        if ($fromCarbon && $toCarbon && $fromCarbon->diffInDays($toCarbon) > $maxDays) {
            $resolvedFrom = $toCarbon->copy()->subDays($maxDays)->toDateString();
        }

        return [$resolvedFrom, $resolvedTo];
    }

    /**
     * @param  Collection<int, Faculty>  $faculties
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, PunctualityObjection>  $objections
     * @param  Collection<int, TeacherNotice>  $notices
     * @return list<array<string, mixed>>
     */
    /**
     * @param  Collection<int, Faculty>  $faculties
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, PunctualityObjection>  $objections
     * @param  Collection<int, TeacherNotice>  $notices
     * @param  Collection<int, FacultyLeave>  $approvedLeaves
     * @return list<array<string, mixed>>
     */
    private function buildAllFacultySummaryTable(
        Collection $faculties,
        Collection $tasks,
        Collection $objections,
        Collection $notices,
        ?Collection $approvedLeaves = null,
        ?Collection $segmentEodsByTask = null,
    ): array {
        $tasksByFac = [];
        $coveredInBySub = [];
        foreach ($tasks as $t) {
            if ($t->faculty_id !== null) {
                $tasksByFac[(int) $t->faculty_id][$t->id] = $t;
            }
            $isShifted = (bool) ($t->has_mid_lecture_shift ?? false);
            if ($isShifted && EffectiveSegmentResolver::hasSchema() && ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)) {
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    $sfid = $seg['assigned_faculty_id'];
                    if ($sfid === null || in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        continue;
                    }
                    $tasksByFac[$sfid][$t->id] = $t;
                    if ($sfid !== (int) $t->faculty_id) {
                        $coveredInBySub[$sfid][$t->id] = $t;
                    }
                }
            } else {
                $subFacId = $t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id;
                if ($subFacId !== null && (int) $subFacId !== (int) $t->faculty_id && ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)) {
                    $coveredInBySub[(int) $subFacId][$t->id] = $t;
                }
            }
        }
        $objByFac = $objections->groupBy('faculty_id');
        $noticesByFac = $notices->groupBy('faculty_id');
        $leavesByFac = ($approvedLeaves ?? collect())->whereNotNull('faculty_id')->groupBy('faculty_id');
        \App\Models\FacultyNormSnapshot::preloadForFacultyIds(
            $faculties->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all()
        );

        return $faculties->map(function (Faculty $f) use ($tasksByFac, $objByFac, $noticesByFac, $leavesByFac, $coveredInBySub, $segmentEodsByTask): array {
            $fTasks = collect(array_values($tasksByFac[$f->id] ?? []));
            $fObjs = $objByFac->get($f->id, collect());
            $fNotices = $noticesByFac->get($f->id, collect());
            /** @var Collection<int, FacultyLeave> $fLeaves */
            $fLeaves = $leavesByFac->get($f->id, collect());

            $reportableFacTasks = $fTasks->filter(
                fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
            );
            $hasShiftedForFac = $reportableFacTasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
            $schedMin = $hasShiftedForFac
                ? EffectiveSegmentResolver::scheduledMinutesForTasks($reportableFacTasks, (int) $f->id)
                : CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($reportableFacTasks);
            $credMin = (int) $reportableFacTasks->sum(
                fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $f->id)
            );

            $coveredTasks = collect(array_values($coveredInBySub[$f->id] ?? []));
            $coveredInCredMin = (int) $coveredTasks->sum(
                fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $f->id)
            );
            $unshiftedCoveredCredMin = (int) $coveredTasks
                ->filter(static fn (FacultyDprTask $t): bool => ! (bool) ($t->has_mid_lecture_shift ?? false))
                ->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $f->id));
            $credMin += $unshiftedCoveredCredMin;

            $leaveWeightByDate = [];
            $leaveLabels = [];
            foreach ($fLeaves as $lv) {
                $dStr = $lv->leave_date->toDateString();
                $leaveWeightByDate[$dStr] = min(1.0, ($leaveWeightByDate[$dStr] ?? 0.0) + $lv->dayWeight());
                $leaveLabels[] = $lv->leave_date->format('d M')." ({$lv->leave_type})";
            }
            $approvedLeaveDays = round(array_sum($leaveWeightByDate), 1);

            $taskDates = $reportableFacTasks->pluck('schedule_date')->map(fn ($d) => $d?->toDateString())->filter()->unique()->all();
            $workingUnits = 0.0;
            $normTotalMin = 0;
            $anyMonitoring = false;
            $allHodExcluded = $taskDates !== [];
            foreach ($taskDates as $dStr) {
                $dayNorm = \App\Models\FacultyNormSnapshot::effectiveForFacultyOnDate($f, $dStr);
                if ($dayNorm['monitoring_enabled']) {
                    $anyMonitoring = true;
                }
                if (! $dayNorm['is_hod_excluded']) {
                    $allHodExcluded = false;
                    $dayWork = max(0.0, 1.0 - ($leaveWeightByDate[$dStr] ?? 0.0));
                    $workingUnits += $dayWork;
                    $normTotalMin += (int) round($dayNorm['min_daily_duty_minutes'] * $dayWork);
                }
            }
            if ($taskDates === []) {
                $allHodExcluded = (bool) $f->is_hod_excluded;
                $anyMonitoring = (bool) $f->monitoring_enabled;
            }

            $heldCount = $reportableFacTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
            $eodCount = $reportableFacTasks->filter(function (FacultyDprTask $t) use ($f, $segmentEodsByTask): bool {
                if ((bool) ($t->has_mid_lecture_shift ?? false)) {
                    $segSubs = $segmentEodsByTask?->get($t->id, collect()) ?? collect();

                    return $segSubs->contains(static fn ($s): bool => (int) $s->faculty_id === (int) $f->id)
                        || ($t->eodTeachingLog !== null && (int) $t->eodTeachingLog->faculty_id === (int) $f->id);
                }

                return $t->eodTeachingLog !== null;
            })->count();
            $clashCount = $reportableFacTasks->filter(fn (FacultyDprTask $t): bool => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash)->count();
            $openRes = $fObjs->filter(fn (PunctualityObjection $o): bool => $o->status->value === 'PENDING_AH')->count();
            $substitutedOutCount = $reportableFacTasks->filter(
                fn (FacultyDprTask $t): bool => ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id) !== null
                    && (int) ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id) !== (int) $f->id
            )->count();

            $complianceStatus = 'COMPLIANT';
            if ($allHodExcluded || ! $anyMonitoring) {
                $complianceStatus = 'EXEMPT';
            } elseif ($clashCount > 0) {
                $complianceStatus = 'CLASH';
            } elseif ($normTotalMin === 0 && $approvedLeaveDays > 0 && $workingUnits <= 0.0) {
                $complianceStatus = 'ON_LEAVE';
            } elseif ($reportableFacTasks->isEmpty()) {
                $complianceStatus = 'NO_TASKS';
            }

            return [
                'faculty_id' => $f->id,
                'faculty_code' => $f->faculty_code,
                'emp_code' => $f->emp_code,
                'name' => $f->name,
                'department' => $f->department ?: ($f->subject ?: 'General'),
                'home_campus_code' => $f->homeCampus?->code ?? 'NA',
                'tasks_count' => $reportableFacTasks->count(),
                'held_count' => $heldCount,
                'scheduled_hours' => round($schedMin / 60, 2),
                'credited_hours' => round($credMin / 60, 2),
                'norm_hours' => round($normTotalMin / 60, 2),
                'variance_minutes' => $schedMin - $normTotalMin,
                'approved_leave_days' => $approvedLeaveDays,
                'leave_dates_summary' => $leaveLabels !== [] ? implode(', ', array_unique($leaveLabels)) : null,
                'substituted_out_count' => $substitutedOutCount,
                'covered_in_count' => $coveredTasks->count(),
                'covered_in_hours' => round($coveredInCredMin / 60, 2),
                'eod_count' => $eodCount,
                'clash_count' => $clashCount,
                'open_resolutions' => $openRes,
                'notices_count' => $fNotices->count(),
                'compliance_status' => $complianceStatus,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, FacultyLeave>|null  $approvedLeaves
     * @param  Collection<int, Faculty>|null  $faculties
     * @return list<array<string, mixed>>
     */
    private function buildDailyAttendanceRows(
        Collection $tasks,
        ?Collection $approvedLeaves = null,
        ?Collection $faculties = null,
        ?int $focusFacultyId = null,
    ): array {
        $leavesByFacDate = [];
        foreach ($approvedLeaves ?? collect() as $lv) {
            if ($lv->faculty_id !== null) {
                $leavesByFacDate["{$lv->faculty_id}|{$lv->leave_date->toDateString()}"][] = $lv;
            }
        }

        $presentFacDateKeys = [];
        $rows = [];

        foreach ($tasks as $t) {
            $dStr = $t->schedule_date->toDateString();
            if ($t->faculty_id !== null) {
                $presentFacDateKeys["{$t->faculty_id}|{$dStr}"] = true;
            }

            $matchedLeave = null;
            if ($t->faculty_id !== null && isset($leavesByFacDate["{$t->faculty_id}|{$dStr}"])) {
                foreach ($leavesByFacDate["{$t->faculty_id}|{$dStr}"] as $candLeave) {
                    if ($candLeave->overlapsTimeWindow((string) $t->start_time, (string) $t->end_time)) {
                        $matchedLeave = $candLeave;
                        break;
                    }
                }
            }

            $subFac = $t->monitoringLog?->substituteFaculty ?: $t->substituteFaculty;
            $isSubstituteDuty = $focusFacultyId !== null && (int) $t->faculty_id !== $focusFacultyId && (int) ($subFac?->id ?? 0) === $focusFacultyId;
            $creditOwnerId = $focusFacultyId ?? ((bool) ($t->has_mid_lecture_shift ?? false)
                ? null
                : ($subFac?->id ? (int) $subFac->id : ($t->faculty_id !== null ? (int) $t->faculty_id : null)));

            $rows[] = [
                'task_id' => $t->id,
                'date' => $dStr,
                'day' => $t->schedule_date->format('D'),
                'faculty_code' => $t->faculty?->faculty_code,
                'faculty_name' => $t->faculty?->name,
                'campus_code' => $t->campus?->code,
                'room_no' => $t->room?->room_no ?? 'COMMON',
                'task_type' => TaskTypeOption::labelFor($t->task_type),
                'batch_display' => $t->batch_display ?? $t->short_class_label ?? '—',
                'time_slot' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                'actual_in' => $t->monitoringLog?->effectiveTeacherInTime((string) $t->start_time),
                'actual_out' => $t->monitoringLog?->actual_out_time ? substr((string) $t->monitoringLog->actual_out_time, 0, 5) : null,
                'log_status' => $matchedLeave !== null && $t->monitoringLog === null
                    ? 'CHHUTTI'
                    : ($t->monitoringLog?->status?->value ?? 'PENDING'),
                'scheduled_minutes' => ($focusFacultyId !== null && (bool) ($t->has_mid_lecture_shift ?? false))
                    ? EffectiveSegmentResolver::scheduledMinutesForTasks(collect([$t]), $focusFacultyId)
                    : CrossWingBreakAnalysisService::taskDurationMinutes($t),
                'credited_minutes' => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $creditOwnerId),
                'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                'shift_segments' => EffectiveSegmentResolver::serializeSegmentsForTask($t),
                'has_clash' => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash,
                'faculty_on_leave' => $matchedLeave !== null,
                'leave_type' => $matchedLeave?->leave_type,
                'substitute_faculty_code' => $subFac?->faculty_code,
                'substitute_faculty_name' => $subFac?->name,
                'is_substitute_duty' => $isSubstituteDuty,
                'coverage_note' => $isSubstituteDuty
                    ? ('Covering for '.($t->faculty?->faculty_code ?: 'Faculty').($matchedLeave !== null ? " (On Leave: {$matchedLeave->leave_type})" : ''))
                    : ($matchedLeave !== null
                        ? ($subFac ? "On Leave ({$matchedLeave->leave_type}) · Sub: {$subFac->faculty_code}" : "On Leave ({$matchedLeave->leave_type}) · Needs Sub")
                        : ($subFac ? "Sub: {$subFac->faculty_code}" : null)),
            ];
        }

        $scopedFacultyIds = $faculties?->keys()->map(static fn ($id): int => (int) $id)->all();
        foreach ($approvedLeaves ?? collect() as $lv) {
            if ($lv->faculty_id === null) {
                continue;
            }
            if ($scopedFacultyIds !== null && ! in_array((int) $lv->faculty_id, $scopedFacultyIds, true)) {
                continue;
            }
            $dStr = $lv->leave_date->toDateString();
            $key = "{$lv->faculty_id}|{$dStr}";
            if (isset($presentFacDateKeys[$key])) {
                continue;
            }
            $presentFacDateKeys[$key] = true;
            $fac = $lv->faculty ?: $faculties?->get($lv->faculty_id);
            $rows[] = [
                'task_id' => -$lv->id,
                'date' => $dStr,
                'day' => $lv->leave_date->format('D'),
                'faculty_code' => $fac?->faculty_code,
                'faculty_name' => $fac?->name,
                'campus_code' => $fac?->homeCampus?->code ?? '—',
                'room_no' => 'OFF DAY',
                'task_type' => "On Leave ({$lv->leave_type})",
                'batch_display' => $lv->scopeLabel(),
                'time_slot' => $lv->start_time && $lv->end_time
                    ? substr((string) $lv->start_time, 0, 5).'–'.substr((string) $lv->end_time, 0, 5)
                    : 'FULL DAY',
                'actual_in' => null,
                'actual_out' => null,
                'log_status' => 'CHHUTTI',
                'scheduled_minutes' => 0,
                'credited_minutes' => 0,
                'has_clash' => false,
                'faculty_on_leave' => true,
                'leave_type' => $lv->leave_type,
                'substitute_faculty_code' => null,
                'substitute_faculty_name' => $lv->replacementUser?->name,
                'is_substitute_duty' => false,
                'coverage_note' => $lv->replacementUser
                    ? "On Leave ({$lv->leave_type}) · Covered by {$lv->replacementUser->name}"
                    : "On Leave ({$lv->leave_type})",
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($b['date'].' '.$a['time_slot'], $a['date'].' '.$b['time_slot']));

        return $rows;
    }

    /**
     * Unified All-Role Leave & Coverage Ledger (Teachers, Floor Persons, Schedulers, Building Incharges).
     *
     * @param  Collection<int, FacultyLeave>  $leaves
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    private function buildStaffLeaveLedgerRows(
        Collection $leaves,
        string $dateFrom,
        string $dateTo,
        User $viewer,
        string $effectiveScope,
        ?int $facultyId,
        int|array|null $campusId,
        Collection $tasks,
    ): array {
        if ($leaves->isEmpty()) {
            return [];
        }

        $floorOverrides = Schema::hasTable('floor_coverage_overrides')
            ? DateFilter::range(
                FloorCoverageOverride::query()->with(['replacementFloorUser:id,name', 'building:id,code']),
                'coverage_date',
                $dateFrom,
                $dateTo,
            )->get()->groupBy(fn (FloorCoverageOverride $o): string => "{$o->original_floor_user_id}|{$o->coverage_date->toDateString()}")
            : collect();

        $staffOverrides = Schema::hasTable('staff_coverage_overrides')
            ? DateFilter::range(
                StaffCoverageOverride::query()->with(['replacementUser:id,name', 'campus:id,code', 'building:id,code'])->where('is_active', true),
                'coverage_date',
                $dateFrom,
                $dateTo,
            )->get()->groupBy(fn (StaffCoverageOverride $o): string => "{$o->original_user_id}|{$o->coverage_date->toDateString()}")
            : collect();

        $tasksByFacDate = $tasks->filter(fn (FacultyDprTask $t): bool => $t->faculty_id !== null && ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type))
            ->groupBy(fn (FacultyDprTask $t): string => "{$t->faculty_id}|{$t->schedule_date->toDateString()}");

        $out = [];
        foreach ($leaves as $lv) {
            if ($lv->user?->role === UserRole::PLATFORM_OWNER) {
                continue;
            }
            if ($effectiveScope === 'SELF') {
                $matchesSelf = ($facultyId !== null && (int) $lv->faculty_id === $facultyId)
                    || ((int) $lv->user_id === $viewer->id);
                if (! $matchesSelf) {
                    continue;
                }
            } elseif ($facultyId !== null) {
                if ((int) $lv->faculty_id !== $facultyId) {
                    continue;
                }
            } elseif ($campusId !== null) {
                $filterIds = is_array($campusId) ? $campusId : [$campusId];
                $leaveCampusId = (int) ($lv->faculty?->home_campus_id ?? $lv->user?->campus_id ?? 0);
                $facMatches = $lv->faculty !== null && collect($filterIds)->contains(fn (int $cid): bool => $cid > 0 && $lv->faculty->isVisibleInCampus($cid));
                if (! $facMatches && ! in_array($leaveCampusId, $filterIds, true)) {
                    continue;
                }
            }

            $dStr = $lv->leave_date->toDateString();
            $roleVal = $lv->role_snapshot ?: ($lv->user?->role?->value ?? ($lv->faculty_id !== null ? UserRole::TEACHER->value : 'STAFF'));
            $roleLabel = match ($roleVal) {
                UserRole::TEACHER->value => 'Teacher / Faculty',
                UserRole::FLOOR_INCHARGE->value => 'Floor Person',
                UserRole::SCHEDULER->value => 'Scheduler',
                UserRole::BUILDING_INCHARGE->value => 'Building Incharge',
                UserRole::ACADEMIC_HEAD->value => 'Academic Head',
                UserRole::ADMIN_HEAD->value => 'Super Admin',
                default => $roleVal,
            };

            $replacementSummary = $lv->replacementUser?->name;
            $affectedCount = 0;
            $uncoveredCount = 0;
            $coverageStatus = 'N/A';

            if ($lv->faculty_id !== null) {
                /** @var Collection<int, FacultyDprTask> $dayTasks */
                $dayTasks = $tasksByFacDate->get("{$lv->faculty_id}|{$dStr}", collect())
                    ->filter(fn (FacultyDprTask $t): bool => $lv->overlapsTimeWindow((string) $t->start_time, (string) $t->end_time));
                $affectedCount = $dayTasks->count();
                if ($affectedCount > 0) {
                    $subNames = $dayTasks->map(fn (FacultyDprTask $t): ?string => $t->monitoringLog?->substituteFaculty?->faculty_code ?? $t->substituteFaculty?->faculty_code)
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();
                    $uncoveredCount = $dayTasks->filter(fn (FacultyDprTask $t): bool => ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id) === null)->count();
                    $replacementSummary = $subNames !== [] ? implode(', ', $subNames) : $replacementSummary;
                    $coverageStatus = $uncoveredCount === 0 ? 'COVERED' : ($subNames !== [] ? 'PARTIAL' : 'UNCOVERED');
                }
            } elseif ($lv->user_id !== null) {
                if ($roleVal === UserRole::FLOOR_INCHARGE->value) {
                    $flCovers = $floorOverrides->get("{$lv->user_id}|{$dStr}", collect());
                    $affectedCount = 1;
                    if ($flCovers->isNotEmpty()) {
                        $replacementSummary = $flCovers->pluck('replacementFloorUser.name')->filter()->unique()->implode(', ');
                        $coverageStatus = 'COVERED';
                    } else {
                        $uncoveredCount = $lv->status === 'APPROVED' ? 1 : 0;
                        $coverageStatus = $lv->status === 'APPROVED' ? 'UNCOVERED' : 'N/A';
                    }
                } elseif (in_array($roleVal, [UserRole::SCHEDULER->value, UserRole::BUILDING_INCHARGE->value], true)) {
                    $stCovers = $staffOverrides->get("{$lv->user_id}|{$dStr}", collect());
                    $affectedCount = 1;
                    if ($stCovers->isNotEmpty()) {
                        $replacementSummary = $stCovers->pluck('replacementUser.name')->filter()->unique()->implode(', ');
                        $coverageStatus = 'COVERED';
                    } else {
                        $uncoveredCount = $lv->status === 'APPROVED' ? 1 : 0;
                        $coverageStatus = $lv->status === 'APPROVED' ? 'UNCOVERED' : 'N/A';
                    }
                }
            }

            $out[] = [
                'leave_id' => $lv->id,
                'date' => $dStr,
                'person_name' => $lv->faculty?->name ?? $lv->user?->name ?? 'Staff',
                'person_code' => $lv->faculty?->faculty_code ?? ($lv->user?->assignedBuilding?->code ?: null),
                'role' => $roleVal,
                'role_label' => $roleLabel,
                'campus_code' => $lv->faculty?->homeCampus?->code ?? $lv->user?->campus?->code ?? '—',
                'leave_type' => $lv->leave_type,
                'leave_scope' => $lv->leave_scope ?: 'FULL_DAY',
                'scope_label' => $lv->scopeLabel(),
                'status' => $lv->status,
                'reason' => $lv->reason,
                'affected_count' => $affectedCount,
                'uncovered_count' => $uncoveredCount,
                'replacement_summary' => $replacementSummary ?: '—',
                'coverage_status' => $coverageStatus,
                'approved_by_name' => $lv->approvedBy?->name,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, PunctualityObjection>  $objections
     * @param  Collection<int, TeacherNotice>  $notices
     * @return list<array<string, mixed>>
     */
    private function buildWeeklySummaryRows(
        Collection $tasks,
        Collection $objections,
        Collection $notices,
        ?int $creditOwnerFacultyId = null,
    ): array {
        $buckets = [];

        foreach ($tasks as $t) {
            $dateStr = $t->schedule_date->toDateString();
            $win = $this->windowService->windowForDate($dateStr);
            $wk = $win['week_start'];
            if (! isset($buckets[$wk])) {
                $buckets[$wk] = [
                    'week_start' => $wk,
                    'week_label' => $win['week_label'],
                    'is_finalized' => $win['is_finalized'],
                    'dates' => [],
                    'tasks' => [],
                    'tasks_count' => 0,
                    'held_count' => 0,
                    'scheduled_minutes' => 0,
                    'credited_minutes' => 0,
                    'eod_count' => 0,
                    'resolutions_count' => 0,
                    'notices_count' => 0,
                ];
            }
            $buckets[$wk]['dates'][$dateStr] = true;
            $buckets[$wk]['tasks'][] = $t;
            $buckets[$wk]['tasks_count']++;
            if ($t->monitoringLog?->status?->value === 'HELD') {
                $buckets[$wk]['held_count']++;
            }
            if ($t->eodTeachingLog !== null) {
                $buckets[$wk]['eod_count']++;
            }
            $buckets[$wk]['credited_minutes'] += CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $creditOwnerFacultyId);
        }

        foreach ($buckets as $wk => $b) {
            $buckets[$wk]['scheduled_minutes'] = EffectiveSegmentResolver::scheduledMinutesForTasks(collect($b['tasks']), $creditOwnerFacultyId);
        }

        foreach ($objections as $o) {
            $wk = $o->week_start_date->toDateString();
            if (isset($buckets[$wk])) {
                $buckets[$wk]['resolutions_count']++;
            }
        }

        foreach ($notices as $n) {
            $wk = $n->week_start_date->toDateString();
            if (isset($buckets[$wk])) {
                $buckets[$wk]['notices_count']++;
            }
        }

        krsort($buckets);

        return array_values(array_map(fn (array $b): array => [
            'week_start' => $b['week_start'],
            'week_label' => $b['week_label'],
            'days_count' => count($b['dates']),
            'tasks_count' => $b['tasks_count'],
            'held_count' => $b['held_count'],
            'eod_count' => $b['eod_count'],
            'scheduled_hours' => round($b['scheduled_minutes'] / 60, 2),
            'credited_hours' => round($b['credited_minutes'] / 60, 2),
            'compliance_pct' => $b['scheduled_minutes'] > 0
                ? round(($b['credited_minutes'] / $b['scheduled_minutes']) * 100, 1)
                : 0.0,
            'resolutions_count' => $b['resolutions_count'],
            'notices_count' => $b['notices_count'],
            'window_status' => $b['is_finalized'] ? 'Finalized' : 'Open Until Monday',
        ], $buckets));
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildEodCoverageRows(Collection $tasks, ?Collection $dailyReportsMap = null, ?Collection $segmentEodsByTask = null): array
    {
        return $tasks
            ->filter(fn (FacultyDprTask $t): bool => $t->task_type === 'OFFLINE_CLASS' || $t->eodTeachingLog !== null)
            ->map(function (FacultyDprTask $t) use ($dailyReportsMap, $segmentEodsByTask): array {
                /** @var EodTeachingLog|null $eod */
                $eod = $t->eodTeachingLog;
                $dateStr = $t->schedule_date->toDateString();
                /** @var TeacherDailyEodReport|null $dayReport */
                $dayReport = $dailyReportsMap?->get("{$t->faculty_id}|{$dateStr}");
                $isLate = (bool) ($eod?->is_late_submission ?? false) || (bool) ($dayReport?->is_late_submission ?? false);
                $lateMins = max((int) ($eod?->late_by_minutes ?? 0), (int) ($dayReport?->late_by_minutes ?? 0));
                $segSubs = (bool) ($t->has_mid_lecture_shift ?? false)
                    ? ($segmentEodsByTask?->get($t->id, collect()) ?? collect())
                    : collect();

                return [
                    'task_id' => $t->id,
                    'date' => $dateStr,
                    'faculty_code' => $t->faculty?->faculty_code,
                    'faculty_name' => $t->faculty?->name,
                    'campus_code' => $t->campus?->code,
                    'batch_display' => $t->batch_display ?? $t->short_class_label ?? '—',
                    'subject' => $t->subject ?? $t->faculty?->subject ?? '—',
                    'task_type' => TaskTypeOption::labelFor($t->task_type),
                    'time_slot' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                    'eod_status' => $eod !== null ? ($eod->eod_status ?: 'COMPLETED') : ($segSubs->isNotEmpty() ? 'COMPLETED' : 'NOT_SUBMITTED'),
                    'topic_name' => $eod?->topic_name,
                    'lecture_no' => $eod?->lecture_no,
                    'test_name' => $eod?->test_name,
                    'remarks' => $eod?->remarks,
                    'daily_remark' => $dayReport?->remarks_by_faculty,
                    'is_late_submission' => $isLate,
                    'late_by_minutes' => $lateMins,
                    'submitted_at' => $eod?->submitted_at?->toIso8601String(),
                    'submitted_at_label' => $eod?->submitted_at
                        ? $eod->submitted_at->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST'
                        : null,
                    'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                    'shift_segments' => EffectiveSegmentResolver::serializeSegmentsForTask($t),
                    'segment_eod_submissions' => $segSubs->map(static fn ($s): array => [
                        'faculty_id' => (int) $s->faculty_id,
                        'faculty_code' => $s->faculty?->faculty_code,
                        'faculty_name' => $s->faculty?->name,
                        'eod_status' => $s->eod_status,
                        'topic_taught' => $s->topic_taught,
                        'remarks' => $s->remarks,
                        'submitted_at' => $s->submitted_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PunctualityObjection>  $objections
     * @param  Collection<int, TeacherNotice>  $notices
     * @return list<array<string, mixed>>
     */
    private function buildGovernanceRows(Collection $objections, Collection $notices): array
    {
        $rows = collect();

        foreach ($objections as $o) {
            $rows->push([
                'record_key' => "res-{$o->id}",
                'kind' => 'RESOLUTION',
                'date' => ($o->task_date ?? $o->week_start_date)->toDateString(),
                'faculty_code' => $o->faculty?->faculty_code,
                'faculty_name' => $o->faculty?->name,
                'category' => $o->resolution_type,
                'severity' => $o->status->value === 'PENDING_AH' ? 'PENDING' : 'RESOLVED',
                'title' => $o->reason_text,
                'status' => $o->status->value,
                'outcome_note' => $o->ah_resolution_note ?? 'Awaiting Admin review',
            ]);
        }

        foreach ($notices as $n) {
            $timeline = $n->timelineSummary();
            $linkedEntry = $n->relationLoaded('penaltyEntries') ? $n->penaltyEntries->sortByDesc('id')->first() : null;
            $faultSuffix = (int) ($n->fault_total_points ?? 0) > 0
                ? " · Fault: {$n->fault_rule_name} (+{$n->fault_total_points} pt · ".($linkedEntry?->status ?? 'LINKED').')'
                : '';
            $statusOutcome = ($n->ah_review_note
                ? "AH Decision: {$n->ah_review_note}"
                : ($n->teacher_reply_text ? "Teacher Reply: {$n->teacher_reply_text}" : "By {$n->issuer?->name} · Email: {$n->email_status} · Push: {$n->push_status}"))
                .$faultSuffix;
            $rows->push([
                'record_key' => "not-{$n->id}",
                'kind' => 'NOTICE',
                'date' => $n->notice_date->toDateString(),
                'faculty_code' => $n->faculty?->faculty_code,
                'faculty_name' => $n->faculty?->name,
                'category' => $n->category,
                'severity' => $n->severity,
                'title' => $n->title,
                'status' => $timeline['final_validity_status'],
                'fault_points' => (int) ($n->fault_total_points ?? 0),
                'fault_status' => $linkedEntry?->status,
                'outcome_note' => $statusOutcome,
            ]);
        }

        return $rows->sortByDesc('date')->values()->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildTaskTypeVisual(Collection $tasks): array
    {
        $totalMinutes = max(1, (int) $tasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t)));

        return $tasks->groupBy(fn (FacultyDprTask $t): string => TaskTypeOption::normalizeCode($t->task_type))
            ->map(function (Collection $group, string $type) use ($totalMinutes): array {
                $minutes = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));

                return [
                    'task_type' => $type,
                    'label' => TaskTypeOption::labelFor($type),
                    'count' => $group->count(),
                    'minutes' => $minutes,
                    'hours' => round($minutes / 60, 2),
                    'pct' => round(($minutes / $totalMinutes) * 100, 1),
                ];
            })
            ->sortByDesc('minutes')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildStatusVisual(Collection $tasks): array
    {
        $total = max(1, $tasks->count());
        $buckets = ['HELD' => 0, 'PENDING' => 0, 'NAHI_HUA' => 0, 'CHHUTTI' => 0, 'CANCELLED' => 0];
        $labels = [
            'HELD' => 'Held',
            'PENDING' => 'Arrival Pending',
            'NAHI_HUA' => 'Not Attended',
            'CHHUTTI' => 'On Leave',
            'CANCELLED' => 'Cancelled',
        ];

        foreach ($tasks as $t) {
            $status = $t->monitoringLog?->status?->value ?? 'PENDING';
            $buckets[$status] = ($buckets[$status] ?? 0) + 1;
        }

        $out = [];
        foreach ($buckets as $key => $count) {
            $out[] = [
                'status' => $key,
                'label' => $labels[$key] ?? $key,
                'count' => $count,
                'pct' => $tasks->isEmpty() ? 0.0 : round(($count / $total) * 100, 1),
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildCampusVisual(Collection $tasks, ?int $creditOwnerFacultyId = null): array
    {
        return $tasks->groupBy('campus_id')
            ->map(function (Collection $group) use ($creditOwnerFacultyId): array {
                $campus = $group->first()?->campus;
                $schedMin = EffectiveSegmentResolver::scheduledMinutesForTasks($group, $creditOwnerFacultyId);
                $credMin = (int) $group->sum(
                    fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $creditOwnerFacultyId)
                );
                $held = $group->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
                $clashes = $group->filter(fn (FacultyDprTask $t): bool => $t->has_fac_clash || $t->has_room_clash || (bool) $t->has_batch_clash)->count();

                return [
                    'campus_code' => $campus?->code ?? 'OTHER',
                    'campus_name' => $campus?->name ?? 'Other Campus',
                    'faculty_count' => $group->pluck('faculty_id')->unique()->count(),
                    'tasks_count' => $group->count(),
                    'held_count' => $held,
                    'scheduled_hours' => round($schedMin / 60, 2),
                    'credit_hours' => round($credMin / 60, 2),
                    'clash_count' => $clashes,
                ];
            })
            ->sortByDesc('scheduled_hours')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildDailyTrendVisual(Collection $tasks, ?int $creditOwnerFacultyId = null): array
    {
        return $tasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString())
            ->map(function (Collection $group, string $dateStr) use ($creditOwnerFacultyId): array {
                $schedMin = EffectiveSegmentResolver::scheduledMinutesForTasks($group, $creditOwnerFacultyId);
                $credMin = (int) $group->sum(
                    fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $creditOwnerFacultyId)
                );
                $held = $group->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
                $eod = $group->filter(fn (FacultyDprTask $t): bool => $t->eodTeachingLog !== null)->count();

                return [
                    'date' => $dateStr,
                    'scheduled_hours' => round($schedMin / 60, 2),
                    'credited_hours' => round($credMin / 60, 2),
                    'tasks_count' => $group->count(),
                    'held_count' => $held,
                    'eod_count' => $eod,
                    'compliance_pct' => $schedMin > 0 ? round(($credMin / $schedMin) * 100, 1) : 0.0,
                ];
            })
            ->sortBy('date')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, PunctualityObjection>  $objections
     * @param  Collection<int, TeacherNotice>  $notices
     * @return list<array<string, mixed>>
     */
    private function buildPeriodRollups(
        Collection $tasks,
        Collection $objections,
        Collection $notices,
        string $granularity,
        ?int $creditOwnerFacultyId = null,
    ): array {
        $buckets = [];

        $initBucket = static function (string $key, string $label): array {
            return [
                'period_key' => $key,
                'period_label' => $label,
                'dates' => [],
                'tasks' => [],
                'tasks_count' => 0,
                'held_count' => 0,
                'eod_count' => 0,
                'scheduled_minutes' => 0,
                'credited_minutes' => 0,
                'resolutions_count' => 0,
                'notices_count' => 0,
            ];
        };

        $keyAndLabel = static function (Carbon $dt) use ($granularity): array {
            if ($granularity === 'YEAR') {
                return [$dt->format('Y'), 'Year '.$dt->format('Y')];
            }

            return [$dt->format('Y-m'), $dt->format('M Y')];
        };

        foreach ($tasks as $t) {
            [$pk, $pl] = $keyAndLabel($t->schedule_date);
            if (! isset($buckets[$pk])) {
                $buckets[$pk] = $initBucket($pk, $pl);
            }
            $buckets[$pk]['dates'][$t->schedule_date->toDateString()] = true;
            $buckets[$pk]['tasks'][] = $t;
            $buckets[$pk]['tasks_count']++;
            if ($t->monitoringLog?->status?->value === 'HELD') {
                $buckets[$pk]['held_count']++;
            }
            if ($t->eodTeachingLog !== null) {
                $buckets[$pk]['eod_count']++;
            }
            $buckets[$pk]['credited_minutes'] += CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $creditOwnerFacultyId);
        }

        foreach ($buckets as $pk => $b) {
            $buckets[$pk]['scheduled_minutes'] = EffectiveSegmentResolver::scheduledMinutesForTasks(collect($b['tasks']), $creditOwnerFacultyId);
        }

        foreach ($objections as $o) {
            $dt = $o->task_date ?? $o->week_start_date;
            [$pk, $pl] = $keyAndLabel($dt);
            if (! isset($buckets[$pk])) {
                $buckets[$pk] = $initBucket($pk, $pl);
            }
            $buckets[$pk]['resolutions_count']++;
        }

        foreach ($notices as $n) {
            [$pk, $pl] = $keyAndLabel($n->notice_date);
            if (! isset($buckets[$pk])) {
                $buckets[$pk] = $initBucket($pk, $pl);
            }
            $buckets[$pk]['notices_count']++;
        }

        krsort($buckets);

        return array_values(array_map(fn (array $b): array => [
            'period_key' => $b['period_key'],
            'period_label' => $b['period_label'],
            'days_count' => count($b['dates']),
            'tasks_count' => $b['tasks_count'],
            'held_count' => $b['held_count'],
            'eod_count' => $b['eod_count'],
            'scheduled_hours' => round($b['scheduled_minutes'] / 60, 2),
            'credited_hours' => round($b['credited_minutes'] / 60, 2),
            'compliance_pct' => $b['scheduled_minutes'] > 0
                ? round(($b['credited_minutes'] / $b['scheduled_minutes']) * 100, 1)
                : 0.0,
            'resolutions_count' => $b['resolutions_count'],
            'notices_count' => $b['notices_count'],
        ], $buckets));
    }

    /**
     * @param  list<array<string, mixed>>  $summaryRows
     * @return list<array<string, mixed>>
     */
    private function buildComplianceBuckets(array $summaryRows): array
    {
        $col = collect($summaryRows);

        return [
            ['bucket' => 'Compliant', 'key' => 'COMPLIANT', 'count' => $col->where('compliance_status', 'COMPLIANT')->count()],
            ['bucket' => 'No Classes Scheduled', 'key' => 'NO_TASKS', 'count' => $col->where('compliance_status', 'NO_TASKS')->count()],
            ['bucket' => 'On Approved Leave', 'key' => 'ON_LEAVE', 'count' => $col->where('compliance_status', 'ON_LEAVE')->count()],
            ['bucket' => 'Clash Flagged', 'key' => 'CLASH', 'count' => $col->where('compliance_status', 'CLASH')->count()],
            ['bucket' => 'HOD / Board Exempt', 'key' => 'EXEMPT', 'count' => $col->where('compliance_status', 'EXEMPT')->count()],
        ];
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildSubjectSummaryRows(Collection $tasks): array
    {
        $totalScheduled = max(1, (int) $tasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t)));

        return $tasks
            ->groupBy(function (FacultyDprTask $t): string {
                $subj = trim((string) ($t->subject ?: $t->faculty?->subject ?: ''));

                return $subj !== '' ? $subj : TaskTypeOption::labelFor($t->task_type);
            })
            ->map(function (Collection $group, string $subject) use ($totalScheduled): array {
                $schedMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
                $credMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t));
                $heldCount = $group->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
                $eodCount = $group->filter(fn (FacultyDprTask $t): bool => $t->eodTeachingLog !== null)->count();
                $offlineCount = $group->where('task_type', 'OFFLINE_CLASS')->count();

                return [
                    'subject' => $subject,
                    'faculty_count' => $group->pluck('faculty_id')->filter()->unique()->count(),
                    'batches_count' => $group->pluck('batch_display')->filter()->unique()->count(),
                    'tasks_count' => $group->count(),
                    'held_count' => $heldCount,
                    'eod_count' => $eodCount,
                    'scheduled_minutes' => $schedMin,
                    'credited_minutes' => $credMin,
                    'scheduled_hours' => round($schedMin / 60, 2),
                    'credited_hours' => round($credMin / 60, 2),
                    'share_pct' => round(($schedMin / $totalScheduled) * 100, 1),
                    'eod_coverage_pct' => $offlineCount > 0 ? round(($eodCount / $offlineCount) * 100, 1) : 0.0,
                    'attainment_pct' => $schedMin > 0 ? round(($credMin / $schedMin) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('scheduled_minutes')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildBatchSummaryRows(Collection $tasks): array
    {
        return $tasks
            ->groupBy(function (FacultyDprTask $t): string {
                $label = trim((string) ($t->batch_display ?: $t->short_class_label ?: ''));

                return $label !== '' ? $label : TaskTypeOption::labelFor($t->task_type);
            })
            ->map(function (Collection $group, string $batch): array {
                $schedMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
                $credMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t));
                $heldCount = $group->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
                $eodCount = $group->filter(fn (FacultyDprTask $t): bool => $t->eodTeachingLog !== null)->count();
                $subjects = $group->pluck('subject')->filter()->unique()->values()->all();
                $campuses = $group->map(fn (FacultyDprTask $t): ?string => $t->campus?->code)->filter()->unique()->values()->all();

                return [
                    'batch_display' => $batch,
                    'campus_codes' => $campuses !== [] ? implode(', ', $campuses) : 'NA',
                    'subjects' => $subjects !== [] ? implode(', ', array_slice($subjects, 0, 5)) : 'General',
                    'faculty_count' => $group->pluck('faculty_id')->filter()->unique()->count(),
                    'tasks_count' => $group->count(),
                    'held_count' => $heldCount,
                    'eod_count' => $eodCount,
                    'scheduled_minutes' => $schedMin,
                    'credited_minutes' => $credMin,
                    'eod_coverage_pct' => $group->count() > 0 ? round(($eodCount / $group->count()) * 100, 1) : 0.0,
                    'attainment_pct' => $schedMin > 0 ? round(($credMin / $schedMin) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('tasks_count')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @param  Collection<int, FacultyDprTask>  $allTasks
     * @return list<array<string, mixed>>
     */
    private function buildRoomUtilizationRows(Collection $tasks, Collection $allTasks, string $dateFrom, string $dateTo): array
    {
        $roomBreakSvc = app(RoomBreakSlotService::class);
        $roomIds = $tasks->pluck('room_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $breaksByRoom = $roomBreakSvc->effectiveBreaksByRoomIds($roomIds, $dateTo);

        $explicitBreaksByRoom = $allTasks
            ->filter(fn (FacultyDprTask $t): bool => in_array($t->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true) && $t->room_id !== null)
            ->groupBy('room_id');

        return $tasks
            ->groupBy(fn (FacultyDprTask $t): string => implode('::', [
                $t->campus?->code ?? 'NA',
                $t->building?->code ?? 'GEN',
                $t->room?->room_no ?? 'COMMON',
            ]))
            ->map(function (Collection $group) use ($breaksByRoom, $explicitBreaksByRoom, $roomBreakSvc): array {
                $first = $group->first();
                $roomId = (int) ($first?->room_id ?? 0);
                $bCode = $first?->building?->code ?? 'GEN';
                $rNo = $first?->room?->room_no ?? 'COMMON';
                $floorLabel = $first?->room?->floor_label
                    ?? RoomFloorResolver::resolve($bCode, $rNo)['floor_label'];

                $roomBreaks = $roomId > 0 ? ($breaksByRoom[$roomId] ?? []) : [];
                $explicitRoomBreaks = $roomId > 0 ? $explicitBreaksByRoom->get($roomId, collect()) : collect();
                $breakWindows = array_map(
                    static fn (array $b): string => "{$b['label']} ({$b['window']})",
                    $roomBreaks,
                );
                foreach ($explicitRoomBreaks as $eb) {
                    $w = substr((string) $eb->start_time, 0, 5).'–'.substr((string) $eb->end_time, 0, 5);
                    $breakWindows[] = ($eb->batch_display ?: TaskTypeOption::labelFor($eb->task_type))." ({$w})";
                }
                $breakWindows = array_values(array_unique($breakWindows));
                $breakMinutes = (int) array_sum(array_column($roomBreaks, 'duration_minutes'));

                $breakOverlapCount = 0;
                if ($roomBreaks !== []) {
                    foreach ($group as $t) {
                        $ts = $roomBreakSvc->toMinutes((string) $t->start_time);
                        $te = $roomBreakSvc->toMinutes((string) $t->end_time);
                        foreach ($roomBreaks as $b) {
                            $bs = $roomBreakSvc->toMinutes((string) $b['start_time']);
                            $be = $roomBreakSvc->toMinutes((string) $b['end_time']);
                            if ($ts < $be && $te > $bs) {
                                $breakOverlapCount++;
                                break;
                            }
                        }
                    }
                }

                $schedMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
                $credMin = (int) $group->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t));
                $held = $group->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
                $notHeld = $group->filter(fn (FacultyDprTask $t): bool => in_array($t->monitoringLog?->status?->value, ['NAHI_HUA', 'CHHUTTI'], true))->count();
                $subCount = $group->filter(fn (FacultyDprTask $t): bool => (bool) ($t->monitoringLog?->substitute_faculty_id))->count();

                return [
                    'room_id' => $roomId > 0 ? $roomId : null,
                    'campus_code' => $first?->campus?->code ?? 'NA',
                    'building_code' => $bCode,
                    'floor_label' => $floorLabel,
                    'room_no' => $rNo,
                    'configured_breaks' => $breakWindows !== [] ? implode(' · ', $breakWindows) : null,
                    'break_slots_count' => count($roomBreaks) + $explicitRoomBreaks->count(),
                    'break_minutes_per_day' => $breakMinutes,
                    'break_overlap_count' => $breakOverlapCount,
                    'faculty_count' => $group->pluck('faculty_id')->filter()->unique()->count(),
                    'tasks_count' => $group->count(),
                    'held_count' => $held,
                    'not_held_count' => $notHeld,
                    'substitute_count' => $subCount,
                    'scheduled_minutes' => $schedMin,
                    'credited_minutes' => $credMin,
                    'utilization_pct' => $schedMin > 0 ? round(($credMin / $schedMin) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('tasks_count')
            ->values()
            ->all();
    }

    /**
     * Build deep-down room-by-room break & session drilldown report across Campus -> Building -> Floor -> Room.
     *
     * @param  Collection<int, FacultyDprTask>  $reportableTasks
     * @param  Collection<int, FacultyDprTask>  $allTasks
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    private function buildRoomBreaksDeepDownReport(
        Collection $reportableTasks,
        Collection $allTasks,
        int|array|null $campusId,
        string $dateFrom,
        string $dateTo,
    ): array {
        $roomBreakSvc = app(RoomBreakSlotService::class);
        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }
        $tasksByRoomId = $reportableTasks->whereNotNull('room_id')->groupBy('room_id');
        $explicitBreaksByRoomId = $allTasks
            ->filter(fn (FacultyDprTask $t): bool => in_array($t->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true) && $t->room_id !== null)
            ->groupBy('room_id');

        $candidateRoomIds = $tasksByRoomId->keys()
            ->concat($explicitBreaksByRoomId->keys())
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $configuredRoomIds = \Illuminate\Support\Facades\Schema::hasTable('room_break_slots')
            ? \App\Models\RoomBreakSlot::query()
                ->where('is_active', true)
                ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
                ->pluck('room_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all()
            : [];

        $allRoomIds = array_values(array_unique([...$candidateRoomIds, ...$configuredRoomIds]));
        if ($allRoomIds === []) {
            return [
                'summary' => [
                    'rooms_total' => 0,
                    'rooms_with_breaks' => 0,
                    'total_break_slots' => 0,
                    'total_break_overlaps' => 0,
                ],
                'rooms' => [],
            ];
        }

        $rooms = \App\Models\Room::query()
            ->with(['campus:id,code', 'building:id,code,name'])
            ->whereIn('id', $allRoomIds)
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderBy('campus_id')
            ->orderBy('building_id')
            ->orderBy('room_no')
            ->get();

        $breaksMap = $roomBreakSvc->effectiveBreaksByRoomIds($rooms->pluck('id')->all(), $dateTo);

        $roomEntries = [];
        $roomsWithBreaks = 0;
        $totalBreakSlots = 0;
        $totalOverlaps = 0;

        foreach ($rooms as $room) {
            $bCode = $room->building?->code ?? 'GEN';
            $floorLabel = $room->floor_label
                ?? RoomFloorResolver::resolve($bCode, $room->room_no)['floor_label'];

            $configuredBreaks = $breaksMap[$room->id] ?? [];
            $slotBreaks = $explicitBreaksByRoomId->get($room->id, collect())->map(fn (FacultyDprTask $bt): array => [
                'id' => $bt->id,
                'schedule_date' => $bt->schedule_date->toDateString(),
                'scope' => 'DATE_SLOT',
                'break_kind' => $bt->task_type,
                'label' => $bt->batch_display ?: TaskTypeOption::labelFor($bt->task_type),
                'start_time' => substr((string) $bt->start_time, 0, 5),
                'end_time' => substr((string) $bt->end_time, 0, 5),
                'window' => substr((string) $bt->start_time, 0, 5).'–'.substr((string) $bt->end_time, 0, 5),
                'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($bt),
            ])->values()->all();

            $combinedBreaks = array_values(array_merge($configuredBreaks, $slotBreaks));
            if ($combinedBreaks !== []) {
                $roomsWithBreaks++;
            }
            $totalBreakSlots += count($combinedBreaks);

            $rTasks = $tasksByRoomId->get($room->id, collect())->sortBy(
                fn (FacultyDprTask $t): string => $t->schedule_date->toDateString().' '.substr((string) $t->start_time, 0, 5)
            )->values();

            $held = 0;
            $notHeld = 0;
            $late = 0;
            $overlapsHere = 0;
            $sessions = [];

            foreach ($rTasks as $t) {
                $log = $t->monitoringLog;
                $statusVal = $log?->status?->value ?? 'PENDING';
                if ($statusVal === 'HELD') {
                    $held++;
                } elseif (in_array($statusVal, ['NAHI_HUA', 'CHHUTTI'], true)) {
                    $notHeld++;
                }
                if ($log !== null && $statusVal === 'HELD' && ! $log->teacher_arrived_on_time) {
                    $late++;
                }

                $ts = $roomBreakSvc->toMinutes((string) $t->start_time);
                $te = $roomBreakSvc->toMinutes((string) $t->end_time);
                $overlapLabels = [];
                foreach ($combinedBreaks as $brk) {
                    $bs = $roomBreakSvc->toMinutes((string) $brk['start_time']);
                    $be = $roomBreakSvc->toMinutes((string) $brk['end_time']);
                    if ($ts < $be && $te > $bs) {
                        $overlapLabels[] = "{$brk['label']} ({$brk['window']})";
                    }
                }
                if ($overlapLabels !== []) {
                    $overlapsHere++;
                }

                if (count($sessions) < 60) {
                    $sessions[] = [
                        'task_id' => $t->id,
                        'date' => $t->schedule_date->toDateString(),
                        'time' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                        'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                        'faculty_code' => $t->faculty?->faculty_code,
                        'faculty_name' => $t->faculty?->name,
                        'batch_display' => $t->batch_display ?: ($t->short_class_label ?: '—'),
                        'task_label' => TaskTypeOption::labelFor($t->task_type),
                        'status' => $statusVal,
                        'actual_in' => $log?->effectiveTeacherInTime((string) $t->start_time),
                        'actual_out' => $log?->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null,
                        'break_overlap' => $overlapLabels !== [],
                        'break_overlap_details' => $overlapLabels !== [] ? implode(', ', array_unique($overlapLabels)) : null,
                    ];
                }
            }

            $totalOverlaps += $overlapsHere;
            $schedMin = (int) $rTasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
            $credMin = (int) $rTasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t));

            $roomEntries[] = [
                'room_id' => $room->id,
                'campus_code' => $room->campus?->code ?? 'NA',
                'building_code' => $bCode,
                'building_name' => $room->building?->name ?? $bCode,
                'floor_label' => $floorLabel,
                'room_no' => $room->room_no,
                'room_type' => $room->room_type,
                'break_slots_count' => count($combinedBreaks),
                'break_minutes_per_day' => (int) array_sum(array_column($configuredBreaks, 'duration_minutes')),
                'break_slots' => $combinedBreaks,
                'tasks_count' => $rTasks->count(),
                'held_count' => $held,
                'not_held_count' => $notHeld,
                'late_count' => $late,
                'break_overlap_count' => $overlapsHere,
                'scheduled_minutes' => $schedMin,
                'credited_minutes' => $credMin,
                'utilization_pct' => $schedMin > 0 ? round(($credMin / $schedMin) * 100, 1) : 0.0,
                'sessions' => $sessions,
            ];
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'summary' => [
                'rooms_total' => count($roomEntries),
                'rooms_with_breaks' => $roomsWithBreaks,
                'total_break_slots' => $totalBreakSlots,
                'total_break_overlaps' => $totalOverlaps,
            ],
            'rooms' => $roomEntries,
        ];
    }

    /**
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function buildPunctualityAndProxyRows(Collection $tasks): array
    {
        return $tasks->map(function (FacultyDprTask $t): array {
            $log = $t->monitoringLog;
            $schedStart = substr((string) $t->start_time, 0, 5);
            $schedEnd = substr((string) $t->end_time, 0, 5);
            $actualIn = $log?->effectiveTeacherInTime((string) $t->start_time);
            $actualOut = $log?->actual_out_time ? substr((string) $log->actual_out_time, 0, 5) : null;

            $toMin = static function (?string $hhmm): ?int {
                if ($hhmm === null || ! str_contains($hhmm, ':')) {
                    return null;
                }
                [$h, $m] = array_map('intval', explode(':', $hhmm));

                return $h * 60 + $m;
            };

            $sIn = $toMin($schedStart);
            $aIn = $toMin($actualIn);
            $sOut = $toMin($schedEnd);
            $aOut = $toMin($actualOut);

            $isHeld = $log?->status === MonitoringStatus::HELD;
            $lateMinutes = (! $isHeld || $log?->teacher_arrived_on_time)
                ? 0
                : (($sIn !== null && $aIn !== null && $aIn > $sIn) ? ($aIn - $sIn) : 0);
            $earlyExitMinutes = ($isHeld && $sOut !== null && $aOut !== null && $aOut < $sOut) ? ($sOut - $aOut) : 0;

            return [
                'task_id' => $t->id,
                'date' => $t->schedule_date->toDateString(),
                'faculty_code' => $t->faculty?->faculty_code,
                'faculty_name' => $t->faculty?->name,
                'campus_code' => $t->campus?->code,
                'room_no' => $t->room?->room_no ?? 'COMMON',
                'batch_display' => $t->batch_display ?: ($t->short_class_label ?: TaskTypeOption::labelFor($t->task_type)),
                'scheduled_slot' => "{$schedStart}–{$schedEnd}",
                'actual_in' => $actualIn,
                'actual_out' => $actualOut,
                'status' => $log?->status?->value ?? 'PENDING',
                'late_minutes' => $lateMinutes,
                'early_exit_minutes' => $earlyExitMinutes,
                'scheduled_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                'credited_minutes' => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t),
                'is_substitute' => $log?->substitute_faculty_id !== null,
                'substitute_faculty_code' => $log?->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $log?->substituteFaculty?->name,
                'missed_before_next_class' => (bool) ($log?->missed_before_next_class ?? false),
            ];
        })->values()->all();
    }

    /**
     * Build Batch x Subject Planned vs Taken Lectures reconciliation matched directly against DPR status & EOD entries.
     *
     * @param  Collection<int, FacultyDprTask>  $reportableTasks
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    private function buildBatchPlannedVsTakenReport(
        Collection $reportableTasks,
        int|array|null $campusId,
        string $dateFrom,
        string $dateTo,
        string $effectiveScope,
    ): array {
        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }
        $lectureTasks = $reportableTasks
            ->where('task_type', 'OFFLINE_CLASS')
            ->values();

        $dspPlansByKey = [];
        $hasDspTables = Schema::hasTable('dsp_plans') && Schema::hasTable('dsp_lectures');
        $activeDspPlans = collect();

        if ($hasDspTables) {
            $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
            $activeDspPlans = DspPlan::query()
                ->with(['campus:id,code,name', 'lectures'])
                ->where('status', 'ACTIVE')
                ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
                ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
                ->orderByDesc('id')
                ->get();

            foreach ($activeDspPlans as $plan) {
                $normBatch = DspTrackingEngineService::normalizeBatchKey((string) $plan->batch_display);
                $k = implode('|', [
                    (int) $plan->campus_id,
                    $normBatch,
                    strtolower(trim((string) $plan->subject)),
                ]);
                if (! isset($dspPlansByKey[$k])) {
                    $dspPlansByKey[$k] = $plan;
                }
            }
        }

        $matchDspPlan = static function (int $cId, string $batch, string $subject) use ($dspPlansByKey, $activeDspPlans): ?DspPlan {
            $normBatch = DspTrackingEngineService::normalizeBatchKey($batch);
            $exactKey = implode('|', [$cId, $normBatch, strtolower(trim($subject))]);
            if (isset($dspPlansByKey[$exactKey])) {
                return $dspPlansByKey[$exactKey];
            }
            if ($normBatch === '') {
                return null;
            }
            foreach ($activeDspPlans as $plan) {
                if ((int) $plan->campus_id !== $cId) {
                    continue;
                }
                if (DspTrackingEngineService::normalizeBatchKey((string) $plan->batch_display) !== $normBatch) {
                    continue;
                }
                if (DspTrackingEngineService::subjectsMatch($subject, (string) $plan->subject)) {
                    return $plan;
                }
            }

            return null;
        };

        /** @var array<string, array{campus_id: int, campus_code: string, batch_display: string, subject: string, tasks: list<FacultyDprTask>, dsp_plan: ?DspPlan}> $groups */
        $groups = [];

        foreach ($lectureTasks as $t) {
            $batch = trim((string) ($t->batch_display ?: $t->short_class_label ?: 'Unassigned Batch'));
            $subject = trim((string) ($t->subject ?: $t->faculty?->subject ?: 'General'));
            $cId = (int) ($t->campus_id ?? 0);
            $matchedPlan = $matchDspPlan($cId, $batch, $subject);
            $k = implode('|', [$cId, DspTrackingEngineService::normalizeBatchKey($batch) ?: strtolower($batch), strtolower($subject)]);

            if (! isset($groups[$k])) {
                $groups[$k] = [
                    'campus_id' => $cId,
                    'campus_code' => $t->campus?->code ?? 'NA',
                    'batch_display' => $batch,
                    'subject' => $subject,
                    'tasks' => [],
                    'dsp_plan' => $matchedPlan,
                ];
            }
            $groups[$k]['tasks'][] = $t;
        }

        if ($effectiveScope === 'ALL' && $hasDspTables) {
            foreach ($activeDspPlans as $plan) {
                $hasInRange = $plan->lectures->contains(function ($lec) use ($dateFrom, $dateTo): bool {
                    $pd = $lec->planned_date?->toDateString();

                    return $pd !== null && $pd >= $dateFrom && $pd <= $dateTo;
                });
                if (! $hasInRange) {
                    continue;
                }
                $batch = trim((string) $plan->batch_display);
                $subject = trim((string) $plan->subject);
                $cId = (int) $plan->campus_id;
                $alreadyMatched = false;
                foreach ($groups as $existingGroup) {
                    if ($existingGroup['dsp_plan'] !== null && (int) $existingGroup['dsp_plan']->id === (int) $plan->id) {
                        $alreadyMatched = true;
                        break;
                    }
                }
                if ($alreadyMatched) {
                    continue;
                }
                $k = implode('|', [$cId, DspTrackingEngineService::normalizeBatchKey($batch) ?: strtolower($batch), strtolower($subject)]);
                if (! isset($groups[$k])) {
                    $groups[$k] = [
                        'campus_id' => $cId,
                        'campus_code' => $plan->campus?->code ?? 'NA',
                        'batch_display' => $batch,
                        'subject' => $subject,
                        'tasks' => [],
                        'dsp_plan' => $plan,
                    ];
                }
            }
        }

        $matchedPlanIds = [];
        foreach ($groups as $g) {
            if ($g['dsp_plan'] !== null) {
                $matchedPlanIds[] = (int) $g['dsp_plan']->id;
            }
        }
        $dspCompletedMaxByPlan = [];
        if ($matchedPlanIds !== [] && Schema::hasTable('eod_teaching_logs') && Schema::hasColumn('eod_teaching_logs', 'dsp_plan_id')) {
            $dspCompletedMaxByPlan = EodTeachingLog::query()
                ->selectRaw('dsp_plan_id, MAX(dsp_completed_lecture_no) as max_lec')
                ->whereIn('dsp_plan_id', array_values(array_unique($matchedPlanIds)))
                ->where('eod_status', 'COMPLETED')
                ->groupBy('dsp_plan_id')
                ->pluck('max_lec', 'dsp_plan_id')
                ->map(static fn ($v): int => (int) ($v ?? 0))
                ->all();
        }

        $rows = [];
        $batchesAgg = [];

        foreach ($groups as $g) {
            $gTasks = collect($g['tasks'])->sortBy(static fn (FacultyDprTask $t): string => $t->schedule_date->toDateString().' '.$t->start_time)->values();
            $plan = $g['dsp_plan'];

            $ocsScheduled = $gTasks->count();
            $dspTotal = (int) ($plan?->total_lectures ?? 0);
            $dspPlannedInRange = 0;
            $dspTargetLectureNo = 0;
            if ($plan !== null) {
                foreach ($plan->lectures as $lec) {
                    $pd = $lec->planned_date?->toDateString();
                    if ($pd === null) {
                        continue;
                    }
                    if ($pd >= $dateFrom && $pd <= $dateTo) {
                        $dspPlannedInRange++;
                    }
                    if ($pd <= $dateTo) {
                        $dspTargetLectureNo = max($dspTargetLectureNo, (int) $lec->lecture_no);
                    }
                }
            }

            $plannedLectures = $dspPlannedInRange > 0 ? $dspPlannedInRange : $ocsScheduled;
            $plannedSource = $dspPlannedInRange > 0 ? 'DSP' : 'OCS';

            $heldCount = 0;
            $heldRegularCount = 0;
            $heldSubstituteCount = 0;
            $notHeldCount = 0;
            $leaveCount = 0;
            $pendingCount = 0;

            $eodCompleted = 0;
            $eodInProcess = 0;
            $eodNotCompleted = 0;
            $eodNotSubmitted = 0;
            $heldWithoutEod = 0;
            $eodWithoutHeld = 0;

            $entries = [];
            foreach ($gTasks as $t) {
                $statusVal = $t->monitoringLog?->status?->value ?? 'PENDING';
                $subCode = $t->monitoringLog?->substituteFaculty?->faculty_code ?? $t->substituteFaculty?->faculty_code;
                $isSub = ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id) !== null
                    && (int) ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id) !== (int) $t->faculty_id;

                if ($statusVal === 'HELD') {
                    $heldCount++;
                    if ($isSub) {
                        $heldSubstituteCount++;
                    } else {
                        $heldRegularCount++;
                    }
                } elseif ($statusVal === 'NAHI_HUA') {
                    $notHeldCount++;
                } elseif ($statusVal === 'CHHUTTI') {
                    $leaveCount++;
                } else {
                    $pendingCount++;
                }

                $eod = $t->eodTeachingLog;
                $eodStatus = $eod !== null ? strtoupper((string) ($eod->eod_status ?: 'COMPLETED')) : 'NOT_SUBMITTED';
                if ($eodStatus === 'COMPLETED' || $eodStatus === 'SUBMITTED') {
                    $eodCompleted++;
                } elseif ($eodStatus === 'IN_PROCESS') {
                    $eodInProcess++;
                } elseif ($eodStatus === 'NOT_COMPLETED') {
                    $eodNotCompleted++;
                } else {
                    $eodNotSubmitted++;
                }

                $mismatchFlag = null;
                if ($statusVal === 'HELD' && ! in_array($eodStatus, ['COMPLETED', 'SUBMITTED'], true)) {
                    $heldWithoutEod++;
                    $mismatchFlag = 'HELD_NO_EOD';
                } elseif (in_array($eodStatus, ['COMPLETED', 'SUBMITTED'], true) && in_array($statusVal, ['NAHI_HUA', 'CHHUTTI'], true)) {
                    $eodWithoutHeld++;
                    $mismatchFlag = 'EOD_NOT_HELD';
                }

                if (count($entries) < 150) {
                    $entries[] = [
                        'task_id' => $t->id,
                        'date' => $t->schedule_date->toDateString(),
                        'time_slot' => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5),
                        'room_no' => $t->room?->room_no ?? 'COMMON',
                        'faculty_code' => $t->faculty?->faculty_code,
                        'faculty_name' => $t->faculty?->name,
                        'substitute_faculty_code' => $subCode,
                        'dpr_status' => $statusVal,
                        'eod_status' => $eodStatus,
                        'topic_name' => $eod?->topic_name,
                        'lecture_no' => $eod?->lecture_no,
                        'mismatch_flag' => $mismatchFlag,
                    ];
                }
            }

            $statusSum = $heldCount + $notHeldCount + $leaveCount + $pendingCount;
            $statusMismatchCount = $heldWithoutEod + $eodWithoutHeld;
            $takenPct = $plannedLectures > 0 ? round(($heldCount / $plannedLectures) * 100, 1) : 0.0;
            $variance = $heldCount - $plannedLectures;

            $row = [
                'group_key' => implode('|', [$g['campus_code'], $g['batch_display'], $g['subject']]),
                'campus_id' => $g['campus_id'],
                'campus_code' => $g['campus_code'],
                'batch_display' => $g['batch_display'],
                'subject' => $g['subject'],
                'planned_source' => $plannedSource,
                'dsp_plan_id' => $plan?->id,
                'dsp_title' => $plan?->title,
                'dsp_total_lectures' => $dspTotal,
                'dsp_planned_in_range' => $dspPlannedInRange,
                'dsp_target_lecture_no' => $dspTargetLectureNo,
                'dsp_completed_lecture_no' => $plan !== null ? ($dspCompletedMaxByPlan[$plan->id] ?? 0) : 0,
                'ocs_scheduled_lectures' => $ocsScheduled,
                'planned_lectures' => $plannedLectures,
                'dpr_held_count' => $heldCount,
                'held_regular_count' => $heldRegularCount,
                'held_substitute_count' => $heldSubstituteCount,
                'dpr_not_held_count' => $notHeldCount,
                'dpr_leave_count' => $leaveCount,
                'dpr_pending_count' => $pendingCount,
                'dpr_status_sum' => $statusSum,
                'dpr_reconciled' => $statusSum === $ocsScheduled,
                'eod_completed_count' => $eodCompleted,
                'eod_in_process_count' => $eodInProcess,
                'eod_not_completed_count' => $eodNotCompleted,
                'eod_not_submitted_count' => $eodNotSubmitted,
                'held_without_eod_count' => $heldWithoutEod,
                'eod_without_held_count' => $eodWithoutHeld,
                'status_mismatch_count' => $statusMismatchCount,
                'variance_lectures' => $variance,
                'taken_pct' => $takenPct,
                'lecture_entries' => $entries,
            ];
            $rows[] = $row;

            $bKey = $g['batch_display'];
            if (! isset($batchesAgg[$bKey])) {
                $batchesAgg[$bKey] = [
                    'batch_display' => $bKey,
                    'campus_codes' => [],
                    'subjects_count' => 0,
                    'planned_lectures' => 0,
                    'ocs_scheduled_lectures' => 0,
                    'dpr_held_count' => 0,
                    'dpr_not_held_count' => 0,
                    'dpr_leave_count' => 0,
                    'dpr_pending_count' => 0,
                    'eod_completed_count' => 0,
                    'status_mismatch_count' => 0,
                ];
            }
            $batchesAgg[$bKey]['campus_codes'][$g['campus_code']] = true;
            $batchesAgg[$bKey]['subjects_count']++;
            $batchesAgg[$bKey]['planned_lectures'] += $plannedLectures;
            $batchesAgg[$bKey]['ocs_scheduled_lectures'] += $ocsScheduled;
            $batchesAgg[$bKey]['dpr_held_count'] += $heldCount;
            $batchesAgg[$bKey]['dpr_not_held_count'] += $notHeldCount;
            $batchesAgg[$bKey]['dpr_leave_count'] += $leaveCount;
            $batchesAgg[$bKey]['dpr_pending_count'] += $pendingCount;
            $batchesAgg[$bKey]['eod_completed_count'] += $eodCompleted;
            $batchesAgg[$bKey]['status_mismatch_count'] += $statusMismatchCount;
        }

        usort($rows, static function (array $a, array $b): int {
            $cmp = strcasecmp((string) $a['batch_display'], (string) $b['batch_display']);

            return $cmp !== 0 ? $cmp : strcasecmp((string) $a['subject'], (string) $b['subject']);
        });

        $batchesList = array_keys($batchesAgg);
        sort($batchesList, SORT_NATURAL | SORT_FLAG_CASE);

        $batchesSummary = array_values(array_map(static function (array $b): array {
            $planned = (int) $b['planned_lectures'];
            $held = (int) $b['dpr_held_count'];

            return [
                'batch_display' => $b['batch_display'],
                'campus_codes' => implode(', ', array_keys($b['campus_codes'])),
                'subjects_count' => $b['subjects_count'],
                'planned_lectures' => $planned,
                'ocs_scheduled_lectures' => $b['ocs_scheduled_lectures'],
                'dpr_held_count' => $held,
                'dpr_not_held_count' => $b['dpr_not_held_count'],
                'dpr_leave_count' => $b['dpr_leave_count'],
                'dpr_pending_count' => $b['dpr_pending_count'],
                'eod_completed_count' => $b['eod_completed_count'],
                'status_mismatch_count' => $b['status_mismatch_count'],
                'variance_lectures' => $held - $planned,
                'taken_pct' => $planned > 0 ? round(($held / $planned) * 100, 1) : 0.0,
            ];
        }, $batchesAgg));
        usort($batchesSummary, static fn (array $a, array $b): int => strcasecmp((string) $a['batch_display'], (string) $b['batch_display']));

        $totPlanned = array_sum(array_column($rows, 'planned_lectures'));
        $totOcs = array_sum(array_column($rows, 'ocs_scheduled_lectures'));
        $totHeld = array_sum(array_column($rows, 'dpr_held_count'));

        return [
            'summary' => [
                'batches_count' => count($batchesList),
                'rows_count' => count($rows),
                'planned_lectures' => $totPlanned,
                'ocs_scheduled_lectures' => $totOcs,
                'dpr_held_count' => $totHeld,
                'dpr_not_held_count' => array_sum(array_column($rows, 'dpr_not_held_count')),
                'dpr_leave_count' => array_sum(array_column($rows, 'dpr_leave_count')),
                'dpr_pending_count' => array_sum(array_column($rows, 'dpr_pending_count')),
                'eod_completed_count' => array_sum(array_column($rows, 'eod_completed_count')),
                'status_mismatch_count' => array_sum(array_column($rows, 'status_mismatch_count')),
                'taken_pct' => $totPlanned > 0 ? round(($totHeld / $totPlanned) * 100, 1) : 0.0,
                'all_reconciled' => ! in_array(false, array_column($rows, 'dpr_reconciled'), true),
                'batches_list' => $batchesList,
            ],
            'batches_summary' => $batchesSummary,
            'rows' => $rows,
        ];
    }

    /**
     * Build Daily Faculty DPR/EOD Compliance report classifying each faculty per day into:
     * ON_TIME_FILLED, LATE_FILLED, PARTIAL (some entries filled only), NOT_FILLED, or ON_LEAVE.
     *
     * @param  Collection<int, FacultyDprTask>  $reportableTasks
     * @param  Collection<int, Faculty>  $faculties
     * @param  Collection<int, FacultyLeave>  $approvedLeaves
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    private function buildDailyDprComplianceReport(
        Collection $reportableTasks,
        Collection $faculties,
        Collection $approvedLeaves,
        string $dateFrom,
        string $dateTo,
        string $effectiveScope,
        ?int $focusFacultyId,
        int|array|null $campusId = null,
        ?Collection $segmentEodsByTask = null,
        ?Collection $preloadedDailyReports = null,
        ?array $preloadedReportFacIds = null,
    ): array {
        $calService = app(AcademicCalendarService::class);
        $holidayWeightsMap = $calService->holidayWeightsMap($dateFrom, $dateTo, $campusId, false);
        $campusHolidayMaps = [];
        if ($campusId === null || is_array($campusId)) {
            foreach ($reportableTasks->pluck('campus_id')->filter()->unique() as $cid) {
                $campusHolidayMaps[(int) $cid] = $calService->holidayWeightsMap($dateFrom, $dateTo, (int) $cid, false);
            }
        }
        $policy = Schema::hasTable('operational_policies') ? OperationalPolicy::forDate($dateTo) : null;
        $rawCutoff = ($policy !== null && Schema::hasColumn('operational_policies', 'eod_on_time_cutoff'))
            ? (string) ($policy->eod_on_time_cutoff ?? '23:59')
            : '23:59';
        $cutoffTime = preg_match('/^\d{2}:\d{2}$/', $rawCutoff) === 1 ? $rawCutoff : '23:59';
        $deadlineMode = ($policy !== null && Schema::hasColumn('operational_policies', 'eod_deadline_mode'))
            ? strtoupper(trim((string) ($policy->eod_deadline_mode ?: 'FIXED_CUTOFF')))
            : 'FIXED_CUTOFF';
        $graceMinutes = ($policy !== null && Schema::hasColumn('operational_policies', 'eod_after_last_class_minutes'))
            ? max(5, min(720, (int) ($policy->eod_after_last_class_minutes ?? 60)))
            : 60;
        $cutoffLabel = $deadlineMode === 'AFTER_LAST_CLASS'
            ? "{$graceMinutes}m after last class ends"
            : Carbon::createFromFormat('H:i', $cutoffTime, 'Asia/Kolkata')->format('h:i A').' IST';

        $leavesByFacDate = [];
        $fullDayLeaveByFacDate = [];
        foreach ($approvedLeaves as $lv) {
            if ($lv->faculty_id === null) {
                continue;
            }
            $k = "{$lv->faculty_id}|{$lv->leave_date->toDateString()}";
            $leavesByFacDate[$k][] = $lv;
            if ($lv->dayWeight() >= 1.0) {
                $fullDayLeaveByFacDate[$k] = $lv;
            }
        }

        /** @var array<string, array{date: string, faculty_id: int, tasks: list<FacultyDprTask>, campus_code: ?string}> $buckets */
        $buckets = [];
        $neededFacIds = [];

        foreach ($reportableTasks as $t) {
            $dStr = $t->schedule_date->toDateString();
            $tCampusId = (int) ($t->campus_id ?? 0);
            $effectiveHolidayWeight = ($campusId === null || is_array($campusId)) && $tCampusId > 0
                ? ($campusHolidayMaps[$tCampusId][$dStr] ?? ($holidayWeightsMap[$dStr] ?? 0.0))
                : ($holidayWeightsMap[$dStr] ?? 0.0);
            if ($effectiveHolidayWeight >= 1.0) {
                // Skip full-day declared institute/wing holidays so faculty are never flagged missing DPR on a holiday.
                continue;
            }

            if ((bool) ($t->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::hasSchema()) {
                $seenSegFacs = [];
                foreach (EffectiveSegmentResolver::activeSegmentsForTask($t) as $seg) {
                    $segFacId = (int) ($seg['assigned_faculty_id'] ?? 0);
                    if ($segFacId <= 0 || isset($seenSegFacs[$segFacId])) {
                        continue;
                    }
                    if (in_array($seg['segment_kind'], [
                        \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                        \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                    ], true)) {
                        continue;
                    }
                    if ($effectiveScope === 'INDIVIDUAL' && $focusFacultyId !== null && $segFacId !== $focusFacultyId) {
                        continue;
                    }
                    $seenSegFacs[$segFacId] = true;
                    $neededFacIds[$segFacId] = true;
                    $sk = "{$dStr}|{$segFacId}";
                    if (! isset($buckets[$sk])) {
                        $buckets[$sk] = [
                            'date' => $dStr,
                            'faculty_id' => $segFacId,
                            'tasks' => [],
                            'campus_code' => $t->campus?->code,
                        ];
                    }
                    $buckets[$sk]['tasks'][] = $t;
                }
                continue;
            }

            $ownerId = (int) ($t->faculty_id ?? 0);
            $subId = (int) ($t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id ?? 0);

            $ownerOnLeave = false;
            if ($ownerId > 0 && isset($leavesByFacDate["{$ownerId}|{$dStr}"])) {
                foreach ($leavesByFacDate["{$ownerId}|{$dStr}"] as $candLeave) {
                    if ($candLeave->overlapsTimeWindow((string) $t->start_time, (string) $t->end_time)) {
                        $ownerOnLeave = true;
                        break;
                    }
                }
            }

            if ($ownerOnLeave && $subId > 0 && $subId !== $ownerId) {
                $effectiveFacId = $subId;
            } elseif ($ownerOnLeave) {
                // Unsubstituted leave task: do not penalize faculty EOD compliance for an approved leave slot.
                continue;
            } else {
                $effectiveFacId = $ownerId;
            }

            if ($effectiveFacId <= 0) {
                continue;
            }
            if ($effectiveScope === 'INDIVIDUAL' && $focusFacultyId !== null && $effectiveFacId !== $focusFacultyId) {
                continue;
            }

            $neededFacIds[$effectiveFacId] = true;
            $k = "{$dStr}|{$effectiveFacId}";
            if (! isset($buckets[$k])) {
                $buckets[$k] = [
                    'date' => $dStr,
                    'faculty_id' => $effectiveFacId,
                    'tasks' => [],
                    'campus_code' => $t->campus?->code,
                ];
            }
            $buckets[$k]['tasks'][] = $t;
        }

        $scopedFacultyIds = $faculties->keys()->map(static fn ($id): int => (int) $id)->all();
        foreach ($fullDayLeaveByFacDate as $facDateKey => $lv) {
            [$facIdStr, $dStr] = explode('|', $facDateKey);
            $fId = (int) $facIdStr;
            if ($effectiveScope === 'INDIVIDUAL' && $focusFacultyId !== null && $fId !== $focusFacultyId) {
                continue;
            }
            if ($scopedFacultyIds !== [] && ! in_array($fId, $scopedFacultyIds, true)) {
                continue;
            }
            $k = "{$dStr}|{$fId}";
            if (! isset($buckets[$k])) {
                $neededFacIds[$fId] = true;
                $buckets[$k] = [
                    'date' => $dStr,
                    'faculty_id' => $fId,
                    'tasks' => [],
                    'campus_code' => $lv->faculty?->homeCampus?->code,
                ];
            }
        }

        $missingFacIds = array_values(array_diff(array_keys($neededFacIds), $scopedFacultyIds));
        $extraFaculties = $missingFacIds !== []
            ? Faculty::query()->with('homeCampus')->whereIn('id', $missingFacIds)->get()->keyBy('id')
            : collect();

        $dailyReportsByFacDate = [];
        $missingReportFacIds = [];
        if ($preloadedDailyReports !== null) {
            foreach ($preloadedDailyReports as $rep) {
                $dailyReportsByFacDate["{$rep->schedule_date->toDateString()}|{$rep->faculty_id}"] = $rep;
            }
            $queriedIds = $preloadedReportFacIds !== null
                ? array_map('intval', $preloadedReportFacIds)
                : $preloadedDailyReports->pluck('faculty_id')->map(static fn ($id): int => (int) $id)->unique()->all();
            $missingReportFacIds = array_values(array_diff(array_map('intval', array_keys($neededFacIds)), $queriedIds));
        } else {
            $missingReportFacIds = array_map('intval', array_keys($neededFacIds));
        }
        if ($missingReportFacIds !== [] && Schema::hasTable('teacher_daily_eod_reports')) {
            $reportsQuery = TeacherDailyEodReport::query()
                ->whereIn('faculty_id', $missingReportFacIds);
            DateFilter::range($reportsQuery, 'schedule_date', $dateFrom, $dateTo);
            foreach ($reportsQuery->get() as $rep) {
                $dailyReportsByFacDate["{$rep->schedule_date->toDateString()}|{$rep->faculty_id}"] = $rep;
            }
        }

        $windowSvc = app(ResolutionWindowService::class);
        $rows = [];
        $availableDates = [];

        foreach ($buckets as $k => $b) {
            $dStr = $b['date'];
            $fId = $b['faculty_id'];
            $availableDates[$dStr] = true;

            /** @var Faculty|null $fac */
            $fac = $faculties->get($fId) ?? $extraFaculties->get($fId);
            $bTasks = collect($b['tasks']);
            $expectedCount = $bTasks->count();
            $offlineCount = $bTasks->where('task_type', 'OFFLINE_CLASS')->count();

            $filledCount = 0;
            $completedCount = 0;
            $inProcessCount = 0;
            $notCompletedCount = 0;
            $latestLogSubmittedAt = null;

            foreach ($bTasks as $t) {
                $eod = $t->eodTeachingLog;
                if ($eod === null && (bool) ($t->has_mid_lecture_shift ?? false) && $segmentEodsByTask !== null) {
                    $segSub = ($segmentEodsByTask->get($t->id) ?? collect())->first(
                        static fn ($s): bool => (int) $s->faculty_id === $fId
                    );
                    if ($segSub !== null) {
                        $segStatus = strtoupper((string) ($segSub->eod_status ?? ''));
                        $isSegFilled = $segSub->submitted_at !== null || ! in_array($segStatus, ['', 'NOT_SUBMITTED', 'PENDING'], true);
                        if ($isSegFilled) {
                            $filledCount++;
                        }
                        if ($segStatus === 'COMPLETED' || $segStatus === 'SUBMITTED') {
                            $completedCount++;
                        } elseif ($segStatus === 'IN_PROCESS') {
                            $inProcessCount++;
                        } elseif ($segStatus === 'NOT_COMPLETED') {
                            $notCompletedCount++;
                        }
                        if ($segSub->submitted_at !== null) {
                            $cand = $segSub->submitted_at->copy()->setTimezone('Asia/Kolkata');
                            if ($latestLogSubmittedAt === null || $cand->greaterThan($latestLogSubmittedAt)) {
                                $latestLogSubmittedAt = $cand;
                            }
                        }
                    }
                    continue;
                }
                if ($eod === null) {
                    continue;
                }
                $status = strtoupper((string) ($eod->eod_status ?? ''));
                $isFilled = $eod->submitted_at !== null || ! in_array($status, ['', 'NOT_SUBMITTED', 'PENDING'], true);
                if ($isFilled) {
                    $filledCount++;
                }
                if ($status === 'COMPLETED' || $status === 'SUBMITTED') {
                    $completedCount++;
                } elseif ($status === 'IN_PROCESS') {
                    $inProcessCount++;
                } elseif ($status === 'NOT_COMPLETED') {
                    $notCompletedCount++;
                }
                if ($eod->submitted_at !== null) {
                    $cand = $eod->submitted_at->copy()->setTimezone('Asia/Kolkata');
                    if ($latestLogSubmittedAt === null || $cand->greaterThan($latestLogSubmittedAt)) {
                        $latestLogSubmittedAt = $cand;
                    }
                }
            }

            /** @var TeacherDailyEodReport|null $dailySignoff */
            $dailySignoff = $dailyReportsByFacDate[$k] ?? null;
            $submittedAtIst = $dailySignoff?->submitted_at
                ? $dailySignoff->submitted_at->copy()->setTimezone('Asia/Kolkata')
                : $latestLogSubmittedAt;

            $lastClassEnd = null;
            foreach ($bTasks as $t) {
                if (CrossWingBreakAnalysisService::isBreakSlot((string) $t->task_type)) {
                    continue;
                }
                $tEnd = substr(trim((string) $t->end_time), 0, 5);
                if (preg_match('/^\d{2}:\d{2}$/', $tEnd) === 1 && ($lastClassEnd === null || strcmp($tEnd, $lastClassEnd) > 0)) {
                    $lastClassEnd = $tEnd;
                }
            }
            $windowMeta = $windowSvc->eodWindowForDate($dStr, $submittedAtIst, $fId, $lastClassEnd);
            $cutoffAt = Carbon::parse($windowMeta['eod_deadline'], 'Asia/Kolkata');
            $rowCutoffTime = $windowMeta['cutoff_time'];
            $rowCutoffLabel = $windowMeta['eod_deadline_label'];
            $lateByMinutes = 0;

            if ($expectedCount === 0) {
                $bucket = 'ON_LEAVE';
                $bucketLabel = 'On Leave';
            } elseif ($filledCount === 0) {
                $bucket = 'NOT_FILLED';
                $bucketLabel = 'Not Filled at All';
            } elseif ($filledCount < $expectedCount) {
                $bucket = 'PARTIAL';
                $bucketLabel = 'Some Entries Filled';
            } elseif ($submittedAtIst !== null && $submittedAtIst->lessThanOrEqualTo($cutoffAt)) {
                $bucket = 'ON_TIME_FILLED';
                $bucketLabel = 'On Time Filled';
            } else {
                $bucket = 'LATE_FILLED';
                $bucketLabel = 'Late Filled';
                if ($submittedAtIst !== null && $submittedAtIst->greaterThan($cutoffAt)) {
                    $lateByMinutes = (int) max(1, (int) round($cutoffAt->diffInSeconds($submittedAtIst) / 60));
                }
            }

            $rows[] = [
                'row_key' => $k,
                'date' => $dStr,
                'faculty_id' => $fId,
                'faculty_code' => $fac?->faculty_code,
                'faculty_name' => $fac?->name ?? "Faculty #{$fId}",
                'campus_code' => $b['campus_code'] ?? ($fac?->homeCampus?->code ?? 'NA'),
                'expected_count' => $expectedCount,
                'offline_classes_count' => $offlineCount,
                'filled_count' => $filledCount,
                'missing_count' => max(0, $expectedCount - $filledCount),
                'completed_count' => $completedCount,
                'in_process_count' => $inProcessCount,
                'not_completed_count' => $notCompletedCount,
                'daily_signoff_submitted' => $dailySignoff !== null,
                'submitted_at' => $submittedAtIst?->toIso8601String(),
                'submitted_at_label' => $submittedAtIst !== null ? $submittedAtIst->format('d M Y, h:i A').' IST' : null,
                'cutoff_time' => $rowCutoffTime,
                'cutoff_label' => $rowCutoffLabel,
                'deadline_mode' => $windowMeta['deadline_mode'],
                'last_class_end_time' => $windowMeta['last_class_end_time'],
                'grace_after_last_class_minutes' => $windowMeta['grace_after_last_class_minutes'],
                'late_by_minutes' => $lateByMinutes,
                'filled_pct' => $expectedCount > 0 ? round(($filledCount / $expectedCount) * 100, 1) : 100.0,
                'compliance_bucket' => $bucket,
                'bucket_label' => $bucketLabel,
            ];
        }

        $bucketOrder = [
            'NOT_FILLED' => 0,
            'PARTIAL' => 1,
            'LATE_FILLED' => 2,
            'ON_TIME_FILLED' => 3,
            'ON_LEAVE' => 4,
        ];
        usort($rows, static function (array $a, array $b) use ($bucketOrder): int {
            if ($a['date'] !== $b['date']) {
                return strcmp((string) $b['date'], (string) $a['date']);
            }
            $ba = $bucketOrder[$a['compliance_bucket']] ?? 9;
            $bb = $bucketOrder[$b['compliance_bucket']] ?? 9;
            if ($ba !== $bb) {
                return $ba <=> $bb;
            }

            return strcasecmp((string) ($a['faculty_code'] ?? ''), (string) ($b['faculty_code'] ?? ''));
        });

        $col = collect($rows);
        $onTimeCount = $col->where('compliance_bucket', 'ON_TIME_FILLED')->count();
        $lateCount = $col->where('compliance_bucket', 'LATE_FILLED')->count();
        $partialCount = $col->where('compliance_bucket', 'PARTIAL')->count();
        $notFilledCount = $col->where('compliance_bucket', 'NOT_FILLED')->count();
        $onLeaveCount = $col->where('compliance_bucket', 'ON_LEAVE')->count();
        $activeDenom = max(0, count($rows) - $onLeaveCount);

        $dateKeys = array_keys($availableDates);
        rsort($dateKeys);

        return [
            'summary' => [
                'cutoff_time' => $cutoffTime,
                'cutoff_label' => $cutoffLabel,
                'deadline_mode' => $deadlineMode,
                'grace_after_last_class_minutes' => $graceMinutes,
                'total_records' => count($rows),
                'active_faculty_days' => $activeDenom,
                'on_time_filled_count' => $onTimeCount,
                'late_filled_count' => $lateCount,
                'partial_count' => $partialCount,
                'not_filled_count' => $notFilledCount,
                'on_leave_count' => $onLeaveCount,
                'compliance_rate_pct' => $activeDenom > 0 ? round(($onTimeCount / $activeDenom) * 100, 1) : 100.0,
                'filled_any_rate_pct' => $activeDenom > 0 ? round((($onTimeCount + $lateCount + $partialCount) / $activeDenom) * 100, 1) : 100.0,
                'available_dates' => $dateKeys,
            ],
            'rows' => $rows,
        ];
    }
}
