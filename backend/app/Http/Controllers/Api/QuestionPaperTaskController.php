<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\QuestionPaperTask;
use App\Models\TeacherNotice;
use App\Services\DualNotificationService;
use App\Services\QuestionPaperTaskService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class QuestionPaperTaskController extends Controller
{
    public function __construct(
        private readonly QuestionPaperTaskService $paperService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! Schema::hasTable('question_paper_tasks')) {
            return response()->json(['success' => true, 'data' => ['tasks' => [], 'summary' => ['total' => 0, 'pending' => 0, 'overdue' => 0, 'late' => 0, 'on_time' => 0]]]);
        }

        $user = $request->user()->loadMissing('faculty');
        $isManager = QuestionPaperTaskService::canAssignOrManage($user);
        $wingCampusId = $user->wingRestrictedCampusId();
        $requestedFacultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;

        if (! $isManager) {
            if ($user->faculty === null) {
                return response()->json(['success' => false, 'message' => 'No faculty profile linked to this account.'], 403);
            }
            if ($requestedFacultyId !== null && $requestedFacultyId !== (int) $user->faculty->id) {
                return response()->json(['success' => false, 'message' => 'Forbidden: you can view only your own question paper tasks.'], 403);
            }
            $requestedFacultyId = (int) $user->faculty->id;
        } elseif ($requestedFacultyId !== null && $wingCampusId !== null) {
            $fac = Faculty::query()->find($requestedFacultyId);
            if ($fac === null || ! $fac->isVisibleInCampus($wingCampusId)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: faculty outside your assigned wing.'], 403);
            }
        }

        $includeCancelled = filter_var($request->query('include_cancelled', '0'), FILTER_VALIDATE_BOOLEAN);
        $query = QuestionPaperTask::query()
            ->with(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status'])
            ->when($requestedFacultyId !== null, fn ($q) => $q->where('faculty_id', $requestedFacultyId))
            ->when($wingCampusId !== null, fn ($q) => $q->where('campus_id', $wingCampusId))
            ->when(! $includeCancelled, fn ($q) => $q->where('status', '!=', 'CANCELLED'))
            ->orderByRaw("CASE WHEN status = 'ASSIGNED' THEN 0 ELSE 1 END")
            ->orderBy('due_at');

        $tasks = $query->limit(250)->get();
        $nowIst = Carbon::now(QuestionPaperTaskService::TZ);
        $serialized = $tasks->map(fn (QuestionPaperTask $t): array => $this->paperService->serializeTask($t, $nowIst))->values()->all();

        $summary = [
            'total' => count(array_filter($serialized, static fn (array $r): bool => $r['effective_status'] !== 'CANCELLED')),
            'pending' => count(array_filter($serialized, static fn (array $r): bool => $r['effective_status'] === 'ASSIGNED')),
            'overdue' => count(array_filter($serialized, static fn (array $r): bool => $r['effective_status'] === 'OVERDUE')),
            'on_time' => count(array_filter($serialized, static fn (array $r): bool => $r['effective_status'] === 'SUBMITTED_ON_TIME' || ($r['effective_status'] === 'VERIFIED' && ($r['late_by_minutes'] ?? 0) === 0))),
            'late' => count(array_filter($serialized, static fn (array $r): bool => $r['effective_status'] === 'SUBMITTED_LATE' || ($r['effective_status'] === 'VERIFIED' && ($r['late_by_minutes'] ?? 0) > 0))),
            'corrections' => array_sum(array_column($serialized, 'correction_count')),
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'tasks' => $serialized,
                'summary' => $summary,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canAssignOrManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: permission required to assign question paper tasks.'], 403);
        }

        $data = $request->validate([
            'faculty_id' => ['required', 'integer', 'exists:faculty,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'exam_type' => ['nullable', 'string', 'max:60'],
            'batch_label' => ['nullable', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:80'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['required', 'string'],
        ]);

        $faculty = Faculty::query()->with('user')->findOrFail((int) $data['faculty_id']);
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && ! $faculty->isVisibleInCampus($wingCampusId)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: cannot assign question papers outside your assigned wing.'], 403);
        }

        $campusId = $wingCampusId ?? (isset($data['campus_id']) ? (int) $data['campus_id'] : $faculty->home_campus_id);

        try {
            $dueIst = Carbon::parse($data['due_at'], QuestionPaperTaskService::TZ)->setTimezone(QuestionPaperTaskService::TZ);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Invalid deadline date/time format.'], 422);
        }

        $task = QuestionPaperTask::query()->create([
            'campus_id' => $campusId,
            'faculty_id' => $faculty->id,
            'assigned_by_user_id' => $user->id,
            'title' => trim($data['title']),
            'exam_type' => trim((string) ($data['exam_type'] ?? 'Minor Test')) ?: 'Minor Test',
            'batch_label' => isset($data['batch_label']) && trim($data['batch_label']) !== '' ? trim($data['batch_label']) : null,
            'subject' => isset($data['subject']) && trim($data['subject']) !== '' ? trim($data['subject']) : $faculty->subject,
            'question_count' => isset($data['question_count']) ? (int) $data['question_count'] : null,
            'instructions' => isset($data['instructions']) && trim($data['instructions']) !== '' ? trim($data['instructions']) : null,
            'due_at' => QuestionPaperTaskService::toStorageTz($dueIst),
            'status' => 'ASSIGNED',
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'QuestionPaperTask',
            'entity_id' => $task->id,
            'action' => 'QUESTION_PAPER_ASSIGNED',
            'old_values' => null,
            'new_values' => [
                'faculty_id' => $faculty->id,
                'title' => $task->title,
                'due_at_ist' => $dueIst->format('Y-m-d H:i'),
            ],
            'reason' => "Assigned standalone question paper task to {$faculty->faculty_code}.",
            'created_at' => now(),
        ]);

        $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $dueIst->toDateString(),
            eventType: 'QUESTION_PAPER_ASSIGNED',
            eventLabel: 'Question Paper Task',
            title: "New Paper Task: {$task->title}",
            reason: "Assigned by {$user->name}. Deadline: {$dueIst->format('d M Y, h:i A')} IST.",
            changes: [
                ['field' => 'Exam Type', 'old' => '—', 'new' => $task->exam_type],
                ['field' => 'Deadline', 'old' => '—', 'new' => $dueIst->format('d M Y, h:i A').' IST'],
                ...(($task->batch_label ?? '') !== '' ? [['field' => 'Batch', 'old' => '—', 'new' => (string) $task->batch_label]] : []),
            ],
            actor: $user,
            targetUrl: '/teacher',
        );

        $fresh = $task->fresh(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status']);

        return response()->json([
            'success' => true,
            'message' => "Question paper task assigned to {$faculty->faculty_code} ({$faculty->name}).",
            'data' => $this->paperService->serializeTask($fresh),
        ], 201);
    }

    public function update(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canAssignOrManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $task->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }

        $data = $request->validate([
            'campus_id' => ['sometimes', 'nullable', 'integer', 'exists:campuses,id'],
            'title' => ['sometimes', 'string', 'min:3', 'max:180'],
            'exam_type' => ['sometimes', 'string', 'max:60'],
            'batch_label' => ['nullable', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:80'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['sometimes', 'string'],
        ]);

        $updates = [];
        if ($wingCampusId === null && array_key_exists('campus_id', $data) && $data['campus_id'] !== null) {
            $updates['campus_id'] = (int) $data['campus_id'];
        }
        foreach (['title', 'exam_type', 'batch_label', 'subject', 'instructions'] as $f) {
            if (array_key_exists($f, $data)) {
                $updates[$f] = is_string($data[$f]) ? (trim($data[$f]) !== '' ? trim($data[$f]) : null) : $data[$f];
            }
        }
        if (array_key_exists('question_count', $data)) {
            $updates['question_count'] = $data['question_count'] !== null ? (int) $data['question_count'] : null;
        }
        if (isset($data['due_at'])) {
            try {
                $dueIst = Carbon::parse($data['due_at'], QuestionPaperTaskService::TZ)->setTimezone(QuestionPaperTaskService::TZ);
                $updates['due_at'] = QuestionPaperTaskService::toStorageTz($dueIst);
                $updates['overdue_flagged_at'] = null;
            } catch (\Throwable) {
                return response()->json(['success' => false, 'message' => 'Invalid deadline date/time format.'], 422);
            }
        }

        $old = $task->only(['title', 'exam_type', 'batch_label', 'due_at', 'instructions']);
        $task->update($updates);

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'QuestionPaperTask',
            'entity_id' => $task->id,
            'action' => 'QUESTION_PAPER_UPDATED',
            'old_values' => $old,
            'new_values' => $task->only(['title', 'exam_type', 'batch_label', 'due_at', 'instructions']),
            'reason' => "Updated question paper task \"{$task->title}\".",
            'created_at' => now(),
        ]);

        $fresh = $task->fresh(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status']);

        return response()->json([
            'success' => true,
            'message' => 'Question paper task updated.',
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function submit(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $isOwner = $user->faculty !== null && (int) $user->faculty->id === (int) $task->faculty_id;
        $isManager = QuestionPaperTaskService::canAssignOrManage($user);
        $wingCampusId = $user->wingRestrictedCampusId();

        if (! $isOwner && (! $isManager || ($wingCampusId !== null && (int) $task->campus_id !== $wingCampusId))) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only the assigned teacher or authorized admin can submit this paper.'], 403);
        }

        if ($task->status === 'CANCELLED') {
            return response()->json(['success' => false, 'message' => 'Cancelled task cannot be submitted.'], 422);
        }

        $data = $request->validate([
            'submission_note' => ['nullable', 'string', 'max:1000'],
            'submission_link' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        if ($task->status === 'VERIFIED') {
            return response()->json([
                'success' => false,
                'message' => 'This question paper is already verified and locked.',
            ], 422);
        }

        $nowIst = Carbon::now(QuestionPaperTaskService::TZ);
        $dueIst = $task->due_at->copy()->setTimezone(QuestionPaperTaskService::TZ);
        // Preserve original submission punctuality when an already-submitted paper's note/link is updated later.
        $effectiveSubmitIst = $task->submitted_at !== null
            ? $task->submitted_at->copy()->setTimezone(QuestionPaperTaskService::TZ)
            : $nowIst;
        $isLate = $effectiveSubmitIst->greaterThan($dueIst);
        $lateMins = $isLate ? max(1, (int) ceil($dueIst->diffInSeconds($effectiveSubmitIst) / 60)) : 0;
        $newStatus = $isLate ? 'SUBMITTED_LATE' : 'SUBMITTED_ON_TIME';

        $effectiveLateMins = $isLate ? ($task->submitted_at !== null ? (int) $task->late_by_minutes : $lateMins) : 0;

        $task->update([
            'status' => $newStatus,
            'submitted_at' => $task->submitted_at ?? QuestionPaperTaskService::toStorageTz($nowIst),
            'late_by_minutes' => $effectiveLateMins,
            'submission_note' => isset($data['submission_note']) ? trim($data['submission_note']) : $task->submission_note,
            'submission_link' => (isset($data['submission_link']) && trim($data['submission_link']) !== '') ? trim($data['submission_link']) : $task->submission_link,
            'question_count' => isset($data['question_count']) ? (int) $data['question_count'] : $task->question_count,
        ]);

        if ($effectiveLateMins > 0) {
            $this->paperService->queueDelayPenaltyIfNeeded($task, max($lateMins, $effectiveLateMins), $user, false);
        } else {
            $task->loadMissing('faculty');
            $this->paperService->notifyAcademicHeads(
                campusId: (int) ($task->campus_id ?? $task->faculty?->home_campus_id ?? 0),
                excludeUserId: (int) $user->id,
                scheduleDate: $nowIst->toDateString(),
                eventType: 'QUESTION_PAPER_SUBMITTED',
                eventLabel: 'Question Paper Submitted',
                title: "Paper Submitted On Time: {$task->faculty?->faculty_code} — {$task->title}",
                reason: "Submitted before deadline ({$dueIst->format('d M Y, h:i A')} IST).",
                changes: [
                    ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                    ['field' => 'Status', 'old' => 'ASSIGNED', 'new' => 'SUBMITTED ON TIME'],
                ],
                actor: $user,
                targetUrl: '/faculty',
            );
        }

        AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'QuestionPaperTask',
            'entity_id' => $task->id,
            'action' => $isLate ? 'QUESTION_PAPER_SUBMITTED_LATE' : 'QUESTION_PAPER_SUBMITTED',
            'old_values' => null,
            'new_values' => [
                'status' => $task->status,
                'late_by_minutes' => $task->late_by_minutes,
                'submission_note' => $task->submission_note,
            ],
            'reason' => $isLate
                ? "Submitted LATE (+".QuestionPaperTaskService::formatDelay((int) $task->late_by_minutes)."). Linked to PAPER_DELAY."
                : 'Submitted on time.',
            'created_at' => now(),
        ]);

        $fresh = $task->fresh(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status']);

        return response()->json([
            'success' => true,
            'message' => $isLate
                ? 'Question paper submitted (marked LATE — queued for Academic Head review under PAPER_DELAY).'
                : 'Question paper submitted on time.',
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function verify(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canAssignOrManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $task->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }
        if (! in_array($task->status, ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE', 'VERIFIED'], true)) {
            return response()->json(['success' => false, 'message' => 'Only submitted question papers can be verified.'], 422);
        }

        $oldStatus = (string) $task->status;
        $task->update([
            'status' => 'VERIFIED',
            'verified_at' => now(),
            'verified_by_user_id' => $user->id,
        ]);

        if ($oldStatus !== 'VERIFIED') {
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $task->id,
                'action' => 'QUESTION_PAPER_VERIFIED',
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'VERIFIED'],
                'reason' => "Verified question paper task \"{$task->title}\".",
                'created_at' => now(),
            ]);
        }

        $fresh = $task->fresh(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status']);

        return response()->json([
            'success' => true,
            'message' => 'Question paper marked Verified.',
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function recordCorrection(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canAssignOrManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $task->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }

        $data = $request->validate([
            'correction_count' => ['required', 'integer', 'min:1', 'max:100'],
            'correction_note' => ['required', 'string', 'min:3', 'max:1000'],
            'linked_notice_id' => ['nullable', 'integer', 'exists:teacher_notices,id'],
        ]);

        $updated = $this->paperService->recordCorrection($task, (int) $data['correction_count'], $data['correction_note'], $user);
        if (! empty($data['linked_notice_id'])) {
            $noticeQuery = TeacherNotice::query()->whereKey((int) $data['linked_notice_id']);
            if ($wingCampusId !== null) {
                $noticeQuery->visibleInWing($wingCampusId);
            }
            $notice = $noticeQuery->first();
            if ($notice !== null && (int) $notice->faculty_id === (int) $task->faculty_id) {
                $this->paperService->linkNotice($updated, $notice);
                $updated = $updated->fresh(['campus:id,code,name', 'faculty:id,faculty_code,name,subject,home_campus_id', 'assignedBy:id,name', 'verifiedBy:id,name', 'delayPenaltyEntry:id,rule_code,status,total_points', 'correctionPenaltyEntry:id,rule_code,status,total_points', 'linkedNotice:id,reference_no,title,reply_status']);
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Logged {$updated->correction_count} correction error(s) linked to tiered PAPER_CORRECTION rule.",
            'data' => $this->paperService->serializeTask($updated),
        ]);
    }

    public function cancel(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canAssignOrManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusId = $user->wingRestrictedCampusId();
        if ($wingCampusId !== null && (int) $task->campus_id !== $wingCampusId) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }
        if ($task->status !== 'ASSIGNED') {
            return response()->json(['success' => false, 'message' => 'Only pending unassigned/unsubmitted tasks can be cancelled.'], 422);
        }

        $oldStatus = $task->status;
        $task->update(['status' => 'CANCELLED']);
        \App\Models\AuditTrail::query()->create([
            'actor_user_id' => $user->id,
            'entity_type' => 'QUESTION_PAPER_TASK',
            'entity_id' => $task->id,
            'action' => 'CANCEL',
            'old_values' => ['status' => $oldStatus],
            'new_values' => ['status' => 'CANCELLED'],
            'reason' => "Cancelled question paper task #{$task->id} ({$task->title})",
            'created_at' => now('Asia/Kolkata'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Question paper task archived (cancelled).',
        ]);
    }

    public function report(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canViewReports($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $report = $this->paperService->buildReport($user, [
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'campus_id' => $request->query('campus_id'),
            'faculty_id' => $request->query('faculty_id'),
        ]);

        return response()->json([
            'success' => true,
            'data' => $report,
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canViewReports($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $report = $this->paperService->buildReport($user, [
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'campus_id' => $request->query('campus_id'),
            'faculty_id' => $request->query('faculty_id'),
        ]);

        $safeCsv = static function (mixed $v): string {
            $s = (string) ($v ?? '');
            $trimmed = ltrim($s, " \t\r\n");
            if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
                return "'".$s;
            }
            if ($s !== '' && in_array($s[0], ["\t", "\r", "\n"], true)) {
                return "'".$s;
            }

            return $s;
        };

        $filename = "question_papers_{$report['date_from']}_to_{$report['date_to']}.csv";

        return response()->streamDownload(function () use ($report, $safeCsv): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['ID', 'Wing', 'Faculty Code', 'Faculty Name', 'Title', 'Exam Type', 'Batch', 'Subject', 'Questions', 'Due (IST)', 'Submitted (IST)', 'Status', 'Late By', 'Delay Rule', 'Corrections', 'Correction Rule', 'Linked Notice', 'Submission Note']);
            foreach ($report['tasks'] as $r) {
                fputcsv($out, [
                    $r['id'],
                    $safeCsv($r['campus_code']),
                    $safeCsv($r['faculty_code']),
                    $safeCsv($r['faculty_name']),
                    $safeCsv($r['title']),
                    $safeCsv($r['exam_type']),
                    $safeCsv($r['batch_label']),
                    $safeCsv($r['subject']),
                    $r['question_count'] ?? '',
                    $safeCsv($r['due_at_label']),
                    $safeCsv($r['submitted_at_label']),
                    $safeCsv($r['effective_status_label']),
                    $safeCsv($r['late_by_label'] ?? 'On Time'),
                    $safeCsv($r['delay_penalty']['rule_code'] ?? ''),
                    $r['correction_count'],
                    $safeCsv($r['correction_penalty']['rule_code'] ?? ''),
                    $safeCsv($r['linked_notice']['reference_no'] ?? ''),
                    $safeCsv($r['submission_note']),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
