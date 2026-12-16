<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\PunctualityObjection;
use App\Models\TeacherNotice;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\PunctualityGovernanceService;
use App\Services\ResolutionWindowService;
use App\Services\TeacherNoticeDispatchService;
use App\Services\TeacherReportPdfService;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ResolutionAndNoticeController extends Controller
{
    public function __construct(
        private readonly ClashDetectionService $clashService,
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherNoticeDispatchService $noticeDispatchService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly PunctualityGovernanceService $governanceService,
    ) {}

    public function indexResolutions(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $facultyId = $request->query('faculty_id');
        $wingCampusId = $request->user()->wingRestrictedCampusId();

        $query = PunctualityObjection::query()
            ->with([
                'faculty.homeCampus',
                'dprTask.campus',
                'dprTask.room',
                'monitoringLog',
                'reviewer',
            ])
            ->when($wingCampusId !== null, fn ($q) => $q->where(function ($wq) use ($wingCampusId): void {
                $wq->whereHas('dprTask', fn ($dq) => $dq->where('campus_id', $wingCampusId))
                    ->orWhere(function ($fb) use ($wingCampusId): void {
                        $fb->whereNull('dpr_task_id')
                            ->whereHas('faculty', fn ($fq) => $fq->where('home_campus_id', $wingCampusId));
                    });
            }))
            ->orderByRaw("CASE WHEN status = 'PENDING_AH' THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        if (is_string($status) && $status !== '' && $status !== 'ALL') {
            $query->where('status', $status);
        }

        if ($facultyId !== null && $facultyId !== '') {
            $query->where('faculty_id', (int) $facultyId);
        }

        $items = $query->limit(100)->get();

        return response()->json([
            'success' => true,
            'data' => $items->map(function (PunctualityObjection $o): array {
                $dateStr = $o->task_date?->toDateString() ?? $o->week_start_date->toDateString();
                $window = $this->windowService->windowForDate($dateStr);

                return [
                    'id' => $o->id,
                    'faculty_id' => $o->faculty_id,
                    'faculty_code' => $o->faculty?->faculty_code,
                    'faculty_name' => $o->faculty?->name,
                    'home_campus' => $o->faculty?->homeCampus?->code,
                    'dpr_task_id' => $o->dpr_task_id,
                    'monitoring_log_id' => $o->monitoring_log_id,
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
                    'current_log' => $o->monitoringLog ? [
                        'status' => $o->monitoringLog->status->value,
                        'actual_in_time' => $o->monitoringLog->actual_in_time ? substr((string) $o->monitoringLog->actual_in_time, 0, 5) : null,
                        'actual_out_time' => $o->monitoringLog->actual_out_time ? substr((string) $o->monitoringLog->actual_out_time, 0, 5) : null,
                        'credit_minutes' => $o->monitoringLog->credit_minutes,
                    ] : null,
                ];
            })->values()->all(),
        ]);
    }

    public function resolve(Request $request, PunctualityObjection $objection): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVE,REJECT'],
            'ah_resolution_note' => ['required', 'string', 'min:3', 'max:1000'],
            'adjusted_status' => ['nullable', 'in:HELD,NAHI_HUA,CHHUTTI,CANCELLED'],
            'adjusted_in_time' => ['nullable', 'date_format:H:i'],
            'adjusted_out_time' => ['nullable', 'date_format:H:i'],
            'adjusted_credit_minutes' => ['nullable', 'integer', 'min:0', 'max:720'],
        ]);

        $admin = $request->user();
        $objection->loadMissing(['faculty.user.pushSubscriptions', 'dprTask', 'monitoringLog']);
        $wingCampusId = $admin->wingRestrictedCampusId();

        $taskCampusId = $objection->dprTask?->campus_id ?? $objection->faculty?->home_campus_id;
        if ($wingCampusId !== null && (int) $taskCampusId !== $wingCampusId) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only review resolutions for tasks inside their assigned wing.',
            ], 403);
        }

        $targetDate = $objection->task_date?->toDateString() ?? $objection->week_start_date->toDateString();
        $window = $this->windowService->windowForDate($targetDate);
        if ($window['is_finalized']) {
            return response()->json([
                'success' => false,
                'message' => "Conditional lock: Week ({$window['week_label']}) is finalized after Monday cutoff ({$window['resolution_deadline_label']}).",
            ], 423);
        }

        $isApprove = $data['decision'] === 'APPROVE';
        $newStatus = $isApprove ? ObjectionStatus::CCTV_VERIFIED_APPROVED : ObjectionStatus::CCTV_VERIFIED_REJECTED;

        $adjStatusStr = $data['adjusted_status'] ?? $objection->requested_status;
        $adjInStr = $data['adjusted_in_time'] ?? ($objection->requested_in_time ? substr((string) $objection->requested_in_time, 0, 5) : null);
        $adjOutStr = $data['adjusted_out_time'] ?? ($objection->requested_out_time ? substr((string) $objection->requested_out_time, 0, 5) : null);

        $existingLog = $objection->monitoringLog;
        $mergedIn = $adjInStr ? $adjInStr.':00' : $existingLog?->actual_in_time;
        $mergedOut = $adjOutStr ? $adjOutStr.':00' : $existingLog?->actual_out_time;

        if ($isApprove && $mergedIn !== null && $mergedOut !== null && $mergedOut <= $mergedIn) {
            return response()->json([
                'success' => false,
                'message' => 'Verified Out time must be strictly after Verified In time.',
            ], 422);
        }

        $oldSnapshot = $objection->toArray();
        $changes = [];

        $alreadyProcessed = false;
        DB::transaction(function () use (
            $objection,
            $admin,
            $data,
            $isApprove,
            $newStatus,
            $adjStatusStr,
            $adjInStr,
            $adjOutStr,
            $oldSnapshot,
            &$changes,
            &$alreadyProcessed
        ): void {
            $lockedObj = PunctualityObjection::query()->whereKey($objection->id)->lockForUpdate()->first();
            if ($lockedObj === null || $lockedObj->status !== ObjectionStatus::PENDING_AH) {
                $alreadyProcessed = true;

                return;
            }

            $resolvedCreditMins = $data['adjusted_credit_minutes'] ?? null;

            if ($isApprove && ($objection->monitoring_log_id !== null || $objection->dpr_task_id !== null)) {
                $task = $objection->dprTask;
                $log = $objection->monitoringLog;

                $finalStatus = $adjStatusStr
                    ? MonitoringStatus::from($adjStatusStr)
                    : ($log?->status ?? MonitoringStatus::HELD);

                $finalIn = $adjInStr ? $adjInStr.':00' : $log?->actual_in_time;
                $finalOut = $adjOutStr ? $adjOutStr.':00' : $log?->actual_out_time;

                $isSelfStudy = $log?->hui_activity === HuiActivity::SELF_STUDY && $finalStatus !== MonitoringStatus::HELD;
                $resolvedHuiActivity = ($finalStatus === MonitoringStatus::HELD && $log?->hui_activity === HuiActivity::SELF_STUDY)
                    ? HuiActivity::AS_SCHEDULED
                    : ($log?->hui_activity ?? HuiActivity::AS_SCHEDULED);
                if ($resolvedCreditMins === null) {
                    if ($isSelfStudy || in_array($finalStatus, [MonitoringStatus::NAHI_HUA, MonitoringStatus::CHHUTTI, MonitoringStatus::CANCELLED], true)) {
                        $resolvedCreditMins = 0;
                    } elseif ($finalIn !== null && $finalOut !== null && $finalOut > $finalIn) {
                        $resolvedCreditMins = $this->clashService->toMinutes($finalOut) - $this->clashService->toMinutes($finalIn);
                    } else {
                        $resolvedCreditMins = $task !== null
                            ? CrossWingBreakAnalysisService::taskDurationMinutes($task)
                            : ($log?->credit_minutes ?? 0);
                    }
                }

                $oldLogStatus = $log?->status?->value ?? 'Pending';
                $oldLogCredit = $log?->credit_minutes ?? 0;

                if ($log !== null) {
                    $shouldLock = $finalStatus !== MonitoringStatus::HELD || $finalOut !== null;
                    $log->update([
                        'status' => $finalStatus->value,
                        'hui_activity' => $resolvedHuiActivity->value,
                        'actual_in_time' => $finalIn,
                        'actual_out_time' => $finalOut,
                        'credit_faculty_id' => $resolvedCreditMins > 0
                            ? ($log->credit_faculty_id ?? $log->substitute_faculty_id ?? $task?->faculty_id)
                            : null,
                        'credit_minutes' => $resolvedCreditMins,
                        'exit_submitted_at' => $shouldLock ? ($log->exit_submitted_at ?? now()) : $log->exit_submitted_at,
                        'is_locked' => $shouldLock,
                        'remark' => trim("Resolution approved: {$data['ah_resolution_note']}"),
                    ]);
                } elseif ($task !== null) {
                    $shouldLock = $finalStatus !== MonitoringStatus::HELD || $finalOut !== null;
                    $createdLog = MonitoringLog::query()->create([
                        'dpr_task_id' => $task->id,
                        'logged_by_user_id' => $admin->id,
                        'status' => $finalStatus->value,
                        'hui_activity' => HuiActivity::AS_SCHEDULED->value,
                        'actual_in_time' => $finalIn,
                        'actual_out_time' => $finalOut,
                        'credit_faculty_id' => $resolvedCreditMins > 0 ? $task->faculty_id : null,
                        'credit_minutes' => $resolvedCreditMins,
                        'remark' => trim("Resolution approved: {$data['ah_resolution_note']}"),
                        'exit_submitted_at' => $shouldLock ? now() : null,
                        'lock_at' => now(),
                        'is_locked' => $shouldLock,
                    ]);
                    $objection->monitoring_log_id = $createdLog->id;
                }

                $changes[] = ['field' => 'Monitoring Status', 'old' => $oldLogStatus, 'new' => $finalStatus->value];
                $changes[] = ['field' => 'Duty Credit', 'old' => "{$oldLogCredit} min", 'new' => "{$resolvedCreditMins} min"];
                if ($adjInStr || $adjOutStr) {
                    $changes[] = ['field' => 'Verified Timing', 'old' => 'Prior Entry', 'new' => ($adjInStr ?: '—').'–'.($adjOutStr ?: '—')];
                }
            } else {
                $changes[] = ['field' => 'Resolution Status', 'old' => $objection->status->value, 'new' => $newStatus->value];
            }

            $objection->update([
                'monitoring_log_id' => $objection->monitoring_log_id,
                'status' => $newStatus->value,
                'reviewed_by_user_id' => $admin->id,
                'adjusted_status' => $isApprove ? ($adjStatusStr ?? null) : null,
                'adjusted_in_time' => $isApprove && $adjInStr ? $adjInStr.':00' : null,
                'adjusted_out_time' => $isApprove && $adjOutStr ? $adjOutStr.':00' : null,
                'adjusted_credit_minutes' => $isApprove ? $resolvedCreditMins : null,
                'ah_resolution_note' => trim((string) $data['ah_resolution_note']),
                'resolved_at' => now(),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $admin->id,
                'entity_type' => 'PunctualityObjection',
                'entity_id' => $objection->id,
                'action' => $isApprove ? 'APPROVE_TEACHER_RESOLUTION' : 'REJECT_TEACHER_RESOLUTION',
                'old_values' => $oldSnapshot,
                'new_values' => $objection->fresh()->toArray(),
                'reason' => trim((string) $data['ah_resolution_note']),
            ]);
        });

        if ($alreadyProcessed) {
            return response()->json([
                'success' => false,
                'message' => 'Conditional lock: This resolution request has already been processed.',
            ], 409);
        }

        $clashWarning = null;
        if ($isApprove && $objection->dprTask !== null) {
            $resolvedTask = $objection->dprTask->fresh(['monitoringLog']);
            if ($resolvedTask !== null) {
                if ($resolvedTask->monitoringLog !== null) {
                    $this->governanceService->syncAndAlertForMonitoringLog($resolvedTask, $resolvedTask->monitoringLog, $admin);
                }
                $this->clashService->recomputeForDate($targetDate);
                $checkIn = $resolvedTask->monitoringLog?->actual_in_time ?? (string) $resolvedTask->start_time;
                $checkOut = $resolvedTask->monitoringLog?->actual_out_time ?? (string) $resolvedTask->end_time;
                if ($checkIn && $checkOut && $checkOut > $checkIn) {
                    $detected = $this->clashService->detectForCandidate(
                        scheduleDate: $targetDate,
                        facultyId: $resolvedTask->monitoringLog?->substitute_faculty_id ?? $resolvedTask->faculty_id,
                        campusId: $resolvedTask->campus_id,
                        buildingId: $resolvedTask->building_id,
                        roomId: $resolvedTask->room_id,
                        startTime: $checkIn,
                        endTime: $checkOut,
                        taskType: $resolvedTask->task_type,
                        ignoreDprTaskId: $resolvedTask->id,
                        batchId: $resolvedTask->batch_id,
                        batchDisplay: $resolvedTask->batch_display,
                    );
                    if ($detected['has_clash']) {
                        $clashWarning = $detected;
                    }
                }
            }
        }

        $notice = $this->noticeDispatchService->issueNotice(
            faculty: $objection->faculty,
            issuer: $admin,
            noticeDate: $targetDate,
            category: 'RESOLUTION_UPDATE',
            severity: $isApprove ? 'INFO' : 'WARNING',
            title: $isApprove
                ? "Resolution Approved ({$targetDate})"
                : "Resolution Decision ({$targetDate})",
            message: ($isApprove ? 'Admin Incharge approved your correction request: ' : 'Admin Incharge reviewed your request: ')
                .trim((string) $data['ah_resolution_note']),
            relatedObjectionId: $objection->id,
            changes: $changes,
        );

        return response()->json([
            'success' => true,
            'message' => $isApprove
                ? ($clashWarning ? 'Resolution approved & synced (clash warning detected on adjusted timings).' : 'Resolution approved & synced. Notice emailed with PDF report.')
                : 'Resolution decision logged and teacher notified.',
            'data' => [
                'objection' => $objection->fresh(['faculty', 'reviewer', 'monitoringLog']),
                'notice' => $notice,
                'clash_warning' => $clashWarning,
            ],
        ]);
    }

    public function indexNotices(Request $request): JsonResponse
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $facultyId = $request->query('faculty_id');
        $query = TeacherNotice::query()
            ->with(['faculty', 'issuer'])
            ->when($wingCampusId !== null, fn ($q) => $q->visibleInWing($wingCampusId))
            ->orderByDesc('id');

        if ($facultyId !== null && $facultyId !== '') {
            $query->where('faculty_id', (int) $facultyId);
        }

        return response()->json([
            'success' => true,
            'data' => $query->limit(100)->get(),
        ]);
    }

    public function storeNotice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'faculty_id' => ['required', 'integer', 'exists:faculty,id'],
            'notice_date' => ['nullable', 'date_format:Y-m-d'],
            'category' => ['required', 'in:NOTICE,COMPLAINT,COMPLIANCE_WARNING,RESOLUTION_UPDATE'],
            'severity' => ['required', 'in:INFO,WARNING,URGENT'],
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        /** @var Faculty $faculty */
        $faculty = Faculty::query()->with(['user.pushSubscriptions', 'homeCampus'])->findOrFail((int) $data['faculty_id']);
        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $faculty->home_campus_id !== $wingCampusId) {
            $wingCheckQuery = FacultyDprTask::query()
                ->where('faculty_id', $faculty->id)
                ->where('campus_id', $wingCampusId);
            if (! DateFilter::eq($wingCheckQuery, 'schedule_date', $noticeDate)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can issue notices only for faculty stationed in or scheduled inside their wing.',
                ], 403);
            }
        }
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();

        if ($noticeDate > $todayIst) {
            return response()->json([
                'success' => false,
                'message' => "Conditional lock: Cannot dispatch notices or complaints for a future date ({$noticeDate}).",
            ], 422);
        }

        if (in_array($data['category'], ['COMPLAINT', 'COMPLIANCE_WARNING'], true) && $noticeDate === $todayIst) {
            $dayTasksQuery = FacultyDprTask::query()
                ->with('monitoringLog')
                ->where('faculty_id', $faculty->id)
                ->where('task_type', '!=', 'LUNCH_BREAK');
            $dayTasks = DateFilter::eq($dayTasksQuery, 'schedule_date', $noticeDate)->get();

            if ($dayTasks->isNotEmpty()) {
                $anyCompletedOrMonitored = $dayTasks->contains(function (FacultyDprTask $t) use ($nowIst, $noticeDate): bool {
                    if ($t->monitoringLog !== null) {
                        return true;
                    }
                    $endAt = Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $noticeDate.' '.substr((string) $t->end_time, 0, 8),
                        'Asia/Kolkata'
                    );

                    return $nowIst->greaterThanOrEqualTo($endAt);
                });

                if (! $anyCompletedOrMonitored) {
                    return response()->json([
                        'success' => false,
                        'message' => "Conditional lock: Cannot issue a complaint or warning before any scheduled class or duty completes or is monitored on {$noticeDate}.",
                    ], 422);
                }
            }
        }

        $notice = $this->noticeDispatchService->issueNotice(
            faculty: $faculty,
            issuer: $request->user(),
            noticeDate: $noticeDate,
            category: $data['category'],
            severity: $data['severity'],
            title: trim((string) $data['title']),
            message: trim((string) $data['message']),
        );

        return response()->json([
            'success' => true,
            'message' => 'Notice issued to teacher with Push Notification, Brevo Email & attached PDF report.',
            'data' => $notice,
        ], 201);
    }

    public function facultyReportPdf(Request $request, Faculty $faculty): Response
    {
        $wingCampusId = $request->user()->wingRestrictedCampusId();
        $todayIst = now('Asia/Kolkata')->toDateString();
        $dateParam = (string) ($request->query('date') ?? $request->query('date_to') ?? $todayIst);
        $date = Carbon::canBeCreatedFromFormat($dateParam, 'Y-m-d') ? $dateParam : $todayIst;
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;
        $layout = strtolower(trim((string) $request->query('layout', 'full')));
        if (! in_array($layout, ['full', 'timetable_daily', 'timetable_weekly'], true)) {
            $layout = 'full';
        }

        if ($wingCampusId !== null && (int) $faculty->home_campus_id !== $wingCampusId) {
            $wingCheck = FacultyDprTask::query()
                ->where('faculty_id', $faculty->id)
                ->where('campus_id', $wingCampusId);
            DateFilter::range($wingCheck, 'schedule_date', $dateFrom ?: $date, $dateTo ?: $date);
            if (! $wingCheck->exists()) {
                abort(403, 'Forbidden: Wing Admin cannot export PDF reports for faculty outside their assigned wing.');
            }
        }

        $pdfBinary = $this->pdfService->renderPdfBinary($faculty, $date, $dateFrom, $dateTo, false, $layout, $wingCampusId);
        $rangeTag = ($dateFrom && $dateTo && $dateFrom !== $dateTo) ? "{$dateFrom}_to_{$dateTo}" : $date;
        $prefix = match ($layout) {
            'timetable_daily' => 'PCP_Timetable_Daily',
            'timetable_weekly' => 'PCP_Timetable_Weekly',
            default => 'PCP_Report',
        };
        $filename = "{$prefix}_{$faculty->faculty_code}_{$rangeTag}.pdf";

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
