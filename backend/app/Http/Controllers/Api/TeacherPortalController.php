<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDailyEodReportRequest;
use App\Http\Requests\StoreEodLogRequest;
use App\Models\AuditTrail;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\NotificationLog;
use App\Models\PunctualityObjection;
use App\Models\TaskTypeOption;
use App\Models\TeacherDailyEodReport;
use App\Models\TeacherNotice;
use App\Models\User;
use App\Services\AcademicCalendarService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DspService;
use App\Services\DualNotificationService;
use App\Services\DutyHoursCalculatorService;
use App\Services\LeaveAndCoverageService;
use App\Services\PenaltyLedgerService;
use App\Services\ProfileDirectoryService;
use App\Services\ResolutionWindowService;
use App\Services\TeacherReportPdfService;
use App\Support\DateFilter;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class TeacherPortalController extends Controller
{
    public function __construct(
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly DualNotificationService $notificationService,
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly ProfileDirectoryService $profileService,
        private readonly CrossWingBreakAnalysisService $breakService,
        private readonly DspService $dspService,
        private readonly PenaltyLedgerService $penaltyService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    public function schedule(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty.homeCampus', 'faculty.campusAssignments.campus']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();
        $requestedDate = trim((string) $request->query('date', ''));
        $date = ($requestedDate !== '' && Carbon::canBeCreatedFromFormat($requestedDate, 'Y-m-d'))
            ? $requestedDate
            : $todayIst;
        $isTeacherViewer = $user->isTeacher() && ! $user->isAdminHead();
        $isFutureLocked = $isTeacherViewer && $date > $tomorrowIst;
        $isTomorrowPreview = $date === $tomorrowIst;

        $window = $this->windowService->windowForDate($date);

        $alertsQuery = NotificationLog::query()
            ->with(['faculty', 'user'])
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('sent_at')
            ->orderByDesc('id');
        if ($isTeacherViewer) {
            $alertsQuery->where(function ($q) use ($tomorrowIst): void {
                $q->whereNull('schedule_date')
                    ->orWhere(fn ($sq) => DateFilter::lte($sq, 'schedule_date', $tomorrowIst));
            });
        }
        $alerts = $alertsQuery->limit(15)->get();

        $facultyNotices = TeacherNotice::query()
            ->activeForProfileAndReports()
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('id')
            ->limit(500)
            ->get(['id', 'notice_date', 'reply_due_date', 'acknowledged_at', 'reply_status']);
        $noticesCount = $facultyNotices->count();
        $openNoticesCount = $facultyNotices->filter(
            static fn (TeacherNotice $n): bool => $n->timelineSummary($todayIst)['is_reply_window_open']
        )->count();

        $isOwnerTeacher = $user->isTeacher() && $user->faculty?->id === $faculty->id;

        $calService = app(\App\Services\AcademicCalendarService::class);
        $activeCalDay = $calService->activeDayOnDate($date, $faculty->home_campus_id ? (int) $faculty->home_campus_id : null);
        $serializedCalDay = $activeCalDay !== null ? $calService->serializeDay($activeCalDay) : null;

        if ($isFutureLocked) {
            return response()->json([
                'success' => true,
                'data' => [
                    'schedule_date' => $date,
                    'calendar_day' => $serializedCalDay,
                    'today_ist' => $todayIst,
                    'tomorrow_ist' => $tomorrowIst,
                    'is_tomorrow_preview' => false,
                    'future_locked' => true,
                    'is_teacher_owner' => $isOwnerTeacher,
                    'window' => $this->serializeWindow($window),
                    'eod_window' => $this->windowService->eodWindowForDate($date, null, $faculty->id),
                    'daily_eod_report' => null,
                    'daily_pattern' => null,
                    'faculty' => $faculty,
                    'profile' => $this->profileService->serializeFacultyProfile($faculty, $user, true),
                    'summary' => null,
                    'penalty_summary' => $this->penaltyService->summaryForFaculty($faculty->id, substr($date, 0, 7)),
                    'notices_count' => $noticesCount,
                    'open_notices_count' => $openNoticesCount,
                    'tasks' => [],
                    'alerts' => $alerts,
                ],
            ]);
        }

        $activeLeave = $this->leaveService->activeFacultyLeave($faculty->id, $date);
        $leaveMap = $this->leaveService->activeLeavesMapForDate($date);

        $tasksQuery = FacultyDprTask::query()
            ->with([
                'campus',
                'creditCampus',
                'building',
                'room',
                'faculty:id,faculty_code,name',
                'substituteFaculty:id,faculty_code,name',
                'ocsSlot:id,last_change_note',
                'monitoringLog.substituteFaculty',
                'eodTeachingLog',
                'objections.reviewer',
            ])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $faculty->id));
                if (\App\Services\EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($isTeacherViewer, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderBy('start_time');
        $allFetchedTasks = DateFilter::eq($tasksQuery, 'schedule_date', $date)->get();
        \App\Services\EffectiveSegmentResolver::preloadActiveSegments($allFetchedTasks);
        $ownTasks = $allFetchedTasks->where('faculty_id', $faculty->id)->values();
        $tasks = $allFetchedTasks->values();
        $weeklyFreqByTask = \App\Services\WeeklySlotFrequencyService::buildMapForTasks(
            $tasks,
            (int) $faculty->id,
            null,
            $isTeacherViewer,
            $isTeacherViewer ? $tomorrowIst : null,
        );

        $dspSessionsByTask = collect();
        if (Schema::hasTable('dsp_lecture_sessions') && $tasks->isNotEmpty()) {
            $dspSessionsByTask = \App\Models\DspLectureSession::query()
                ->whereIn('dpr_task_id', $tasks->pluck('id')->all())
                ->orderBy('id')
                ->get()
                ->groupBy('dpr_task_id');
        }

        $segmentEodsByTask = collect();
        if (\App\Services\EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions') && $tasks->isNotEmpty()) {
            $shiftedIds = $tasks
                ->filter(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false))
                ->pluck('id')
                ->all();
            if ($shiftedIds !== []) {
                $segmentEodsByTask = \App\Models\SegmentEodSubmission::query()
                    ->whereIn('dpr_task_id', $shiftedIds)
                    ->where('faculty_id', $faculty->id)
                    ->orderByDesc('submitted_at')
                    ->orderByDesc('id')
                    ->get()
                    ->groupBy('dpr_task_id');
            }
        }

        $dayAnalysis = $this->breakService->analyzeDayTasks($tasks, null, $date, (int) $faculty->id);
        $analytics = $this->dutyService->buildDailyAnalytics($date, null, $faculty->id, $isTeacherViewer);
        $rawSummary = collect($analytics['faculty_audits'])->firstWhere('faculty_id', $faculty->id);
        $summary = $rawSummary;
        if (is_array($rawSummary)) {
            $hasAnyShifted = $tasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
            $pureMins = ($isTeacherViewer && ! $hasAnyShifted)
                ? CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($ownTasks)
                : (int) ($rawSummary['pure_class_minutes'] ?? $dayAnalysis['active_unique_minutes'] ?? 0);
            $lunchTravelMins = (int) ($dayAnalysis['lunch_travel_minutes'] ?? $rawSummary['lunch_travel_minutes'] ?? 0);
            $directTravelMins = (int) ($dayAnalysis['direct_travel_minutes'] ?? $rawSummary['direct_travel_minutes'] ?? 0);
            $transitMins = (int) ($dayAnalysis['cross_wing_transit_minutes'] ?? $rawSummary['cross_wing_transit_minutes'] ?? 0);
            $totalDutyMins = $pureMins + $transitMins;
            if ($isTeacherViewer) {
                if ($hasAnyShifted) {
                    $summary['task_count'] = $tasks->filter(
                        fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $date)
                            && \App\Services\EffectiveSegmentResolver::taskHasActiveFaculty($t, (int) $faculty->id)
                    )->count();
                    $summary['raw_scheduled_minutes'] = $pureMins;
                } else {
                    $summary['task_count'] = $ownTasks->filter(fn (FacultyDprTask $t): bool => TaskTypeOption::countsTowardDutyHoursFor($t->task_type, $date))->count();
                    $summary['raw_scheduled_minutes'] = (int) $ownTasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
                }
            }
            $summary['pure_class_minutes'] = $pureMins;
            $summary['lunch_travel_minutes'] = $lunchTravelMins;
            $summary['direct_travel_minutes'] = $directTravelMins;
            $summary['cross_wing_transit_minutes'] = $transitMins;
            $summary['room_break_minutes'] = 0;
            $summary['effective_duty_minutes'] = $totalDutyMins;
            $summary['effective_duty_hours'] = round($totalDutyMins / 60, 2);
            $summary['gap_credit_minutes'] = 0;
            $auditedNorm = (bool) ($rawSummary['audited_for_norm'] ?? false);
            $normMins = (int) ($rawSummary['norm_minutes'] ?? 0);
            $defMin = $auditedNorm ? max(0, $normMins - $totalDutyMins) : 0;
            $summary['deficit_minutes'] = $defMin;
            $summary['deficit_hours'] = round($defMin / 60, 2);
        }

        $teacherPattern = [
            'first_start' => $dayAnalysis['daily_pattern']['first_start'] ?? null,
            'last_end' => $dayAnalysis['daily_pattern']['last_end'] ?? null,
            'class_slots_count' => $ownTasks->filter(fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type))->count(),
            'pure_class_minutes' => (int) ($summary['pure_class_minutes'] ?? $dayAnalysis['active_unique_minutes']),
            'cross_wing_transit_minutes' => (int) ($dayAnalysis['cross_wing_transit_minutes'] ?? 0),
            'lunch_travel_minutes' => (int) ($dayAnalysis['lunch_travel_minutes'] ?? 0),
            'direct_travel_minutes' => (int) ($dayAnalysis['direct_travel_minutes'] ?? 0),
            'lunch_source' => $dayAnalysis['lunch_source'] ?? 'WING_POLICY',
            'lunch_window' => $dayAnalysis['lunch_window'],
            'lunch_break_enabled' => (bool) ($dayAnalysis['lunch_break_enabled'] ?? true),
            'lunch_break_tracking' => $dayAnalysis['lunch_break_tracking'] ?? null,
            'morning_breaks' => $dayAnalysis['morning_breaks'] ?? [],
            'campuses' => $dayAnalysis['wings_covered'] ?? [],
            'blocks' => array_map(fn (array $b): array => [
                'kind' => match ($b['kind']) {
                    'WING_TRAVEL', 'LUNCH_AS_TRAVEL', 'LUNCH_AND_WING_TRAVEL' => 'CROSS_WING_TRAVEL',
                    'MID_BREAK_GAP', 'EXCESS_GAP', 'PRE_LUNCH_GAP', 'FREE_GAP', 'LUNCH_AND_FREE_GAP' => 'FREE_WINDOW',
                    default => $b['kind'],
                },
                'start' => $b['start'],
                'end' => $b['end'],
                'minutes' => $b['minutes'],
                'label' => match ($b['kind']) {
                    'LUNCH_AS_TRAVEL' => 'Lunch Break + Wing Transfer',
                    'LUNCH_AND_WING_TRAVEL' => 'Lunch + Wing Transfer',
                    'WING_TRAVEL' => 'Wing Transfer',
                    'MID_BREAK_GAP', 'EXCESS_GAP', 'PRE_LUNCH_GAP', 'FREE_GAP', 'LUNCH_AND_FREE_GAP' => 'Free Window',
                    default => $b['label'],
                },
                'campus_code' => $b['campus_code'],
            ], $dayAnalysis['daily_pattern']['blocks'] ?? []),
        ];

        $dailyEodQuery = TeacherDailyEodReport::query()
            ->with('submittedBy:id,name,role')
            ->where('faculty_id', $faculty->id);
        $dailyEodReport = DateFilter::eq($dailyEodQuery, 'schedule_date', $date)->first();

        $teacherDspPlans = [];
        if (Schema::hasTable('dsp_plans')) {
            $hasOwnerCol = Schema::hasColumn('dsp_plans', 'owner_faculty_id');
            if ($hasOwnerCol) {
                $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
                $teacherDspPlans = \App\Models\DspPlan::query()
                    ->with($hasMasterCol ? ['campus:id,code', 'masterPlan:id,title'] : ['campus:id,code'])
                    ->where('status', 'ACTIVE')
                    ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
                    ->where('owner_faculty_id', $faculty->id)
                    ->orderByDesc('id')
                    ->get($hasMasterCol
                        ? ['id', 'campus_id', 'batch_id', 'batch_display', 'class_label', 'master_plan_id', 'subject', 'title', 'total_lectures']
                        : ['id', 'campus_id', 'batch_id', 'batch_display', 'subject', 'title', 'total_lectures'])
                    ->map(static fn ($p): array => [
                        'id' => (int) $p->id,
                        'campus_id' => (int) $p->campus_id,
                        'campus_code' => $p->campus?->code,
                        'batch_id' => $p->batch_id ? (int) $p->batch_id : null,
                        'batch_display' => $p->batch_display,
                        'class_label' => $hasMasterCol ? $p->class_label : null,
                        'master_plan_id' => $hasMasterCol ? $p->master_plan_id : null,
                        'master_plan_title' => ($hasMasterCol && $p->relationLoaded('masterPlan')) ? $p->masterPlan?->title : null,
                        'subject' => $p->subject,
                        'title' => $p->title,
                        'total_lectures' => (int) $p->total_lectures,
                    ])
                    ->values()
                    ->all();
            }
        }

        $dspMemo = [];

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_date' => $date,
                'calendar_day' => $serializedCalDay,
                'today_ist' => $todayIst,
                'tomorrow_ist' => $tomorrowIst,
                'is_tomorrow_preview' => $isTomorrowPreview,
                'is_tomorrow_final_plan' => $isTomorrowPreview,
                'schedule_day_num' => Carbon::createFromFormat('Y-m-d', $date, 'Asia/Kolkata')?->dayOfWeekIso,
                'teacher_note' => TeacherReportPdfService::SCHEDULE_CHANGE_NOTE,
                'future_locked' => false,
                'is_teacher_owner' => $isOwnerTeacher,
                'teacher_dsp_plans' => $teacherDspPlans,
                'active_leave' => $activeLeave ? [
                    'id' => $activeLeave->id,
                    'leave_date' => $activeLeave->leave_date->toDateString(),
                    'leave_type' => $activeLeave->leave_type,
                    'leave_scope' => $activeLeave->leave_scope ?: 'FULL_DAY',
                    'scope_label' => $activeLeave->scopeLabel(),
                    'start_time' => $activeLeave->start_time ? substr((string) $activeLeave->start_time, 0, 5) : null,
                    'end_time' => $activeLeave->end_time ? substr((string) $activeLeave->end_time, 0, 5) : null,
                    'status' => $activeLeave->status,
                    'reason' => $activeLeave->reason,
                ] : null,
                'window' => $this->serializeWindow($window),
                'eod_window' => $this->windowService->eodWindowForDate($date, null, $faculty->id),
                'daily_eod_report' => $dailyEodReport,
                'daily_pattern' => $teacherPattern,
                'faculty' => $faculty,
                'profile' => $this->profileService->serializeFacultyProfile($faculty, $user, true),
                'summary' => $summary,
                'penalty_summary' => $this->penaltyService->summaryForFaculty($faculty->id, substr($date, 0, 7)),
                'notices_count' => $noticesCount,
                'open_notices_count' => $openNoticesCount,
                'tasks' => $tasks->map(function (FacultyDprTask $t) use ($date, $isOwnerTeacher, $window, $faculty, $leaveMap, $dspSessionsByTask, $segmentEodsByTask, $weeklyFreqByTask, &$dspMemo): array {
                    $nowIst = now('Asia/Kolkata');
                    $taskEndAt = Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $date.' '.substr((string) $t->end_time, 0, 8),
                        'Asia/Kolkata'
                    );
                    $hasPendingResolution = $t->objections->contains(
                        fn (PunctualityObjection $o): bool => $o->status === ObjectionStatus::PENDING_AH
                    );
                    $slotCompleted = $nowIst->greaterThanOrEqualTo($taskEndAt);
                    $isBreakTask = CrossWingBreakAnalysisService::isBreakSlot($t->task_type);
                    $rawDayRule = strtoupper(trim((string) ($t->day_rule ?? '')));
                    $freqLabel17 = $weeklyFreqByTask[(int) $t->id]['day_numbers_label'] ?? null;
                    $dayCode17 = $isBreakTask
                        ? null
                        : (($rawDayRule === '' || $rawDayRule === 'DAILY') && ! empty($freqLabel17)
                            ? (string) $freqLabel17
                            : \App\Services\WeeklySlotFrequencyService::formatDayRuleAsNumbers($t->day_rule, $date));
                    $isSubstituteDuty = $t->faculty_id !== $faculty->id
                        && ($t->substitute_faculty_id === $faculty->id || $t->monitoringLog?->substitute_faculty_id === $faculty->id);
                    $rowLeave = $t->faculty_id !== null && ! $isBreakTask
                        ? $this->leaveService->matchLeaveFromMap($leaveMap, (int) $t->faculty_id, null, $date, (string) $t->start_time, (string) $t->end_time)
                        : null;
                    $subFacIdOnRow = $t->monitoringLog?->substitute_faculty_id ?? $t->substitute_faculty_id;
                    $coveredByOtherOnLeave = ! $isSubstituteDuty
                        && $rowLeave !== null
                        && $subFacIdOnRow !== null
                        && (int) $subFacIdOnRow !== (int) $faculty->id;
                    $canRaiseResolution = $isOwnerTeacher
                        && ! $coveredByOtherOnLeave
                        && ! $window['is_finalized']
                        && ! $isBreakTask
                        && $slotCompleted
                        && ! $hasPendingResolution;
                    $resolutionBlockReason = match (true) {
                        $coveredByOtherOnLeave => 'Covered by substitute during leave',
                        $window['is_finalized'] => 'Week finalized after Monday cutoff',
                        $isBreakTask => 'Break slot (no resolution needed)',
                        ! $slotCompleted => 'Wait until '.substr((string) $t->end_time, 0, 5).' IST',
                        $hasPendingResolution => 'Pending review in progress',
                        ! $isOwnerTeacher => 'Owner teacher account only',
                        default => null,
                    };

                    return [
                        'id' => $t->id,
                        'ocs_slot_id' => $t->ocs_slot_id,
                        'campus_code' => $t->campus?->code,
                        'credit_campus_code' => $t->creditCampus?->code,
                        'building_code' => $t->building?->code,
                        'room_no' => $t->room?->room_no,
                        'batch_display' => $t->batch_display,
                        'short_class_label' => $t->short_class_label,
                        'subject' => $t->subject,
                        'topic_name' => $t->topic_name,
                        'planned_dsp_lecture_id' => $t->planned_dsp_lecture_id,
                        'faculty_id' => $t->faculty_id,
                        'faculty_code' => $t->faculty?->faculty_code,
                        'faculty_name' => $t->faculty?->name,
                        'substitute_faculty_id' => $t->substitute_faculty_id,
                        'substitute_faculty_code' => $t->substituteFaculty?->faculty_code,
                        'substitute_faculty_name' => $t->substituteFaculty?->name,
                        'admin_change_note' => $t->ocsSlot?->last_change_note,
                        'is_substitute_duty' => $isSubstituteDuty,
                        'covering_for_code' => $isSubstituteDuty ? $t->faculty?->faculty_code : null,
                        'covering_for_name' => $isSubstituteDuty ? $t->faculty?->name : null,
                        'faculty_on_leave' => $rowLeave !== null,
                        'leave_type' => $rowLeave?->leave_type,
                        'task_type' => $t->task_type,
                        'task_label' => TaskTypeOption::labelFor($t->task_type),
                        'task_color' => TaskTypeOption::colorFor($t->task_type),
                        'start_time' => substr((string) $t->start_time, 0, 5),
                        'end_time' => substr((string) $t->end_time, 0, 5),
                        'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                        'day_code_1_7' => $dayCode17,
                        'weekly_frequency' => $weeklyFreqByTask[(int) $t->id] ?? null,
                        'status' => $t->status->value,
                        'published_at' => $t->published_at?->toIso8601String(),
                        'has_fac_clash' => $t->has_fac_clash,
                        'has_room_clash' => $t->has_room_clash,
                        'has_batch_clash' => (bool) $t->has_batch_clash,
                        'clash_details' => $t->clash_details,
                        'is_completed_time' => $slotCompleted,
                        'can_raise_resolution' => $canRaiseResolution,
                        'resolution_block_reason' => $resolutionBlockReason,
                        'monitoring_log' => $t->monitoringLog ? [
                            'id' => $t->monitoringLog->id,
                            'status' => $t->monitoringLog->status->value,
                            'hui_activity' => $t->monitoringLog->hui_activity->value,
                            'actual_in_time' => $t->monitoringLog->effectiveTeacherInTime((string) $t->start_time),
                            'actual_out_time' => $t->monitoringLog->actual_out_time ? substr((string) $t->monitoringLog->actual_out_time, 0, 5) : null,
                            'credit_minutes' => (bool) ($t->has_mid_lecture_shift ?? false)
                                ? \App\Services\EffectiveSegmentResolver::creditMinutesForFacultyTask($t, (int) $faculty->id)
                                : $t->monitoringLog->credit_minutes,
                            'substitute_faculty_code' => $t->monitoringLog->substituteFaculty?->faculty_code,
                            'substitute_faculty_name' => $t->monitoringLog->substituteFaculty?->name,
                            'remark' => $t->monitoringLog->remark,
                        ] : null,
                        'eod_teaching_log' => (function () use ($t, $faculty, $segmentEodsByTask): mixed {
                            $isShiftedTask = (bool) ($t->has_mid_lecture_shift ?? false);
                            if (! $isShiftedTask) {
                                return $t->eodTeachingLog;
                            }
                            $viewerSegEod = $segmentEodsByTask->get($t->id, collect())->first();
                            if ($viewerSegEod !== null) {
                                $isPrimaryOwner = $t->eodTeachingLog !== null && (int) $t->eodTeachingLog->faculty_id === (int) $faculty->id;

                                return [
                                    'id' => $viewerSegEod->id,
                                    'dpr_task_id' => $t->id,
                                    'faculty_id' => (int) $faculty->id,
                                    'eod_status' => $viewerSegEod->eod_status,
                                    'topic_name' => $viewerSegEod->topic_taught,
                                    'lecture_no' => $isPrimaryOwner ? $t->eodTeachingLog->lecture_no : null,
                                    'test_name' => $isPrimaryOwner ? $t->eodTeachingLog->test_name : null,
                                    'remarks' => $viewerSegEod->remarks,
                                    'is_auto_accepted' => true,
                                    'submitted_at' => $viewerSegEod->submitted_at?->toIso8601String(),
                                    'saved_as_segment' => true,
                                ];
                            }
                            if ($t->eodTeachingLog !== null && (int) $t->eodTeachingLog->faculty_id !== (int) $faculty->id) {
                                return null;
                            }

                            return $t->eodTeachingLog;
                        })(),
                        'eod_dsp_selection' => (function () use ($dspSessionsByTask, $t): ?array {
                            $rows = $dspSessionsByTask->get($t->id, collect());
                            if ($rows->isEmpty()) {
                                return null;
                            }
                            $first = $rows->first();

                            $coveredPaths = [];
                            $topicProgressMap = [];
                            foreach ($rows as $row) {
                                $rawCovered = is_array($row->covered_topic_paths_json ?? null) ? $row->covered_topic_paths_json : [];
                                foreach ($rawCovered as $path) {
                                    $trimmed = trim((string) $path);
                                    if ($trimmed !== '') {
                                        $coveredPaths[] = "L{$row->dsp_lecture_id}::{$trimmed}";
                                    }
                                }
                                $rawTopicProg = is_array($row->topic_progress_json ?? null) ? $row->topic_progress_json : [];
                                foreach ($rawTopicProg as $path => $pct) {
                                    $trimmed = trim((string) $path);
                                    if ($trimmed !== '' && is_numeric($pct)) {
                                        $scopedKey = str_starts_with($trimmed, "L{$row->dsp_lecture_id}::")
                                            ? $trimmed
                                            : "L{$row->dsp_lecture_id}::{$trimmed}";
                                        $topicProgressMap[$scopedKey] = max(0, min(100, (int) round((float) $pct)));
                                    }
                                }
                            }

                            return [
                                'dsp_lecture_ids' => $rows->pluck('dsp_lecture_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(),
                                'session_outcome' => (string) ($first->session_outcome ?: 'COMPLETED'),
                                'actual_minutes' => (int) $rows->sum('actual_minutes'),
                                'progress_pct_delta' => (int) ($first->progress_pct_delta ?? 100),
                                'remaining_subtopic' => $first->remaining_subtopic,
                                'covered_topic_paths' => array_values(array_unique($coveredPaths)),
                                'topic_progress' => $topicProgressMap,
                                'delay_reason_code' => $first->delay_reason_code,
                            ];
                        })(),
                        'dsp_progress' => $isBreakTask ? null : $this->dspService->resolveTargetForTask($t, $dspMemo),
                        'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                        'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($t),
                        'objections' => $t->objections->map(fn (PunctualityObjection $o): array => $this->serializeObjection($o))->values()->all(),
                    ];
                })->values()->all(),
                'alerts' => $alerts,
            ],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $isTeacherViewer = $user->isTeacher() && ! $user->isAdminHead();
        $rawFrom = trim((string) $request->query('date_from', ''));
        $rawTo = trim((string) $request->query('date_to', ''));
        $historyTo = ($rawTo !== '' && Carbon::canBeCreatedFromFormat($rawTo, 'Y-m-d')) ? $rawTo : $todayIst;
        if ($isTeacherViewer && $historyTo > $todayIst) {
            $historyTo = $todayIst;
        }
        $historyFrom = ($rawFrom !== '' && Carbon::canBeCreatedFromFormat($rawFrom, 'Y-m-d'))
            ? $rawFrom
            : Carbon::createFromFormat('Y-m-d', $historyTo, 'Asia/Kolkata')->subDays(365)->toDateString();
        if ($historyFrom > $historyTo) {
            [$historyFrom, $historyTo] = [$historyTo, $historyFrom];
        }
        $hFromC = Carbon::createFromFormat('Y-m-d', $historyFrom, 'Asia/Kolkata');
        $hToC = Carbon::createFromFormat('Y-m-d', $historyTo, 'Asia/Kolkata');
        if ($hFromC && $hToC && $hFromC->diffInDays($hToC) > 366) {
            $historyFrom = $hToC->copy()->subDays(366)->toDateString();
        }

        $tasksQuery = FacultyDprTask::query()
            ->with(['monitoringLog', 'eodTeachingLog'])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id)
                    ->orWhereHas('monitoringLog', fn ($mq) => $mq->where('substitute_faculty_id', $faculty->id));
                if (\App\Services\EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($isTeacherViewer, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->orderByDesc('schedule_date')
            ->orderBy('start_time');
        DateFilter::range($tasksQuery, 'schedule_date', $historyFrom, $historyTo);
        $tasks = $tasksQuery->get();
        \App\Services\EffectiveSegmentResolver::preloadActiveSegments($tasks);

        $historySegEodsByTask = collect();
        if (\App\Services\EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions') && $tasks->isNotEmpty()) {
            $shiftedTaskIds = $tasks
                ->filter(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false))
                ->pluck('id')
                ->all();
            if ($shiftedTaskIds !== []) {
                $historySegEodsByTask = \App\Models\SegmentEodSubmission::query()
                    ->whereIn('dpr_task_id', $shiftedTaskIds)
                    ->where('faculty_id', $faculty->id)
                    ->get()
                    ->groupBy('dpr_task_id');
            }
        }

        $objectionsByDate = DateFilter::range(
            PunctualityObjection::query()->where('faculty_id', $faculty->id),
            'week_start_date',
            $historyFrom,
            $historyTo,
        )
            ->get()
            ->groupBy(fn (PunctualityObjection $o): string => $o->task_date?->toDateString() ?? $o->week_start_date->toDateString())
            ->when($isTeacherViewer, fn ($c) => $c->filter(fn ($_, string $d): bool => $d <= $todayIst));

        $noticesByDate = DateFilter::range(
            TeacherNotice::query()
                ->activeForProfileAndReports()
                ->where('faculty_id', $faculty->id),
            'notice_date',
            $historyFrom,
            $historyTo,
        )
            ->get()
            ->groupBy(fn (TeacherNotice $n): string => $n->notice_date->toDateString())
            ->when($isTeacherViewer, fn ($c) => $c->filter(fn ($_, string $d): bool => $d <= $todayIst));

        $groupedTasks = $tasks->groupBy(fn (FacultyDprTask $t): string => $t->schedule_date->toDateString());
        $allDates = $groupedTasks->keys()
            ->merge($objectionsByDate->keys())
            ->merge($noticesByDate->keys())
            ->unique()
            ->sortDesc()
            ->values();

        $dailyHistory = [];
        $weeklyBuckets = [];

        foreach ($allDates as $dateStr) {
            $dayTasks = $groupedTasks->get($dateStr, collect());
            $reportableDayTasks = $dayTasks->filter(
                fn (FacultyDprTask $t): bool => ! CrossWingBreakAnalysisService::isBreakSlot($t->task_type)
            );
            $window = $this->windowService->windowForDate($dateStr);

            $heldCount = $reportableDayTasks->filter(fn (FacultyDprTask $t): bool => $t->monitoringLog?->status?->value === 'HELD')->count();
            $eodDoneCount = $reportableDayTasks->filter(function (FacultyDprTask $t) use ($faculty, $historySegEodsByTask): bool {
                if ((bool) ($t->has_mid_lecture_shift ?? false)) {
                    return $historySegEodsByTask->has($t->id)
                        || ($t->eodTeachingLog !== null && (int) $t->eodTeachingLog->faculty_id === (int) $faculty->id);
                }

                return $t->eodTeachingLog !== null;
            })->count();
            $dayHasShifted = $reportableDayTasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
            if ($dayHasShifted) {
                $intervals = [];
                foreach ($reportableDayTasks as $dt) {
                    foreach (\App\Services\EffectiveSegmentResolver::activeSegmentsForTask($dt) as $seg) {
                        if ($seg['assigned_faculty_id'] === null || (int) $seg['assigned_faculty_id'] !== (int) $faculty->id) {
                            continue;
                        }
                        if (in_array($seg['segment_kind'], [
                            \App\Models\FacultyDprTaskSegment::KIND_SELF_STUDY_REMAINDER,
                            \App\Models\FacultyDprTaskSegment::KIND_CANCELLED_REMAINDER,
                        ], true)) {
                            continue;
                        }
                        if ($seg['end_min'] > $seg['start_min']) {
                            $intervals[] = [$seg['start_min'], $seg['end_min']];
                        }
                    }
                }
                usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $merged = [];
                foreach ($intervals as $iv) {
                    if ($merged === [] || $iv[0] > $merged[count($merged) - 1][1]) {
                        $merged[] = $iv;
                    } else {
                        $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $iv[1]);
                    }
                }
                $scheduledMinutes = array_reduce($merged, static fn (int $sum, array $iv): int => $sum + ($iv[1] - $iv[0]), 0);
            } else {
                $scheduledMinutes = CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($reportableDayTasks);
            }
            $creditMinutes = (int) $reportableDayTasks->sum(
                fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t, $faculty->id)
            );
            $objCount = $objectionsByDate->get($dateStr, collect())->count();
            $noticeCount = $noticesByDate->get($dateStr, collect())->count();

            $dailyHistory[] = [
                'date' => $dateStr,
                'day_name' => $window['day_name'],
                'week_start' => $window['week_start'],
                'week_label' => $window['week_label'],
                'resolution_deadline_label' => $window['resolution_deadline_label'],
                'is_finalized' => $window['is_finalized'],
                'tasks_count' => $reportableDayTasks->count(),
                'held_count' => $heldCount,
                'eod_done_count' => $eodDoneCount,
                'scheduled_hours' => round($scheduledMinutes / 60, 2),
                'credited_hours' => round($creditMinutes / 60, 2),
                'objections_count' => $objCount,
                'notices_count' => $noticeCount,
            ];

            $wk = $window['week_start'];
            if (! isset($weeklyBuckets[$wk])) {
                $weeklyBuckets[$wk] = [
                    'week_start' => $wk,
                    'week_end' => $window['week_end'],
                    'week_label' => $window['week_label'],
                    'resolution_deadline_label' => $window['resolution_deadline_label'],
                    'is_finalized' => $window['is_finalized'],
                    'days_count' => 0,
                    'tasks_count' => 0,
                    'held_count' => 0,
                    'scheduled_minutes' => 0,
                    'credit_minutes' => 0,
                    'objections_count' => 0,
                    'notices_count' => 0,
                ];
            }
            $weeklyBuckets[$wk]['days_count']++;
            $weeklyBuckets[$wk]['tasks_count'] += $reportableDayTasks->count();
            $weeklyBuckets[$wk]['held_count'] += $heldCount;
            $weeklyBuckets[$wk]['scheduled_minutes'] += $scheduledMinutes;
            $weeklyBuckets[$wk]['credit_minutes'] += $creditMinutes;
            $weeklyBuckets[$wk]['objections_count'] += $objCount;
            $weeklyBuckets[$wk]['notices_count'] += $noticeCount;
        }

        $weeks = array_values(array_map(fn (array $w): array => [
            'week_start' => $w['week_start'],
            'week_end' => $w['week_end'],
            'week_label' => $w['week_label'],
            'resolution_deadline_label' => $w['resolution_deadline_label'],
            'is_finalized' => $w['is_finalized'],
            'days_count' => $w['days_count'],
            'tasks_count' => $w['tasks_count'],
            'held_count' => $w['held_count'],
            'scheduled_hours' => round($w['scheduled_minutes'] / 60, 2),
            'credited_hours' => round($w['credit_minutes'] / 60, 2),
            'objections_count' => $w['objections_count'],
            'notices_count' => $w['notices_count'],
        ], $weeklyBuckets));

        return response()->json([
            'success' => true,
            'data' => [
                'daily_history' => $dailyHistory,
                'weekly_summaries' => $weeks,
            ],
        ]);
    }

    public function resolutions(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $items = PunctualityObjection::query()
            ->with(['dprTask.campus', 'dprTask.room', 'monitoringLog', 'reviewer'])
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $items->map(fn (PunctualityObjection $o): array => $this->serializeObjection($o))->values()->all(),
        ]);
    }

    public function submitResolution(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        if (! $user->isTeacher() || $user->faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'Only a Teacher account can submit a resolution inside the Teacher Portal.',
            ], 403);
        }

        $data = $request->validate([
            'dpr_task_id' => ['required', 'integer', 'exists:faculty_dpr_tasks,id'],
            'resolution_type' => ['required', 'in:TIMING_ERROR,SCHEDULE_ERROR,CREDIT_DISPUTE,STATUS_ERROR'],
            'reason_text' => ['required', 'string', 'min:5', 'max:1000'],
            'requested_status' => ['nullable', 'in:HELD,NAHI_HUA,CHHUTTI,CANCELLED'],
            'requested_in_time' => ['nullable', 'date_format:H:i'],
            'requested_out_time' => ['nullable', 'date_format:H:i', 'after:requested_in_time'],
        ]);

        /** @var FacultyDprTask $task */
        $task = FacultyDprTask::query()
            ->with(['monitoringLog', 'campus', 'room'])
            ->findOrFail((int) $data['dpr_task_id']);

        $subFacId = $task->monitoringLog?->substitute_faculty_id ?? $task->substitute_faculty_id;
        $isSubRequester = $subFacId !== null && (int) $subFacId === (int) $user->faculty->id;
        $isMainRequester = (int) $task->faculty_id === (int) $user->faculty->id;
        if (! $isMainRequester && ! $isSubRequester) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: you can request resolutions only on your own or assigned substitute schedule tasks.',
            ], 403);
        }

        if ($task->status !== ScheduleStatus::PUBLISHED) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: Unpublished or cancelled slots cannot receive resolution requests.',
            ], 422);
        }

        $taskDate = $task->schedule_date->toDateString();
        $resHoliday = app(AcademicCalendarService::class)->activeDayOnDate($taskDate, $task->campus_id ? (int) $task->campus_id : null);
        if ($resHoliday !== null && $resHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$taskDate} is marked as {$resHoliday->day_type} ({$resHoliday->title}). Resolutions are paused during full-day holidays.",
            ], 422);
        }

        if ($isMainRequester && ! $isSubRequester && $subFacId !== null && (int) $subFacId !== (int) $user->faculty->id) {
            $ownerLeave = $this->leaveService->activeFacultyLeave((int) $task->faculty_id, $taskDate, (string) $task->start_time, (string) $task->end_time);
            if ($ownerLeave !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'You were on approved leave and this slot was covered by a substitute teacher. Only the teacher who took the class can raise a resolution.',
                ], 422);
            }
        }
        $window = $this->windowService->windowForDate($taskDate);

        if ($window['is_finalized']) {
            return response()->json([
                'success' => false,
                'message' => "This week ({$window['week_label']}) is finalized after the Monday cutoff ({$window['resolution_deadline_label']}). Past data is locked.",
            ], 423);
        }

        if (CrossWingBreakAnalysisService::isBreakSlot($task->task_type)) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: Break / lunch slots cannot have attendance or timing resolutions.',
            ], 422);
        }

        $nowIst = now('Asia/Kolkata');
        $taskEndAt = Carbon::createFromFormat(
            'Y-m-d H:i:s',
            $taskDate.' '.substr((string) $task->end_time, 0, 8),
            'Asia/Kolkata'
        );
        if ($nowIst->lessThan($taskEndAt)) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: You cannot submit a resolution before the scheduled slot completes (ends at '.substr((string) $task->end_time, 0, 5)." IST on {$taskDate}).",
            ], 422);
        }

        $objection = DB::transaction(function () use ($task, $user, $taskDate, $window, $data): ?PunctualityObjection {
            $existingPending = PunctualityObjection::query()
                ->where('dpr_task_id', $task->id)
                ->where('status', ObjectionStatus::PENDING_AH->value)
                ->lockForUpdate()
                ->exists();

            if ($existingPending) {
                return null;
            }

            return PunctualityObjection::query()->create([
                'monitoring_log_id' => $task->monitoringLog?->id,
                'dpr_task_id' => $task->id,
                'faculty_id' => $user->faculty->id,
                'task_date' => $taskDate,
                'week_start_date' => $window['week_start'],
                'resolution_type' => $data['resolution_type'],
                'reason_text' => trim((string) $data['reason_text']),
                'requested_status' => $data['requested_status'] ?? null,
                'requested_in_time' => isset($data['requested_in_time']) ? $data['requested_in_time'].':00' : null,
                'requested_out_time' => isset($data['requested_out_time']) ? $data['requested_out_time'].':00' : null,
                'status' => ObjectionStatus::PENDING_AH->value,
                'auto_accept_deadline' => $window['deadline_carbon']->copy()->setTimezone(config('app.timezone', 'UTC')),
            ]);
        });

        if ($objection === null) {
            return response()->json([
                'success' => false,
                'message' => 'A pending resolution request already exists for this slot.',
            ], 409);
        }

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'PunctualityObjection',
            'entity_id' => $objection->id,
            'action' => 'SUBMIT_TEACHER_RESOLUTION',
            'new_values' => $objection->toArray(),
            'reason' => $objection->reason_text,
        ]);

        $slotTime = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
        $changes = [
            ['field' => 'Resolution Type', 'old' => '—', 'new' => $data['resolution_type']],
            ['field' => 'Slot', 'old' => "{$taskDate} · {$slotTime}", 'new' => $task->room?->room_no ?? ($task->campus?->code ?? 'COMMON')],
        ];
        if (! empty($data['requested_in_time']) || ! empty($data['requested_out_time'])) {
            $reqIn = $data['requested_in_time'] ?? '—';
            $reqOut = $data['requested_out_time'] ?? '—';
            $changes[] = ['field' => 'Requested Timing', 'old' => $task->monitoringLog?->actual_in_time ? substr((string) $task->monitoringLog->actual_in_time, 0, 5) : '—', 'new' => "{$reqIn}–{$reqOut}"];
        }

        // Notify Admin Incharges so resolution reaches Admin Queue
        $admins = User::query()
            ->with('pushSubscriptions')
            ->where('role', UserRole::ADMIN_HEAD->value)
            ->where('is_active', true)
            ->get();

        foreach ($admins as $adminUser) {
            $this->notificationService->notifyChange(
                faculty: $user->faculty,
                targetUser: $adminUser,
                scheduleDate: $taskDate,
                eventType: 'RESOLUTION_REQUESTED',
                eventLabel: 'Resolution Request',
                title: "Resolution Request from {$user->faculty->faculty_code}",
                reason: $objection->reason_text,
                changes: $changes,
                actor: $user,
                targetUrl: '/resolutions',
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Resolution request submitted to Admin Incharge.',
            'data' => $this->serializeObjection($objection->fresh(['dprTask.campus', 'dprTask.room', 'monitoringLog', 'reviewer'])),
        ], 201);
    }

    public function notices(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        app(\App\Services\PenaltyLedgerService::class)->activateExpiredNoticeLinkedEntries($faculty->id);

        $notices = TeacherNotice::query()
            ->activeForProfileAndReports()
            ->with([
                'campus.academicHeadUser',
                'faculty.homeCampus.academicHeadUser',
                'issuer',
                'ahReviewer',
                'objection',
                'template:id,name,slug',
                'penaltyRule:id,code,name,category,default_points',
                'penaltyEntries:id,teacher_notice_id,status,total_points',
            ])
            ->where('faculty_id', $faculty->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $notices->map(fn (TeacherNotice $n): array => $n->serializeForApi($todayIst))->values()->all(),
        ]);
    }

    public function acknowledgeNotice(Request $request, TeacherNotice $notice): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        if (! $user->isTeacher() || $user->faculty === null || (int) $notice->faculty_id !== (int) $user->faculty->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only the target teacher can acknowledge this notice.',
            ], 403);
        }

        $updates = [];
        if ($notice->acknowledged_at === null) {
            $updates['acknowledged_at'] = now();
        }
        if (($notice->reply_status ?? 'NONE') === 'NONE') {
            $updates['reply_status'] = 'ACKNOWLEDGED';
            $updates['teacher_replied_at'] = $notice->teacher_replied_at ?? now();
        }
        if ($updates !== []) {
            $notice->update($updates);
        }

        $fresh = $notice->fresh(['campus.academicHeadUser', 'faculty.homeCampus.academicHeadUser', 'issuer', 'ahReviewer', 'template:id,name,slug', 'penaltyRule:id,code,name,category,default_points', 'penaltyEntries:id,teacher_notice_id,status,total_points']);
        if ($fresh !== null) {
            app(\App\Services\PenaltyLedgerService::class)->syncNoticeOutcomeToPenalty($fresh, $user);
            $fresh->load(['penaltyEntries:id,teacher_notice_id,status,total_points']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Notice acknowledged and confirmed.',
            'data' => $fresh?->serializeForApi(now('Asia/Kolkata')->toDateString()),
        ]);
    }

    public function replyNotice(Request $request, TeacherNotice $notice): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        if (! $user->isTeacher() || $user->faculty === null || (int) $notice->faculty_id !== (int) $user->faculty->id) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only the target teacher can reply or raise an objection on this notice.',
            ], 403);
        }

        $data = $request->validate([
            'action' => ['required', 'in:OBJECTION,ACKNOWLEDGE'],
            'reply_text' => [
                Rule::requiredIf(fn (): bool => $request->input('action') === 'OBJECTION'),
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $action = (string) $data['action'];
        $replyText = trim((string) ($data['reply_text'] ?? ''));

        if ($action === 'OBJECTION' && mb_strlen($replyText) < 5) {
            return response()->json([
                'success' => false,
                'message' => 'Please explain your objection clearly (minimum 5 characters).',
            ], 422);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $conflictMessage = null;
        $deadlineMessage = null;

        DB::transaction(function () use ($notice, $user, $action, $replyText, $todayIst, &$conflictMessage, &$deadlineMessage): void {
            $locked = TeacherNotice::query()->whereKey($notice->id)->lockForUpdate()->first();
            if ($locked === null) {
                $conflictMessage = 'Notice not found.';

                return;
            }

            $currentStatus = strtoupper((string) ($locked->reply_status ?: 'NONE'));
            if ($currentStatus === 'NONE' && $locked->acknowledged_at !== null) {
                $currentStatus = 'ACKNOWLEDGED';
            }

            if ($currentStatus !== 'NONE') {
                $conflictMessage = 'A response or objection has already been recorded for this notice.';

                return;
            }

            $timeline = $locked->timelineSummary($todayIst);
            if ($action === 'OBJECTION' && $timeline['is_deadline_expired']) {
                $deadlineMessage = "Reply timeline ended on {$timeline['effective_reply_deadline_slash']}. Since no objection was submitted within the timeline, this notice stands confirmed.";

                return;
            }

            $oldValues = ['reply_status' => $locked->reply_status];
            if ($action === 'OBJECTION') {
                $locked->update([
                    'reply_status' => 'OBJECTION_PENDING',
                    'teacher_reply_text' => $replyText,
                    'teacher_replied_at' => now(),
                ]);
                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'TeacherNotice',
                    'entity_id' => $locked->id,
                    'action' => 'TEACHER_NOTICE_OBJECTION_SUBMITTED',
                    'old_values' => $oldValues,
                    'new_values' => ['reply_status' => 'OBJECTION_PENDING', 'teacher_reply_text' => $replyText],
                    'reason' => $replyText,
                ]);
            } else {
                $locked->update([
                    'acknowledged_at' => $locked->acknowledged_at ?? now(),
                    'reply_status' => 'ACKNOWLEDGED',
                    'teacher_reply_text' => $replyText !== '' ? $replyText : null,
                    'teacher_replied_at' => now(),
                ]);
                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'TeacherNotice',
                    'entity_id' => $locked->id,
                    'action' => 'TEACHER_NOTICE_ACKNOWLEDGED',
                    'old_values' => $oldValues,
                    'new_values' => ['reply_status' => 'ACKNOWLEDGED'],
                    'reason' => $replyText !== '' ? $replyText : 'Teacher accepted & acknowledged notice',
                ]);
            }
        });

        if ($conflictMessage !== null) {
            return response()->json(['success' => false, 'message' => $conflictMessage], 409);
        }
        if ($deadlineMessage !== null) {
            return response()->json(['success' => false, 'message' => $deadlineMessage], 422);
        }

        $fresh = $notice->fresh(['campus.academicHeadUser', 'faculty.homeCampus.academicHeadUser', 'issuer', 'ahReviewer', 'template:id,name,slug', 'penaltyRule:id,code,name,category,default_points', 'penaltyEntries:id,teacher_notice_id,status,total_points']);

        if ($action === 'ACKNOWLEDGE' && $fresh !== null) {
            app(\App\Services\PenaltyLedgerService::class)->syncNoticeOutcomeToPenalty($fresh, $user);
            $fresh->load(['penaltyEntries:id,teacher_notice_id,status,total_points']);
        }

        if ($action === 'OBJECTION' && $fresh !== null) {
            $wingId = $fresh->campus_id ?? $fresh->faculty?->home_campus_id;
            $ahRecipients = User::query()
                ->with('pushSubscriptions')
                ->where('is_active', true)
                ->where('role', UserRole::ADMIN_HEAD->value)
                ->when($wingId !== null, fn ($q) => $q->where(fn ($sq) => $sq->where('campus_id', $wingId)->orWhereNull('campus_id')))
                ->get();

            if ($fresh->issuer !== null && $fresh->issuer->is_active && ! $ahRecipients->contains('id', $fresh->issuer->id)) {
                $fresh->issuer->loadMissing('pushSubscriptions');
                $ahRecipients->push($fresh->issuer);
            }

            $notifySvc = app(DualNotificationService::class);
            foreach ($ahRecipients as $recipientUser) {
                $notifySvc->notifyChange(
                    faculty: $user->faculty,
                    targetUser: $recipientUser,
                    scheduleDate: $fresh->notice_date?->toDateString() ?? $todayIst,
                    eventType: 'TEACHER_NOTICE_OBJECTION',
                    eventLabel: 'Notice Objection Raised',
                    title: "{$user->faculty->faculty_code} objected on Notice: {$fresh->title}",
                    reason: $replyText,
                    changes: [
                        ['field' => 'Notice Ref', 'old' => 'ISSUED', 'new' => $fresh->reference_no ?: "#{$fresh->id}"],
                        ['field' => 'Objection Status', 'old' => 'OPEN', 'new' => 'PENDING AH APPROVAL'],
                    ],
                    actor: $user,
                    targetUrl: '/notices',
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => $action === 'OBJECTION'
                ? 'Your objection has been submitted to the Academic Head for review.'
                : 'Notice acknowledged and confirmed.',
            'data' => $fresh?->serializeForApi($todayIst),
        ]);
    }

    public function downloadReportPdf(Request $request): Response|JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $tomorrowIst = now('Asia/Kolkata')->addDay()->toDateString();
        $dateParam = (string) ($request->query('date') ?? $request->query('date_to') ?? $todayIst);
        $date = Carbon::canBeCreatedFromFormat($dateParam, 'Y-m-d') ? $dateParam : $todayIst;
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;
        $layout = strtolower(trim((string) $request->query('layout', 'full')));
        if (! in_array($layout, ['full', 'timetable_daily', 'timetable_weekly'], true)) {
            $layout = 'full';
        }
        $isTeacherViewer = $user->isTeacher() && ! $user->isAdminHead();

        $currentWeekEnd = now('Asia/Kolkata')->endOfWeek(Carbon::SUNDAY)->toDateString();
        $isAllowedWeeklyWindow = $layout === 'timetable_weekly' && $date <= $currentWeekEnd && ($dateTo === null || $dateTo <= $currentWeekEnd);
        if ($isTeacherViewer && ! $isAllowedWeeklyWindow && ($date > $tomorrowIst || ($dateTo !== null && $dateTo > $tomorrowIst))) {
            $blockedDate = ($dateTo !== null && $dateTo > $tomorrowIst) ? $dateTo : $date;

            return response()->json([
                'success' => false,
                'message' => "Schedule & report for {$blockedDate} unlocks closer to its active day (IST).",
            ], 422);
        }

        $pdfBinary = $this->pdfService->renderPdfBinary($faculty, $date, $dateFrom, $dateTo, $isTeacherViewer, $layout);
        $rangeTag = ($dateFrom && $dateTo && $dateFrom !== $dateTo) ? "{$dateFrom}_to_{$dateTo}" : $date;
        $prefix = match ($layout) {
            'timetable_daily' => 'PCP_Timetable_Daily',
            'timetable_weekly' => 'PCP_Timetable_Weekly',
            default => 'PCP_Report',
        };
        $safeFac = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $faculty->faculty_code) ?: 'FACULTY';
        $filename = "{$prefix}_{$safeFac}_{$rangeTag}.pdf";

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function weeklyGrid(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['faculty']);
        $faculty = $this->resolveTargetFaculty($user, $request);

        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No faculty profile linked to this account.',
            ], 404);
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();
        $dateParam = (string) $request->query('date', $todayIst);
        $date = Carbon::canBeCreatedFromFormat($dateParam, 'Y-m-d') ? $dateParam : $todayIst;
        $isTeacherViewer = $user->isTeacher() && ! $user->isAdminHead();

        if ($isTeacherViewer && $date > $tomorrowIst) {
            return response()->json([
                'success' => false,
                'message' => "Schedule for {$date} opens closer to its active day (IST).",
            ], 422);
        }

        $data = $this->pdfService->buildReportData($faculty, $date, null, null, $isTeacherViewer, 'timetable_weekly');

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'today_ist' => $data['today_ist'],
                'tomorrow_ist' => $data['tomorrow_ist'],
                'teacher_note' => $data['teacher_note'],
                'window' => $data['window'],
                'weekly_rect_grid' => $data['weekly_rect_grid'],
                'daily_timeline_items' => $data['daily_timeline_items'],
            ],
        ]);
    }

    public function submitEod(StoreEodLogRequest $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdminHead()) {
            $user->loadMissing('faculty');
            $task->loadMissing('monitoringLog');
            $facId = $user->faculty?->id;
            $subFacId = $task->monitoringLog?->substitute_faculty_id ?? $task->substitute_faculty_id;
            if ($facId === null || ($facId !== $task->faculty_id && $facId !== $subFacId && ! \App\Services\EffectiveSegmentResolver::taskHasActiveFaculty($task, $facId))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can submit EOD topic logs only for your own or assigned coverage classes.',
                ], 403);
            }
        }

        if ($task->status === ScheduleStatus::CANCELLED || CrossWingBreakAnalysisService::isBreakSlot($task->task_type)) {
            return response()->json([
                'success' => false,
                'message' => 'Cancelled or Break slots do not accept EOD teaching logs.',
            ], 422);
        }
        if (! $user->isAdminHead() && $task->status !== ScheduleStatus::PUBLISHED) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: This slot is still in Draft and cannot accept EOD logs until published.',
            ], 422);
        }

        $dateStr = $task->schedule_date->toDateString();
        $calHoliday = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($dateStr, $task->campus_id ? (int) $task->campus_id : null);
        if ($calHoliday !== null && $calHoliday->blocksOperations()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$dateStr} is marked as {$calHoliday->day_type} ({$calHoliday->title}). Teacher EOD & duties are paused during this holiday and resume automatically next working day.",
            ], 422);
        }
        $submitterFacultyId = $user->faculty?->id ?? ($task->faculty_id ? (int) $task->faculty_id : null);
        $eodWindow = $this->windowService->eodWindowForDate($dateStr, null, $submitterFacultyId);
        if (! $eodWindow['can_edit_eod']) {
            return response()->json([
                'success' => false,
                'message' => "Cannot submit EOD report for future date {$dateStr}.",
                'data' => ['eod_window' => $eodWindow],
            ], 422);
        }

        $isLateSubmission = (bool) ($eodWindow['is_late_window'] ?? false);
        $lateByMinutes = (int) ($eodWindow['late_by_minutes'] ?? 0);

        $data = $request->validated();
        $task->loadMissing(['faculty.user.pushSubscriptions', 'eodTeachingLog']);
        $oldEod = $task->eodTeachingLog;
        $eodStatus = (string) ($data['eod_status'] ?? 'COMPLETED');
        $now = now();

        $dspTarget = $this->dspService->resolveTargetForTask($task);
        $dspFields = $this->resolveDspFieldsForEod($data, $dspTarget, $eodStatus);

        $eodPayload = [
            'faculty_id' => $task->faculty_id,
            'dsp_plan_id' => $dspFields['dsp_plan_id'],
            'eod_status' => $eodStatus,
            'topic_name' => $data['topic_name'] ?? null,
            'lecture_no' => $data['lecture_no'] ?? null,
            'dsp_target_lecture_no' => $dspFields['dsp_target_lecture_no'],
            'dsp_completed_lecture_no' => $dspFields['dsp_completed_lecture_no'],
            'dsp_progress_status' => $dspFields['dsp_progress_status'],
            'test_name' => $data['test_name'] ?? null,
            'remarks' => $data['remarks'] ?? null,
            'is_auto_accepted' => true,
            'submitted_at' => $now,
        ];
        if (Schema::hasColumn('eod_teaching_logs', 'is_late_submission')) {
            $eodPayload['is_late_submission'] = $isLateSubmission || (bool) ($oldEod?->is_late_submission ?? false);
            $eodPayload['late_by_minutes'] = $isLateSubmission ? $lateByMinutes : (int) ($oldEod?->late_by_minutes ?? 0);
        }

        if ((bool) ($task->has_mid_lecture_shift ?? false) && \App\Services\EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions')) {
            $submitterFacId = $user->faculty?->id ?? $task->faculty_id;
            $ownSegs = $submitterFacId !== null
                ? $task->activeSegments()->where('assigned_faculty_id', $submitterFacId)->get()
                : collect();
            foreach ($ownSegs as $ownSeg) {
                \App\Models\SegmentEodSubmission::query()->updateOrCreate(
                    [
                        'segment_id' => $ownSeg->id,
                        'faculty_id' => $submitterFacId,
                    ],
                    [
                        'dpr_task_id' => $task->id,
                        'eod_status' => $eodStatus,
                        'topic_taught' => $data['topic_name'] ?? null,
                        'remarks' => $data['remarks'] ?? null,
                        'submitted_at' => $now,
                        'submitted_by_user_id' => $user->id,
                    ],
                );
            }
            if ($submitterFacId !== null && (int) $submitterFacId !== (int) $task->faculty_id) {
                $submitterFaculty = Faculty::query()->with('user.pushSubscriptions')->find((int) $submitterFacId);
                $tempEod = new EodTeachingLog($eodPayload);
                $tempEod->faculty_id = (int) $submitterFacId;
                app(\App\Services\DspTrackingEngineService::class)->syncSessionsFromEod($task, $tempEod, $data, $user);

                if ($isLateSubmission && $submitterFaculty !== null) {
                    $this->penaltyService->queueLateDprPendingEntry($submitterFaculty, $dateStr, $lateByMinutes, $user);
                }

                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'SegmentEodSubmission',
                    'entity_id' => $task->id,
                    'action' => 'SEGMENT_EOD_SUBMITTED',
                    'new_values' => [
                        'dpr_task_id' => $task->id,
                        'faculty_id' => (int) $submitterFacId,
                        'eod_status' => $eodStatus,
                        'topic_taught' => $data['topic_name'] ?? null,
                        'is_late_submission' => $isLateSubmission,
                        'late_by_minutes' => $lateByMinutes,
                    ],
                    'reason' => "Shifted-in teacher submitted segment EOD for {$dateStr}.",
                    'created_at' => $now,
                ]);

                if ($submitterFaculty !== null) {
                    $this->notificationService->notifyChange(
                        faculty: $submitterFaculty,
                        targetUser: $submitterFaculty->user,
                        scheduleDate: $dateStr,
                        eventType: 'EOD_SUBMITTED',
                        eventLabel: 'Segment EOD Logged',
                        title: "Segment EOD Saved ({$dateStr})",
                        reason: 'Your shifted class segment EOD progress was saved separately.',
                        changes: [
                            ['field' => 'EOD Status', 'old' => 'Segment', 'new' => $eodStatus],
                            ['field' => 'Topic', 'old' => '—', 'new' => trim((string) ($data['topic_name'] ?? $eodStatus))],
                        ],
                        actor: $user,
                        targetUrl: "/teacher?date={$dateStr}&tab=eod",
                    );
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Your segment EOD progress was saved separately without overwriting the other teacher\'s entry.',
                    'data' => ['dpr_task_id' => $task->id, 'eod_status' => $eodStatus, 'saved_as_segment' => true],
                    'eod_window' => $eodWindow,
                ]);
            }
        }

        $eodLog = EodTeachingLog::query()->updateOrCreate(
            ['dpr_task_id' => $task->id],
            $eodPayload,
        );

        app(\App\Services\DspTrackingEngineService::class)->syncSessionsFromEod($task, $eodLog, $data, $user);

        if ($isLateSubmission && $task->faculty !== null) {
            $this->penaltyService->queueLateDprPendingEntry($task->faculty, $dateStr, $lateByMinutes, $user);
        }

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'EodTeachingLog',
            'entity_id' => $eodLog->id,
            'action' => $oldEod !== null ? 'EOD_SLOT_UPDATED' : 'EOD_SLOT_SUBMITTED',
            'old_values' => $oldEod?->only(['eod_status', 'topic_name', 'lecture_no', 'test_name', 'remarks']),
            'new_values' => $eodLog->only(['eod_status', 'topic_name', 'lecture_no', 'test_name', 'remarks', 'is_late_submission', 'late_by_minutes']),
            'reason' => $isLateSubmission
                ? "Teacher submitted LATE EOD slot report for {$dateStr} (+{$lateByMinutes}m after {$eodWindow['eod_deadline_label']}, flagged in reports & linked to DPR_PENDING)."
                : "Teacher EOD slot report saved for {$dateStr} (Auto-Accepted, on time before {$eodWindow['eod_deadline_label']}).",
            'created_at' => $now,
        ]);

        $topicLabel = trim((string) ($data['topic_name'] ?? $data['test_name'] ?? ''));
        $newSummary = $topicLabel !== '' ? $topicLabel : $eodStatus;

        $this->notificationService->notifyChange(
            faculty: $task->faculty,
            targetUser: $task->faculty?->user,
            scheduleDate: $dateStr,
            eventType: 'EOD_SUBMITTED',
            eventLabel: 'EOD Logged',
            title: "EOD Slot Saved ({$dateStr})",
            reason: 'Teacher submitted EOD slot status & work summary (Auto-Accepted)',
            changes: [
                ['field' => 'EOD Status', 'old' => $oldEod?->eod_status ?? 'Pending', 'new' => $eodStatus],
                ['field' => 'Topic / Work Done', 'old' => $oldEod?->topic_name ?? '—', 'new' => $newSummary],
                ['field' => 'Lecture No.', 'old' => $oldEod?->lecture_no ?? '—', 'new' => (string) ($data['lecture_no'] ?? '—')],
            ],
            actor: $user,
            targetUrl: "/teacher?date={$dateStr}&tab=eod",
        );

        return response()->json([
            'success' => true,
            'data' => $eodLog,
            'eod_window' => $eodWindow,
        ]);
    }

    public function submitDailyReport(StoreDailyEodReportRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $date = $data['schedule_date'];

        $user->loadMissing('faculty.user.pushSubscriptions');
        $requestedFacultyId = isset($data['faculty_id']) ? (int) $data['faculty_id'] : null;

        if ($user->isTeacher()) {
            if ($user->faculty === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Faculty profile not linked to your teacher account.',
                ], 422);
            }
            if ($requestedFacultyId !== null && $requestedFacultyId !== $user->faculty->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can submit EOD Daily Progress Reports only for your own faculty account.',
                ], 403);
            }
            $faculty = $user->faculty;
        } elseif ($requestedFacultyId !== null && $user->hasPermission('faculty_dpr', 'reports_all_faculty')) {
            $faculty = Faculty::query()->with('user.pushSubscriptions')->findOrFail($requestedFacultyId);
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin cannot submit EOD reports for faculty outside their assigned wing(s).',
                ], 403);
            }
        } elseif ($user->faculty !== null) {
            $faculty = $user->faculty;
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Select a valid faculty profile to submit the daily EOD report.',
            ], 422);
        }

        $calSvc = app(\App\Services\AcademicCalendarService::class);
        $slotCampusIds = FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->tap(fn ($q) => DateFilter::eq($q, 'schedule_date', $date))
            ->pluck('campus_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $checkCampusIds = $slotCampusIds !== []
            ? $slotCampusIds
            : ($faculty->home_campus_id ? [(int) $faculty->home_campus_id] : []);
        $hasWorkingWing = $checkCampusIds === [];
        $blockingHoliday = null;
        foreach ($checkCampusIds as $cid) {
            $calDay = $calSvc->activeDayOnDate($date, $cid);
            if ($calDay !== null && $calDay->blocksOperations()) {
                $blockingHoliday ??= $calDay;
            } else {
                $hasWorkingWing = true;
            }
        }
        if (! $hasWorkingWing && $blockingHoliday !== null) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$date} is marked as {$blockingHoliday->day_type} ({$blockingHoliday->title}). Daily EOD report submission is paused during this holiday and resumes automatically next working day.",
            ], 422);
        }

        $eodWindow = $this->windowService->eodWindowForDate($date, null, $faculty->id);
        if (! $eodWindow['can_edit_eod']) {
            return response()->json([
                'success' => false,
                'message' => "Cannot submit Daily EOD Progress Report for future date {$date}.",
                'data' => ['eod_window' => $eodWindow],
            ], 422);
        }

        $isLateSubmission = (bool) ($eodWindow['is_late_window'] ?? false);
        $lateByMinutes = (int) ($eodWindow['late_by_minutes'] ?? 0);

        $entries = collect($data['entries'] ?? []);
        $taskIds = $entries->pluck('dpr_task_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $matchingTasks = $taskIds === []
            ? collect()
            : FacultyDprTask::query()
                ->with(['eodTeachingLog', 'monitoringLog'])
                ->whereIn('id', $taskIds)
                ->get()
                ->keyBy('id');

        foreach ($entries as $entry) {
            $taskId = (int) $entry['dpr_task_id'];
            $task = $matchingTasks->get($taskId);
            $subFacId = $task?->monitoringLog?->substitute_faculty_id ?? $task?->substitute_faculty_id;
            $isAssignedFaculty = $task !== null && (
                $task->faculty_id === $faculty->id
                || ($subFacId !== null && (int) $subFacId === (int) $faculty->id)
                || \App\Services\EffectiveSegmentResolver::taskHasActiveFaculty($task, (int) $faculty->id)
            );
            if (! $isAssignedFaculty) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: one or more DPR tasks do not belong to your faculty profile.',
                ], 403);
            }
            if ($task->status === ScheduleStatus::CANCELLED || CrossWingBreakAnalysisService::isBreakSlot($task->task_type)) {
                return response()->json([
                    'success' => false,
                    'message' => "Task #{$taskId} is cancelled or a break slot and cannot be logged in EOD.",
                ], 422);
            }
            if (! $user->isAdminHead() && $task->status !== ScheduleStatus::PUBLISHED) {
                return response()->json([
                    'success' => false,
                    'message' => "Task #{$taskId} is still in Draft and cannot be logged in EOD until published.",
                ], 422);
            }
            if ($task->schedule_date->toDateString() !== $date) {
                return response()->json([
                    'success' => false,
                    'message' => "Task #{$taskId} is not scheduled on {$date}.",
                ], 422);
            }
        }

        $now = now();

        [$savedReport, $savedLogs, $wasExisting] = DB::transaction(function () use (
            $faculty,
            $date,
            $data,
            $entries,
            $matchingTasks,
            $user,
            $now,
            $isLateSubmission,
            $lateByMinutes,
            $eodWindow,
        ): array {
            $existingQuery = TeacherDailyEodReport::query()
                ->where('faculty_id', $faculty->id);
            $existingReport = DateFilter::eq($existingQuery, 'schedule_date', $date)
                ->lockForUpdate()
                ->first();
            $hasLateEodCol = Schema::hasColumn('eod_teaching_logs', 'is_late_submission');
            $hasLateReportCol = Schema::hasColumn('teacher_daily_eod_reports', 'is_late_submission');

            $logs = [];
            foreach ($entries as $entry) {
                $entryTask = $matchingTasks->get((int) $entry['dpr_task_id']);
                $entryDspTarget = $entryTask !== null ? $this->dspService->resolveTargetForTask($entryTask) : null;
                $entryDspFields = $this->resolveDspFieldsForEod($entry, $entryDspTarget, (string) $entry['eod_status']);
                $oldEntryLog = $entryTask?->eodTeachingLog;
                $entryPayload = [
                    'faculty_id' => $faculty->id,
                    'dsp_plan_id' => $entryDspFields['dsp_plan_id'],
                    'eod_status' => (string) $entry['eod_status'],
                    'topic_name' => $entry['topic_name'] ?? null,
                    'lecture_no' => $entry['lecture_no'] ?? null,
                    'dsp_target_lecture_no' => $entryDspFields['dsp_target_lecture_no'],
                    'dsp_completed_lecture_no' => $entryDspFields['dsp_completed_lecture_no'],
                    'dsp_progress_status' => $entryDspFields['dsp_progress_status'],
                    'test_name' => $entry['test_name'] ?? null,
                    'remarks' => $entry['remarks'] ?? null,
                    'is_auto_accepted' => true,
                    'submitted_at' => $now,
                ];
                if ($hasLateEodCol) {
                    $entryPayload['is_late_submission'] = $isLateSubmission || (bool) ($oldEntryLog?->is_late_submission ?? false);
                    $entryPayload['late_by_minutes'] = $isLateSubmission ? $lateByMinutes : (int) ($oldEntryLog?->late_by_minutes ?? 0);
                }
                if ((bool) ($entryTask?->has_mid_lecture_shift ?? false) && \App\Services\EffectiveSegmentResolver::hasSchema() && Schema::hasTable('segment_eod_submissions')) {
                    $ownSegs = $entryTask->activeSegments()->where('assigned_faculty_id', $faculty->id)->get();
                    foreach ($ownSegs as $ownSeg) {
                        \App\Models\SegmentEodSubmission::query()->updateOrCreate(
                            [
                                'segment_id' => $ownSeg->id,
                                'faculty_id' => $faculty->id,
                            ],
                            [
                                'dpr_task_id' => $entryTask->id,
                                'eod_status' => (string) $entry['eod_status'],
                                'topic_taught' => $entry['topic_name'] ?? null,
                                'remarks' => $entry['remarks'] ?? null,
                                'submitted_at' => $now,
                                'submitted_by_user_id' => $user->id,
                            ],
                        );
                    }
                    // Preserve primary eod_teaching_logs for the original task owner even if the shifted-in teacher submits first.
                    $shouldWritePrimaryLog = $entryTask !== null && (int) $entryTask->faculty_id === (int) $faculty->id;
                    if (! $shouldWritePrimaryLog) {
                        if ($entryTask !== null) {
                            $tempEntryEod = new EodTeachingLog($entryPayload);
                            $tempEntryEod->faculty_id = (int) $faculty->id;
                            app(\App\Services\DspTrackingEngineService::class)->syncSessionsFromEod($entryTask, $tempEntryEod, $entry, $user);
                        }

                        continue;
                    }
                }
                $savedEntryLog = EodTeachingLog::query()->updateOrCreate(
                    ['dpr_task_id' => (int) $entry['dpr_task_id']],
                    $entryPayload,
                );
                if ($entryTask !== null) {
                    app(\App\Services\DspTrackingEngineService::class)->syncSessionsFromEod($entryTask, $savedEntryLog, $entry, $user);
                }
                $logs[] = $savedEntryLog;
            }

            if ($existingReport !== null) {
                $oldRemarks = $existingReport->remarks_by_faculty;
                $reportUpdates = [
                    'remarks_by_faculty' => $data['remarks_by_faculty'] ?? null,
                    'faculty_signature' => ($data['faculty_signature'] ?? null) ?: ($existingReport->faculty_signature ?? $faculty->name),
                    'submitted_by_user_id' => $user->id,
                    'is_auto_accepted' => true,
                    'last_edited_at' => $now,
                ];
                if ($hasLateReportCol) {
                    $reportUpdates['is_late_submission'] = $isLateSubmission || (bool) $existingReport->is_late_submission;
                    $reportUpdates['late_by_minutes'] = $isLateSubmission ? $lateByMinutes : (int) ($existingReport->late_by_minutes ?? 0);
                }
                $existingReport->update($reportUpdates);
                $report = $existingReport->fresh('submittedBy:id,name,role');
            } else {
                $oldRemarks = null;
                $reportCreate = [
                    'faculty_id' => $faculty->id,
                    'schedule_date' => $date,
                    'remarks_by_faculty' => $data['remarks_by_faculty'] ?? null,
                    'faculty_signature' => ($data['faculty_signature'] ?? null) ?: $faculty->name,
                    'submitted_by_user_id' => $user->id,
                    'is_auto_accepted' => true,
                    'submitted_at' => $now,
                    'last_edited_at' => $now,
                ];
                if ($hasLateReportCol) {
                    $reportCreate['is_late_submission'] = $isLateSubmission;
                    $reportCreate['late_by_minutes'] = $lateByMinutes;
                }
                $report = TeacherDailyEodReport::query()->create($reportCreate)->load('submittedBy:id,name,role');
            }

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'TeacherDailyEodReport',
                'entity_id' => $report->id,
                'action' => $existingReport !== null ? 'DAILY_EOD_UPDATED' : 'DAILY_EOD_SUBMITTED',
                'old_values' => $existingReport ? ['remarks_by_faculty' => $oldRemarks] : null,
                'new_values' => [
                    'schedule_date' => $date,
                    'entries_count' => count($logs),
                    'remarks_by_faculty' => $report->remarks_by_faculty,
                    'faculty_signature' => $report->faculty_signature,
                    'is_late_submission' => $isLateSubmission || (bool) ($report->is_late_submission ?? false),
                    'late_by_minutes' => (int) ($report->late_by_minutes ?? 0),
                ],
                'reason' => $isLateSubmission
                    ? "Teacher submitted LATE Daily EOD report for {$date} (+{$lateByMinutes}m after {$eodWindow['eod_deadline_label']}, flagged in reports & linked to DPR_PENDING)."
                    : "Teacher evening Time Table cum DPR report submitted (Auto-Accepted, on time before {$eodWindow['eod_deadline_label']}).",
                'created_at' => $now,
            ]);

            return [$report, $logs, $existingReport !== null];
        });

        if ($isLateSubmission) {
            $this->penaltyService->queueLateDprPendingEntry($faculty, $date, $lateByMinutes, $user);
        }

        $completedCount = collect($savedLogs)->where('eod_status', 'COMPLETED')->count();
        $inProcessCount = collect($savedLogs)->where('eod_status', 'IN_PROCESS')->count();
        $pendingCount = collect($savedLogs)->whereIn('eod_status', ['PENDING', 'NOT_COMPLETED'])->count();

        $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $date,
            eventType: $wasExisting ? 'DAILY_EOD_UPDATED' : 'DAILY_EOD_SUBMITTED',
            eventLabel: $wasExisting ? 'Daily EOD Updated' : 'Daily EOD Submitted',
            title: "Daily EOD Progress Report Saved ({$date})",
            reason: 'Evening Time Table cum DPR submitted directly (Auto-Accepted, editable until midnight)',
            changes: [
                ['field' => 'Slots Logged', 'old' => $wasExisting ? 'Previous EOD' : 'Not Submitted', 'new' => count($savedLogs).' tasks'],
                ['field' => 'Status Breakdown', 'old' => '—', 'new' => "{$completedCount} Completed · {$inProcessCount} In Process · {$pendingCount} Pending/Incomplete"],
                ['field' => 'Sign-Off', 'old' => '—', 'new' => (string) ($savedReport->faculty_signature ?? $faculty->faculty_code)],
            ],
            actor: $user,
            targetUrl: "/teacher?date={$date}&tab=eod",
        );

        return response()->json([
            'success' => true,
            'message' => $wasExisting
                ? "Daily EOD Progress Report updated for {$date} (Auto-Accepted)."
                : "Daily EOD Progress Report submitted for {$date} (Auto-Accepted).",
            'data' => [
                'daily_eod_report' => $savedReport,
                'entries' => $savedLogs,
                'entries_count' => count($savedLogs),
                'eod_window' => $eodWindow,
            ],
        ]);
    }

    private function resolveTargetFaculty(User $user, Request $request): ?Faculty
    {
        if (
            $request->filled('faculty_id') &&
            $user->hasPermission('faculty_dpr', 'ocs_scheduler', 'reports_all_faculty', 'resolutions_approval', 'notices_dispatch')
        ) {
            $target = Faculty::query()->with(['homeCampus', 'campusAssignments.campus'])->find((int) $request->query('faculty_id'));
            if ($target === null) {
                return null;
            }
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null && $user->faculty?->id !== $target->id && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $target->isVisibleInCampus($cid))) {
                return null;
            }

            return $target;
        }

        if ($user->faculty !== null) {
            return $user->faculty;
        }

        return null;
    }

    /**
     * Resolve DSP target/completion columns for an EOD log submission without breaking non-DSP slots.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $dspTarget
     * @return array{dsp_plan_id: ?int, dsp_target_lecture_no: ?int, dsp_completed_lecture_no: ?int, dsp_progress_status: ?string}
     */
    private function resolveDspFieldsForEod(array $payload, ?array $dspTarget, string $eodStatus): array
    {
        $planId = isset($payload['dsp_plan_id']) ? (int) $payload['dsp_plan_id'] : ($dspTarget['dsp_plan_id'] ?? null);
        $targetNo = isset($dspTarget['target_lecture_no']) ? (int) $dspTarget['target_lecture_no'] : null;

        $completedNo = null;
        if (array_key_exists('dsp_completed_lecture_no', $payload) && $payload['dsp_completed_lecture_no'] !== null && $payload['dsp_completed_lecture_no'] !== '') {
            $completedNo = (int) $payload['dsp_completed_lecture_no'];
        } elseif ($planId !== null && ! empty($payload['lecture_no'])) {
            $digits = preg_replace('/\D+/', '', (string) $payload['lecture_no']);
            if ($digits !== '' && $digits !== null) {
                $completedNo = (int) $digits;
            }
        } elseif ($planId !== null && $eodStatus === 'COMPLETED' && $targetNo !== null) {
            $completedNo = $targetNo;
        }

        $status = $payload['dsp_progress_status'] ?? null;
        if ($status === null && $planId !== null && $targetNo !== null && $completedNo !== null) {
            $lag = $targetNo - $completedNo;
            $totalLectures = (int) ($dspTarget['total_lectures'] ?? 0);
            $status = match (true) {
                $totalLectures > 0 && $completedNo >= $totalLectures => 'COMPLETED',
                $lag < 0 => 'AHEAD',
                $lag === 0 => 'ON_TRACK',
                $lag === 1 => 'SLIGHT_LAG',
                default => 'BEHIND',
            };
        }

        return [
            'dsp_plan_id' => $planId,
            'dsp_target_lecture_no' => $targetNo,
            'dsp_completed_lecture_no' => $completedNo,
            'dsp_progress_status' => $status,
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    private function serializeWindow(array $window): array
    {
        return [
            'schedule_date' => $window['schedule_date'],
            'day_name' => $window['day_name'],
            'week_start' => $window['week_start'],
            'week_end' => $window['week_end'],
            'week_label' => $window['week_label'],
            'resolution_deadline' => $window['resolution_deadline'],
            'resolution_deadline_label' => $window['resolution_deadline_label'],
            'is_finalized' => $window['is_finalized'],
            'can_submit_resolution' => $window['can_submit_resolution'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeObjection(PunctualityObjection $o): array
    {
        $dateStr = $o->task_date?->toDateString() ?? $o->week_start_date->toDateString();
        $window = $this->windowService->windowForDate($dateStr);

        return [
            'id' => $o->id,
            'monitoring_log_id' => $o->monitoring_log_id,
            'dpr_task_id' => $o->dpr_task_id,
            'faculty_id' => $o->faculty_id,
            'task_date' => $dateStr,
            'week_start_date' => $o->week_start_date->toDateString(),
            'week_label' => $window['week_label'],
            'is_finalized' => $window['is_finalized'],
            'resolution_type' => $o->resolution_type,
            'reason_text' => $o->reason_text,
            'requested_status' => $o->requested_status,
            'requested_in_time' => $o->requested_in_time ? substr((string) $o->requested_in_time, 0, 5) : null,
            'requested_out_time' => $o->requested_out_time ? substr((string) $o->requested_out_time, 0, 5) : null,
            'status' => $o->status->value,
            'adjusted_status' => $o->adjusted_status,
            'adjusted_in_time' => $o->adjusted_in_time ? substr((string) $o->adjusted_in_time, 0, 5) : null,
            'adjusted_out_time' => $o->adjusted_out_time ? substr((string) $o->adjusted_out_time, 0, 5) : null,
            'adjusted_credit_minutes' => $o->adjusted_credit_minutes,
            'ah_resolution_note' => $o->ah_resolution_note,
            'reviewer_name' => $o->reviewer?->name,
            'resolved_at' => $o->resolved_at?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
            'task_summary' => $o->dprTask ? [
                'time' => substr((string) $o->dprTask->start_time, 0, 5).'–'.substr((string) $o->dprTask->end_time, 0, 5),
                'campus_code' => $o->dprTask->campus?->code,
                'room_no' => $o->dprTask->room?->room_no,
                'batch_display' => $o->dprTask->batch_display,
                'task_type' => $o->dprTask->task_type,
            ] : null,
        ];
    }

    public function dspPlans(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $faculty = $this->resolveTargetFaculty($user, $request);
        if ($faculty === null) {
            return response()->json(['success' => true, 'data' => ['plans' => []]]);
        }
        $faculty->loadMissing('homeCampus');

        if (! Schema::hasTable('dsp_plans')) {
            return response()->json(['success' => true, 'data' => ['plans' => []]]);
        }

        $hasSubCol = Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id');
        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasLecCols = Schema::hasColumn('dsp_lectures', 'planned_sessions');
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'forecast_end_date');
        $hasCoveredCol = Schema::hasTable('dsp_lecture_sessions')
            && Schema::hasColumn('dsp_lecture_sessions', 'covered_topic_paths_json');
        $hasSessTopicProgCol = Schema::hasTable('dsp_lecture_sessions')
            && Schema::hasColumn('dsp_lecture_sessions', 'topic_progress_json');
        $hasLecTopicProgCol = Schema::hasColumn('dsp_lectures', 'topic_progress_json');
        $sessCols = 'id,dsp_plan_id,dsp_lecture_id,dpr_task_id,schedule_date,session_outcome,progress_pct_delta,remaining_subtopic,mismatch_flag,dpr_status_snapshot,timeline_match_status,actual_minutes,planned_minutes'
            .($hasCoveredCol ? ',covered_topic_paths_json' : '')
            .($hasSessTopicProgCol ? ',topic_progress_json' : '');
        $onlyOwned = filter_var($request->query('only_owned', false), FILTER_VALIDATE_BOOLEAN);
        $plans = \App\Models\DspPlan::query()
            ->with([
                'campus:id,code,name',
                'lectures',
                ...($hasMasterCol ? ['masterPlan:id,title,class_label,subject'] : []),
                ...($hasPlanCols ? ['ownerFaculty:id,faculty_code,name'] : []),
                ...(Schema::hasTable('dsp_lecture_sessions') ? ["sessions:{$sessCols}"] : []),
            ])
            ->when($hasMasterCol, fn ($q) => $q->where('is_master_plan', false))
            ->where(function ($q) use ($faculty, $hasSubCol, $hasPlanCols, $onlyOwned): void {
                if ($hasPlanCols) {
                    $q->where('owner_faculty_id', $faculty->id);
                }
                if ($hasSubCol) {
                    $method = $hasPlanCols ? 'orWhere' : 'where';
                    $q->{$method}('submitted_by_faculty_id', $faculty->id);
                }
                if (! $onlyOwned && $faculty->home_campus_id !== null) {
                    $method = ($hasSubCol || $hasPlanCols) ? 'orWhere' : 'where';
                    $q->{$method}(function ($mq) use ($faculty): void {
                        $mq->where('campus_id', $faculty->home_campus_id)
                            ->where('status', 'ACTIVE');
                    });
                }
                if ($onlyOwned && ! $hasPlanCols && ! $hasSubCol) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->when($hasPlanCols, fn ($q) => $q->orderByRaw('CASE WHEN owner_faculty_id = ? THEN 0 ELSE 1 END', [$faculty->id]))
            ->orderByRaw("CASE status WHEN 'ACTIVE' THEN 0 WHEN 'PENDING_APPROVAL' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        $myRequests = Schema::hasTable('dsp_change_requests')
            ? \App\Models\DspChangeRequest::query()
                ->with(['plan:id,title,batch_display,subject', 'lecture:id,lecture_no,topic_name'])
                ->where('requested_by_faculty_id', $faculty->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(static fn ($cr): array => [
                    'id' => $cr->id,
                    'dsp_plan_id' => $cr->dsp_plan_id,
                    'plan_label' => $cr->plan ? "{$cr->plan->batch_display} · {$cr->plan->subject}" : '',
                    'lecture_label' => $cr->lecture ? "L{$cr->lecture->lecture_no} · {$cr->lecture->topic_name}" : null,
                    'request_type' => $cr->request_type,
                    'requested_extra_sessions' => $cr->requested_extra_sessions,
                    'reason' => $cr->reason,
                    'status' => $cr->status,
                    'review_note' => $cr->review_note,
                    'created_at' => $cr->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
                ])->values()->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'faculty' => [
                    'id' => $faculty->id,
                    'faculty_code' => $faculty->faculty_code,
                    'name' => $faculty->name,
                    'subject' => $faculty->subject,
                    'home_campus_id' => $faculty->home_campus_id,
                    'home_campus_code' => $faculty->homeCampus?->code,
                ],
                'plans' => $plans->map(function ($p) use ($hasPlanCols, $hasMasterCol, $hasLecCols, $hasLecTopicProgCol, $hasSubCol, $faculty): array {
                    $ownerFac = $hasPlanCols ? $p->ownerFaculty : null;
                    $sessionsByLec = $p->relationLoaded('sessions') ? $p->sessions->groupBy('dsp_lecture_id') : collect();
                    $matchedCount = 0;
                    $flaggedCount = 0;

                    $planDefaultMins = ($hasPlanCols && (int) ($p->default_minutes_per_lecture ?? 0) > 0)
                        ? (int) $p->default_minutes_per_lecture
                        : \App\Services\DspTrackingEngineService::defaultPeriodMinutesForCampus($p->campus_id ? (int) $p->campus_id : null);

                    $lecturesArr = $p->lectures->map(static function ($l) use ($hasLecCols, $hasLecTopicProgCol, $sessionsByLec, &$matchedCount, &$flaggedCount, $planDefaultMins): array {
                        $plannedMins = $hasLecCols ? (int) ($l->planned_minutes ?: $planDefaultMins) : $planDefaultMins;
                        $actualMins = $hasLecCols ? (int) ($l->actual_minutes_spent ?? 0) : 0;
                        $delayDays = $hasLecCols ? (int) ($l->delay_days ?? 0) : 0;
                        $status = $hasLecCols ? (string) ($l->status ?: 'PENDING') : 'PENDING';
                        $lecSess = $sessionsByLec->get($l->id, collect());
                        $hasDprMismatch = $lecSess->where('mismatch_flag', true)->isNotEmpty();
                        $isOverTime = $plannedMins > 0 && $actualMins > $plannedMins;
                        $isDelayed = $delayDays > 0;
                        $flagReasons = [];
                        if ($hasDprMismatch) {
                            $flagReasons[] = 'DPR Mismatch';
                        }
                        if ($isOverTime) {
                            $flagReasons[] = 'Over Time (+'.($actualMins - $plannedMins).'m)';
                        }
                        if ($isDelayed) {
                            $flagReasons[] = "Delayed (+{$delayDays}d)";
                        }
                        $verifyStatus = match (true) {
                            $flagReasons !== [] => 'FLAGGED',
                            $status === 'PENDING' && $actualMins === 0 => 'PENDING',
                            default => 'MATCHED',
                        };
                        if ($verifyStatus === 'FLAGGED') {
                            $flaggedCount++;
                        } elseif ($verifyStatus === 'MATCHED') {
                            $matchedCount++;
                        }

                        $coveredPaths = [];
                        $lecPrefix = "L{$l->id}::";
                        foreach ($lecSess as $ls) {
                            if ((bool) $ls->mismatch_flag && $ls->dpr_status_snapshot !== 'HELD') {
                                continue;
                            }
                            $rawCovered = is_array($ls->covered_topic_paths_json ?? null) ? $ls->covered_topic_paths_json : [];
                            foreach ($rawCovered as $p) {
                                $trimmed = trim((string) $p);
                                if ($trimmed === '') {
                                    continue;
                                }
                                $coveredPaths[] = str_starts_with($trimmed, $lecPrefix) ? substr($trimmed, strlen($lecPrefix)) : $trimmed;
                            }
                        }
                        $latestRem = $lecSess->sortByDesc('id')->first(static fn ($ls): bool => trim((string) ($ls->remaining_subtopic ?? '')) !== '');
                        $remainingSub = $status === 'COMPLETED'
                            ? null
                            : ($latestRem?->remaining_subtopic ?: ($hasLecCols ? ($l->delay_note ?: null) : null));

                        return [
                            'id' => $l->id,
                            'lecture_no' => $l->lecture_no,
                            'week_no' => $hasLecCols ? (int) ($l->week_no ?: 1) : 1,
                            'lecture_name' => $l->lecture_name ?? null,
                            'topic_name' => $l->topic_name,
                            'subtopic' => $l->subtopic,
                            'topics' => is_array($l->topics_json ?? null) ? $l->topics_json : [],
                            'topic_progress' => $hasLecTopicProgCol && is_array($l->topic_progress_json ?? null) ? $l->topic_progress_json : [],
                            'covered_topic_paths' => array_values(array_unique($coveredPaths)),
                            'session_history' => \App\Services\DspTrackingEngineService::buildSessionHistory($lecSess, null, $plannedMins),
                            'remaining_subtopic' => $remainingSub,
                            'planned_sessions' => $hasLecCols ? max(1, (int) ($l->planned_sessions ?: $l->topic_planned_days ?: 1)) : max(1, (int) ($l->topic_planned_days ?: 1)),
                            'planned_minutes' => $plannedMins,
                            'planned_start_date' => $hasLecCols ? $l->planned_start_date?->toDateString() : $l->planned_date?->toDateString(),
                            'planned_end_date' => $hasLecCols ? $l->planned_end_date?->toDateString() : $l->planned_date?->toDateString(),
                            'planned_date' => $l->planned_date?->toDateString(),
                            'actual_start_date' => $hasLecCols ? $l->actual_start_date?->toDateString() : null,
                            'actual_end_date' => $hasLecCols ? $l->actual_end_date?->toDateString() : null,
                            'actual_sessions_count' => $hasLecCols ? (int) ($l->actual_sessions_count ?? 0) : 0,
                            'actual_minutes_spent' => $actualMins,
                            'time_variance_minutes' => $actualMins > 0 ? ($actualMins - $plannedMins) : 0,
                            'completion_pct' => $hasLecCols ? (int) ($l->completion_pct ?? 0) : 0,
                            'delay_days' => $delayDays,
                            'status' => $status,
                            'verify_status' => $verifyStatus,
                            'flag_reason' => $flagReasons !== [] ? implode(' · ', $flagReasons) : null,
                        ];
                    })->values()->all();

                    return [
                        'id' => $p->id,
                        'campus_id' => $p->campus_id,
                        'campus_code' => $p->campus?->code,
                        'batch_display' => $p->batch_display,
                        'class_label' => $hasMasterCol ? $p->class_label : null,
                        'master_plan_id' => $hasMasterCol ? $p->master_plan_id : null,
                        'master_plan_title' => ($hasMasterCol && $p->relationLoaded('masterPlan')) ? $p->masterPlan?->title : null,
                        'subject' => $p->subject,
                        'title' => $p->title,
                        'default_minutes_per_lecture' => $planDefaultMins,
                        'owner_faculty_code' => $ownerFac?->faculty_code,
                        'owner_faculty_name' => $ownerFac?->name,
                        'is_owner' => $hasPlanCols && (int) $p->owner_faculty_id === (int) $faculty->id,
                        'start_date' => $p->start_date->toDateString(),
                        'target_end_date' => $hasPlanCols ? $p->target_end_date?->toDateString() : null,
                        'forecast_end_date' => $hasPlanCols ? $p->forecast_end_date?->toDateString() : null,
                        'total_lectures' => $p->total_lectures,
                        'completed_lectures' => $hasLecCols ? $p->lectures->where('status', 'COMPLETED')->count() : 0,
                        'all_lectures_completed' => $hasLecCols && $p->lectures->isNotEmpty() && $p->lectures->where('status', 'COMPLETED')->count() === $p->lectures->count(),
                        'matched_lectures' => $matchedCount,
                        'flagged_lectures' => $flaggedCount,
                        'planned_minutes' => $hasLecCols ? (int) $p->lectures->sum('planned_minutes') : ((int) $p->total_planned_days * $planDefaultMins),
                        'actual_minutes' => $hasLecCols ? (int) $p->lectures->sum('actual_minutes_spent') : 0,
                        'status' => $p->status,
                        'is_mine' => $hasSubCol && (int) $p->submitted_by_faculty_id === (int) $faculty->id,
                        'approval_note' => $hasSubCol ? $p->approval_note : null,
                        'lectures' => $lecturesArr,
                    ];
                })->values()->all(),
                'change_requests' => $myRequests,
                'delay_reasons' => \App\Services\DspTrackingEngineService::DELAY_REASONS,
            ],
        ]);
    }

    public function submitDspPlan(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('ocs_scheduler', 'user_access_management')) {
            return response()->json([
                'success' => false,
                'message' => 'Master Lecture Plans are created by Academy Head / Scheduler. Please submit a Revision / Extension Request instead.',
            ], 403);
        }

        return response()->json([
            'success' => false,
            'message' => 'Use Governance -> Master Lecture Plans (POST /api/v1/governance/dsp) to create Master Lecture Plans.',
        ], 422);
    }

    public function submitDspChangeRequest(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $faculty = $user->faculty;
        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'Faculty profile must be linked to submit a lecture plan revision request.',
            ], 422);
        }

        $data = $request->validate([
            'dsp_plan_id' => ['required', 'integer', 'exists:dsp_plans,id'],
            'dsp_lecture_id' => ['nullable', 'integer', 'exists:dsp_lectures,id'],
            'request_type' => ['required', 'string', \Illuminate\Validation\Rule::in(['EXTENSION', 'REORDER', 'PACE_ADJUST', 'OTHER'])],
            'requested_extra_sessions' => ['nullable', 'integer', 'min:1', 'max:20'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $plan = \App\Models\DspPlan::query()->find((int) $data['dsp_plan_id']);
        if ($plan === null) {
            return response()->json(['success' => false, 'message' => 'Lecture plan not found.'], 404);
        }

        $hasMasterCol = Schema::hasColumn('dsp_plans', 'is_master_plan');
        $hasPlanCols = Schema::hasColumn('dsp_plans', 'owner_faculty_id');
        $hasSubCol = Schema::hasColumn('dsp_plans', 'submitted_by_faculty_id');

        if ($hasMasterCol && (bool) $plan->is_master_plan) {
            return response()->json([
                'success' => false,
                'message' => 'Revision requests must target an assigned batch lecture plan, not a master template.',
            ], 422);
        }

        $ownsOrSubmitted = ($hasPlanCols && (int) $plan->owner_faculty_id === (int) $faculty->id)
            || ($hasSubCol && (int) $plan->submitted_by_faculty_id === (int) $faculty->id);
        $isUnassignedInOwnWing = ($hasPlanCols ? $plan->owner_faculty_id === null : true)
            && ($hasSubCol ? $plan->submitted_by_faculty_id === null : true)
            && $faculty->home_campus_id !== null
            && (int) $plan->campus_id === (int) $faculty->home_campus_id
            && (string) $plan->status === 'ACTIVE';
        $taughtAsSubstitute = ! $ownsOrSubmitted
            && Schema::hasTable('dsp_lecture_sessions')
            && \App\Models\DspLectureSession::query()
                ->where('dsp_plan_id', $plan->id)
                ->where('taught_by_faculty_id', $faculty->id)
                ->exists();

        if (! $ownsOrSubmitted && ! $isUnassignedInOwnWing && ! $taughtAsSubstitute) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: you can only submit revision requests for lecture plans assigned to you, unassigned in your wing, or taught by you as substitute.',
            ], 403);
        }

        if (isset($data['dsp_lecture_id'])) {
            $lectureBelongsToPlan = \App\Models\DspLecture::query()
                ->where('id', (int) $data['dsp_lecture_id'])
                ->where('dsp_plan_id', $plan->id)
                ->exists();
            if (! $lectureBelongsToPlan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected lecture does not belong to the specified lecture plan.',
                ], 422);
            }
        }

        $cr = \App\Models\DspChangeRequest::query()->create([
            'dsp_plan_id' => $plan->id,
            'dsp_lecture_id' => isset($data['dsp_lecture_id']) ? (int) $data['dsp_lecture_id'] : null,
            'requested_by_faculty_id' => $faculty->id,
            'request_type' => $data['request_type'],
            'requested_extra_sessions' => (int) ($data['requested_extra_sessions'] ?? 1),
            'reason' => trim($data['reason']),
            'status' => 'PENDING',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Revision request sent to Academy Head for review.',
            'data' => $cr,
        ], 201);
    }

    public function downloadPenaltyNoticePdf(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $faculty = $user->faculty;
        if ($faculty === null) {
            return response()->json([
                'success' => false,
                'message' => 'No linked faculty profile found for CL Notice PDF.',
            ], 404);
        }

        $month = trim((string) $request->query('month', now('Asia/Kolkata')->format('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            $month = now('Asia/Kolkata')->format('Y-m');
        }

        $ledger = Schema::hasTable('faculty_penalty_monthly_ledgers')
            ? \App\Models\FacultyPenaltyMonthlyLedger::query()
                ->where('faculty_id', $faculty->id)
                ->where('billing_month', $month)
                ->first()
            : null;

        $data = app(\App\Services\PenaltyLedgerService::class)->buildNoticePdfData($faculty, $month, $ledger);
        $pdf = Pdf::loadView('pdf.cl_deduction_notice', ['notice' => $data])->setPaper('a4', 'portrait');
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $faculty->faculty_code) ?: 'faculty';

        return $pdf->download("PCP_CL_Notice_{$safeCode}_{$month}.pdf");
    }
}
