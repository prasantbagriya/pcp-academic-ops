<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ScheduleStatus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\StaffNotice;
use App\Models\TaskTypeOption;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Support\DateFilter;
use App\Support\RoomFloorResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class TeacherReportPdfService
{
    public const SCHEDULE_CHANGE_NOTE = 'Note: Schedule mein kuch badlaav (changes) ho sakte hain. Next day ka published plan final hota hai.';

    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly CrossWingBreakAnalysisService $breakService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    /**
     * @param  int|list<int>|null  $restrictCampusId
     * @return array<string, mixed>
     */
    public function buildReportData(
        Faculty $faculty,
        string $date,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $teacherSelfView = false,
        string $layout = 'full',
        int|array|null $restrictCampusId = null,
    ): array {
        $faculty->loadMissing(['homeCampus']);
        $restrictCampusIds = is_array($restrictCampusId)
            ? array_values(array_unique(array_map('intval', $restrictCampusId)))
            : ($restrictCampusId !== null ? [$restrictCampusId] : null);

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();
        $anchorDate = Carbon::canBeCreatedFromFormat($date, 'Y-m-d') ? $date : $todayIst;
        $resolvedTo = $dateTo !== null && Carbon::canBeCreatedFromFormat($dateTo, 'Y-m-d') ? $dateTo : $anchorDate;
        $resolvedFrom = $dateFrom !== null && Carbon::canBeCreatedFromFormat($dateFrom, 'Y-m-d') ? $dateFrom : $resolvedTo;
        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }

        $window = $this->windowService->windowForDate($resolvedTo);

        $dailyQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'batch', 'faculty:id,faculty_code,name', 'substituteFaculty', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $faculty->id));
                if (EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->when($restrictCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $restrictCampusIds))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($teacherSelfView, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderBy('start_time');
        $allDailyTasks = DateFilter::eq($dailyQuery, 'schedule_date', $resolvedTo)->get();
        EffectiveSegmentResolver::preloadActiveSegments($allDailyTasks);
        $dailyTasks = $allDailyTasks->filter(
            static fn (FacultyDprTask $t): bool => (int) $t->faculty_id === (int) $faculty->id
                || ((bool) ($t->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::taskHasActiveFaculty($t, (int) $faculty->id))
        )->values();
        $dailyCoveredTasks = $allDailyTasks->reject(
            static fn (FacultyDprTask $t): bool => (int) $t->faculty_id === (int) $faculty->id
                || ((bool) ($t->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::taskHasActiveFaculty($t, (int) $faculty->id))
        )->values();
        $dailyWeeklyFrequency = WeeklySlotFrequencyService::buildMapForTasks(
            $dailyTasks,
            (int) $faculty->id,
            $restrictCampusId,
            $teacherSelfView,
            $teacherSelfView ? $tomorrowIst : null,
        );

        $periodQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'batch', 'faculty:id,faculty_code,name', 'substituteFaculty', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $faculty->id));
                if (EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->when($restrictCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $restrictCampusIds))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $allPeriodTasks = DateFilter::range($periodQuery, 'schedule_date', $resolvedFrom, $resolvedTo)
            ->get()
            ->filter(function (FacultyDprTask $t) use ($teacherSelfView, $todayIst, $tomorrowIst): bool {
                if (! $teacherSelfView) {
                    return true;
                }
                $dStr = $t->schedule_date->toDateString();
                if ($dStr > $tomorrowIst) {
                    return false;
                }

                return $t->status === ScheduleStatus::PUBLISHED;
            })
            ->values();
        EffectiveSegmentResolver::preloadActiveSegments($allPeriodTasks);
        $periodTasks = $allPeriodTasks->filter(
            static fn (FacultyDprTask $t): bool => (int) $t->faculty_id === (int) $faculty->id
                || ((bool) ($t->has_mid_lecture_shift ?? false) && EffectiveSegmentResolver::taskHasActiveFaculty($t, (int) $faculty->id))
        )->values();
        $periodSegEodsByTask = collect();
        if (EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions') && $periodTasks->isNotEmpty()) {
            $shiftedPIds = $periodTasks
                ->filter(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false))
                ->pluck('id')
                ->all();
            if ($shiftedPIds !== []) {
                $periodSegEodsByTask = \App\Models\SegmentEodSubmission::query()
                    ->whereIn('dpr_task_id', $shiftedPIds)
                    ->where('faculty_id', $faculty->id)
                    ->get()
                    ->groupBy('dpr_task_id');
            }
        }

        $leavesMinDate = min($resolvedFrom, $window['week_start'], $resolvedTo);
        $leavesMaxDate = max($resolvedTo, $window['week_end']);
        $facultyLeavesGrouped = Schema::hasTable('faculty_leaves')
            ? DateFilter::range(
                FacultyLeave::query()
                    ->with(['replacementUser:id,name'])
                    ->where('faculty_id', $faculty->id)
                    ->where('status', 'APPROVED')
                    ->orderBy('leave_date')
                    ->orderBy('id'),
                'leave_date',
                $leavesMinDate,
                $leavesMaxDate,
            )->get()->groupBy(fn (FacultyLeave $l): string => $l->leave_date->toDateString())
            : collect();
        $facultyLeavesByDate = $facultyLeavesGrouped->map(static fn ($group) => $group->first());

        $dailyLeave = $facultyLeavesByDate->get($resolvedTo);
        $periodLeaves = $facultyLeavesGrouped
            ->filter(fn ($group, string $dStr): bool => $dStr >= $resolvedFrom && $dStr <= $resolvedTo)
            ->flatten(1)
            ->values();

        $reportablePeriodTasks = $periodTasks->filter(
            fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
        );
        $periodSummary = [
            'tasks_count' => $reportablePeriodTasks->count(),
            'held_count' => $reportablePeriodTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count(),
            'eod_count' => $reportablePeriodTasks->filter(function (FacultyDprTask $t) use ($faculty, $periodSegEodsByTask): bool {
                if ((bool) ($t->has_mid_lecture_shift ?? false)) {
                    return $periodSegEodsByTask->has($t->id)
                        || ($t->eodTeachingLog !== null && (int) $t->eodTeachingLog->faculty_id === (int) $faculty->id);
                }

                return $t->eodTeachingLog !== null;
            })->count(),
            'scheduled_hours' => round(EffectiveSegmentResolver::scheduledMinutesForTasks($reportablePeriodTasks, (int) $faculty->id) / 60, 2),
            'credited_hours' => round(((int) $reportablePeriodTasks->sum(
                fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $faculty->id)
            )) / 60, 2),
            'leave_days' => round((float) $periodLeaves->sum(fn (FacultyLeave $l): float => $l->dayWeight()), 1),
        ];

        $dailyAnalytics = $this->dutyService->buildDailyAnalytics($resolvedTo, $restrictCampusId, $faculty->id, $teacherSelfView);
        $dailySummary = collect($dailyAnalytics['faculty_audits'])->firstWhere('faculty_id', $faculty->id);
        if (is_array($dailySummary)) {
            // Live Class + tagged Cross-Wing Transfer = Total Duty Time (consistent with Teacher Portal & Admin DPR).
            $pureMins = $resolvedTo > $todayIst
                ? EffectiveSegmentResolver::scheduledMinutesForTasks($dailyTasks, (int) $faculty->id)
                : (int) ($dailySummary['pure_class_minutes'] ?? 0);
            $transitMins = (int) ($dailySummary['cross_wing_transit_minutes'] ?? 0);
            $totalDutyMins = $pureMins + $transitMins;
            $dailySummary['pure_class_minutes'] = $pureMins;
            $dailySummary['effective_duty_minutes'] = $totalDutyMins;
            $dailySummary['effective_duty_hours'] = round($totalDutyMins / 60, 2);
            $dailySummary['gap_credit_minutes'] = 0;
            $auditedNorm = (bool) ($dailySummary['audited_for_norm'] ?? false);
            $normMins = (int) ($dailySummary['norm_minutes'] ?? 0);
            $defMin = $auditedNorm ? max(0, $normMins - $totalDutyMins) : 0;
            $dailySummary['deficit_minutes'] = $defMin;
            $dailySummary['deficit_hours'] = round($defMin / 60, 2);
        } elseif ($dailyLeave !== null) {
            $dailySummary = [
                'faculty_id' => $faculty->id,
                'effective_duty_minutes' => 0,
                'effective_duty_hours' => 0.0,
                'norm_minutes' => 0,
                'deficit_minutes' => 0,
                'deficit_hours' => 0.0,
                'gap_credit_minutes' => 0,
                'audited_for_norm' => false,
                'has_clash' => false,
                'on_leave' => true,
                'leave_type' => $dailyLeave->leave_type,
                'leave_scope_label' => $dailyLeave->scopeLabel(),
            ];
        }

        $weekTasksQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'substituteFaculty', 'monitoringLog.substituteFaculty', 'eodTeachingLog'])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id);
                if (EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->when($restrictCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $restrictCampusIds))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $weekTasks = DateFilter::range($weekTasksQuery, 'schedule_date', $window['week_start'], $window['week_end'])
            ->get()
            ->filter(function (FacultyDprTask $t) use ($teacherSelfView, $layout, $tomorrowIst): bool {
                if (! $teacherSelfView) {
                    return true;
                }
                // Week Plan shows all PUBLISHED slots across days 1–7 (Mon–Sun); Daily stays capped at tomorrow.
                if ($layout !== 'timetable_weekly' && $t->schedule_date->toDateString() > $tomorrowIst) {
                    return false;
                }

                return $t->status === ScheduleStatus::PUBLISHED;
            })
            ->values();
        EffectiveSegmentResolver::preloadActiveSegments($weekTasks);

        $weeklyDays = [];
        $cursor = Carbon::createFromFormat('Y-m-d', $window['week_start'], 'Asia/Kolkata');
        for ($i = 0; $i < 7; $i++) {
            $dayStr = $cursor->toDateString();
            $dayTasks = $weekTasks->filter(
                fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $dayStr && ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
            );
            $heldCount = $dayTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
            $creditMins = $dayTasks->sum(
                fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $faculty->id)
            );
            $scheduledMins = EffectiveSegmentResolver::scheduledMinutesForTasks($dayTasks, (int) $faculty->id);
            /** @var FacultyLeave|null $dayLeave */
            $dayLeave = $facultyLeavesByDate->get($dayStr);

            $isoNum = (int) $cursor->dayOfWeekIso;
            $weeklyDays[] = [
                'date' => $dayStr,
                'day_num' => $isoNum,
                'day_heading' => $isoNum.' · '.$cursor->format('D'),
                'day' => $cursor->format('D, d M'),
                'short_day' => $cursor->format('D'),
                'is_today' => $dayStr === $todayIst,
                'is_tomorrow_final' => $dayStr === $tomorrowIst,
                'is_tentative' => $dayStr > $tomorrowIst,
                'tasks_count' => $dayTasks->count(),
                'held_count' => $heldCount,
                'scheduled_hours' => round($scheduledMins / 60, 2),
                'credited_hours' => round($creditMins / 60, 2),
                'on_leave' => $dayLeave !== null,
                'leave_type' => $dayLeave?->leave_type,
                'leave_scope_label' => $dayLeave?->scopeLabel(),
                'replacement_name' => $dayLeave?->replacementUser?->name,
            ];
            $cursor->addDay();
        }

        $policy = OperationalPolicy::forDate($resolvedTo);
        $dayAnalysis = $this->breakService->analyzeDayTasks($dailyTasks, $policy, $resolvedTo, (int) $faculty->id);
        $reportableDailyTasks = $dailyTasks->filter(
            fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
        )->values();
        $pureDailyMinutes = EffectiveSegmentResolver::scheduledMinutesForTasks($reportableDailyTasks, (int) $faculty->id);
        $teacherPattern = [
            'first_start' => $dayAnalysis['daily_pattern']['first_start'] ?? null,
            'last_end' => $dayAnalysis['daily_pattern']['last_end'] ?? null,
            'class_slots_count' => $reportableDailyTasks->count(),
            'period_breakdown' => $this->buildPeriodBreakdown($reportableDailyTasks),
            'pure_class_minutes' => $pureDailyMinutes,
            'lunch_window' => $dayAnalysis['lunch_window'],
            'campuses' => $dayAnalysis['wings_covered'] ?? [],
        ];

        $dailyTimelineItems = $this->buildDailyTimelineItems($dailyTasks, $dayAnalysis['lunch_window'], $faculty, $resolvedTo, $dailyWeeklyFrequency);
        $continuousStretches = $this->detectContinuousStretches($reportableDailyTasks);
        $weeklyRectGrid = $this->buildWeeklyRectangularGrid($faculty, $weekTasks, $weeklyDays, $policy, $resolvedTo);
        $abbreviationLegend = $this->buildAbbreviationLegend($dailyTasks->concat($weekTasks));
        $showEmpInPdf = (bool) ($policy->show_emp_in_pdf ?? false);
        $logoDataUri = $this->resolveInstitutionalLogoDataUri();

        $periodStartFilter = $resolvedFrom !== $resolvedTo ? $resolvedFrom : $window['week_start'];
        $periodEndFilter = $resolvedFrom !== $resolvedTo ? $resolvedTo : $window['week_end'];

        $objections = PunctualityObjection::query()
            ->with(['dprTask', 'monitoringLog', 'reviewer'])
            ->where('faculty_id', $faculty->id)
            ->where(function ($q) use ($periodStartFilter, $periodEndFilter): void {
                $q->whereBetween('task_date', [$periodStartFilter, $periodEndFilter])
                    ->orWhereBetween('week_start_date', [$periodStartFilter, $periodEndFilter]);
            })
            ->when($restrictCampusIds !== null, function ($q) use ($restrictCampusIds): void {
                $q->where(function ($sub) use ($restrictCampusIds): void {
                    $sub->whereHas('dprTask', fn ($tq) => $tq->whereIn('campus_id', $restrictCampusIds))
                        ->orWhere(function ($hq) use ($restrictCampusIds): void {
                            $hq->whereNull('dpr_task_id')
                                ->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $restrictCampusIds));
                        });
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $notices = TeacherNotice::query()
            ->activeForProfileAndReports()
            ->with(['issuer'])
            ->where('faculty_id', $faculty->id)
            ->when($restrictCampusIds !== null, fn ($q) => $q->visibleInWings($restrictCampusIds))
            ->tap(fn ($q) => DateFilter::range($q, 'notice_date', $periodStartFilter, $periodEndFilter))
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $dailyEodQuery = TeacherDailyEodReport::query()
            ->with('submittedBy:id,name,role')
            ->where('faculty_id', $faculty->id);
        $dailyEodReport = DateFilter::eq($dailyEodQuery, 'schedule_date', $resolvedTo)->first();

        $anchorDayObj = Carbon::createFromFormat('Y-m-d', $resolvedTo, 'Asia/Kolkata');

        return [
            'layout' => $layout,
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'today_ist' => $todayIst,
            'tomorrow_ist' => $tomorrowIst,
            'is_tomorrow_final_plan' => $resolvedTo === $tomorrowIst,
            'schedule_day_num' => $anchorDayObj?->dayOfWeekIso,
            'teacher_note' => self::SCHEDULE_CHANGE_NOTE,
            'faculty' => $faculty,
            'show_emp_in_pdf' => $showEmpInPdf,
            'logo_data_uri' => $logoDataUri,
            'date' => $resolvedTo,
            'date_from' => $resolvedFrom,
            'date_to' => $resolvedTo,
            'window' => $window,
            'daily_summary' => $dailySummary,
            'daily_leave' => $dailyLeave ? [
                'id' => $dailyLeave->id,
                'leave_type' => $dailyLeave->leave_type,
                'leave_scope_label' => $dailyLeave->scopeLabel(),
                'reason' => $dailyLeave->reason,
                'replacement_name' => $dailyLeave->replacementUser?->name,
            ] : null,
            'period_leaves' => $periodLeaves->map(fn (FacultyLeave $lv): array => [
                'date' => $lv->leave_date->toDateString(),
                'leave_type' => $lv->leave_type,
                'scope_label' => $lv->scopeLabel(),
                'replacement_name' => $lv->replacementUser?->name,
                'reason' => $lv->reason,
            ])->values()->all(),
            'daily_covered_tasks' => $dailyCoveredTasks,
            'daily_pattern' => $teacherPattern,
            'daily_timeline_items' => $dailyTimelineItems,
            'continuous_stretches' => $continuousStretches,
            'abbreviation_legend' => $abbreviationLegend,
            'weekly_rect_grid' => $weeklyRectGrid,
            'period_summary' => $periodSummary,
            'daily_tasks' => $dailyTasks,
            'daily_weekly_frequency' => $dailyWeeklyFrequency,
            'period_tasks' => $periodTasks,
            'daily_eod_report' => $dailyEodReport,
            'weekly_days' => $weeklyDays,
            'objections' => $objections,
            'notices' => $notices,
        ];
    }

    /**
     * @param  int|list<int>|null  $restrictCampusId
     */
    public function renderPdfBinary(
        Faculty $faculty,
        string $date,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $teacherSelfView = false,
        string $layout = 'full',
        int|array|null $restrictCampusId = null,
    ): string {
        $resolvedLayout = in_array($layout, ['full', 'timetable_daily', 'timetable_weekly'], true)
            ? $layout
            : 'full';
        $data = $this->buildReportData($faculty, $date, $dateFrom, $dateTo, $teacherSelfView, $resolvedLayout, $restrictCampusId);

        if ($resolvedLayout !== 'full') {
            return Pdf::loadView('pdf.teacher_timetable_rect', $data)
                ->setPaper('a4', 'portrait')
                ->output();
        }

        return Pdf::loadView('pdf.teacher_report', $data)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    public function renderFormalNoticePdfBinary(TeacherNotice $notice): string
    {
        $notice->loadMissing([
            'campus.academicHeadUser',
            'faculty.homeCampus.academicHeadUser',
            'issuer',
            'ahReviewer',
        ]);
        $faculty = $notice->faculty;
        $campus = $notice->effectiveCampus();
        $wingProfile = $campus?->effectiveNoticeProfile();
        $timeline = $notice->timelineSummary();
        $noticeDateYmd = $notice->notice_date?->toDateString() ?? now('Asia/Kolkata')->toDateString();
        $policy = OperationalPolicy::forDate($noticeDateYmd);
        $noticeDateStr = $notice->notice_date?->format('d/m/Y') ?? now('Asia/Kolkata')->format('d/m/Y');

        return Pdf::loadView('pdf.formal_notice', [
            'notice' => $notice,
            'faculty' => $faculty,
            'campus' => $campus,
            'wingProfile' => $wingProfile,
            'timeline' => $timeline,
            'showEmp' => (bool) $policy->show_emp_in_pdf,
            'logoDataUri' => $this->resolveInstitutionalLogoDataUri(),
            'bodyHtml' => $notice->effectiveBodyHtml(),
            'structuredTable' => $notice->structured_table_json,
            'noticeDateFormatted' => $noticeDateStr,
            'generatedAtIst' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }

    public function renderStaffNoticePdfBinary(StaffNotice $notice): string
    {
        $notice->loadMissing([
            'campus.academicHeadUser',
            'building.campus.academicHeadUser',
            'recipient.campus',
            'recipient.assignedBuilding',
            'recipient.assignedBuildings',
            'issuer',
            'ahReviewer',
        ]);
        $recipient = $notice->recipient;
        $campus = $notice->effectiveCampus();
        $wingProfile = $campus?->effectiveNoticeProfile();
        $timeline = $notice->timelineSummary();
        $noticeDateStr = $notice->notice_date?->format('d/m/Y') ?? now('Asia/Kolkata')->format('d/m/Y');

        $building = $notice->building ?? $recipient?->assignedBuilding ?? $recipient?->assignedBuildings?->first();
        $scopeParts = [];
        if ($building !== null) {
            $scopeParts[] = trim(($building->code ? "{$building->code}" : '').($building->name ? " ({$building->name})" : ''));
        }
        if (! empty($recipient?->assigned_floor)) {
            $scopeParts[] = "Floor: {$recipient->assigned_floor}";
        } elseif ($notice->recipient_role === 'BUILDING_INCHARGE' && $recipient !== null && $recipient->assignedBuildings->count() > 1) {
            $codes = $recipient->assignedBuildings->pluck('code')->filter()->implode(', ');
            if ($codes !== '') {
                $scopeParts = ["Assigned Buildings: {$codes}"];
            }
        }
        $staffScopeLine = $scopeParts !== []
            ? implode(' · ', $scopeParts)
            : ($campus ? "Wing: {$campus->name} ({$campus->code})" : 'Academic Operations');

        return Pdf::loadView('pdf.formal_notice', [
            'notice' => $notice,
            'isStaffNotice' => true,
            'staffRecipient' => $recipient,
            'staffRoleLabel' => $notice->roleLabel(),
            'staffScopeLine' => $staffScopeLine,
            'faculty' => null,
            'campus' => $campus,
            'wingProfile' => $wingProfile,
            'timeline' => $timeline,
            'showEmp' => false,
            'logoDataUri' => $this->resolveInstitutionalLogoDataUri(),
            'bodyHtml' => $notice->effectiveBodyHtml(),
            'structuredTable' => $notice->structured_table_json,
            'noticeDateFormatted' => $noticeDateStr,
            'generatedAtIst' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * Build chronological daily timetable entries with Lunch Break and Free gap rows inserted cleanly.
     *
     * @param  Collection<int, FacultyDprTask>  $dailyTasks
     * @param  array<int, array<string, mixed>>  $dailyWeeklyFrequency
     * @return list<array<string, mixed>>
     */
    private function buildDailyTimelineItems(
        Collection $dailyTasks,
        string $lunchWindow,
        Faculty $faculty,
        ?string $scheduleDate = null,
        array $dailyWeeklyFrequency = [],
    ): array {
        $items = [];
        $hasExplicitLunchTask = $dailyTasks->contains(fn (FacultyDprTask $t): bool => $t->task_type === 'LUNCH_BREAK');
        $facultySubjectNorm = strtolower(trim((string) ($faculty->subject ?? '')));

        foreach ($dailyTasks as $t) {
            $floorLabel = $t->room?->floor_label
                ?? ($t->room ? RoomFloorResolver::resolve($t->building?->code, $t->room->room_no)['floor_label'] : null);

            if (CrossWingBreakAnalysisService::isBreakSlot($t->task_type)) {
                $isRoomBreak = $t->task_type === 'ROOM_BREAK';
                $items[] = [
                    'kind' => 'LUNCH_BREAK',
                    'start_time' => substr((string) $t->start_time, 0, 5),
                    'end_time' => substr((string) $t->end_time, 0, 5),
                    'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                    'label' => ($t->batch_display ?: ($isRoomBreak ? 'Room Break' : 'Lunch Break')).($t->campus?->code ? " · {$t->campus->code}" : ''),
                ];

                continue;
            }

            $taskSubject = trim((string) ($t->subject ?? ''));
            $isRepeatedSubject = $taskSubject !== '' && $facultySubjectNorm !== '' && strtolower($taskSubject) === $facultySubjectNorm;
            $changedAtIst = $t->last_published_changed_at
                ? $t->last_published_changed_at->copy()->setTimezone('Asia/Kolkata')->format('h:i A').' IST'
                : null;

            $taskDateStr = $scheduleDate ?? $t->schedule_date?->toDateString();
            $rawDayRule = strtoupper(trim((string) ($t->day_rule ?? '')));
            $dayNumbersLabel = WeeklySlotFrequencyService::formatDayRuleAsNumbers(
                $t->day_rule,
                $taskDateStr,
            );
            if (
                ($rawDayRule === '' || $rawDayRule === 'DAILY')
                && ! empty($dailyWeeklyFrequency[(int) $t->id]['day_numbers_label'])
            ) {
                $dayNumbersLabel = (string) $dailyWeeklyFrequency[(int) $t->id]['day_numbers_label'];
            }

            $items[] = [
                'kind' => 'TASK',
                'start_time' => substr((string) $t->start_time, 0, 5),
                'end_time' => substr((string) $t->end_time, 0, 5),
                'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                'day_numbers_label' => $dayNumbersLabel,
                'campus_code' => $t->campus?->code,
                'credit_campus_code' => $t->creditCampus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'floor_label' => $floorLabel,
                'batch_display' => $t->batch_display,
                'short_class_label' => $t->short_class_label,
                'coordinator_name' => $t->batch?->coordinator_name,
                'coordinator_phone' => $t->batch?->coordinator_phone,
                'subject' => $taskSubject !== '' ? $taskSubject : null,
                'show_subject' => $taskSubject !== '' && ! $isRepeatedSubject,
                'topic_name' => $t->topic_name,
                'substitute_faculty_code' => $t->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $t->substituteFaculty?->name,
                'is_self_study' => (bool) $t->is_self_study,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'schedule_status' => $this->humanizeScheduleStatus($t->status->value),
                'is_changed_after_publish' => $changedAtIst !== null,
                'changed_at_ist' => $changedAtIst,
                'has_clash' => (bool) ($t->has_fac_clash || $t->has_room_clash || $t->has_batch_clash),
                'monitoring_status' => $t->monitoringLog?->status?->value,
                'credit_minutes' => $t->monitoringLog?->credit_minutes,
                'actual_in_time' => $t->monitoringLog?->effectiveTeacherInTime((string) $t->start_time),
                'actual_out_time' => $t->monitoringLog?->actual_out_time ? substr((string) $t->monitoringLog->actual_out_time, 0, 5) : null,
            ];
        }

        if (! $hasExplicitLunchTask && str_contains($lunchWindow, '–')) {
            [$lStart, $lEnd] = array_pad(explode('–', $lunchWindow), 2, '');
            if ($lStart !== '' && $lEnd !== '' && $dailyTasks->isNotEmpty()) {
                $lStartMin = $this->toMinutes($lStart);
                $lEndMin = $this->toMinutes($lEnd);
                $items[] = [
                    'kind' => 'LUNCH_BREAK',
                    'start_time' => trim($lStart),
                    'end_time' => trim($lEnd),
                    'duration_minutes' => max(0, $lEndMin - $lStartMin),
                    'label' => 'Lunch Break',
                ];
            }
        }

        usort($items, fn (array $a, array $b): int => [
            (string) $a['start_time'],
            $a['kind'] === 'LUNCH_BREAK' ? 1 : 0,
        ] <=> [
            (string) $b['start_time'],
            $b['kind'] === 'LUNCH_BREAK' ? 1 : 0,
        ]);

        // Insert Free gap rows between non-overlapping chronological blocks >= 15 minutes
        $withGaps = [];
        $highWater = null;
        $highWaterStr = null;
        foreach ($items as $item) {
            $sMin = $this->toMinutes((string) $item['start_time']);
            $eMin = $this->toMinutes((string) $item['end_time']);
            if ($highWater !== null && $highWaterStr !== null && $sMin - $highWater >= 15) {
                $withGaps[] = [
                    'kind' => 'FREE',
                    'start_time' => $highWaterStr,
                    'end_time' => (string) $item['start_time'],
                    'duration_minutes' => $sMin - $highWater,
                    'label' => 'Free',
                ];
            }
            $withGaps[] = $item;
            if ($highWater === null || $eMin > $highWater) {
                $highWater = $eMin;
                $highWaterStr = (string) $item['end_time'];
            }
        }

        return $withGaps;
    }

    /**
     * Summarize daily period count breakdown (e.g. "Class 2 · DC 1 · Other 2").
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     */
    private function buildPeriodBreakdown(Collection $tasks): string
    {
        if ($tasks->isEmpty()) {
            return '';
        }

        $counts = [
            'Class' => 0,
            'DC' => 0,
            'Recording' => 0,
            'Other' => 0,
        ];
        foreach ($tasks as $t) {
            match ($t->task_type) {
                'OFFLINE_CLASS' => $counts['Class']++,
                'DOUBT_CLEARING' => $counts['DC']++,
                'VIDEO_RECORDING' => $counts['Recording']++,
                default => $counts['Other']++,
            };
        }

        $parts = [];
        foreach ($counts as $label => $cnt) {
            if ($cnt > 0) {
                $parts[] = "{$label} {$cnt}";
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Detect continuous teaching/duty stretches exceeding 180 min without at least a 10-min break.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<array{start_time: string, end_time: string, duration_minutes: int}>
     */
    private function detectContinuousStretches(Collection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $sorted = $tasks->sortBy('start_time')->values();
        $stretches = [];
        $runStartStr = substr((string) $sorted[0]->start_time, 0, 5);
        $runStartMin = $this->toMinutes($runStartStr);
        $runEndStr = substr((string) $sorted[0]->end_time, 0, 5);
        $runEndMin = $this->toMinutes($runEndStr);

        for ($i = 1; $i < $sorted->count(); $i++) {
            $nextStartStr = substr((string) $sorted[$i]->start_time, 0, 5);
            $nextEndStr = substr((string) $sorted[$i]->end_time, 0, 5);
            $nextStartMin = $this->toMinutes($nextStartStr);
            $nextEndMin = $this->toMinutes($nextEndStr);

            if ($nextStartMin - $runEndMin < 10) {
                if ($nextEndMin > $runEndMin) {
                    $runEndMin = $nextEndMin;
                    $runEndStr = $nextEndStr;
                }
            } else {
                if ($runEndMin - $runStartMin > 180) {
                    $stretches[] = [
                        'start_time' => $runStartStr,
                        'end_time' => $runEndStr,
                        'duration_minutes' => $runEndMin - $runStartMin,
                    ];
                }
                $runStartStr = $nextStartStr;
                $runStartMin = $nextStartMin;
                $runEndStr = $nextEndStr;
                $runEndMin = $nextEndMin;
            }
        }

        if ($runEndMin - $runStartMin > 180) {
            $stretches[] = [
                'start_time' => $runStartStr,
                'end_time' => $runEndStr,
                'duration_minutes' => $runEndMin - $runStartMin,
            ];
        }

        return $stretches;
    }

    /**
     * Dynamically build bottom abbreviation legend from active TaskTypeOption entries.
     *
     * @param  Collection<int, FacultyDprTask>  $tasks
     * @return list<string>
     */
    private function buildAbbreviationLegend(Collection $tasks): array
    {
        $usedCodes = $tasks->pluck('task_type')->filter()->unique()->values()->all();
        $legend = [];
        $shortMap = [
            'DOUBT_CLEARING' => 'DC',
            'OTHER_DUTY' => 'SSM',
            'SELF_REPORTING' => 'Biometric SR',
            'SMTP' => 'SMTP',
            'AJC' => 'AJC',
            'TPF' => 'TPF',
            'SMDP' => 'SMDP',
        ];
        $catalog = TaskTypeOption::catalog();
        foreach ($shortMap as $code => $abbr) {
            $entry = $catalog[$code] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($usedCodes !== [] && ! in_array($code, $usedCodes, true) && ! in_array($code, ['DOUBT_CLEARING', 'OTHER_DUTY', 'TPF', 'AJC', 'SMTP', 'SMDP'], true)) {
                continue;
            }
            $desc = trim((string) ($entry['description'] ?? ''));
            $full = $desc !== ''
                ? rtrim(explode(';', $desc)[0], '.')
                : (string) $entry['name'];
            $legend[] = "{$abbr} = {$full}";
        }

        return $legend;
    }

    private function humanizeScheduleStatus(string $raw): string
    {
        return match (strtoupper(trim($raw))) {
            'DRAFT' => 'Unpublished',
            'PUBLISHED' => 'Published',
            'CANCELLED' => 'Cancelled',
            default => ucwords(strtolower(str_replace('_', ' ', $raw))),
        };
    }

    private function resolveInstitutionalLogoDataUri(): ?string
    {
        $candidates = [
            public_path('pcp-logo.png'),
            base_path('../frontend/public/pcp-logo.png'),
            base_path('../web/pcp-logo.png'),
        ];
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                $bytes = file_get_contents($path);
                if (is_string($bytes) && $bytes !== '') {
                    return 'data:image/png;base64,'.base64_encode($bytes);
                }
            }
        }

        return null;
    }

    /**
     * Build A4-Portrait Weekly Rectangular Timetable Grid (Time Slots × Mon–Sat/Sun + Wing Lunch Break Banner).
     *
     * @param  Collection<int, FacultyDprTask>  $weekTasks
     * @param  list<array<string, mixed>>  $weeklyDays
     * @return array<string, mixed>
     */
    private function buildWeeklyRectangularGrid(
        Faculty $faculty,
        Collection $weekTasks,
        array $weeklyDays,
        OperationalPolicy $policy,
        ?string $referenceDate = null,
    ): array {
        $sundayStr = end($weeklyDays)['date'] ?? null;
        $hasSundayTasks = $sundayStr !== null && $weekTasks->contains(
            fn (FacultyDprTask $t): bool => $t->schedule_date->toDateString() === $sundayStr && ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
        );
        $gridDays = $hasSundayTasks ? $weeklyDays : array_slice($weeklyDays, 0, 6);

        $dutyWeekTasks = $weekTasks->filter(
            fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
        )->values();
        $resolvedRefDate = $referenceDate
            ?? $dutyWeekTasks->max(static fn (FacultyDprTask $t): ?string => $t->schedule_date?->toDateString())
            ?? ($gridDays[0]['date'] ?? null);
        // Let the break service pick the teacher's actual active teaching wing (falls back to homeCampus if empty).
        $effWeekBreak = $this->breakService->resolveEffectiveBreakPolicy($weekTasks, $policy, null, $resolvedRefDate);
        $weekLunch = $this->breakService->resolveLunchWindow($weekTasks, $policy, null, $resolvedRefDate);
        $weekLunchEnabled = (bool) ($weekLunch['has_explicit_lunch'] ?? false) || (bool) ($effWeekBreak['lunch_break_enabled'] ?? true);
        $fmt = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $lunchStartStr = $fmt((int) $weekLunch['start']);
        $lunchEndStr = $fmt((int) $weekLunch['end']);
        $lunchWindowStr = $weekLunchEnabled ? "{$lunchStartStr}–{$lunchEndStr}" : 'Off';

        $timeSlots = $dutyWeekTasks
            ->map(fn (FacultyDprTask $t): string => substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $cellsByTime = [];
        $facultySubjectNorm = strtolower(trim((string) ($faculty->subject ?? '')));
        foreach ($dutyWeekTasks as $t) {
            $tk = substr((string) $t->start_time, 0, 5).'-'.substr((string) $t->end_time, 0, 5);
            $dStr = $t->schedule_date->toDateString();
            $floorLabel = $t->room?->floor_label
                ?? ($t->room ? RoomFloorResolver::resolve($t->building?->code, $t->room->room_no)['floor_label'] : null);
            $taskSubject = trim((string) ($t->subject ?? ''));
            $isRepeatedSubject = $taskSubject !== '' && $facultySubjectNorm !== '' && strtolower($taskSubject) === $facultySubjectNorm;

            $cellsByTime[$tk][$dStr][] = [
                'id' => $t->id,
                'campus_code' => $t->campus?->code,
                'building_code' => $t->building?->code,
                'room_no' => $t->room?->room_no,
                'floor_label' => $floorLabel,
                'batch_display' => $t->batch_display,
                'short_class_label' => $t->short_class_label,
                'subject' => $taskSubject !== '' ? $taskSubject : null,
                'show_subject' => $taskSubject !== '' && ! $isRepeatedSubject,
                'topic_name' => $t->topic_name,
                'is_self_study' => (bool) $t->is_self_study,
                'changed_at_ist' => $t->last_published_changed_at
                    ? $t->last_published_changed_at->copy()->setTimezone('Asia/Kolkata')->format('h:i A').' IST'
                    : null,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'day_numbers_label' => WeeklySlotFrequencyService::formatDayRuleAsNumbers($t->day_rule, $dStr),
            ];
        }

        $rows = [];
        $lunchInserted = ! $weekLunchEnabled;
        $lunchLabel = "LUNCH BREAK · {$lunchWindowStr}";
        foreach ($timeSlots as $tk) {
            [$tStart] = explode('-', $tk);
            if (! $lunchInserted && $tStart >= $lunchStartStr) {
                $rows[] = [
                    'row_type' => 'LUNCH_BREAK',
                    'time_key' => "{$lunchStartStr}-{$lunchEndStr}",
                    'label' => $lunchLabel,
                ];
                $lunchInserted = true;
            }
            $rows[] = [
                'row_type' => 'SLOT',
                'time_key' => $tk,
                'cells' => $cellsByTime[$tk] ?? [],
            ];
        }
        if ($rows !== [] && ! $lunchInserted) {
            $rows[] = [
                'row_type' => 'LUNCH_BREAK',
                'time_key' => "{$lunchStartStr}-{$lunchEndStr}",
                'label' => $lunchLabel,
            ];
        }

        return [
            'days' => $gridDays,
            'rows' => $rows,
            'lunch_window' => $lunchWindowStr,
            'wings' => $dutyWeekTasks->pluck('campus.code')->filter()->unique()->values()->all(),
            'total_tasks' => $dutyWeekTasks->count(),
            'total_scheduled_hours' => round(EffectiveSegmentResolver::scheduledMinutesForTasks($dutyWeekTasks, (int) $faculty->id) / 60, 2),
            'teacher_note' => self::SCHEDULE_CHANGE_NOTE,
        ];
    }

    private function toMinutes(string $hhmm): int
    {
        $parts = explode(':', substr(trim($hhmm), 0, 5));

        return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
    }
}
