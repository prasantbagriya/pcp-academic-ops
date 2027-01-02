<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\NoticeTemplate;
use App\Models\PunctualityObjection;
use App\Models\TeacherNotice;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DocxNoticeParserService;
use App\Services\NoticeTemplateService;
use App\Services\PunctualityGovernanceService;
use App\Services\ResolutionWindowService;
use App\Services\TeacherNoticeDispatchService;
use App\Services\TeacherReportPdfService;
use App\Support\DateFilter;
use App\Support\NoticeHtmlSanitizer;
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
        private readonly NoticeTemplateService $templateService,
        private readonly DocxNoticeParserService $docxParser,
    ) {}

    public function indexResolutions(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $facultyId = $request->query('faculty_id');
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();

        $query = PunctualityObjection::query()
            ->with([
                'faculty.homeCampus',
                'dprTask.campus',
                'dprTask.room',
                'monitoringLog',
                'reviewer',
            ])
            ->when($wingCampusIds !== null, fn ($q) => $q->where(function ($wq) use ($wingCampusIds): void {
                $wq->whereHas('dprTask', fn ($dq) => $dq->whereIn('campus_id', $wingCampusIds))
                    ->orWhere(function ($fb) use ($wingCampusIds): void {
                        $fb->whereNull('dpr_task_id')
                            ->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $wingCampusIds));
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
        $wingCampusIds = $admin->wingRestrictedCampusIds();

        $taskCampusId = $objection->dprTask?->campus_id ?? $objection->faculty?->home_campus_id;
        if ($wingCampusIds !== null && ! in_array((int) $taskCampusId, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can only review resolutions for tasks inside their assigned wing(s).',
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
                    $verifiedOnTime = $finalStatus === MonitoringStatus::HELD
                        && $finalIn !== null
                        && $task !== null
                        && $this->clashService->toMinutes($finalIn) <= $this->clashService->toMinutes((string) $task->start_time);
                    $log->update([
                        'status' => $finalStatus->value,
                        'hui_activity' => $resolvedHuiActivity->value,
                        'actual_in_time' => $finalIn,
                        'actual_out_time' => $finalOut,
                        'teacher_arrived_on_time' => $verifiedOnTime ? true : $log->teacher_arrived_on_time,
                        'credit_faculty_id' => ($resolvedCreditMins > 0 && ! (bool) ($task?->has_mid_lecture_shift ?? false))
                            ? (($log->substitute_faculty_id !== null && (int) $objection->faculty_id === (int) $log->substitute_faculty_id)
                                ? $log->substitute_faculty_id
                                : ($log->credit_faculty_id ?? $log->substitute_faculty_id ?? $task?->substitute_faculty_id ?? $task?->faculty_id))
                            : null,
                        'credit_minutes' => $resolvedCreditMins,
                        'exit_submitted_at' => $shouldLock ? ($log->exit_submitted_at ?? now()) : $log->exit_submitted_at,
                        'is_locked' => $shouldLock,
                        'remark' => trim("Resolution approved: {$data['ah_resolution_note']}"),
                    ]);
                } elseif ($task !== null) {
                    $shouldLock = $finalStatus !== MonitoringStatus::HELD || $finalOut !== null;
                    $verifiedOnTime = $finalStatus === MonitoringStatus::HELD
                        && $finalIn !== null
                        && $this->clashService->toMinutes($finalIn) <= $this->clashService->toMinutes((string) $task->start_time);
                    $createdLog = MonitoringLog::query()->create([
                        'dpr_task_id' => $task->id,
                        'logged_by_user_id' => $admin->id,
                        'status' => $finalStatus->value,
                        'hui_activity' => HuiActivity::AS_SCHEDULED->value,
                        'actual_in_time' => $finalIn,
                        'actual_out_time' => $finalOut,
                        'teacher_arrived_on_time' => $verifiedOnTime,
                        'credit_faculty_id' => ($resolvedCreditMins > 0 && ! (bool) ($task->has_mid_lecture_shift ?? false))
                            ? ($task->substitute_faculty_id ?? $task->faculty_id)
                            : null,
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
                app(\App\Services\DspTrackingEngineService::class)->syncFromMonitoringLog($resolvedTask);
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
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $facultyId = $request->query('faculty_id');
        $replyStatus = $request->query('reply_status');
        $todayIst = now('Asia/Kolkata')->toDateString();

        app(\App\Services\PenaltyLedgerService::class)->activateExpiredNoticeLinkedEntries(
            is_numeric($facultyId) ? (int) $facultyId : null,
            $wingCampusIds,
        );

        $baseQuery = TeacherNotice::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->visibleInWings($wingCampusIds))
            ->when($facultyId !== null && $facultyId !== '', fn ($q) => $q->where('faculty_id', (int) $facultyId));

        $activeCount = (clone $baseQuery)
            ->activeForProfileAndReports()
            ->count();

        $pendingObjectionsCount = (clone $baseQuery)
            ->where('reply_status', 'OBJECTION_PENDING')
            ->count();

        $rejectedCount = (clone $baseQuery)
            ->whereIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED'])
            ->count();

        $query = $baseQuery
            ->with([
                'campus.academicHeadUser',
                'faculty.homeCampus.academicHeadUser',
                'issuer',
                'ahReviewer',
                'template:id,name,slug',
                'penaltyRule:id,code,name,category,default_points',
                'penaltyEntries:id,teacher_notice_id,status,total_points',
            ])
            ->orderByRaw("CASE WHEN reply_status = 'OBJECTION_PENDING' THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        if ($replyStatus === 'NOTICE_REJECTED') {
            $query->whereIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED']);
        } elseif ($replyStatus === 'ALL') {
            // Return both active and rejected notices for scoped history drawers
        } elseif (is_string($replyStatus) && $replyStatus !== '') {
            $query->where('reply_status', $replyStatus);
        } else {
            $query->activeForProfileAndReports();
        }

        return response()->json([
            'success' => true,
            'active_count' => $activeCount,
            'pending_objections_count' => $pendingObjectionsCount,
            'rejected_count' => $rejectedCount,
            'data' => $query->limit(100)->get()->map(fn (TeacherNotice $n): array => $n->serializeForApi($todayIst))->values()->all(),
        ]);
    }

    public function reviewNoticeReply(Request $request, TeacherNotice $notice): JsonResponse
    {
        $admin = $request->user();
        if (! $admin->isAdminHead() && ! $admin->hasPermission('resolutions_approval')) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or authorized approvers can decide notice objections.',
            ], 403);
        }

        $notice->loadMissing(['campus', 'faculty.homeCampus', 'issuer']);
        $wingCampusIds = $admin->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! TeacherNotice::query()->whereKey($notice->id)->visibleInWings($wingCampusIds)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Academic Head can review notice objections only within their assigned wing.',
            ], 403);
        }

        $data = $request->validate([
            'decision' => ['required', 'in:APPROVE_NOTICE,REJECT_NOTICE'],
            'ah_review_note' => ['required', 'string', 'min:3', 'max:1500'],
        ]);

        // APPROVE_NOTICE -> AH keeps/approves the notice (stays in teacher's profile & reports)
        // REJECT_NOTICE  -> AH rejects/removes the notice (removed from teacher's profile & reports)
        $isNoticeApproved = $data['decision'] === 'APPROVE_NOTICE';
        $nextReplyStatus = $isNoticeApproved ? 'NOTICE_APPROVED' : 'NOTICE_REJECTED';
        $note = trim((string) $data['ah_review_note']);
        $alreadyReviewed = false;
        $fresh = null;

        DB::transaction(function () use ($notice, $admin, $isNoticeApproved, $nextReplyStatus, $note, &$alreadyReviewed, &$fresh): void {
            $locked = TeacherNotice::query()->whereKey($notice->id)->lockForUpdate()->first();
            if ($locked === null || $locked->reply_status !== 'OBJECTION_PENDING') {
                $alreadyReviewed = true;

                return;
            }

            $oldValues = [
                'reply_status' => $locked->reply_status,
                'ah_review_note' => $locked->ah_review_note,
            ];

            $locked->update([
                'reply_status' => $nextReplyStatus,
                'ah_reviewed_by_user_id' => $admin->id,
                'ah_review_note' => $note,
                'ah_reviewed_at' => now(),
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $admin->id,
                'entity_type' => 'TeacherNotice',
                'entity_id' => $locked->id,
                'action' => $isNoticeApproved ? 'AH_APPROVE_NOTICE' : 'AH_REJECT_REMOVE_NOTICE',
                'old_values' => $oldValues,
                'new_values' => [
                    'reply_status' => $nextReplyStatus,
                    'ah_review_note' => $note,
                ],
                'reason' => $note,
            ]);

            $lockedFresh = $locked->fresh(['campus.academicHeadUser', 'faculty.user.pushSubscriptions', 'faculty.homeCampus.academicHeadUser', 'issuer', 'ahReviewer', 'template:id,name,slug', 'penaltyRule:id,code,name,category,default_points', 'penaltyEntries:id,teacher_notice_id,status,total_points']);
            if ($lockedFresh !== null) {
                app(\App\Services\PenaltyLedgerService::class)->syncNoticeOutcomeToPenalty($lockedFresh, $admin, $note);
                $lockedFresh->load(['penaltyEntries:id,teacher_notice_id,status,total_points']);
            }
            $fresh = $lockedFresh;
        });

        if ($alreadyReviewed) {
            return response()->json([
                'success' => false,
                'message' => 'This notice objection has already been reviewed or no objection is pending.',
            ], 409);
        }
        if ($fresh !== null && $fresh->faculty !== null) {
            app(\App\Services\DualNotificationService::class)->notifyChange(
                faculty: $fresh->faculty,
                targetUser: $fresh->faculty->user,
                scheduleDate: $fresh->notice_date?->toDateString() ?? now('Asia/Kolkata')->toDateString(),
                eventType: 'NOTICE_OBJECTION_DECISION',
                eventLabel: $isNoticeApproved ? 'Notice Approved (Stands Valid)' : 'Notice Rejected & Removed',
                title: $isNoticeApproved
                    ? "Notice Approved (Kept in Profile & Reports): {$fresh->title}"
                    : "Notice Rejected & Removed: {$fresh->title}",
                reason: $note,
                changes: [
                    ['field' => 'Notice Outcome', 'old' => 'OBJECTION_PENDING', 'new' => $fresh->timelineSummary()['final_validity_label']],
                    ['field' => 'AH Remarks', 'old' => '—', 'new' => $note],
                ],
                actor: $admin,
                targetUrl: '/teacher',
            );
        }

        $todayIst = now('Asia/Kolkata')->toDateString();

        return response()->json([
            'success' => true,
            'message' => $isNoticeApproved
                ? 'Notice approved by Academic Head — remains active in teacher profile & reports.'
                : 'Notice rejected & removed — excluded from teacher profile & reports.',
            'data' => $fresh?->serializeForApi($todayIst),
        ]);
    }

    public function indexTemplates(Request $request): JsonResponse
    {
        $this->templateService->ensureSystemTemplates();
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedRole = strtoupper(trim((string) $request->query('target_role', 'TEACHER')));
        $effectiveRole = in_array($requestedRole, [...NoticeTemplate::TARGET_ROLES, 'ALL'], true)
            ? $requestedRole
            : 'TEACHER';

        $templates = NoticeTemplate::query()
            ->with(['campus:id,code,name', 'penaltyRule:id,code,name,category,default_points,is_active'])
            ->visibleToWings($wingCampusIds)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role'), fn ($q) => $q->forTargetRole($effectiveRole))
            ->orderByDesc('is_system')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $templates,
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $this->validateTemplatePayload($request);
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: selected wing is outside your assigned access.'], 403);
        }
        $resolvedCampusId = $requestedCampusId ?? ($wingCampusIds !== null ? $wingCampusIds[0] : null);
        $targetRole = strtoupper((string) ($data['target_role'] ?? 'TEACHER'));
        $isTeacher = $targetRole === 'TEACHER';
        $ruleId = ($isTeacher && isset($data['penalty_rule_id']) && $data['penalty_rule_id'] !== null)
            ? (int) $data['penalty_rule_id']
            : null;
        $applyFault = $isTeacher && (array_key_exists('apply_fault_points', $data)
            ? (bool) $data['apply_fault_points']
            : ($ruleId !== null));
        $defaultPrefix = match ($targetRole) {
            'FLOOR_INCHARGE' => 'No./AHO-FI/',
            'BUILDING_INCHARGE' => 'No./AHO-BI/',
            'SCHEDULER' => 'No./AHO-OCS/',
            'QA_MANAGER' => 'No./AHO-QA/',
            default => 'No./AHO/',
        };

        $payload = [
            'campus_id' => $resolvedCampusId,
            'name' => trim((string) $data['name']),
            'category' => $data['category'],
            'custom_type_label' => isset($data['custom_type_label']) && trim((string) $data['custom_type_label']) !== ''
                ? trim((string) $data['custom_type_label'])
                : null,
            'severity' => $data['severity'],
            'penalty_rule_id' => $ruleId,
            'apply_fault_points' => $applyFault && $ruleId !== null,
            'default_fault_quantity' => max(1, min(100, (int) ($data['default_fault_quantity'] ?? 1))),
            'reference_prefix' => isset($data['reference_prefix']) && trim((string) $data['reference_prefix']) !== ''
                ? trim((string) $data['reference_prefix'])
                : $defaultPrefix,
            'default_subject' => trim((string) $data['default_subject']),
            'default_salutation' => isset($data['default_salutation']) && trim((string) $data['default_salutation']) !== ''
                ? trim((string) $data['default_salutation'])
                : ($isTeacher ? 'Dear {{faculty_name}},' : 'Dear {{recipient_name}},'),
            'body_html' => NoticeHtmlSanitizer::sanitize((string) $data['body_html']),
            'structured_table_json' => NoticeHtmlSanitizer::sanitizeStructuredTable($data['structured_table_json'] ?? null),
            'default_action_note' => isset($data['default_action_note']) && trim((string) $data['default_action_note']) !== ''
                ? trim((string) $data['default_action_note'])
                : null,
            'default_cc' => isset($data['default_cc']) && trim((string) $data['default_cc']) !== ''
                ? trim((string) $data['default_cc'])
                : null,
            'default_signatory' => isset($data['default_signatory']) && trim((string) $data['default_signatory']) !== ''
                ? trim((string) $data['default_signatory'])
                : '{{issuer_name}}',
            'default_designation' => isset($data['default_designation']) && trim((string) $data['default_designation']) !== ''
                ? trim((string) $data['default_designation'])
                : 'Academic Head ({{campus_code}}) Campus',
            'default_contact_line' => isset($data['default_contact_line']) && trim((string) $data['default_contact_line']) !== ''
                ? trim((string) $data['default_contact_line'])
                : 'www.pcpsikar.com · pcpsikar@gmail.com',
            'is_system' => false,
            'is_active' => true,
            'created_by_user_id' => $request->user()->id,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role')) {
            $payload['target_role'] = $targetRole;
        }

        $template = NoticeTemplate::query()->create($payload);

        return response()->json([
            'success' => true,
            'message' => 'Notice format saved as reusable template.',
            'data' => $template->fresh(['campus:id,code,name', 'penaltyRule:id,code,name,category,default_points,is_active']),
        ], 201);
    }

    public function updateTemplate(Request $request, NoticeTemplate $template): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && $template->campus_id !== null && ! in_array((int) $template->campus_id, $wingCampusIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Cannot edit another wing notice template.',
            ], 403);
        }

        $data = $this->validateTemplatePayload($request);
        $existingRole = strtoupper((string) ($template->target_role ?? 'TEACHER'));
        $requestedRole = isset($data['target_role']) ? strtoupper((string) $data['target_role']) : $existingRole;
        if ($template->is_system && \Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role') && $requestedRole !== $existingRole) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot change target role of a core PCP starter format. Save a new custom template instead.',
            ], 422);
        }
        $targetRole = $template->is_system ? $existingRole : $requestedRole;
        $isTeacher = $targetRole === 'TEACHER';
        $ruleId = $isTeacher
            ? (array_key_exists('penalty_rule_id', $data)
                ? ($data['penalty_rule_id'] !== null ? (int) $data['penalty_rule_id'] : null)
                : $template->penalty_rule_id)
            : null;
        $applyFault = $isTeacher && (array_key_exists('apply_fault_points', $data)
            ? (bool) $data['apply_fault_points']
            : ($ruleId !== null));
        $defaultPrefix = match ($targetRole) {
            'FLOOR_INCHARGE' => 'No./AHO-FI/',
            'BUILDING_INCHARGE' => 'No./AHO-BI/',
            'SCHEDULER' => 'No./AHO-OCS/',
            'QA_MANAGER' => 'No./AHO-QA/',
            default => 'No./AHO/',
        };

        $attrs = [
            'name' => trim((string) $data['name']),
            'category' => $data['category'],
            'custom_type_label' => isset($data['custom_type_label']) && trim((string) $data['custom_type_label']) !== ''
                ? trim((string) $data['custom_type_label'])
                : null,
            'severity' => $data['severity'],
            'penalty_rule_id' => $ruleId,
            'apply_fault_points' => $applyFault && $ruleId !== null,
            'default_fault_quantity' => max(1, min(100, (int) ($data['default_fault_quantity'] ?? $template->default_fault_quantity ?? 1))),
            'reference_prefix' => isset($data['reference_prefix']) && trim((string) $data['reference_prefix']) !== ''
                ? trim((string) $data['reference_prefix'])
                : $defaultPrefix,
            'default_subject' => trim((string) $data['default_subject']),
            'default_salutation' => isset($data['default_salutation']) && trim((string) $data['default_salutation']) !== ''
                ? trim((string) $data['default_salutation'])
                : 'Dear {{faculty_name}},',
            'body_html' => NoticeHtmlSanitizer::sanitize((string) $data['body_html']),
            'structured_table_json' => NoticeHtmlSanitizer::sanitizeStructuredTable($data['structured_table_json'] ?? null),
            'default_action_note' => isset($data['default_action_note']) && trim((string) $data['default_action_note']) !== ''
                ? trim((string) $data['default_action_note'])
                : null,
            'default_cc' => isset($data['default_cc']) && trim((string) $data['default_cc']) !== ''
                ? trim((string) $data['default_cc'])
                : null,
            'default_signatory' => isset($data['default_signatory']) && trim((string) $data['default_signatory']) !== ''
                ? trim((string) $data['default_signatory'])
                : '{{issuer_name}}',
            'default_designation' => isset($data['default_designation']) && trim((string) $data['default_designation']) !== ''
                ? trim((string) $data['default_designation'])
                : 'Academic Head ({{campus_code}}) Campus',
            'default_contact_line' => isset($data['default_contact_line']) && trim((string) $data['default_contact_line']) !== ''
                ? trim((string) $data['default_contact_line'])
                : 'www.pcpsikar.com · pcpsikar@gmail.com',
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role')) {
            $attrs['target_role'] = $targetRole;
        }

        // Wing Admin customizing a Global/System preset clones a dedicated Wing copy so other wings stay intact
        if ($wingCampusIds !== null && $template->campus_id === null) {
            $cloneCampusId = (isset($data['campus_id']) && in_array((int) $data['campus_id'], $wingCampusIds, true))
                ? (int) $data['campus_id']
                : $wingCampusIds[0];
            $cloned = NoticeTemplate::query()->create([
                ...$attrs,
                'campus_id' => $cloneCampusId,
                'slug' => null,
                'is_system' => false,
                'is_active' => true,
                'created_by_user_id' => $request->user()->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Saved a customizable copy of this format for your wing.',
                'data' => $cloned->fresh(['campus:id,code,name', 'penaltyRule:id,code,name,category,default_points,is_active']),
            ]);
        }

        if (array_key_exists('campus_id', $data)) {
            if ($wingCampusIds !== null && ($data['campus_id'] === null || ! in_array((int) $data['campus_id'], $wingCampusIds, true))) {
                return response()->json(['success' => false, 'message' => 'Forbidden: target wing is outside your assigned access.'], 403);
            }
            $attrs['campus_id'] = $data['campus_id'];
        }

        $template->update($attrs);

        return response()->json([
            'success' => true,
            'message' => 'Notice format updated.',
            'data' => $template->fresh(['campus:id,code,name', 'penaltyRule:id,code,name,category,default_points,is_active']),
        ]);
    }

    public function archiveTemplate(Request $request, NoticeTemplate $template): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ($template->campus_id === null || ! in_array((int) $template->campus_id, $wingCampusIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing Admin can archive only templates belonging to their assigned wing.',
            ], 403);
        }

        if ($template->is_system) {
            return response()->json([
                'success' => false,
                'message' => 'Core PCP starter formats cannot be archived. You can edit them directly.',
            ], 422);
        }

        $template->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Notice template archived.',
        ]);
    }

    public function importDocxTemplate(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'extensions:docx',
                'mimetypes:application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/zip',
                'max:3072',
            ],
            'save_as_template' => ['nullable', 'boolean'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'target_role' => ['nullable', 'in:TEACHER,FLOOR_INCHARGE,BUILDING_INCHARGE,SCHEDULER'],
            'name' => ['nullable', 'string', 'min:2', 'max:140'],
        ]);

        try {
            $parsed = $this->docxParser->parseUploadedFile($request->file('file'));
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DOCX notice template import failed', ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Could not safely parse the uploaded .docx file.',
            ], 422);
        }

        if ($request->filled('name')) {
            $parsed['name'] = trim((string) $request->input('name'));
        }

        $savedTemplate = null;
        if ($request->boolean('save_as_template', false)) {
            $wingCampusIds = $request->user()->wingRestrictedCampusIds();
            $reqCid = $request->filled('campus_id') ? (int) $request->input('campus_id') : null;
            if ($wingCampusIds !== null && $reqCid !== null && ! in_array($reqCid, $wingCampusIds, true)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: selected wing is outside your assigned access.'], 403);
            }
            $resolvedCampusId = $reqCid ?? ($wingCampusIds !== null ? $wingCampusIds[0] : null);
            $importTargetRole = strtoupper((string) ($request->input('target_role', 'TEACHER')));
            $createAttrs = [
                'campus_id' => $resolvedCampusId,
                'name' => $parsed['name'],
                'category' => $parsed['category'],
                'custom_type_label' => $parsed['custom_type_label'],
                'severity' => $parsed['severity'],
                'reference_prefix' => match ($importTargetRole) {
                    'FLOOR_INCHARGE' => 'No./AHO-FI/',
                    'BUILDING_INCHARGE' => 'No./AHO-BI/',
                    'SCHEDULER' => 'No./AHO-OCS/',
                    'QA_MANAGER' => 'No./AHO-QA/',
                    default => $parsed['reference_prefix'],
                },
                'default_subject' => $parsed['default_subject'],
                'default_salutation' => $importTargetRole === 'TEACHER'
                    ? $parsed['default_salutation']
                    : 'Dear {{recipient_name}},',
                'body_html' => $parsed['body_html'],
                'structured_table_json' => $parsed['structured_table_json'],
                'default_action_note' => $parsed['default_action_note'],
                'default_cc' => $parsed['default_cc'],
                'default_signatory' => $parsed['default_signatory'],
                'default_designation' => $parsed['default_designation'],
                'default_contact_line' => $parsed['default_contact_line'],
                'is_system' => false,
                'is_active' => true,
                'created_by_user_id' => $request->user()->id,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role')) {
                $createAttrs['target_role'] = $importTargetRole;
            }

            $savedTemplate = NoticeTemplate::query()->create($createAttrs)->fresh('campus:id,code,name');
        }

        return response()->json([
            'success' => true,
            'message' => $savedTemplate !== null
                ? "Imported '{$savedTemplate->name}' from .docx and saved to selectable templates."
                : 'Extracted notice content and tables from .docx cleanly.',
            'data' => [
                'parsed' => $parsed,
                'template' => $savedTemplate,
            ],
        ], $savedTemplate !== null ? 201 : 200);
    }

    public function nextNoticeReference(Request $request): JsonResponse
    {
        $data = $request->validate([
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'template_id' => ['nullable', 'integer', 'exists:notice_templates,id'],
            'notice_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $user = $request->user();
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());

        $faculty = null;
        if (isset($data['faculty_id'])) {
            /** @var Faculty $faculty */
            $faculty = Faculty::query()->with('homeCampus')->findOrFail((int) $data['faculty_id']);
            if (! $this->isFacultyAllowedForWing($faculty, $wingCampusIds, $noticeDate)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can inspect notice references only for faculty inside their wing(s).',
                ], 403);
            }
        }

        $requestedCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: selected wing is outside your assigned access.'], 403);
        }
        $resolvedCampusId = $requestedCampusId
            ?? ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null)
            ?? ($faculty?->home_campus_id ? (int) $faculty->home_campus_id : null)
            ?? ($user->campus_id ? (int) $user->campus_id : null);

        $resolvedCampus = $resolvedCampusId !== null
            ? Campus::query()->find($resolvedCampusId)
            : $faculty?->homeCampus;

        $templatePrefix = 'No./AHO/';
        if (isset($data['template_id'])) {
            $tpl = NoticeTemplate::query()->find((int) $data['template_id']);
            if ($tpl !== null && trim((string) $tpl->reference_prefix) !== '') {
                $templatePrefix = trim((string) $tpl->reference_prefix);
            }
        }

        $meta = $this->templateService->previewReferenceMeta(
            prefix: $templatePrefix,
            facultyId: $faculty?->id,
            campusId: $resolvedCampus?->id,
            campusCode: $resolvedCampus?->code,
        );

        return response()->json([
            'success' => true,
            'data' => [
                ...$meta,
                'faculty_id' => $faculty?->id,
            ],
        ]);
    }

    public function storeNotice(Request $request): JsonResponse
    {
        $data = $this->validateNoticeComposePayload($request);
        $targetIds = $this->resolveTargetFacultyIds($data);
        if ($targetIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'Select at least one recipient faculty member.',
            ], 422);
        }

        $faculties = Faculty::query()
            ->with(['user.pushSubscriptions', 'homeCampus'])
            ->whereIn('id', $targetIds)
            ->get()
            ->keyBy('id');

        $orderedFaculties = collect($targetIds)
            ->map(fn (int $id): ?Faculty => $faculties->get($id))
            ->filter()
            ->values();

        if ($orderedFaculties->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No valid faculty recipients found.',
            ], 404);
        }

        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if ($tplError = $this->validateTemplateForTeacher(isset($data['template_id']) ? (int) $data['template_id'] : null, $wingCampusIds)) {
            return $tplError;
        }
        $nowIst = now('Asia/Kolkata');
        $todayIst = $nowIst->toDateString();

        if ($noticeDate > $todayIst) {
            return response()->json([
                'success' => false,
                'message' => "Conditional lock: Cannot dispatch notices or complaints for a future date ({$noticeDate}).",
            ], 422);
        }

        $qpTask = null;
        $hasPaperTaskContext = false;
        if (isset($data['question_paper_task_id']) && $data['question_paper_task_id'] !== null) {
            $qpTask = \App\Models\QuestionPaperTask::query()->find((int) $data['question_paper_task_id']);
            if ($qpTask === null || $qpTask->status === 'CANCELLED') {
                return response()->json([
                    'success' => false,
                    'message' => 'Referenced question paper task was not found or is cancelled.',
                ], 422);
            }
            if ($wingCampusIds !== null && ! in_array((int) $qpTask->campus_id, $wingCampusIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: question paper task belongs to another wing.',
                ], 403);
            }
            if (count($orderedFaculties) !== 1 || (int) $qpTask->faculty_id !== (int) $orderedFaculties[0]->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Question paper task does not match the selected teacher recipient.',
                ], 422);
            }
            $hasPaperTaskContext = true;
        }

        foreach ($orderedFaculties as $faculty) {
            if (! $this->isFacultyAllowedForWing($faculty, $wingCampusIds, $noticeDate)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can issue notices only for faculty stationed in or scheduled inside their wing.',
                ], 403);
            }

            if (! $hasPaperTaskContext && in_array($data['category'], ['COMPLAINT', 'COMPLIANCE_WARNING'], true) && $noticeDate === $todayIst) {
                $dayTasksQuery = FacultyDprTask::query()
                    ->with('monitoringLog')
                    ->where('faculty_id', $faculty->id)
                    ->where('status', ScheduleStatus::PUBLISHED->value)
                    ->whereNotIn('task_type', ['LUNCH_BREAK', 'ROOM_BREAK']);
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
                            'message' => "Conditional lock: Cannot issue a complaint or warning for {$faculty->faculty_code} before any scheduled class or duty completes or is monitored on {$noticeDate}.",
                        ], 422);
                    }
                }
            }
        }

        $bodyHtml = $data['body_html'] ?? null;
        $plainMsg = (string) ($data['message'] ?? '');
        if (NoticeHtmlSanitizer::toPlainText($bodyHtml ?: $plainMsg) === '') {
            return response()->json([
                'success' => false,
                'message' => 'Notice content cannot be empty.',
            ], 422);
        }

        $requestedCampusId = isset($data['campus_id']) && $data['campus_id'] !== null ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: selected wing is outside your assigned access.'], 403);
        }

        $issued = [];
        foreach ($orderedFaculties as $faculty) {
            $noticeWingId = $requestedCampusId
                ?? ($wingCampusIds !== null && $faculty->home_campus_id !== null && in_array((int) $faculty->home_campus_id, $wingCampusIds, true)
                    ? (int) $faculty->home_campus_id
                    : ($wingCampusIds !== null ? $wingCampusIds[0] : ($faculty->home_campus_id ? (int) $faculty->home_campus_id : null)));
            $issued[] = $this->noticeDispatchService->issueNotice(
                faculty: $faculty,
                issuer: $request->user(),
                noticeDate: $noticeDate,
                category: $data['category'],
                severity: $data['severity'],
                title: trim((string) $data['title']),
                message: trim($plainMsg),
                templateId: isset($data['template_id']) ? (int) $data['template_id'] : null,
                referenceNo: null, // Strictly server-generated from saved DB sequence (tamper-proof)
                customTypeLabel: $data['custom_type_label'] ?? null,
                salutation: $data['salutation'] ?? null,
                bodyHtml: $bodyHtml,
                structuredTable: $data['structured_table_json'] ?? null,
                actionRequired: $data['action_required'] ?? null,
                replyDueDate: $data['reply_due_date'] ?? null,
                ccLine: $data['cc_line'] ?? null,
                signatoryLine: $data['signatory_line'] ?? null,
                signatoryDesignation: $data['signatory_designation'] ?? null,
                contactLine: $data['contact_line'] ?? null,
                sendEmail: (bool) ($data['send_email'] ?? true),
                sendPush: (bool) ($data['send_push'] ?? true),
                includeDailyReportPdf: (bool) ($data['include_daily_report_pdf'] ?? false),
                contextOverrides: is_array($data['context'] ?? null) ? $data['context'] : [],
                campusId: $noticeWingId,
                ahContactName: $data['ah_contact_name'] ?? null,
                ahContactPhone: $data['ah_contact_phone'] ?? null,
                penaltyRuleId: isset($data['penalty_rule_id']) && $data['penalty_rule_id'] !== null ? (int) $data['penalty_rule_id'] : null,
                applyFaultPoints: array_key_exists('apply_fault_points', $data) && $data['apply_fault_points'] !== null ? (bool) $data['apply_fault_points'] : null,
                faultQuantity: isset($data['fault_quantity']) && $data['fault_quantity'] !== null ? (int) $data['fault_quantity'] : null,
                faultPointsOverride: isset($data['fault_points_override']) && $data['fault_points_override'] !== null ? (int) $data['fault_points_override'] : null,
                customFaultName: $data['custom_fault_name'] ?? null,
            );
        }

        $count = count($issued);
        if ($hasPaperTaskContext && $qpTask !== null && $issued !== []) {
            $freshQpTask = \App\Models\QuestionPaperTask::query()->find($qpTask->id);
            if ($freshQpTask !== null && $freshQpTask->status !== 'CANCELLED' && (int) $freshQpTask->faculty_id === (int) $issued[0]->faculty_id) {
                $noticeScope = isset($data['question_paper_notice_type']) ? strtoupper(trim((string) $data['question_paper_notice_type'])) : null;
                app(\App\Services\QuestionPaperTaskService::class)->linkNotice(
                    $freshQpTask,
                    $issued[0],
                    $request->user(),
                    in_array($noticeScope, ['CORRECTION', 'DELAY'], true) ? $noticeScope : null,
                );
            }
        }
        $serialized = array_map(
            static fn (TeacherNotice $n): array => $n->serializeForApi($todayIst),
            $issued,
        );

        return response()->json([
            'success' => true,
            'message' => $count === 1
                ? 'Notice issued to teacher with Official Notice PDF, Email & Push Alert.'
                : "{$count} personalized notices issued with Official Notice PDF, Email & Push Alert.",
            'data' => $serialized[0],
            'notices' => $serialized,
            'dispatched_count' => $count,
        ], 201);
    }

    public function previewFormalNoticePdf(Request $request): Response|JsonResponse
    {
        $data = $this->validateNoticeComposePayload($request);
        $targetIds = $this->resolveTargetFacultyIds($data);
        if ($targetIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'Select a recipient faculty member to preview.',
            ], 422);
        }

        /** @var Faculty $faculty */
        $faculty = Faculty::query()->with(['homeCampus'])->findOrFail($targetIds[0]);
        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = isset($data['campus_id']) && $data['campus_id'] !== null ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: selected wing is outside your assigned access.'], 403);
        }
        $noticeWingId = $requestedCampusId
            ?? ($wingCampusIds !== null && $faculty->home_campus_id !== null && in_array((int) $faculty->home_campus_id, $wingCampusIds, true)
                ? (int) $faculty->home_campus_id
                : ($wingCampusIds !== null ? $wingCampusIds[0] : ($faculty->home_campus_id ? (int) $faculty->home_campus_id : null)));

        if (! $this->isFacultyAllowedForWing($faculty, $wingCampusIds, $noticeDate)) {
            abort(403, 'Forbidden: Wing Admin can preview notices only for faculty inside their wing(s).');
        }
        if ($tplError = $this->validateTemplateForTeacher(isset($data['template_id']) ? (int) $data['template_id'] : null, $wingCampusIds)) {
            return $tplError;
        }

        $window = $this->windowService->windowForDate($noticeDate);
        $previewNotice = $this->noticeDispatchService->hydrateUnsavedNotice(
            faculty: $faculty,
            issuer: $request->user(),
            noticeDate: $noticeDate,
            weekStartDate: $window['week_start'],
            category: $data['category'],
            severity: $data['severity'],
            title: trim((string) $data['title']),
            message: trim((string) ($data['message'] ?? '')),
            templateId: isset($data['template_id']) ? (int) $data['template_id'] : null,
            referenceNo: null, // Strictly server-generated from saved DB sequence (tamper-proof)
            customTypeLabel: $data['custom_type_label'] ?? null,
            salutation: $data['salutation'] ?? null,
            bodyHtml: $data['body_html'] ?? null,
            structuredTable: $data['structured_table_json'] ?? null,
            actionRequired: $data['action_required'] ?? null,
            replyDueDate: $data['reply_due_date'] ?? null,
            ccLine: $data['cc_line'] ?? null,
            signatoryLine: $data['signatory_line'] ?? null,
            signatoryDesignation: $data['signatory_designation'] ?? null,
            contactLine: $data['contact_line'] ?? null,
            includeDailyReportPdf: (bool) ($data['include_daily_report_pdf'] ?? false),
            contextOverrides: is_array($data['context'] ?? null) ? $data['context'] : [],
            campusId: $noticeWingId,
            ahContactName: $data['ah_contact_name'] ?? null,
            ahContactPhone: $data['ah_contact_phone'] ?? null,
            penaltyRuleId: isset($data['penalty_rule_id']) && $data['penalty_rule_id'] !== null ? (int) $data['penalty_rule_id'] : null,
            applyFaultPoints: array_key_exists('apply_fault_points', $data) && $data['apply_fault_points'] !== null ? (bool) $data['apply_fault_points'] : null,
            faultQuantity: isset($data['fault_quantity']) && $data['fault_quantity'] !== null ? (int) $data['fault_quantity'] : null,
            faultPointsOverride: isset($data['fault_points_override']) && $data['fault_points_override'] !== null ? (int) $data['fault_points_override'] : null,
            customFaultName: $data['custom_fault_name'] ?? null,
        );

        $pdfBinary = $this->pdfService->renderFormalNoticePdfBinary($previewNotice);
        $safeFac = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $faculty->faculty_code) ?: 'FACULTY';
        $filename = "PCP_Notice_Preview_{$safeFac}.pdf";

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function downloadFormalNoticePdf(Request $request, TeacherNotice $notice): Response
    {
        $user = $request->user()->loadMissing(['faculty']);
        $canReviewOrDispatch = $user->hasPermission('notices_dispatch', 'resolutions_approval');
        $canCaView = $user->hasPermission('ca_payroll_approval');

        if (! $canReviewOrDispatch && ! $canCaView) {
            if ($user->faculty === null || (int) $user->faculty->id !== (int) $notice->faculty_id) {
                abort(403, 'Forbidden: You can download only your own official notices.');
            }
        } else {
            if (! $canReviewOrDispatch && $canCaView) {
                $isActiveForCa = TeacherNotice::query()
                    ->whereKey($notice->id)
                    ->activeForProfileAndReports()
                    ->exists();
                $isCaRelevant = $notice->category === 'CL_DEDUCTION_NOTICE';
                if (! $isCaRelevant && \Illuminate\Support\Facades\Schema::hasTable('faculty_penalty_monthly_ledgers')) {
                    $noticeMonth = $notice->notice_date?->format('Y-m');
                    if ($noticeMonth !== null) {
                        $isCaRelevant = \App\Models\FacultyPenaltyMonthlyLedger::query()
                            ->where('faculty_id', $notice->faculty_id)
                            ->where('billing_month', $noticeMonth)
                            ->whereIn('ca_status', ['SENT_TO_CA', 'APPROVED'])
                            ->exists();
                    }
                    if (! $isCaRelevant && \Illuminate\Support\Facades\Schema::hasTable('faculty_penalty_entries')) {
                        $billingMonths = \App\Models\FacultyPenaltyEntry::query()
                            ->where('linked_notice_id', $notice->id)
                            ->pluck('billing_month')
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();
                        if ($billingMonths !== []) {
                            $isCaRelevant = \App\Models\FacultyPenaltyMonthlyLedger::query()
                                ->where('faculty_id', $notice->faculty_id)
                                ->whereIn('billing_month', $billingMonths)
                                ->whereIn('ca_status', ['SENT_TO_CA', 'APPROVED'])
                                ->exists();
                        }
                    }
                }
                if (! $isActiveForCa || ! $isCaRelevant) {
                    abort(403, 'Forbidden: CA / Accounts can download only active CL deduction notices or notices linked to submitted monthly payroll statements.');
                }
            }
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null && ! TeacherNotice::query()->whereKey($notice->id)->visibleInWings($wingCampusIds)->exists()) {
                abort(403, 'Forbidden: Wing Admin cannot download notices outside their assigned wing.');
            }
        }

        $notice->loadMissing(['campus.academicHeadUser', 'faculty.homeCampus.academicHeadUser', 'issuer', 'ahReviewer']);
        $pdfBinary = $this->pdfService->renderFormalNoticePdfBinary($notice);
        $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($notice->reference_no ?? $notice->id)) ?: (string) $notice->id;
        $facCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($notice->faculty?->faculty_code ?: 'FACULTY')) ?: 'FACULTY';
        $filename = "PCP_Notice_{$facCode}_{$safeRef}.pdf";

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTemplatePayload(Request $request): array
    {
        return $request->validate([
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'target_role' => ['nullable', 'in:TEACHER,FLOOR_INCHARGE,BUILDING_INCHARGE,SCHEDULER,QA_MANAGER'],
            'name' => ['required', 'string', 'min:2', 'max:140'],
            'category' => ['required', 'in:NOTICE,COMPLAINT,COMPLIANCE_WARNING,CUSTOM'],
            'custom_type_label' => ['nullable', 'string', 'max:80'],
            'severity' => ['required', 'in:INFO,WARNING,URGENT'],
            'penalty_rule_id' => ['nullable', 'integer', 'exists:penalty_rules,id'],
            'apply_fault_points' => ['nullable', 'boolean'],
            'default_fault_quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'reference_prefix' => ['nullable', 'string', 'max:48'],
            'default_subject' => ['required', 'string', 'min:2', 'max:200'],
            'default_salutation' => ['nullable', 'string', 'max:160'],
            'body_html' => ['required', 'string', 'min:3', 'max:15000'],
            'structured_table_json' => ['nullable', 'array'],
            'default_action_note' => ['nullable', 'string', 'max:1000'],
            'default_cc' => ['nullable', 'string', 'max:200'],
            'default_signatory' => ['nullable', 'string', 'max:160'],
            'default_designation' => ['nullable', 'string', 'max:160'],
            'default_contact_line' => ['nullable', 'string', 'max:220'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateNoticeComposePayload(Request $request): array
    {
        return $request->validate([
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id', 'required_without:faculty_ids'],
            'faculty_ids' => ['nullable', 'array', 'min:1', 'max:50', 'required_without:faculty_id'],
            'faculty_ids.*' => ['integer', 'exists:faculty,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'notice_date' => ['nullable', 'date_format:Y-m-d'],
            'template_id' => ['nullable', 'integer', 'exists:notice_templates,id'],
            'reference_no' => ['nullable', 'string', 'max:64'],
            'category' => ['required', 'in:NOTICE,COMPLAINT,COMPLIANCE_WARNING,RESOLUTION_UPDATE,CUSTOM'],
            'custom_type_label' => ['nullable', 'string', 'max:80'],
            'severity' => ['required', 'in:INFO,WARNING,URGENT'],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'salutation' => ['nullable', 'string', 'max:160'],
            'message' => ['nullable', 'string', 'max:8000', 'required_without:body_html'],
            'body_html' => ['nullable', 'string', 'max:20000', 'required_without:message'],
            'structured_table_json' => ['nullable', 'array'],
            'action_required' => ['nullable', 'string', 'max:1500'],
            'reply_due_date' => ['nullable', 'date_format:Y-m-d'],
            'cc_line' => ['nullable', 'string', 'max:200'],
            'signatory_line' => ['nullable', 'string', 'max:160'],
            'signatory_designation' => ['nullable', 'string', 'max:160'],
            'contact_line' => ['nullable', 'string', 'max:220'],
            'ah_contact_name' => ['nullable', 'string', 'max:120'],
            'ah_contact_phone' => ['nullable', 'string', 'max:32'],
            'penalty_rule_id' => ['nullable', 'integer', 'exists:penalty_rules,id'],
            'apply_fault_points' => ['nullable', 'boolean'],
            'fault_quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'fault_points_override' => ['nullable', 'integer', 'min:1', 'max:50'],
            'custom_fault_name' => ['nullable', 'string', 'max:120'],
            'send_email' => ['nullable', 'boolean'],
            'send_push' => ['nullable', 'boolean'],
            'include_daily_report_pdf' => ['nullable', 'boolean'],
            'question_paper_task_id' => ['nullable', 'integer', 'exists:question_paper_tasks,id'],
            'question_paper_notice_type' => ['nullable', 'string', 'in:CORRECTION,DELAY'],
            'context' => ['nullable', 'array'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function resolveTargetFacultyIds(array $data): array
    {
        $ids = [];
        if (isset($data['faculty_ids']) && is_array($data['faculty_ids'])) {
            foreach ($data['faculty_ids'] as $id) {
                $ids[] = (int) $id;
            }
        }
        if (isset($data['faculty_id'])) {
            $ids[] = (int) $data['faculty_id'];
        }

        return array_values(array_unique(array_filter($ids, static fn (int $v): bool => $v > 0)));
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     */
    private function isFacultyAllowedForWing(Faculty $faculty, int|array|null $wingCampusIds, string $noticeDate): bool
    {
        if ($wingCampusIds === null) {
            return true;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($wingCampusIds) ? $wingCampusIds : [$wingCampusIds]), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return false;
        }
        if (in_array((int) $faculty->home_campus_id, $ids, true)) {
            return true;
        }

        $wingCheckQuery = FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->whereIn('campus_id', $ids);

        return DateFilter::eq($wingCheckQuery, 'schedule_date', $noticeDate)->exists();
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     */
    private function validateTemplateForTeacher(?int $templateId, int|array|null $wingCampusIds): ?JsonResponse
    {
        if ($templateId === null || $templateId <= 0) {
            return null;
        }
        $tpl = NoticeTemplate::query()->find($templateId);
        if ($tpl === null) {
            return response()->json(['success' => false, 'message' => 'Selected notice template not found.'], 404);
        }
        $ids = is_array($wingCampusIds)
            ? array_values(array_unique(array_map('intval', $wingCampusIds)))
            : ($wingCampusIds !== null ? [$wingCampusIds] : null);
        if ($ids !== null && $tpl->campus_id !== null && ! in_array((int) $tpl->campus_id, $ids, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: template belongs to another wing.'], 403);
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('notice_templates', 'target_role')) {
            $tplRole = strtoupper((string) ($tpl->target_role ?: 'TEACHER'));
            if ($tplRole !== 'TEACHER') {
                return response()->json([
                    'success' => false,
                    'message' => "Selected template is for {$tplRole} and cannot be used for Teacher notices.",
                ], 422);
            }
        }

        return null;
    }

    public function facultyReportPdf(Request $request, Faculty $faculty): Response
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $todayIst = now('Asia/Kolkata')->toDateString();
        $dateParam = (string) ($request->query('date') ?? $request->query('date_to') ?? $todayIst);
        $date = Carbon::canBeCreatedFromFormat($dateParam, 'Y-m-d') ? $dateParam : $todayIst;
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;
        $layout = strtolower(trim((string) $request->query('layout', 'full')));
        if (! in_array($layout, ['full', 'timetable_daily', 'timetable_weekly'], true)) {
            $layout = 'full';
        }

        if ($wingCampusIds !== null && ! in_array((int) $faculty->home_campus_id, $wingCampusIds, true)) {
            $wingCheck = FacultyDprTask::query()
                ->where('faculty_id', $faculty->id)
                ->whereIn('campus_id', $wingCampusIds);
            DateFilter::range($wingCheck, 'schedule_date', $dateFrom ?: $date, $dateTo ?: $date);
            if (! $wingCheck->exists()) {
                abort(403, 'Forbidden: Wing Admin cannot export PDF reports for faculty outside their assigned wing(s).');
            }
        }

        $pdfBinary = $this->pdfService->renderPdfBinary($faculty, $date, $dateFrom, $dateTo, false, $layout, $wingCampusIds);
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
}
