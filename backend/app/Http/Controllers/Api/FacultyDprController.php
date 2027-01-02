<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDprTaskRequest;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\TaskTypeOption;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DualNotificationService;
use App\Services\DutyHoursCalculatorService;
use App\Services\LeaveAndCoverageService;
use App\Services\ProfileDirectoryService;
use App\Support\DateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FacultyDprController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly DutyHoursCalculatorService $dutyService,
        private readonly DualNotificationService $notificationService,
        private readonly ProfileDirectoryService $profileService,
        private readonly LeaveAndCoverageService $leaveService,
    ) {}

    public function show(Request $request, Faculty $faculty): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $isAdminOrScheduler = $user->hasPermission('faculty_dpr', 'ocs_scheduler', 'reports_all_faculty');
        if (! $isAdminOrScheduler) {
            if ($user->faculty?->id !== $faculty->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: you can view only your own DPR schedule.',
                ], 403);
            }
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $tomorrowIst = $nowIst->copy()->addDay()->toDateString();
        $rawDate = trim((string) $request->query('date', ''));
        if ($rawDate !== '' && ! \Carbon\Carbon::canBeCreatedFromFormat($rawDate, 'Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid schedule date format. Use YYYY-MM-DD.',
            ], 422);
        }
        $date = $rawDate !== '' ? $rawDate : $todayIst;
        $isTeacherViewer = ! $isAdminOrScheduler && $user->isTeacher() && ! $user->isAdminHead();

        if ($isTeacherViewer && $date > $tomorrowIst) {
            return response()->json([
                'success' => false,
                'message' => "Schedule for {$date} opens closer to its active day (IST).",
            ], 422);
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $canViewFacInWing = $wingCampusIds === null
            || $user->faculty?->id === $faculty->id
            || collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid));
        if (! $canViewFacInWing) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: this teacher is scoped outside your assigned wing(s).',
            ], 403);
        }

        $activeLeave = $this->leaveService->activeFacultyLeave($faculty->id, $date);
        $leaveMap = $this->leaveService->activeLeavesMapForDate($date);

        $hasDspSessionsTable = \Illuminate\Support\Facades\Schema::hasTable('dsp_lecture_sessions');
        $tasksQuery = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'batch', 'ocsSlot:id,ocs_division_id', 'faculty:id,faculty_code,name', 'substituteFaculty:id,faculty_code,name', 'monitoringLog.creditFaculty', 'eodTeachingLog'])
            ->withExists('objections')
            ->when($hasDspSessionsTable, fn ($q) => $q->withExists('dspSessions'))
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id);
                if (\App\Services\EffectiveSegmentResolver::hasSchema()) {
                    $q->orWhereHas('activeSegments', fn ($sq) => $sq->where('assigned_faculty_id', $faculty->id));
                }
            })
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->when($isTeacherViewer, fn ($q) => $q->where('status', ScheduleStatus::PUBLISHED->value))
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->orderBy('start_time');
        $allFetchedTasks = DateFilter::eq($tasksQuery, 'schedule_date', $date)->get();
        \App\Services\EffectiveSegmentResolver::preloadActiveSegments($allFetchedTasks);
        $dspTargetByTask = \App\Services\DspTrackingEngineService::resolveActiveLectureMapForTasks($allFetchedTasks);
        $weeklyFreqByTask = \App\Services\WeeklySlotFrequencyService::buildMapForTasks(
            $allFetchedTasks,
            (int) $faculty->id,
            $wingCampusIds,
            $isTeacherViewer,
            $isTeacherViewer ? $tomorrowIst : null,
        );
        $dspSessionsByTask = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('dsp_lecture_sessions') && $allFetchedTasks->isNotEmpty()) {
            $dspSessionsByTask = \App\Models\DspLectureSession::query()
                ->with('lecture:id,lecture_no,week_no,topic_name,planned_minutes,actual_minutes_spent,delay_days')
                ->whereIn('dpr_task_id', $allFetchedTasks->pluck('id')->all())
                ->get()
                ->groupBy('dpr_task_id');
        }
        $tasks = $allFetchedTasks->where('faculty_id', $faculty->id)->values();
        $coveredTasks = $allFetchedTasks->where('faculty_id', '!=', $faculty->id)->values();

        $analytics = $this->dutyService->buildDailyAnalytics($date, $wingCampusIds, $faculty->id, $isTeacherViewer);
        $facultyAudit = collect($analytics['faculty_audits'])
            ->firstWhere('faculty_id', $faculty->id);

        if (is_array($facultyAudit)) {
            $dutyTasks = $tasks->filter(fn (FacultyDprTask $t): bool => ! in_array($t->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true))->values();
            $hasAnyShifted = $allFetchedTasks->contains(static fn (FacultyDprTask $t): bool => (bool) ($t->has_mid_lecture_shift ?? false));
            $pureMins = ($isTeacherViewer && ! $hasAnyShifted)
                ? CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($dutyTasks)
                : (int) ($facultyAudit['pure_class_minutes'] ?? $facultyAudit['effective_duty_minutes'] ?? 0);
            $transitMins = (int) ($facultyAudit['cross_wing_transit_minutes'] ?? 0);
            $lunchTravelMins = (int) ($facultyAudit['lunch_travel_minutes'] ?? 0);
            $directTravelMins = (int) ($facultyAudit['direct_travel_minutes'] ?? 0);
            $totalDutyMins = $pureMins + $transitMins;
            if ($isTeacherViewer) {
                $rawMins = (int) $dutyTasks->sum(fn (FacultyDprTask $t): int => CrossWingBreakAnalysisService::taskDurationMinutes($t));
                $facultyAudit['task_count'] = $dutyTasks->count();
                $facultyAudit['raw_scheduled_minutes'] = $rawMins;
                $facultyAudit['overlap_deducted_minutes'] = max(0, $rawMins - $pureMins);
                $facultyAudit['free_gap_minutes'] = 0;
                $facultyAudit['excluded_pre_lunch_minutes'] = 0;
                $facultyAudit['excess_uncredited_minutes'] = 0;
            }
            $facultyAudit['pure_class_minutes'] = $pureMins;
            $facultyAudit['lunch_travel_minutes'] = $lunchTravelMins;
            $facultyAudit['direct_travel_minutes'] = $directTravelMins;
            $facultyAudit['cross_wing_transit_minutes'] = $transitMins;
            $facultyAudit['room_break_minutes'] = 0;
            $facultyAudit['admin_effective_working_minutes'] = $totalDutyMins;
            $facultyAudit['admin_effective_duty_hours'] = round($totalDutyMins / 60, 2);
            $facultyAudit['effective_duty_minutes'] = $totalDutyMins;
            $facultyAudit['effective_duty_hours'] = round($totalDutyMins / 60, 2);
            $facultyAudit['gap_credit_minutes'] = 0;
            $auditedNorm = (bool) ($facultyAudit['audited_for_norm'] ?? false);
            $normMins = (int) ($facultyAudit['norm_minutes'] ?? 0);
            $defMin = ($auditedNorm && (! $isTeacherViewer || $dutyTasks->isNotEmpty())) ? max(0, $normMins - $totalDutyMins) : 0;
            $facultyAudit['deficit_minutes'] = $defMin;
            $facultyAudit['deficit_hours'] = round($defMin / 60, 2);
        }

        $serializeTaskRow = function (FacultyDprTask $t) use ($leaveMap, $date, $faculty, $dspSessionsByTask, $dspTargetByTask, $weeklyFreqByTask, $nowIst, $wingCampusIds): array {
            $hasHistorical = $t->monitoringLog !== null
                || $t->eodTeachingLog !== null
                || (bool) ($t->objections_exists ?? false)
                || (bool) ($t->dsp_sessions_exists ?? false)
                || (bool) ($t->has_mid_lecture_shift ?? false);
            $rowLeave = $t->faculty_id !== null && ! in_array($t->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
                ? $this->leaveService->matchLeaveFromMap($leaveMap, (int) $t->faculty_id, null, $date, (string) $t->start_time, (string) $t->end_time)
                : null;
            $hasSub = $t->substitute_faculty_id !== null || $t->monitoringLog?->substitute_faculty_id !== null;
            $covStatus = $rowLeave === null
                ? 'ON_SCHEDULE'
                : ($hasSub ? 'COVERED' : 'NEEDS_SUBSTITUTE');
            $dspSessRows = $dspSessionsByTask->get($t->id, collect())->map(static function ($s): array {
                $pMins = (int) ($s->planned_minutes ?: $s->lecture?->planned_minutes ?: 80);
                $aMins = (int) ($s->actual_minutes ?: 0);
                $cumActual = (int) ($s->lecture?->actual_minutes_spent ?? $aMins);
                $flagged = (bool) $s->mismatch_flag || ($pMins > 0 && $cumActual > $pMins) || (int) ($s->lecture?->delay_days ?? 0) > 0;
                return [
                    'lecture_no' => $s->lecture?->lecture_no,
                    'week_no' => $s->lecture?->week_no ?? 1,
                    'topic_name' => $s->lecture?->topic_name,
                    'planned_minutes' => $pMins,
                    'actual_minutes' => $aMins,
                    'verify_status' => $flagged ? 'FLAGGED' : 'MATCHED',
                    'timeline_match_status' => $s->timeline_match_status,
                    'covered_topic_paths' => is_array($s->covered_topic_paths_json ?? null) ? array_values($s->covered_topic_paths_json) : [],
                ];
            })->values()->all();

            return [
                'id' => $t->id,
                'ocs_slot_id' => $t->ocs_slot_id,
                'ocs_division_id' => $t->ocsSlot?->ocs_division_id,
                'campus_id' => $t->campus_id,
                'credit_campus_id' => $t->credit_campus_id,
                'building_id' => $t->building_id,
                'room_id' => $t->room_id,
                'batch_id' => $t->batch_id,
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
                'is_substitute_duty' => $t->faculty_id !== $faculty->id && $t->substitute_faculty_id === $faculty->id,
                'faculty_on_leave' => $rowLeave !== null,
                'leave_type' => $rowLeave?->leave_type,
                'leave_scope' => $rowLeave?->leave_scope,
                'coverage_status' => $covStatus,
                'is_self_study' => (bool) $t->is_self_study,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'start_time' => substr((string) $t->start_time, 0, 5),
                'end_time' => substr((string) $t->end_time, 0, 5),
                'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                'day_rule' => $t->day_rule,
                'status' => $t->status->value,
                'source' => $t->source,
                'has_fac_clash' => $t->has_fac_clash,
                'has_room_clash' => $t->has_room_clash,
                'has_batch_clash' => (bool) $t->has_batch_clash,
                'clash_details' => is_array($t->clash_details)
                    ? $this->clashService->redactForWing($t->clash_details, $wingCampusIds)
                    : $t->clash_details,
                'has_started' => $t->hasStartedInIst($nowIst),
                'has_historical_records' => $hasHistorical,
                'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($t),
                'monitoring_log' => $t->monitoringLog,
                'eod_teaching_log' => $t->eodTeachingLog,
                'dsp_sessions' => $dspSessRows,
                'dsp_target' => $dspTargetByTask[(int) $t->id] ?? null,
                'weekly_frequency' => $weeklyFreqByTask[(int) $t->id] ?? null,
            ];
        };

        $faculty->loadMissing(['homeCampus', 'campusAssignments.campus', 'user.campus']);
        $dob = $faculty->date_of_birth ?? $faculty->user?->date_of_birth;
        $todayMd = substr($todayIst, 5, 5);
        $dateMd = substr($date, 5, 5);
        $resolvedHomeCampus = $faculty->homeCampus
            ?? $faculty->campusAssignments->firstWhere('is_primary', true)?->campus
            ?? $faculty->campusAssignments->first()?->campus
            ?? $faculty->user?->campus;
        $facultyPayload = $faculty->toArray();
        unset($facultyPayload['user']);
        $facultyPayload['home_campus_id'] = $faculty->home_campus_id ?? $resolvedHomeCampus?->id;
        $facultyPayload['home_campus_code'] = $resolvedHomeCampus?->code;
        $facultyPayload['home_campus_name'] = $resolvedHomeCampus?->name;
        $facultyPayload['is_birthday_today'] = $dob !== null && $dob->format('m-d') === $todayMd;
        $facultyPayload['is_birthday_on_date'] = $dob !== null && $dob->format('m-d') === $dateMd;
        $facultyPayload['birth_day_label'] = $dob?->format('d M');
        $dailyEodReport = \Illuminate\Support\Facades\Schema::hasTable('teacher_daily_eod_reports')
            ? DateFilter::eq(
                \App\Models\TeacherDailyEodReport::query()
                    ->with('submittedBy:id,name,role')
                    ->where('faculty_id', $faculty->id),
                'schedule_date',
                $date,
            )->first()
            : null;

        $paperDailyNotes = app(\App\Services\QuestionPaperTaskService::class)->dailyNotesForFaculty((int) $faculty->id, $date);

        return response()->json([
            'success' => true,
            'data' => [
                'schedule_date' => $date,
                'faculty' => $facultyPayload,
                'daily_eod_report' => $dailyEodReport,
                'question_paper_daily_notes' => $paperDailyNotes,
                'profile' => $this->profileService->serializeFacultyProfile($faculty, $user, true),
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
                'summary' => $facultyAudit,
                'tasks' => $tasks->map($serializeTaskRow)->values()->all(),
                'covered_tasks' => $coveredTasks->map($serializeTaskRow)->values()->all(),
            ],
        ]);
    }

    public function storeTask(StoreDprTaskRequest $request, Faculty $faculty): JsonResponse
    {
        $faculty->loadMissing('user:id,is_active');
        if ($faculty->user !== null && ! $faculty->user->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$faculty->faculty_code} ({$faculty->name}) is deactivated. Past records stay saved, and new DPR tasks are blocked until reactivated.",
            ], 422);
        }

        $data = $request->validated();
        $wingCampusId = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusId !== null && ! in_array((int) $data['campus_id'], $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only assign DPR slots in their assigned wing(s).',
            ], 403);
        }

        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';

        $holidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($data['schedule_date'], (int) $data['campus_id']);
        if ($holidayCheck !== null && $holidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$data['schedule_date']} is marked as {$holidayCheck->day_type} ({$holidayCheck->title}). Schedule changes are locked while existing schedules remain safely preserved.",
            ], 422);
        }

        $subFacId = isset($data['substitute_faculty_id']) ? (int) $data['substitute_faculty_id'] : null;
        if (! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)) {
            $activeLeave = $this->leaveService->activeFacultyLeave($faculty->id, $data['schedule_date'], $startTime, $endTime);
            if ($activeLeave !== null && ($subFacId === null || $subFacId === $faculty->id)) {
                return response()->json([
                    'success' => false,
                    'code' => 'FACULTY_ON_LEAVE',
                    'message' => "Teacher {$faculty->faculty_code} is on approved leave ({$activeLeave->leave_type} · {$activeLeave->scopeLabel()}) on {$data['schedule_date']} and cannot be assigned duties during this window.",
                    'data' => [
                        'leave_id' => $activeLeave->id,
                        'leave_type' => $activeLeave->leave_type,
                        'leave_date' => $activeLeave->leave_date->toDateString(),
                    ],
                ], 422);
            }
            if ($subFacId !== null) {
                $subLeave = $this->leaveService->activeFacultyLeave($subFacId, $data['schedule_date'], $startTime, $endTime);
                if ($subLeave !== null) {
                    return response()->json([
                        'success' => false,
                        'code' => 'SUBSTITUTE_ON_LEAVE',
                        'message' => "Selected substitute teacher is on approved leave ({$subLeave->leave_type} · {$subLeave->scopeLabel()}) on {$data['schedule_date']}.",
                    ], 422);
                }
            }
        }

        $creditCampusId = $taskType === 'VIDEO_RECORDING'
            ? (int) ($data['credit_campus_id'] ?? $data['campus_id'])
            : (int) $data['campus_id'];

        if ($wingCampusId !== null && ! in_array($creditCampusId, $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can credit recording hours only to their assigned wing(s).',
            ], 403);
        }

        $faculty->loadMissing('campusAssignments');
        if (
            ! $faculty->isVisibleInCampus((int) $data['campus_id'])
            || ($creditCampusId !== (int) $data['campus_id'] && ! $faculty->isVisibleInCampus($creditCampusId))
        ) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$faculty->faculty_code} ({$faculty->name}) is scoped to their Primary Branch and is not assigned/shared to this wing.",
            ], 422);
        }

        $batchDisplay = $data['batch_display'] ?? null;
        if (($batchDisplay === null || trim((string) $batchDisplay) === '') && ! empty($data['batch_id'])) {
            $batchRow = Batch::query()->find((int) $data['batch_id']);
            if ($batchRow !== null) {
                $batchDisplay = $batchRow->name;
            }
        }
        if ($locErr = $this->validateDprLocationHierarchy($data)) {
            return $locErr;
        }
        if ($subErr = $this->validateSubstituteEligibility($subFacId, $faculty->id, (int) $data['campus_id'], $creditCampusId)) {
            return $subErr;
        }

        $allowClash = (bool) ($data['allow_clash'] ?? false);

        return \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$data['schedule_date']}", 10)->block(5, function () use ($request, $faculty, $data, $wingCampusId, $taskType, $startTime, $endTime, $subFacId, $creditCampusId, $batchDisplay, $allowClash): JsonResponse {
            $clash = $this->clashService->detectForCandidate(
                scheduleDate: $data['schedule_date'],
                facultyId: $faculty->id,
                campusId: (int) $data['campus_id'],
                buildingId: isset($data['building_id']) ? (int) $data['building_id'] : null,
                roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
                startTime: $startTime,
                endTime: $endTime,
                taskType: $taskType,
                batchId: isset($data['batch_id']) ? (int) $data['batch_id'] : null,
                batchDisplay: $batchDisplay,
            );

            if ($wingCampusId !== null && ! empty($clash['faculty_clashes']) && is_array($clash['faculty_clashes'])) {
                $clash['faculty_clashes'] = array_map(static function (array $item): array {
                    if (empty($item['cross_campus'])) {
                        return $item;
                    }

                    return array_merge($item, [
                        'campus_code' => 'OTHER_WING',
                        'building_code' => null,
                        'room_no' => null,
                        'batch_display' => 'Busy in another wing',
                    ]);
                }, $clash['faculty_clashes']);
            }

            if (! empty($clash['faculty_clashes'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Teacher time overlap blocked: a faculty member cannot be assigned to two places at the same time.',
                    'data' => $clash,
                ], 409);
            }

            if ($clash['has_clash'] && ! $allowClash) {
                return response()->json([
                    'success' => false,
                    'message' => 'Clash detected on faculty timeline or room.',
                    'data' => $clash,
                ], 409);
            }

            $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
            $isBreakStore = in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
            $plannedLectureId = (! $isBreakStore && isset($data['planned_dsp_lecture_id'])) ? (int) $data['planned_dsp_lecture_id'] : null;
            $topicName = ! $isBreakStore && isset($data['topic_name']) && trim((string) $data['topic_name']) !== '' ? trim((string) $data['topic_name']) : null;
            if ($plannedLectureId !== null && \Illuminate\Support\Facades\Schema::hasTable('dsp_lectures')) {
                $lec = \App\Models\DspLecture::query()->with('plan:id,campus_id,status,is_master_plan')->find($plannedLectureId);
                if ($lec === null || $lec->plan === null || (int) $lec->plan->campus_id !== (int) $data['campus_id']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Selected planned lecture does not belong to this wing.',
                    ], 422);
                }
                if ((string) ($lec->plan->status ?? 'ACTIVE') !== 'ACTIVE' || ! empty($lec->plan->is_master_plan)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Selected lecture must belong to an active batch DSP plan.',
                    ], 422);
                }
                if ($topicName === null) {
                    $lbl = trim((string) ($lec->lecture_name ?: $lec->topic_name));
                    $topicName = mb_substr($lbl !== '' ? "L{$lec->lecture_no}: {$lbl}" : "Lecture {$lec->lecture_no}", 0, 200);
                }
            }

            $task = FacultyDprTask::query()->create([
                'schedule_date' => $data['schedule_date'],
                'faculty_id' => $faculty->id,
                'substitute_faculty_id' => $data['substitute_faculty_id'] ?? null,
                'campus_id' => (int) $data['campus_id'],
                'credit_campus_id' => $creditCampusId,
                'building_id' => $data['building_id'] ?? null,
                'room_id' => $data['room_id'] ?? null,
                'batch_id' => $data['batch_id'] ?? null,
                'batch_display' => $batchDisplay,
                'short_class_label' => $data['short_class_label'] ?? null,
                'subject' => $data['subject'] ?? $faculty->subject,
                'topic_name' => $topicName,
                'planned_dsp_lecture_id' => $plannedLectureId,
                'task_type' => $taskType,
                'is_self_study' => (bool) ($data['is_self_study'] ?? false),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_minutes' => $duration,
                'day_rule' => $data['day_rule'] ?? 'DAILY',
                'status' => ScheduleStatus::DRAFT->value,
                'source' => 'MANUAL_DPR',
            ]);

            $this->clashService->recomputeForDate($data['schedule_date']);

            $freshTask = $task->fresh(['campus', 'creditCampus', 'building', 'room']);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'FacultyDprTask',
                'entity_id' => $task->id,
                'action' => 'CREATE_MANUAL_DPR_TASK',
                'new_values' => $task->toArray(),
            ]);

            return response()->json([
                'success' => true,
                'data' => $freshTask,
            ], 201);
        });
    }

    public function updateTask(StoreDprTaskRequest $request, FacultyDprTask $task): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusId !== null && ! in_array((int) $task->campus_id, $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only edit manual DPR tasks within their assigned wing(s).',
            ], 403);
        }

        if ($task->ocs_slot_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'OCS-synced tasks must be updated via PUT /ocs/slots/{id}.',
            ], 422);
        }

        $data = $request->validated();
        if ($wingCampusId !== null && ! in_array((int) $data['campus_id'], $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only move DPR tasks inside their assigned wing(s).',
            ], 403);
        }

        $faculty = Faculty::query()->with(['user:id,is_active', 'campusAssignments'])->findOrFail((int) $task->faculty_id);
        if ($faculty->user !== null && ! $faculty->user->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$faculty->faculty_code} ({$faculty->name}) is deactivated. Past records stay saved, and DPR edits are blocked until reactivated.",
            ], 422);
        }
        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $oldDate = $task->schedule_date->toDateString();
        $newDate = (string) $data['schedule_date'];
        if ($task->hasHistoricalRecords()) {
            $dateChanged = $newDate !== $oldDate;
            $campusChangedHist = (int) $data['campus_id'] !== (int) $task->campus_id;
            $typeChangedHist = $taskType !== TaskTypeOption::normalizeCode($task->task_type);
            if ($dateChanged || $campusChangedHist || $typeChangedHist) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot change date, wing, or task type on a DPR task with existing floor monitoring, EOD, syllabus tracking, or resolution history.',
                ], 422);
            }
        }

        $oldHolidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($oldDate, (int) $task->campus_id);
        if ($oldHolidayCheck !== null && $oldHolidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$oldDate} is marked as {$oldHolidayCheck->day_type} ({$oldHolidayCheck->title}). Existing slots on this holiday cannot be changed while Lock Schedule is ON.",
            ], 422);
        }

        $newHolidayCheck = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($newDate, (int) $data['campus_id']);
        if ($newHolidayCheck !== null && $newHolidayCheck->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$newDate} is marked as {$newHolidayCheck->day_type} ({$newHolidayCheck->title}). Schedule changes are locked while existing schedules remain safely preserved.",
            ], 422);
        }

        $authUser = $request->user();
        $canManageStarted = $authUser->isAdminHead() || $authUser->isAcademicHead() || $authUser->isSuperAdmin();
        $isStartedEdit = $task->hasStartedInIst();
        $changeReason = trim((string) ($data['change_reason'] ?? ''));

        if ($isStartedEdit && ! $canManageStarted) {
            $startLabel = $task->startAtIst()?->format('d M Y, H:i') ?? ($oldDate.' '.substr((string) $task->start_time, 0, 5));

            return response()->json([
                'success' => false,
                'code' => 'SLOT_ALREADY_STARTED',
                'message' => "Cannot edit this slot because the class has already started ({$startLabel} IST). Only Admin or Academic Head can edit a started class with a reason.",
            ], 422);
        }

        if ($isStartedEdit && $canManageStarted && mb_strlen($changeReason) < 5) {
            return response()->json([
                'success' => false,
                'code' => 'CHANGE_REASON_REQUIRED',
                'message' => 'Change reason (min 5 characters) is required when editing a started class.',
                'errors' => ['change_reason' => ['Change reason (min 5 characters) is required.']],
            ], 422);
        }

        $subFacId = isset($data['substitute_faculty_id']) ? (int) $data['substitute_faculty_id'] : null;
        if (! in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true)) {
            $activeLeave = $this->leaveService->activeFacultyLeave($faculty->id, $newDate, $startTime, $endTime);
            if ($activeLeave !== null && ($subFacId === null || $subFacId === $faculty->id)) {
                return response()->json([
                    'success' => false,
                    'code' => 'FACULTY_ON_LEAVE',
                    'message' => "Teacher {$faculty->faculty_code} is on approved leave ({$activeLeave->leave_type} · {$activeLeave->scopeLabel()}) on {$newDate} and requires a substitute during this window.",
                ], 422);
            }
            if ($subFacId !== null) {
                $subLeave = $this->leaveService->activeFacultyLeave($subFacId, $newDate, $startTime, $endTime);
                if ($subLeave !== null) {
                    return response()->json([
                        'success' => false,
                        'code' => 'SUBSTITUTE_ON_LEAVE',
                        'message' => "Selected substitute teacher is on approved leave ({$subLeave->leave_type} · {$subLeave->scopeLabel()}) on {$newDate}.",
                    ], 422);
                }
            }
        }

        $creditCampusId = $taskType === 'VIDEO_RECORDING'
            ? (int) ($data['credit_campus_id'] ?? $data['campus_id'])
            : (int) $data['campus_id'];

        if ($wingCampusId !== null && ! in_array($creditCampusId, $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can credit recording hours only to their assigned wing(s).',
            ], 403);
        }

        if (
            ! $faculty->isVisibleInCampus((int) $data['campus_id'])
            || ($creditCampusId !== (int) $data['campus_id'] && ! $faculty->isVisibleInCampus($creditCampusId))
        ) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$faculty->faculty_code} ({$faculty->name}) is scoped to their Primary Branch and is not assigned/shared to this wing.",
            ], 422);
        }

        $batchDisplay = $data['batch_display'] ?? null;
        if (($batchDisplay === null || trim((string) $batchDisplay) === '') && ! empty($data['batch_id'])) {
            $batchRow = Batch::query()->find((int) $data['batch_id']);
            if ($batchRow !== null) {
                $batchDisplay = $batchRow->name;
            }
        }
        if ($locErr = $this->validateDprLocationHierarchy($data)) {
            return $locErr;
        }
        if ($subErr = $this->validateSubstituteEligibility($subFacId, $faculty->id, (int) $data['campus_id'], $creditCampusId)) {
            return $subErr;
        }

        $allowClash = (bool) ($data['allow_clash'] ?? false);
        $lockDates = array_values(array_unique([$oldDate, $newDate]));
        sort($lockDates);
        $runUpdate = function () use ($request, $task, $faculty, $data, $wingCampusId, $oldDate, $newDate, $taskType, $startTime, $endTime, $subFacId, $creditCampusId, $batchDisplay, $allowClash, $authUser, $changeReason, &$isStartedEdit): JsonResponse {
            $lockedTask = FacultyDprTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($lockedTask->status === ScheduleStatus::CANCELLED) {
                return response()->json([
                    'success' => false,
                    'code' => 'SLOT_ALREADY_CANCELLED',
                    'message' => 'Cannot edit a cancelled slot. Add a new slot instead.',
                ], 422);
            }
            $isStartedEdit = $lockedTask->hasStartedInIst();
            $canManageStartedLocked = $authUser->isAdminHead() || $authUser->isAcademicHead() || $authUser->isSuperAdmin();
            if ($isStartedEdit && ! $canManageStartedLocked) {
                $startLabel = $lockedTask->startAtIst()?->format('d M Y, H:i') ?? ($oldDate.' '.substr((string) $lockedTask->start_time, 0, 5));

                return response()->json([
                    'success' => false,
                    'code' => 'SLOT_ALREADY_STARTED',
                    'message' => "Cannot edit this slot because the class has already started ({$startLabel} IST). Only Admin or Academic Head can edit a started class with a reason.",
                ], 422);
            }
            if ($isStartedEdit && $canManageStartedLocked && mb_strlen($changeReason) < 5) {
                return response()->json([
                    'success' => false,
                    'code' => 'CHANGE_REASON_REQUIRED',
                    'message' => 'Change reason (min 5 characters) is required when editing a started class.',
                    'errors' => ['change_reason' => ['Change reason (min 5 characters) is required.']],
                ], 422);
            }
            $task = $lockedTask;

            $clash = $this->clashService->detectForCandidate(
                scheduleDate: $newDate,
                facultyId: $faculty->id,
                campusId: (int) $data['campus_id'],
                buildingId: isset($data['building_id']) ? (int) $data['building_id'] : null,
                roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
                startTime: $startTime,
                endTime: $endTime,
                taskType: $taskType,
                ignoreDprTaskId: $task->id,
                batchId: isset($data['batch_id']) ? (int) $data['batch_id'] : null,
                batchDisplay: $batchDisplay,
            );

            if ($wingCampusId !== null && ! empty($clash['faculty_clashes']) && is_array($clash['faculty_clashes'])) {
                $clash['faculty_clashes'] = array_map(static function (array $item): array {
                    if (empty($item['cross_campus'])) {
                        return $item;
                    }

                    return array_merge($item, [
                        'campus_code' => 'OTHER_WING',
                        'building_code' => null,
                        'room_no' => null,
                        'batch_display' => 'Busy in another wing',
                    ]);
                }, $clash['faculty_clashes']);
            }

            if (! empty($clash['faculty_clashes'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Teacher time overlap blocked: a faculty member cannot be assigned to two places at the same time.',
                    'data' => $clash,
                ], 409);
            }

            if ($clash['has_clash'] && ! $allowClash) {
                return response()->json([
                    'success' => false,
                    'message' => 'Clash detected on faculty timeline or room.',
                    'data' => $clash,
                ], 409);
            }

            $oldValues = $task->toArray();
            $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
            $isBreakUpd = in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
            $campusChangedUpd = (int) $data['campus_id'] !== (int) $task->campus_id;
            $hasLecKey = array_key_exists('planned_dsp_lecture_id', $data);
            $plannedLectureId = $isBreakUpd
                ? null
                : ($hasLecKey
                    ? ($data['planned_dsp_lecture_id'] ? (int) $data['planned_dsp_lecture_id'] : null)
                    : ($campusChangedUpd ? null : $task->planned_dsp_lecture_id));
            $hasTopicKey = array_key_exists('topic_name', $data);
            $topicName = $isBreakUpd
                ? null
                : ($hasTopicKey
                    ? (trim((string) ($data['topic_name'] ?? '')) !== '' ? trim((string) $data['topic_name']) : null)
                    : $task->topic_name);
            if ($plannedLectureId !== null && \Illuminate\Support\Facades\Schema::hasTable('dsp_lectures')) {
                $lec = \App\Models\DspLecture::query()->with('plan:id,campus_id,status,is_master_plan')->find($plannedLectureId);
                if ($lec === null || $lec->plan === null || (int) $lec->plan->campus_id !== (int) $data['campus_id']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Selected planned lecture does not belong to this wing.',
                    ], 422);
                }
                if ((string) ($lec->plan->status ?? 'ACTIVE') !== 'ACTIVE' || ! empty($lec->plan->is_master_plan)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Selected lecture must belong to an active batch DSP plan.',
                    ], 422);
                }
                if ($topicName === null && (! $hasTopicKey || ($hasLecKey && (int) $plannedLectureId !== (int) $task->planned_dsp_lecture_id))) {
                    $lbl = trim((string) ($lec->lecture_name ?: $lec->topic_name));
                    $topicName = mb_substr($lbl !== '' ? "L{$lec->lecture_no}: {$lbl}" : "Lecture {$lec->lecture_no}", 0, 200);
                }
            }

            $task->update([
                'schedule_date' => $newDate,
                'substitute_faculty_id' => $subFacId,
                'campus_id' => (int) $data['campus_id'],
                'credit_campus_id' => $creditCampusId,
                'building_id' => $data['building_id'] ?? null,
                'room_id' => $data['room_id'] ?? null,
                'batch_id' => $data['batch_id'] ?? null,
                'batch_display' => $batchDisplay,
                'short_class_label' => $data['short_class_label'] ?? null,
                'subject' => $data['subject'] ?? $faculty->subject,
                'topic_name' => $topicName,
                'planned_dsp_lecture_id' => $plannedLectureId,
                'task_type' => $taskType,
                'is_self_study' => (bool) ($data['is_self_study'] ?? false),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_minutes' => $duration,
                'day_rule' => $data['day_rule'] ?? $task->day_rule ?? 'DAILY',
            ]);

            $this->clashService->recomputeForDate($oldDate);
            if ($newDate !== $oldDate) {
                $this->clashService->recomputeForDate($newDate);
            }

            if ($isStartedEdit) {
                app(\App\Services\OcsToDprSyncService::class)->reconcileAfterStartedEdit(
                    task: $task->fresh(),
                    oldFacultyId: isset($oldValues['faculty_id']) ? (int) $oldValues['faculty_id'] : null,
                    reason: $changeReason,
                    actor: $request->user(),
                );
            }

            $freshTask = $task->fresh(['campus', 'creditCampus', 'building', 'room']);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'FacultyDprTask',
                'entity_id' => $task->id,
                'action' => $isStartedEdit ? 'ADMIN_EDIT_STARTED_DPR_TASK' : 'UPDATE_MANUAL_DPR_TASK',
                'old_values' => $oldValues,
                'new_values' => $freshTask?->toArray(),
                'reason' => $isStartedEdit ? $changeReason : null,
            ]);

            if ($isStartedEdit && $freshTask !== null) {
                $notif = app(\App\Services\DualNotificationService::class);
                $timeStr = substr((string) $freshTask->start_time, 0, 5).'–'.substr((string) $freshTask->end_time, 0, 5);
                $notif->notifyChange(
                    faculty: $faculty->loadMissing('user.pushSubscriptions'),
                    targetUser: null,
                    scheduleDate: $freshTask->schedule_date->toDateString(),
                    eventType: 'STARTED_SLOT_EDITED',
                    eventLabel: 'Live Class Updated',
                    title: "Class Updated ({$timeStr})",
                    reason: $changeReason,
                    changes: [['field' => 'Time', 'old' => substr((string) ($oldValues['start_time'] ?? ''), 0, 5).'–'.substr((string) ($oldValues['end_time'] ?? ''), 0, 5), 'new' => $timeStr]],
                    actor: $request->user(),
                    targetUrl: '/teacher',
                );
            }

            return response()->json([
                'success' => true,
                'message' => $isStartedEdit ? 'Started DPR slot updated with reason logged.' : 'DPR slot updated.',
                'data' => $freshTask,
            ]);
        };
        $runWithLocks = static function (array $dates, callable $callback) use (&$runWithLocks): JsonResponse {
            if ($dates === []) {
                return $callback();
            }
            $date = array_shift($dates);

            return \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$date}", 10)->block(5, static fn (): JsonResponse => $runWithLocks($dates, $callback));
        };

        return $runWithLocks($lockDates, $runUpdate);
    }

    public function destroyTask(Request $request, FacultyDprTask $task): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusId !== null && ! in_array((int) $task->campus_id, $wingCampusId, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only delete manual DPR tasks within their assigned wing(s).',
            ], 403);
        }

        if ($task->ocs_slot_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'OCS-synced tasks must be modified or deleted from the OCS Matrix Grid.',
            ], 422);
        }

        $taskDateStr = $task->schedule_date->toDateString();
        $calHoliday = app(\App\Services\AcademicCalendarService::class)->activeDayOnDate($taskDateStr, (int) $task->campus_id);
        if ($calHoliday !== null && $calHoliday->blocksSchedule()) {
            return response()->json([
                'success' => false,
                'code' => 'HOLIDAY_LOCKED',
                'message' => "{$taskDateStr} is marked as {$calHoliday->day_type} ({$calHoliday->title}). Deleting slots on a holiday is locked.",
            ], 422);
        }

        return \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$taskDateStr}", 10)->block(5, function () use ($request, $task, $taskDateStr): JsonResponse {
            $lockedTask = FacultyDprTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($lockedTask->status === ScheduleStatus::CANCELLED) {
                return response()->json([
                    'success' => false,
                    'code' => 'SLOT_ALREADY_CANCELLED',
                    'message' => 'This slot is already cancelled.',
                ], 422);
            }
            $task = $lockedTask;

            $user = $request->user();
            $canCancelStarted = $user->isAdminHead() || $user->isAcademicHead() || $user->isSuperAdmin();
            $cancelReason = trim((string) ($request->input('reason') ?? $request->query('reason') ?? ''));

            if ($task->hasStartedInIst()) {
                if (! $canCancelStarted) {
                    $startLabel = $task->startAtIst()?->format('d M Y, H:i') ?? ($taskDateStr.' '.substr((string) $task->start_time, 0, 5));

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

                $oldValues = $task->toArray();
                $task->update(['status' => ScheduleStatus::CANCELLED->value]);
                app(\App\Services\OcsToDprSyncService::class)->reconcileAfterStartedCancel(
                    task: $task->fresh(),
                    reason: $cancelReason,
                    actor: $user,
                );
                $this->clashService->recomputeForDate($taskDateStr);

                AuditTrail::query()->create([
                    'actor_user_id' => $user->id,
                    'entity_type' => 'FacultyDprTask',
                    'entity_id' => $task->id,
                    'action' => 'CANCEL_STARTED_DPR_TASK',
                    'old_values' => $oldValues,
                    'new_values' => $task->fresh()?->toArray(),
                    'reason' => $cancelReason,
                ]);

                $task->loadMissing(['faculty.user.pushSubscriptions', 'substituteFaculty.user.pushSubscriptions']);
                $notif = app(\App\Services\DualNotificationService::class);
                $timeStr = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
                foreach (array_filter([$task->faculty, $task->substituteFaculty]) as $facModel) {
                    $notif->notifyChange(
                        faculty: $facModel,
                        targetUser: null,
                        scheduleDate: $taskDateStr,
                        eventType: 'STARTED_SLOT_CANCELLED',
                        eventLabel: 'Class Cancelled',
                        title: "Class Cancelled ({$timeStr})",
                        reason: $cancelReason,
                        changes: [['field' => 'Status', 'old' => 'SCHEDULED', 'new' => 'CANCELLED']],
                        actor: $user,
                        targetUrl: '/teacher',
                    );
                }

                return response()->json([
                    'success' => true,
                    'action' => 'CANCELLED',
                    'message' => 'Started DPR slot cancelled (archived with reason; historical records preserved).',
                ]);
            }

            if ($task->hasHistoricalRecords()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete this DPR task because historical Floor Monitoring, EOD Teaching, Syllabus Tracking, or Resolution records are linked to it.',
                ], 422);
            }

            $oldValues = $task->toArray();
            $taskId = $task->id;

            $task->delete();
            $this->clashService->recomputeForDate($taskDateStr);

            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'FacultyDprTask',
                'entity_id' => $taskId,
                'action' => 'DELETE_MANUAL_DPR_TASK',
                'old_values' => $oldValues,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Manual DPR task deleted.',
            ]);
        });
    }

    /**
     * Manually dispatch a single schedule update notification from a teacher's profile/DPR page.
     */
    public function notifySchedule(Request $request, Faculty $faculty): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: this teacher is scoped outside your assigned wing(s).',
            ], 403);
        }

        $data = $request->validate([
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $scheduleDate = (string) $data['schedule_date'];
        $customNote = trim((string) ($data['note'] ?? ''));

        $tasksQuery = FacultyDprTask::query()
            ->with(['campus:id,code', 'building:id,code', 'room:id,room_no'])
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id);
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK'])
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->orderBy('start_time');

        $tasks = DateFilter::eq($tasksQuery, 'schedule_date', $scheduleDate)->get();
        $totalMins = CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks($tasks);
        $durationText = \App\Support\DurationFormatter::formatMinutes((int) $totalMins);

        $slotLines = [];
        foreach ($tasks->take(5) as $t) {
            $range = substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5);
            $loc = trim(($t->campus?->code ?? '').' '.($t->building?->code ?? '').' '.($t->room?->room_no ?? ''));
            $label = trim(($t->batch_display ?: '').' '.($t->subject ?: TaskTypeOption::labelFor($t->task_type)));
            $slotLines[] = trim("{$range} {$label}".($loc !== '' ? " ({$loc})" : ''));
        }
        if ($tasks->count() > 5) {
            $slotLines[] = '+'.($tasks->count() - 5).' more slot(s)';
        }

        $reason = $customNote !== ''
            ? $customNote
            : ($tasks->count() > 0
                ? "Your schedule for {$scheduleDate} has been updated ({$tasks->count()} task(s), {$durationText})."
                : "Your schedule for {$scheduleDate} currently has 0 active tasks.");

        $changes = [
            ['field' => 'Schedule Load', 'old' => 'Check latest', 'new' => "{$tasks->count()} task(s) ({$durationText})"],
        ];
        if ($slotLines !== []) {
            $changes[] = ['field' => 'Slots', 'old' => 'Updated', 'new' => implode('; ', $slotLines)];
        }
        if ($customNote !== '') {
            $changes[] = ['field' => 'Note', 'old' => '—', 'new' => $customNote];
        }

        $faculty->loadMissing('user.pushSubscriptions');
        $res = $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $scheduleDate,
            eventType: 'SCHEDULE_MANUAL_UPDATE',
            eventLabel: 'Schedule Update',
            title: "Schedule Updated ({$scheduleDate})",
            reason: $reason,
            changes: $changes,
            actor: $user,
            targetUrl: '/teacher?date='.$scheduleDate,
        );

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'Faculty',
            'entity_id' => $faculty->id,
            'action' => 'MANUAL_NOTIFY_FACULTY_SCHEDULE',
            'new_values' => [
                'schedule_date' => $scheduleDate,
                'tasks_count' => $tasks->count(),
                'note' => $customNote !== '' ? $customNote : null,
                'delivery_status' => $res['delivery_status'] ?? 'IN_APP_READY',
            ],
            'reason' => $customNote !== '' ? $customNote : 'Manual schedule update sent from teacher profile',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Schedule update notification sent to {$faculty->faculty_code} ({$tasks->count()} task(s) on {$scheduleDate}).",
            'data' => [
                'schedule_date' => $scheduleDate,
                'tasks_count' => $tasks->count(),
                'delivery_status' => $res['delivery_status'] ?? 'IN_APP_READY',
            ],
        ]);
    }

    public function assignSubstitute(Request $request, FacultyDprTask $task): JsonResponse
    {
        $user = $request->user();
        $dateStr = $task->schedule_date->toDateString();
        if (! $this->leaveService->canSchedulerOperateCampus($user, (int) $task->campus_id, $dateStr)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can assign substitutes only inside their assigned or covered wing.',
            ], 403);
        }

        $data = $request->validate([
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'allow_clash' => ['sometimes', 'boolean'],
        ]);

        $substitute = ! empty($data['substitute_faculty_id'])
            ? Faculty::query()->findOrFail((int) $data['substitute_faculty_id'])
            : null;

        $res = $this->leaveService->assignDprTaskSubstitute(
            task: $task,
            substituteFaculty: $substitute,
            actor: $user,
            allowClash: (bool) ($data['allow_clash'] ?? false),
        );

        $responseData = $res['data'] ?? null;
        if (($res['code'] ?? null) === 'SUBSTITUTE_CLASH' && is_array($responseData)) {
            $responseData = $this->clashService->redactForWing($responseData, $user->wingRestrictedCampusIds());
        }

        return response()->json([
            'success' => $res['ok'],
            'code' => $res['code'] ?? null,
            'message' => $res['message'],
            'data' => $responseData,
        ], $res['status']);
    }

    /**
     * Multi-date manual DPR task planner (skips holiday / leave / clash dates cleanly).
     */
    public function storeBulkTasks(Request $request, Faculty $faculty): JsonResponse
    {
        if ($request->has('task_type')) {
            $raw = preg_replace('/[^A-Z0-9_]+/', '_', strtoupper(trim((string) $request->input('task_type')))) ?: '';
            $request->merge(['task_type' => trim($raw, '_')]);
        }
        TaskTypeOption::ensureDefaults();

        $faculty->loadMissing(['user:id,is_active', 'campusAssignments']);
        if ($faculty->user !== null && ! $faculty->user->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Faculty member {$faculty->faculty_code} ({$faculty->name}) is deactivated.",
            ], 422);
        }

        $data = $request->validate([
            'dates' => ['nullable', 'array', 'min:1', 'max:31'],
            'dates.*' => ['date_format:Y-m-d'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'min:1', 'max:7'],
            'campus_id' => ['required', 'integer', 'exists:campuses,id'],
            'credit_campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_display' => ['nullable', 'string', 'max:128'],
            'short_class_label' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:64'],
            'topic_name' => ['nullable', 'string', 'max:200'],
            'planned_lecture_ids' => ['nullable', 'array', 'max:31'],
            'planned_lecture_ids.*' => ['nullable', 'integer', 'exists:dsp_lectures,id'],
            'substitute_faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'is_self_study' => ['nullable', 'boolean'],
            'task_type' => ['required', 'string', 'max:32', \Illuminate\Validation\Rule::in(TaskTypeOption::activeCodes())],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'allow_clash' => ['nullable', 'boolean'],
        ]);

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $data['campus_id'], $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only assign DPR slots in their assigned wing(s).',
            ], 403);
        }

        $plannedIdsInput = array_values($data['planned_lecture_ids'] ?? []);
        $isExplicitDatesMode = ! empty($data['dates']) && is_array($data['dates']);
        if ($isExplicitDatesMode) {
            $pairsByDate = [];
            foreach (array_values($data['dates']) as $idx => $rawDate) {
                $d = trim((string) $rawDate);
                if ($d === '' || isset($pairsByDate[$d])) {
                    continue;
                }
                $pairsByDate[$d] = isset($plannedIdsInput[$idx]) && $plannedIdsInput[$idx] ? (int) $plannedIdsInput[$idx] : null;
            }
            ksort($pairsByDate);
            $pairsByDate = array_slice($pairsByDate, 0, 31, true);
            $dates = array_keys($pairsByDate);
            $plannedIds = array_values($pairsByDate);
        } elseif (! empty($data['date_from']) && ! empty($data['date_to'])) {
            $from = \Carbon\Carbon::createFromFormat('Y-m-d', (string) $data['date_from']);
            $to = \Carbon\Carbon::createFromFormat('Y-m-d', (string) $data['date_to']);
            if (! $from || ! $to || $from->diffInDays($to) > 60) {
                return response()->json(['success' => false, 'message' => 'Date range must be 60 days or fewer.'], 422);
            }
            $weekdays = ! empty($data['weekdays']) ? array_values(array_unique(array_map('intval', $data['weekdays']))) : [1, 2, 3, 4, 5, 6];
            $dates = [];
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                if (in_array($d->dayOfWeekIso, $weekdays, true)) {
                    $dates[] = $d->toDateString();
                }
                if (count($dates) >= 31) {
                    break;
                }
            }
            $plannedIds = $plannedIdsInput;
        } else {
            return response()->json(['success' => false, 'message' => 'Provide either dates[] or date_from + date_to.'], 422);
        }
        if ($dates === []) {
            return response()->json(['success' => false, 'message' => 'No dates match the selected range and weekdays.'], 422);
        }

        $taskType = TaskTypeOption::normalizeCode($data['task_type']);
        $startTime = $data['start_time'].':00';
        $endTime = $data['end_time'].':00';
        $creditCampusId = $taskType === 'VIDEO_RECORDING'
            ? (int) ($data['credit_campus_id'] ?? $data['campus_id'])
            : (int) $data['campus_id'];
        if ($wingCampusIds !== null && ! in_array($creditCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only assign credit campus within their assigned wing(s).',
            ], 403);
        }
        if ($locErr = $this->validateDprLocationHierarchy($data)) {
            return $locErr;
        }
        $subFacId = isset($data['substitute_faculty_id']) ? (int) $data['substitute_faculty_id'] : null;
        if ($subErr = $this->validateSubstituteEligibility($subFacId, $faculty->id, (int) $data['campus_id'], $creditCampusId)) {
            return $subErr;
        }
        if (! $faculty->isVisibleInCampus((int) $data['campus_id']) || ($creditCampusId !== (int) $data['campus_id'] && ! $faculty->isVisibleInCampus($creditCampusId))) {
            return response()->json(['success' => false, 'message' => "Faculty {$faculty->faculty_code} is not assigned to this wing."], 422);
        }

        $batchDisplay = $data['batch_display'] ?? null;
        if (($batchDisplay === null || trim((string) $batchDisplay) === '') && ! empty($data['batch_id'])) {
            $batchDisplay = Batch::query()->whereKey((int) $data['batch_id'])->value('name');
        }
        $duration = $this->clashService->toMinutes($endTime) - $this->clashService->toMinutes($startTime);
        $isBreakBulk = in_array($taskType, ['LUNCH_BREAK', 'ROOM_BREAK'], true);
        $plannedLectureMap = [];
        if (! $isBreakBulk && $plannedIds !== [] && \Illuminate\Support\Facades\Schema::hasTable('dsp_lectures')) {
            $nonNullIds = array_values(array_unique(array_filter(array_map(static fn ($v): int => (int) ($v ?: 0), $plannedIds), static fn (int $id): bool => $id > 0)));
            if ($nonNullIds !== []) {
                $lecs = \App\Models\DspLecture::query()->with('plan:id,campus_id,status,is_master_plan')->whereIn('id', $nonNullIds)->get()->keyBy('id');
                foreach ($nonNullIds as $lid) {
                    $lec = $lecs->get($lid);
                    if ($lec === null || $lec->plan === null || (int) $lec->plan->campus_id !== (int) $data['campus_id']) {
                        return response()->json(['success' => false, 'message' => 'Selected planned lecture does not belong to this wing.'], 422);
                    }
                    if ((string) ($lec->plan->status ?? 'ACTIVE') !== 'ACTIVE' || ! empty($lec->plan->is_master_plan)) {
                        return response()->json(['success' => false, 'message' => 'Selected lecture must belong to an active batch DSP plan.'], 422);
                    }
                    $lbl = trim((string) ($lec->lecture_name ?: $lec->topic_name));
                    $plannedLectureMap[$lid] = mb_substr($lbl !== '' ? "L{$lec->lecture_no}: {$lbl}" : "Lecture {$lec->lecture_no}", 0, 200);
                }
            }
        }
        $allowClash = (bool) ($data['allow_clash'] ?? false);
        $calService = app(\App\Services\AcademicCalendarService::class);

        $created = [];
        $skipped = [];
        $lecIdx = 0;
        $todayIst = now('Asia/Kolkata')->toDateString();
        $derivedDayRule = \App\Services\WeeklySlotFrequencyService::dayRuleFromDates($dates);

        foreach ($dates as $targetDate) {
            if ($targetDate < $todayIst) {
                $skipped[] = ['date' => $targetDate, 'reason_code' => 'PAST_DATE', 'reason' => 'Past date skipped (planning only assigns today or upcoming dates)'];

                continue;
            }
            $holiday = $calService->activeDayOnDate($targetDate, (int) $data['campus_id']);
            if ($holiday !== null && $holiday->blocksSchedule()) {
                $skipped[] = ['date' => $targetDate, 'reason_code' => 'HOLIDAY_LOCKED', 'reason' => "{$holiday->day_type}: {$holiday->title}"];

                continue;
            }

            $outcome = \Illuminate\Support\Facades\Cache::lock("ocs_slot_write_{$targetDate}", 10)->block(5, function () use (
                $request,
                $data,
                $faculty,
                $targetDate,
                $taskType,
                $isBreakBulk,
                $startTime,
                $endTime,
                $duration,
                $creditCampusId,
                $batchDisplay,
                $plannedIds,
                $plannedLectureMap,
                &$lecIdx,
                $allowClash,
                $subFacId,
                $derivedDayRule,
            ): array {
                if (! $isBreakBulk) {
                    $activeLeave = $this->leaveService->activeFacultyLeave($faculty->id, $targetDate, $startTime, $endTime);
                    if ($activeLeave !== null && ($subFacId === null || $subFacId === $faculty->id)) {
                        return ['skip' => ['date' => $targetDate, 'reason_code' => 'FACULTY_ON_LEAVE', 'reason' => "Teacher on {$activeLeave->leave_type} leave"]];
                    }
                    if ($subFacId !== null) {
                        $subLeave = $this->leaveService->activeFacultyLeave($subFacId, $targetDate, $startTime, $endTime);
                        if ($subLeave !== null) {
                            return ['skip' => ['date' => $targetDate, 'reason_code' => 'SUBSTITUTE_ON_LEAVE', 'reason' => "Substitute on {$subLeave->leave_type} leave"]];
                        }
                    }
                }

                $clash = $this->clashService->detectForCandidate(
                    scheduleDate: $targetDate,
                    facultyId: $faculty->id,
                    campusId: (int) $data['campus_id'],
                    buildingId: isset($data['building_id']) ? (int) $data['building_id'] : null,
                    roomId: isset($data['room_id']) ? (int) $data['room_id'] : null,
                    startTime: $startTime,
                    endTime: $endTime,
                    taskType: $taskType,
                    batchId: isset($data['batch_id']) ? (int) $data['batch_id'] : null,
                    batchDisplay: $batchDisplay,
                );
                if (! empty($clash['faculty_clashes'])) {
                    return ['skip' => ['date' => $targetDate, 'reason_code' => 'FACULTY_CLASH', 'reason' => 'Teacher time overlap']];
                }
                if ($clash['has_clash'] && ! $allowClash) {
                    return ['skip' => ['date' => $targetDate, 'reason_code' => 'CLASH', 'reason' => 'Room or batch clash']];
                }

                $plannedLecId = ! $isBreakBulk && isset($plannedIds[$lecIdx]) && $plannedIds[$lecIdx] ? (int) $plannedIds[$lecIdx] : null;
                $topicName = $isBreakBulk
                    ? null
                    : (isset($data['topic_name']) && trim((string) $data['topic_name']) !== ''
                        ? trim((string) $data['topic_name'])
                        : ($plannedLecId !== null ? ($plannedLectureMap[$plannedLecId] ?? null) : null));

                $task = FacultyDprTask::query()->create([
                    'schedule_date' => $targetDate,
                    'faculty_id' => $faculty->id,
                    'substitute_faculty_id' => $subFacId,
                    'campus_id' => (int) $data['campus_id'],
                    'credit_campus_id' => $creditCampusId,
                    'building_id' => $data['building_id'] ?? null,
                    'room_id' => $data['room_id'] ?? null,
                    'batch_id' => $data['batch_id'] ?? null,
                    'batch_display' => $batchDisplay,
                    'short_class_label' => $data['short_class_label'] ?? null,
                    'subject' => $data['subject'] ?? $faculty->subject,
                    'topic_name' => $topicName,
                    'planned_dsp_lecture_id' => $plannedLecId,
                    'task_type' => $taskType,
                    'is_self_study' => (bool) ($data['is_self_study'] ?? false),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'duration_minutes' => $duration,
                    'day_rule' => $derivedDayRule,
                    'status' => ScheduleStatus::DRAFT->value,
                    'source' => 'MANUAL_DPR',
                ]);
                $this->clashService->recomputeForDate($targetDate);

                AuditTrail::query()->create([
                    'actor_user_id' => $request->user()->id,
                    'entity_type' => 'FacultyDprTask',
                    'entity_id' => $task->id,
                    'action' => 'CREATE_BULK_MANUAL_DPR_TASK',
                    'new_values' => [
                        'schedule_date' => $targetDate,
                        'campus_id' => (int) $data['campus_id'],
                        'credit_campus_id' => $creditCampusId,
                        'faculty_id' => $faculty->id,
                        'substitute_faculty_id' => $subFacId,
                        'room_id' => $data['room_id'] ?? null,
                        'batch_display' => $batchDisplay,
                        'task_type' => $taskType,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'allow_clash' => $allowClash,
                        'planned_dsp_lecture_id' => $plannedLecId,
                    ],
                ]);

                $lecIdx++;

                return ['created' => ['date' => $targetDate, 'task_id' => $task->id, 'planned_dsp_lecture_id' => $plannedLecId, 'topic_name' => $topicName]];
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
                FacultyDprTask::query()->whereIn('id', array_column($created, 'task_id'))->update(['day_rule' => $actualDayRule]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => count($created).' DPR slot(s) created (DRAFT)'.(count($skipped) > 0 ? ', '.count($skipped).' date(s) skipped.' : '.'),
            'data' => [
                'created_count' => count($created),
                'skipped_count' => count($skipped),
                'created' => $created,
                'skipped' => $skipped,
            ],
        ], count($created) > 0 ? 201 : 200);
    }

    /**
     * Multi-day upcoming & planned DPR schedule for Admin/Scheduler (includes DRAFT + PUBLISHED).
     */
    public function upcomingSchedule(Request $request, Faculty $faculty): JsonResponse
    {
        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: this teacher is scoped outside your assigned wing(s).',
            ], 403);
        }

        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();
        $hasDspSessionsTable = \Illuminate\Support\Facades\Schema::hasTable('dsp_lecture_sessions');
        $rawFrom = trim((string) $request->query('date_from', $todayIst));
        $rawTo = trim((string) $request->query('date_to', $nowIst->copy()->addDays(30)->toDateString()));
        $dateFrom = \Carbon\Carbon::canBeCreatedFromFormat($rawFrom, 'Y-m-d') ? $rawFrom : $todayIst;
        $dateTo = \Carbon\Carbon::canBeCreatedFromFormat($rawTo, 'Y-m-d') ? $rawTo : $nowIst->copy()->addDays(30)->toDateString();
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $fromC = \Carbon\Carbon::createFromFormat('Y-m-d', $dateFrom);
        $toC = \Carbon\Carbon::createFromFormat('Y-m-d', $dateTo);
        if ($fromC && $toC && $fromC->diffInDays($toC) > 60) {
            $dateTo = $fromC->copy()->addDays(60)->toDateString();
        }

        $tasks = FacultyDprTask::query()
            ->with(['campus', 'creditCampus', 'building', 'room', 'ocsSlot:id,ocs_division_id', 'faculty:id,faculty_code,name', 'substituteFaculty:id,faculty_code,name', 'monitoringLog', 'eodTeachingLog'])
            ->withExists('objections')
            ->when($hasDspSessionsTable, fn ($q) => $q->withExists('dspSessions'))
            ->where(function ($q) use ($faculty): void {
                $q->where('faculty_id', $faculty->id)
                    ->orWhere('substitute_faculty_id', $faculty->id);
            })
            ->where('status', '!=', ScheduleStatus::CANCELLED->value)
            ->when($wingCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $wingCampusIds))
            ->orderBy('schedule_date')
            ->orderBy('start_time');
        $rawRows = DateFilter::range($tasks, 'schedule_date', $dateFrom, $dateTo)->limit(501)->get();
        $truncated = $rawRows->count() > 500;
        $rows = $truncated ? $rawRows->take(500)->values() : $rawRows;
        $dspTargetByTask = \App\Services\DspTrackingEngineService::resolveActiveLectureMapForTasks($rows);
        $weeklyFreqByTask = \App\Services\WeeklySlotFrequencyService::buildMapForTasks(
            $rows,
            (int) $faculty->id,
            $wingCampusIds,
            false,
            null,
        );

        $grouped = [];
        foreach ($rows as $t) {
            $d = $t->schedule_date->toDateString();
            $hasHistorical = $t->monitoringLog !== null
                || $t->eodTeachingLog !== null
                || (bool) ($t->objections_exists ?? false)
                || (bool) ($t->dsp_sessions_exists ?? false)
                || (bool) ($t->has_mid_lecture_shift ?? false);
            $grouped[$d][] = [
                'id' => $t->id,
                'schedule_date' => $d,
                'ocs_slot_id' => $t->ocs_slot_id,
                'ocs_division_id' => $t->ocsSlot?->ocs_division_id,
                'campus_id' => $t->campus_id,
                'credit_campus_id' => $t->credit_campus_id,
                'building_id' => $t->building_id,
                'room_id' => $t->room_id,
                'batch_id' => $t->batch_id,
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
                'is_substitute_duty' => $t->faculty_id !== $faculty->id && $t->substitute_faculty_id === $faculty->id,
                'is_self_study' => (bool) $t->is_self_study,
                'task_type' => $t->task_type,
                'task_label' => TaskTypeOption::labelFor($t->task_type),
                'task_color' => TaskTypeOption::colorFor($t->task_type),
                'start_time' => substr((string) $t->start_time, 0, 5),
                'end_time' => substr((string) $t->end_time, 0, 5),
                'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($t),
                'status' => $t->status->value,
                'source' => $t->source,
                'has_fac_clash' => $t->has_fac_clash,
                'has_room_clash' => $t->has_room_clash,
                'has_batch_clash' => (bool) $t->has_batch_clash,
                'clash_details' => is_array($t->clash_details)
                    ? $this->clashService->redactForWing($t->clash_details, $wingCampusIds)
                    : $t->clash_details,
                'has_started' => $t->hasStartedInIst($nowIst),
                'has_historical_records' => $hasHistorical,
                'has_mid_lecture_shift' => (bool) ($t->has_mid_lecture_shift ?? false),
                'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($t),
                'monitoring_log' => $t->monitoringLog,
                'eod_teaching_log' => $t->eodTeachingLog,
                'dsp_target' => $dspTargetByTask[(int) $t->id] ?? null,
                'weekly_frequency' => $weeklyFreqByTask[(int) $t->id] ?? null,
            ];
        }

        $days = [];
        foreach ($grouped as $d => $dayTasks) {
            $days[] = [
                'date' => $d,
                'day_label' => \Carbon\Carbon::createFromFormat('Y-m-d', $d)?->format('D') ?? '',
                'tasks_count' => count($dayTasks),
                'draft_count' => count(array_filter($dayTasks, static fn (array $r): bool => $r['status'] === ScheduleStatus::DRAFT->value)),
                'tasks' => $dayTasks,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'total_slots' => $rows->count(),
                'truncated' => $truncated,
                'days' => $days,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateDprLocationHierarchy(array $data): ?JsonResponse
    {
        $campusId = (int) $data['campus_id'];
        if (! empty($data['building_id'])) {
            $building = \App\Models\Building::query()->find((int) $data['building_id']);
            if ($building === null || (int) $building->campus_id !== $campusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Building does not belong to the specified wing.',
                ], 422);
            }
        }
        if (! empty($data['room_id'])) {
            $room = \App\Models\Room::query()->find((int) $data['room_id']);
            if ($room === null || (int) $room->campus_id !== $campusId || (! empty($data['building_id']) && (int) $room->building_id !== (int) $data['building_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Room does not belong to the specified wing/building.',
                ], 422);
            }
        }
        if (! empty($data['batch_id'])) {
            $batch = Batch::query()->find((int) $data['batch_id']);
            if ($batch === null || (int) $batch->campus_id !== $campusId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Batch does not belong to the specified wing.',
                ], 422);
            }
        }

        return null;
    }

    private function validateSubstituteEligibility(?int $subFacId, int $primaryFacultyId, int $campusId, int $creditCampusId): ?JsonResponse
    {
        if ($subFacId === null || $subFacId <= 0) {
            return null;
        }
        if ($subFacId === $primaryFacultyId) {
            return response()->json([
                'success' => false,
                'message' => 'Substitute faculty must be different from the assigned faculty.',
            ], 422);
        }
        $sub = Faculty::query()->with(['user:id,is_active', 'campusAssignments'])->find($subFacId);
        if ($sub === null || ($sub->user !== null && ! $sub->user->is_active)) {
            return response()->json([
                'success' => false,
                'message' => 'Selected substitute faculty is deactivated or not found.',
            ], 422);
        }
        if (! $sub->isVisibleInCampus($campusId) || ($creditCampusId !== $campusId && ! $sub->isVisibleInCampus($creditCampusId))) {
            return response()->json([
                'success' => false,
                'message' => "Substitute faculty {$sub->faculty_code} is not assigned/shared to this wing.",
            ], 422);
        }

        return null;
    }

    public function showTask(Request $request, FacultyDprTask $task): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! in_array((int) $task->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: task belongs to another wing.',
            ], 403);
        }

        $hasDspSessionsTable = \Illuminate\Support\Facades\Schema::hasTable('dsp_lecture_sessions');
        $task->load([
            'campus',
            'creditCampus',
            'building.campus',
            'room',
            'batch',
            'faculty',
            'substituteFaculty',
            'ocsSlot.ocsDivision',
            'ocsSlot.executionCampus',
            'ocsSlot.batch',
            'monitoringLog',
            'eodTeachingLog',
        ]);
        $task->loadExists('objections');
        if ($hasDspSessionsTable) {
            $task->loadExists('dspSessions');
        }

        $taskDate = $task->schedule_date->toDateString();
        $nowIst = now('Asia/Kolkata');
        $hasHistorical = $task->monitoringLog !== null
            || $task->eodTeachingLog !== null
            || (bool) ($task->objections_exists ?? false)
            || (bool) ($task->dsp_sessions_exists ?? false)
            || (bool) ($task->has_mid_lecture_shift ?? false);

        $safeClashDetails = is_array($task->clash_details)
            ? $this->clashService->redactForWing($task->clash_details, $wingCampusIds)
            : $task->clash_details;

        $rowLeave = $task->faculty_id !== null && ! in_array($task->task_type, ['LUNCH_BREAK', 'ROOM_BREAK'], true)
            ? $this->leaveService->activeFacultyLeave((int) $task->faculty_id, $taskDate, (string) $task->start_time, (string) $task->end_time)
            : null;
        $hasSub = $task->substitute_faculty_id !== null;
        $covStatus = $rowLeave === null ? 'ON_SCHEDULE' : ($hasSub ? 'COVERED' : 'NEEDS_SUBSTITUTE');

        $serializedTask = [
            'id' => $task->id,
            'ocs_slot_id' => $task->ocs_slot_id,
            'ocs_division_id' => $task->ocsSlot?->ocs_division_id,
            'campus_id' => $task->campus_id,
            'credit_campus_id' => $task->credit_campus_id,
            'building_id' => $task->building_id,
            'room_id' => $task->room_id,
            'batch_id' => $task->batch_id,
            'campus_code' => $task->campus?->code,
            'credit_campus_code' => $task->creditCampus?->code,
            'building_code' => $task->building?->code,
            'room_no' => $task->room?->room_no,
            'batch_display' => $task->batch_display,
            'short_class_label' => $task->short_class_label,
            'subject' => $task->subject,
            'topic_name' => $task->topic_name,
            'planned_dsp_lecture_id' => $task->planned_dsp_lecture_id,
            'faculty_id' => $task->faculty_id,
            'faculty_code' => $task->faculty?->faculty_code,
            'faculty_name' => $task->faculty?->name,
            'substitute_faculty_id' => $task->substitute_faculty_id,
            'substitute_faculty_code' => $task->substituteFaculty?->faculty_code,
            'substitute_faculty_name' => $task->substituteFaculty?->name,
            'faculty_on_leave' => $rowLeave !== null,
            'leave_type' => $rowLeave?->leave_type,
            'leave_scope' => $rowLeave?->leave_scope,
            'coverage_status' => $covStatus,
            'is_self_study' => (bool) $task->is_self_study,
            'task_type' => $task->task_type,
            'task_label' => TaskTypeOption::labelFor($task->task_type),
            'task_color' => TaskTypeOption::colorFor($task->task_type),
            'start_time' => substr((string) $task->start_time, 0, 5),
            'end_time' => substr((string) $task->end_time, 0, 5),
            'duration_minutes' => CrossWingBreakAnalysisService::taskDurationMinutes($task),
            'day_rule' => $task->day_rule,
            'status' => $task->status->value,
            'source' => $task->source,
            'has_fac_clash' => (bool) $task->has_fac_clash,
            'has_room_clash' => (bool) $task->has_room_clash,
            'has_batch_clash' => (bool) $task->has_batch_clash,
            'clash_details' => $safeClashDetails,
            'has_started' => $task->hasStartedInIst($nowIst),
            'has_historical_records' => $hasHistorical,
            'has_mid_lecture_shift' => (bool) ($task->has_mid_lecture_shift ?? false),
            'shift_segments' => \App\Services\EffectiveSegmentResolver::serializeSegmentsForTask($task),
        ];

        $ocsSlotPayload = null;
        if ($task->ocsSlot !== null) {
            $slot = $task->ocsSlot;
            $slotDate = $slot->schedule_date->toDateString();
            $floorInfo = $task->room?->floor_label !== null
                ? ['floor_number' => (int) ($task->room->floor_number ?? 99), 'floor_label' => $task->room->floor_label]
                : \App\Support\RoomFloorResolver::resolve($task->building?->code, $task->room?->room_no);
            $ocsSlotPayload = [
                'id' => $slot->id,
                'dpr_task_id' => $task->id,
                'has_mid_lecture_shift' => (bool) ($task->has_mid_lecture_shift ?? false),
                'shift_segments' => $serializedTask['shift_segments'],
                'has_started' => $slot->hasStartedInIst($nowIst),
                'has_historical_records' => $hasHistorical,
                'ocs_division_id' => $slot->ocs_division_id,
                'ocs_division_code' => $slot->ocsDivision?->code,
                'ocs_division_name' => $slot->ocsDivision?->name,
                'schedule_date' => $slotDate,
                'campus_id' => $slot->campus_id,
                'campus_code' => $task->campus?->code,
                'building_id' => $slot->building_id,
                'building_code' => $task->building?->code,
                'room_id' => $slot->room_id,
                'room_no' => $task->room?->room_no,
                'floor_number' => $floorInfo['floor_number'],
                'floor_label' => $floorInfo['floor_label'],
                'batch_id' => $slot->batch_id,
                'batch_display' => $slot->batch_display,
                'short_class_label' => $slot->short_class_label ?: $slot->batch?->short_class_label,
                'faculty_id' => $slot->faculty_id,
                'faculty_code' => $task->faculty?->faculty_code,
                'faculty_name' => $task->faculty?->name,
                'substitute_faculty_id' => $slot->substitute_faculty_id,
                'substitute_faculty_code' => $task->substituteFaculty?->faculty_code,
                'substitute_faculty_name' => $task->substituteFaculty?->name,
                'faculty_on_leave' => $rowLeave !== null,
                'leave_type' => $rowLeave?->leave_type,
                'leave_scope' => $rowLeave?->leave_scope,
                'coverage_status' => $covStatus,
                'emp_code' => $task->faculty?->emp_code,
                'subject' => $slot->subject,
                'topic_name' => $slot->topic_name,
                'planned_dsp_lecture_id' => $slot->planned_dsp_lecture_id,
                'task_type' => $slot->task_type,
                'is_self_study' => (bool) $slot->is_self_study,
                'task_label' => TaskTypeOption::labelFor($slot->task_type),
                'task_color' => TaskTypeOption::colorFor($slot->task_type),
                'execution_campus_id' => $slot->execution_campus_id,
                'execution_campus_code' => $slot->executionCampus?->code,
                'start_time' => substr((string) $slot->start_time, 0, 5),
                'end_time' => substr((string) $slot->end_time, 0, 5),
                'time_key' => substr((string) $slot->start_time, 0, 5).'-'.substr((string) $slot->end_time, 0, 5),
                'duration_minutes' => $slot->duration_minutes,
                'status' => $slot->status->value,
                'has_unpublished_changes' => (bool) $slot->has_unpublished_changes || $slot->status === ScheduleStatus::DRAFT,
                'last_change_note' => $slot->last_change_note,
                'has_fac_clash' => (bool) $task->has_fac_clash,
                'has_room_clash' => (bool) $task->has_room_clash,
                'has_batch_clash' => (bool) $task->has_batch_clash,
                'clash_details' => $safeClashDetails,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'kind' => $ocsSlotPayload !== null ? 'ocs' : 'dpr',
                'schedule_date' => $ocsSlotPayload['schedule_date'] ?? $taskDate,
                'ocs_slot' => $ocsSlotPayload,
                'task' => $serializedTask,
            ],
        ]);
    }
}
