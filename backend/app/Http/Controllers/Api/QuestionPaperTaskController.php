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
        $isManager = QuestionPaperTaskService::canAssignOrManage($user) || QuestionPaperTaskService::canApproveAndFinalize($user);
        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedFacultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;
        $requestedCampusId = $request->filled('campus_id') && (int) $request->query('campus_id') > 0
            ? (int) $request->query('campus_id')
            : null;
        if ($isManager && $wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: wing outside your assigned access.'], 403);
        }
        $effectiveCampusIds = $requestedCampusId !== null
            ? [$requestedCampusId]
            : $wingCampusIds;
        $statusFilter = strtoupper(trim((string) ($request->query('qa_status') ?? $request->query('status') ?? 'ALL')));
        $examTypeFilter = trim((string) $request->query('exam_type', ''));
        $searchFilter = strtolower(trim((string) $request->query('search', '')));

        if (! $isManager) {
            if ($user->faculty === null) {
                return response()->json(['success' => false, 'message' => 'No faculty profile linked to this account.'], 403);
            }
            if ($requestedFacultyId !== null && $requestedFacultyId !== (int) $user->faculty->id) {
                return response()->json(['success' => false, 'message' => 'Forbidden: you can view only your own question paper tasks.'], 403);
            }
            $requestedFacultyId = (int) $user->faculty->id;
        } elseif ($requestedFacultyId !== null && $wingCampusIds !== null) {
            $fac = Faculty::query()->find($requestedFacultyId);
            if ($fac === null || ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $fac->isVisibleInCampus($cid))) {
                return response()->json(['success' => false, 'message' => 'Forbidden: faculty outside your assigned wing.'], 403);
            }
        }

        $includeCancelled = filter_var($request->query('include_cancelled', '0'), FILTER_VALIDATE_BOOLEAN);
        $query = QuestionPaperTask::query()
            ->with(QuestionPaperTaskService::defaultEagerLoads())
            ->when($requestedFacultyId !== null, fn ($q) => $q->where('faculty_id', $requestedFacultyId))
            ->when($effectiveCampusIds !== null, fn ($q) => $q->whereIn('campus_id', $effectiveCampusIds))
            ->when($examTypeFilter !== '' && strtoupper($examTypeFilter) !== 'ALL', fn ($q) => $q->where('exam_type', $examTypeFilter))
            ->when(! $includeCancelled, fn ($q) => $q->where('status', '!=', 'CANCELLED'))
            ->orderByRaw("CASE WHEN status IN ('SUBMITTED_ON_TIME', 'SUBMITTED_LATE') THEN 0 WHEN status = 'CHANGES_REQUESTED' THEN 1 WHEN status = 'ASSIGNED' THEN 2 WHEN status = 'VERIFIED' THEN 3 ELSE 4 END")
            ->orderBy('due_at');

        $tasks = $query->limit(500)->get();
        $nowIst = Carbon::now(QuestionPaperTaskService::TZ);
        $allSerialized = $tasks->map(fn (QuestionPaperTask $t): array => $this->paperService->serializeTask($t, $nowIst))->values()->all();

        $summary = [
            'total' => count(array_filter($allSerialized, static fn (array $r): bool => $r['effective_status'] !== 'CANCELLED')),
            'pending' => count(array_filter($allSerialized, static fn (array $r): bool => $r['effective_status'] === 'ASSIGNED')),
            'overdue' => count(array_filter($allSerialized, static fn (array $r): bool => $r['effective_status'] === 'OVERDUE')),
            'not_submitted_total' => count(array_filter($allSerialized, static fn (array $r): bool => in_array($r['effective_status'], ['ASSIGNED', 'OVERDUE'], true))),
            'awaiting_qa_approval' => count(array_filter($allSerialized, static fn (array $r): bool => $r['qa_review_status'] === 'PENDING_QA_REVIEW')),
            'changes_requested' => count(array_filter($allSerialized, static fn (array $r): bool => $r['qa_review_status'] === 'CHANGES_REQUESTED')),
            'approved_final' => count(array_filter($allSerialized, static fn (array $r): bool => $r['qa_review_status'] === 'APPROVED_FINAL')),
            'on_time' => count(array_filter($allSerialized, static fn (array $r): bool => $r['effective_status'] === 'SUBMITTED_ON_TIME' || ($r['effective_status'] === 'VERIFIED' && ($r['late_by_minutes'] ?? 0) === 0))),
            'late' => count(array_filter($allSerialized, static fn (array $r): bool => $r['effective_status'] === 'SUBMITTED_LATE' || ($r['effective_status'] === 'VERIFIED' && ($r['late_by_minutes'] ?? 0) > 0))),
            'corrections' => array_sum(array_column($allSerialized, 'correction_count')),
            'notices_linked' => count(array_filter($allSerialized, static fn (array $r): bool => $r['linked_notice'] !== null)),
        ];

        $filtered = array_values(array_filter($allSerialized, static function (array $row) use ($statusFilter, $searchFilter): bool {
            if ($statusFilter !== '' && $statusFilter !== 'ALL') {
                $statusMatch = match ($statusFilter) {
                    'PENDING_QA_REVIEW', 'AWAITING_APPROVAL' => $row['qa_review_status'] === 'PENDING_QA_REVIEW',
                    'APPROVED_FINAL', 'VERIFIED', 'FINAL' => $row['qa_review_status'] === 'APPROVED_FINAL',
                    'CHANGES_REQUESTED', 'RETURNED' => $row['qa_review_status'] === 'CHANGES_REQUESTED',
                    'NOT_SUBMITTED' => in_array($row['effective_status'], ['ASSIGNED', 'OVERDUE'], true),
                    'OVERDUE' => $row['effective_status'] === 'OVERDUE',
                    'ASSIGNED' => $row['effective_status'] === 'ASSIGNED',
                    default => $row['effective_status'] === $statusFilter || $row['qa_review_status'] === $statusFilter,
                };
                if (! $statusMatch) {
                    return false;
                }
            }
            if ($searchFilter !== '') {
                $hay = strtolower(implode(' ', array_filter([
                    $row['title'] ?? '',
                    $row['faculty_code'] ?? '',
                    $row['faculty_name'] ?? '',
                    $row['batch_label'] ?? '',
                    $row['subject'] ?? '',
                    $row['exam_type'] ?? '',
                    $row['campus_code'] ?? '',
                    $row['linked_notice']['reference_no'] ?? '',
                ])));
                if (! str_contains($hay, $searchFilter)) {
                    return false;
                }
            }

            return true;
        }));

        return response()->json([
            'success' => true,
            'data' => [
                'tasks' => $filtered,
                'summary' => $summary,
                'can_approve_qa' => QuestionPaperTaskService::canApproveAndFinalize($user),
                'can_manage' => QuestionPaperTaskService::canAssignOrManage($user),
                'can_log_corrections' => QuestionPaperTaskService::canLogCorrections($user),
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
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! collect($wingCampusIds)->contains(fn (int $cid): bool => $cid > 0 && $faculty->isVisibleInCampus($cid))) {
            return response()->json(['success' => false, 'message' => 'Forbidden: cannot assign question papers outside your assigned wing.'], 403);
        }

        $requestedCampusId = isset($data['campus_id']) && (int) $data['campus_id'] > 0 ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: cannot assign question papers outside your assigned wing.'], 403);
        }
        $campusId = $requestedCampusId
            ?? ($wingCampusIds !== null && $faculty->home_campus_id !== null && in_array((int) $faculty->home_campus_id, $wingCampusIds, true)
                ? (int) $faculty->home_campus_id
                : ($wingCampusIds !== null ? $wingCampusIds[0] : $faculty->home_campus_id));

        try {
            $dueIst = Carbon::parse($data['due_at'], QuestionPaperTaskService::TZ)->setTimezone(QuestionPaperTaskService::TZ);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Invalid deadline date/time format.'], 422);
        }

        $createAttrs = [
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
        ];
        if (QuestionPaperTaskService::hasQaColumns()) {
            $createAttrs['qa_review_status'] = 'PENDING_SUBMISSION';
            $createAttrs['qa_review_history_json'] = [
                [
                    'action' => 'ASSIGNED',
                    'status' => 'PENDING_SUBMISSION',
                    'note' => "Deadline: {$dueIst->format('d M Y, h:i A')} IST",
                    'actor_id' => $user->id,
                    'actor_name' => $user->name,
                    'actor_role' => $user->role?->label(),
                    'at_ist' => Carbon::now(QuestionPaperTaskService::TZ)->format('d M Y, h:i A').' IST',
                    'at_iso' => Carbon::now(QuestionPaperTaskService::TZ)->toIso8601String(),
                ],
            ];
        }
        $task = QuestionPaperTask::query()->create($createAttrs);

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
            reason: "Assigned by {$user->name}. Deadline: {$dueIst->format('d M Y, h:i A')} IST. Final only after Q & A Manager approval.",
            changes: [
                ['field' => 'Exam Type', 'old' => '—', 'new' => $task->exam_type],
                ['field' => 'Deadline', 'old' => '—', 'new' => $dueIst->format('d M Y, h:i A').' IST'],
                ...(($task->batch_label ?? '') !== '' ? [['field' => 'Batch', 'old' => '—', 'new' => (string) $task->batch_label]] : []),
            ],
            actor: $user,
            targetUrl: '/teacher',
        );

        $fresh = $task->fresh(QuestionPaperTaskService::defaultEagerLoads());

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
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if (! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null)) {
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
        if (array_key_exists('campus_id', $data) && $data['campus_id'] !== null) {
            if ($wingCampusIds !== null && ! in_array((int) $data['campus_id'], $wingCampusIds, true)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: target wing outside your assigned access.'], 403);
            }
            if ($wingCampusIds === null || count($wingCampusIds) > 1) {
                $updates['campus_id'] = (int) $data['campus_id'];
            }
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

        if (in_array($task->status, ['VERIFIED', 'CANCELLED'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Finalized or cancelled question paper tasks cannot be edited.',
            ], 422);
        }

        $old = $task->only(['title', 'exam_type', 'batch_label', 'due_at', 'instructions']);
        $blocked = \Illuminate\Support\Facades\DB::transaction(function () use ($task, $updates, $old, $user): bool {
            $locked = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['VERIFIED', 'CANCELLED'], true)) {
                return true;
            }
            $locked->update($updates);
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $locked->id,
                'action' => 'QUESTION_PAPER_UPDATED',
                'old_values' => $old,
                'new_values' => $locked->only(['title', 'exam_type', 'batch_label', 'due_at', 'instructions']),
                'reason' => "Updated question paper task \"{$locked->title}\".",
                'created_at' => now(),
            ]);

            return false;
        });

        if ($blocked) {
            return response()->json([
                'success' => false,
                'message' => 'Finalized or cancelled question paper tasks cannot be edited.',
            ], 422);
        }

        $fresh = $task->fresh(QuestionPaperTaskService::defaultEagerLoads());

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

        if (! $isOwner && (! $isManager || ! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null))) {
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
        $submitResult = \Illuminate\Support\Facades\DB::transaction(function () use ($task, $data, $user, $nowIst): array {
            $locked = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'CANCELLED') {
                return ['error' => 'Cancelled task cannot be submitted.'];
            }
            if ($locked->status === 'VERIFIED') {
                return ['error' => 'This question paper is already verified and locked.'];
            }

            $wasResubmission = in_array($locked->status, ['CHANGES_REQUESTED', 'SUBMITTED_ON_TIME', 'SUBMITTED_LATE'], true);
            $dueIst = $locked->due_at->copy()->setTimezone(QuestionPaperTaskService::TZ);
            // Preserve original submission timestamp when an already-submitted or returned paper is resubmitted.
            $effectiveSubmitIst = $locked->submitted_at !== null
                ? $locked->submitted_at->copy()->setTimezone(QuestionPaperTaskService::TZ)
                : $nowIst;
            $isLate = $effectiveSubmitIst->greaterThan($dueIst);
            $lateMins = $isLate ? max(1, (int) ceil($dueIst->diffInSeconds($effectiveSubmitIst) / 60)) : 0;
            $newStatus = $isLate ? 'SUBMITTED_LATE' : 'SUBMITTED_ON_TIME';
            $effectiveLateMins = $isLate ? max((int) $locked->late_by_minutes, $lateMins) : 0;

            $submitUpdates = [
                'status' => $newStatus,
                'submitted_at' => $locked->submitted_at ?? QuestionPaperTaskService::toStorageTz($nowIst),
                'late_by_minutes' => $effectiveLateMins,
                'submission_note' => isset($data['submission_note']) ? trim($data['submission_note']) : $locked->submission_note,
                'submission_link' => (isset($data['submission_link']) && trim($data['submission_link']) !== '') ? trim($data['submission_link']) : $locked->submission_link,
                'question_count' => isset($data['question_count']) ? (int) $data['question_count'] : $locked->question_count,
            ];
            if (QuestionPaperTaskService::hasQaColumns()) {
                $submitUpdates['qa_review_status'] = 'PENDING_QA_REVIEW';
                $submitUpdates['qa_decision'] = null;
                $submitUpdates['last_submitted_at'] = QuestionPaperTaskService::toStorageTz($nowIst);
                $submitUpdates['qa_review_history_json'] = $this->paperService->appendHistory(
                    $locked,
                    $wasResubmission ? 'RESUBMITTED' : 'SUBMITTED',
                    'PENDING_QA_REVIEW',
                    $user,
                    trim((string) ($submitUpdates['submission_note'] ?? '')) ?: ($isLate ? 'Submitted late — awaiting Q & A Manager approval' : 'Submitted on time — awaiting Q & A Manager approval'),
                );
            }
            $locked->update($submitUpdates);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $locked->id,
                'action' => $wasResubmission ? 'QUESTION_PAPER_RESUBMITTED' : ($isLate ? 'QUESTION_PAPER_SUBMITTED_LATE' : 'QUESTION_PAPER_SUBMITTED'),
                'old_values' => null,
                'new_values' => [
                    'status' => $locked->status,
                    'qa_review_status' => 'PENDING_QA_REVIEW',
                    'late_by_minutes' => $locked->late_by_minutes,
                    'submission_note' => $locked->submission_note,
                ],
                'reason' => $isLate
                    ? 'Submitted LATE (+'.QuestionPaperTaskService::formatDelay((int) $locked->late_by_minutes).'). Awaiting Q & A Manager approval.'
                    : ($wasResubmission ? 'Resubmitted after Q & A Manager feedback. Awaiting Q & A approval.' : 'Submitted on time. Awaiting Q & A Manager approval.'),
                'created_at' => now(),
            ]);

            return [
                'error' => null,
                'was_resubmission' => $wasResubmission,
                'is_late' => $isLate,
                'late_mins' => $lateMins,
                'effective_late_mins' => $effectiveLateMins,
            ];
        });

        if ($submitResult['error'] !== null) {
            return response()->json([
                'success' => false,
                'message' => $submitResult['error'],
            ], 422);
        }

        $wasResubmission = $submitResult['was_resubmission'];
        $isLate = $submitResult['is_late'];
        $lateMins = $submitResult['late_mins'];
        $effectiveLateMins = $submitResult['effective_late_mins'];
        $task = $task->fresh(['faculty']);

        if ($effectiveLateMins > 0) {
            $this->paperService->queueDelayPenaltyIfNeeded($task, max($lateMins, $effectiveLateMins), $user, false);
        }

        // Always notify Q & A Managers (and Academic Heads) so every submission / resubmission enters the Q & A approval queue.
        $this->paperService->notifyQaReviewers(
            campusId: (int) ($task->campus_id ?? $task->faculty?->home_campus_id ?? 0),
            excludeUserId: (int) $user->id,
            scheduleDate: $nowIst->toDateString(),
            eventType: $wasResubmission ? 'QUESTION_PAPER_RESUBMITTED' : 'QUESTION_PAPER_SUBMITTED',
            eventLabel: $wasResubmission ? 'Paper Resubmitted (Q & A Review)' : 'Paper Submitted (Q & A Review)',
            title: ($wasResubmission ? 'Resubmitted for Q & A: ' : 'Q & A Approval Needed: ')."{$task->faculty?->faculty_code} — {$task->title}",
            reason: ($isLate ? 'Submitted LATE' : 'Submitted on time').' — NOT final until Q & A Manager approves.',
            changes: [
                ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                ['field' => 'Status', 'old' => $wasResubmission ? 'REVISION' : 'ASSIGNED', 'new' => 'PENDING Q & A APPROVAL'],
                ['field' => 'Punctuality', 'old' => '—', 'new' => $isLate ? 'LATE (+'.QuestionPaperTaskService::formatDelay($effectiveLateMins).')' : 'ON TIME'],
            ],
            actor: $user,
        );

        $fresh = $task->fresh(QuestionPaperTaskService::defaultEagerLoads());

        return response()->json([
            'success' => true,
            'message' => $isLate
                ? 'Question paper submitted (marked LATE & sent to Q & A Manager for approval — not final yet).'
                : ($wasResubmission
                    ? 'Revised question paper resubmitted to Q & A Manager for final approval.'
                    : 'Question paper submitted on time — sent to Q & A Manager for final approval.'),
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function verify(Request $request, QuestionPaperTask $task): JsonResponse
    {
        return $this->approve($request, $task);
    }

    public function approve(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canApproveAndFinalize($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Q & A Manager (or Academic Head / Super Admin with Q & A approval permission) can approve and finalize a question paper.',
            ], 403);
        }
        if (! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }
        if (! in_array($task->status, ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE', 'VERIFIED'], true)) {
            return response()->json([
                'success' => false,
                'message' => $task->status === 'CHANGES_REQUESTED'
                    ? 'Teacher must resubmit the revised paper before Q & A Manager can approve and finalize it.'
                    : 'Teacher has not submitted this question paper yet. Only submitted papers can be approved and finalized.',
            ], 422);
        }

        $data = $request->validate([
            'qa_review_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $reviewNote = isset($data['qa_review_note']) && trim((string) $data['qa_review_note']) !== ''
            ? trim((string) $data['qa_review_note'])
            : null;

        $approveOutcome = \Illuminate\Support\Facades\DB::transaction(function () use ($task, $user, $reviewNote): array {
            $locked = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE', 'VERIFIED'], true)) {
                return [
                    'error' => $locked->status === 'CHANGES_REQUESTED'
                        ? 'Teacher must resubmit the revised paper before Q & A Manager can approve and finalize it.'
                        : 'Teacher has not submitted this question paper yet. Only submitted papers can be approved and finalized.',
                    'transitioned' => false,
                ];
            }

            $oldStatus = (string) $locked->status;
            if ($oldStatus === 'VERIFIED') {
                return ['error' => null, 'transitioned' => false];
            }

            $now = now();
            $approveUpdates = [
                'status' => 'VERIFIED',
                'verified_at' => $now,
                'verified_by_user_id' => $user->id,
            ];
            if (QuestionPaperTaskService::hasQaColumns()) {
                $approveUpdates['qa_review_status'] = 'APPROVED_FINAL';
                $approveUpdates['qa_decision'] = 'APPROVED';
                $approveUpdates['qa_review_note'] = $reviewNote ?? $locked->qa_review_note;
                $approveUpdates['qa_reviewed_at'] = $now;
                $approveUpdates['qa_reviewed_by_user_id'] = $user->id;
                $approveUpdates['finalized_at'] = $now;
                $approveUpdates['qa_review_history_json'] = $this->paperService->appendHistory(
                    $locked,
                    'APPROVED_FINAL',
                    'APPROVED_FINAL',
                    $user,
                    $reviewNote ?? 'Approved & finalized by Q & A Manager.',
                );
            }
            $locked->update($approveUpdates);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $locked->id,
                'action' => 'QUESTION_PAPER_VERIFIED',
                'old_values' => ['status' => $oldStatus],
                'new_values' => [
                    'status' => 'VERIFIED',
                    'qa_review_status' => 'APPROVED_FINAL',
                    'qa_review_note' => $reviewNote,
                ],
                'reason' => "Approved & finalized question paper task \"{$locked->title}\" by Q & A Manager.",
                'created_at' => $now,
            ]);

            return ['error' => null, 'transitioned' => true];
        });

        if ($approveOutcome['error'] !== null) {
            return response()->json([
                'success' => false,
                'message' => $approveOutcome['error'],
            ], 422);
        }

        if ($approveOutcome['transitioned']) {
            $task = $task->fresh(['faculty.user']);
            if ($task->faculty !== null) {
                $this->notificationService->notifyChange(
                    faculty: $task->faculty,
                    targetUser: $task->faculty->user,
                    scheduleDate: Carbon::now(QuestionPaperTaskService::TZ)->toDateString(),
                    eventType: 'QUESTION_PAPER_APPROVED',
                    eventLabel: 'Question Paper Finalized',
                    title: "Paper Approved & Final: {$task->title}",
                    reason: $reviewNote
                        ? "Approved by Q & A Manager ({$user->name}): {$reviewNote}"
                        : "Approved & finalized by Q & A Manager ({$user->name}). Submission is now locked as final.",
                    changes: [
                        ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                        ['field' => 'Final Status', 'old' => 'PENDING Q & A', 'new' => 'APPROVED & FINAL'],
                    ],
                    actor: $user,
                    targetUrl: '/teacher',
                );
            }
        }

        $fresh = $task->fresh(QuestionPaperTaskService::defaultEagerLoads());

        return response()->json([
            'success' => true,
            'message' => 'Question paper approved & finalized by Q & A Manager.',
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function requestChanges(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canApproveAndFinalize($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Q & A Manager (or Academic Head / Super Admin with Q & A approval permission) can return a submitted paper for revision.',
            ], 403);
        }
        if (! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }
        if ($task->status === 'VERIFIED') {
            return response()->json([
                'success' => false,
                'message' => 'This question paper is already approved and finalized.',
            ], 422);
        }
        if (! in_array($task->status, ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE', 'CHANGES_REQUESTED'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only teacher-submitted question papers can be returned for revision.',
            ], 422);
        }

        $data = $request->validate([
            'qa_review_note' => ['required', 'string', 'min:3', 'max:1000'],
            'correction_count' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $note = trim((string) $data['qa_review_note']);
        $oldStatus = (string) $task->status;
        $now = now();

        if (! empty($data['correction_count'])) {
            try {
                $task = $this->paperService->recordCorrection($task, (int) $data['correction_count'], $note, $user);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            } catch (\DomainException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
            }
        }

        $returnErr = \Illuminate\Support\Facades\DB::transaction(function () use ($task, $user, $note): ?string {
            $locked = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'VERIFIED') {
                return 'This question paper is already approved and finalized.';
            }
            if (! in_array($locked->status, ['SUBMITTED_ON_TIME', 'SUBMITTED_LATE', 'CHANGES_REQUESTED'], true)) {
                return 'Only teacher-submitted question papers can be returned for revision.';
            }
            $oldStatus = (string) $locked->status;
            $now = now();
            $updates = [
                'status' => 'CHANGES_REQUESTED',
            ];
            if (QuestionPaperTaskService::hasQaColumns()) {
                $updates['qa_review_status'] = 'CHANGES_REQUESTED';
                $updates['qa_decision'] = 'CHANGES_REQUESTED';
                $updates['qa_review_note'] = $note;
                $updates['qa_reviewed_at'] = $now;
                $updates['qa_reviewed_by_user_id'] = $user->id;
                $updates['revision_count'] = ((int) ($locked->revision_count ?? 0)) + 1;
                $updates['qa_review_history_json'] = $this->paperService->appendHistory(
                    $locked,
                    'CHANGES_REQUESTED',
                    'CHANGES_REQUESTED',
                    $user,
                    $note,
                );
            }
            $locked->update($updates);

            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $locked->id,
                'action' => 'QUESTION_PAPER_CHANGES_REQUESTED',
                'old_values' => ['status' => $oldStatus],
                'new_values' => [
                    'status' => 'CHANGES_REQUESTED',
                    'qa_review_status' => 'CHANGES_REQUESTED',
                    'qa_review_note' => $note,
                    'revision_count' => (int) ($locked->revision_count ?? 1),
                ],
                'reason' => "Returned question paper \"{$locked->title}\" for revision: {$note}",
                'created_at' => $now,
            ]);

            return null;
        });

        if ($returnErr !== null) {
            return response()->json(['success' => false, 'message' => $returnErr], 422);
        }

        $task->loadMissing('faculty.user');
        if ($task->faculty !== null) {
            $this->notificationService->notifyChange(
                faculty: $task->faculty,
                targetUser: $task->faculty->user,
                scheduleDate: Carbon::now(QuestionPaperTaskService::TZ)->toDateString(),
                eventType: 'QUESTION_PAPER_CHANGES_REQUESTED',
                eventLabel: 'Paper Revision Requested',
                title: "Changes Requested by Q & A: {$task->title}",
                reason: "Returned by Q & A Manager ({$user->name}): {$note}. Please revise and resubmit.",
                changes: [
                    ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                    ['field' => 'Status', 'old' => 'PENDING Q & A', 'new' => 'REVISION NEEDED (NOT FINAL)'],
                    ['field' => 'Feedback', 'old' => '—', 'new' => mb_substr($note, 0, 120)],
                ],
                actor: $user,
                targetUrl: '/teacher',
            );
        }

        $fresh = $task->fresh(QuestionPaperTaskService::defaultEagerLoads());

        return response()->json([
            'success' => true,
            'message' => 'Question paper returned to teacher for revision (not final until approved).',
            'data' => $this->paperService->serializeTask($fresh),
        ]);
    }

    public function recordCorrection(Request $request, QuestionPaperTask $task): JsonResponse
    {
        $user = $request->user();
        if (! QuestionPaperTaskService::canLogCorrections($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if (! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }

        $data = $request->validate([
            'correction_count' => ['required', 'integer', 'min:1', 'max:100'],
            'correction_note' => ['required', 'string', 'min:3', 'max:1000'],
            'linked_notice_id' => ['nullable', 'integer', 'exists:teacher_notices,id'],
        ]);

        if ($task->status === 'CANCELLED') {
            return response()->json(['success' => false, 'message' => 'Cannot log corrections on a cancelled question paper task.'], 422);
        }

        try {
            $updated = $this->paperService->recordCorrection($task, (int) $data['correction_count'], $data['correction_note'], $user);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }
        if (! empty($data['linked_notice_id'])) {
            $noticeQuery = TeacherNotice::query()->whereKey((int) $data['linked_notice_id']);
            if ($wingCampusIds !== null) {
                $noticeQuery->visibleInWings($wingCampusIds);
            }
            $notice = $noticeQuery->first();
            if ($notice !== null && (int) $notice->faculty_id === (int) $task->faculty_id) {
                $this->paperService->linkNotice($updated, $notice, $user);
                $updated = $updated->fresh(QuestionPaperTaskService::defaultEagerLoads());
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
        if (! $user->hasWingAccess($task->campus_id !== null ? (int) $task->campus_id : null)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: task outside your assigned wing.'], 403);
        }
        $cancelBlocked = \Illuminate\Support\Facades\DB::transaction(function () use ($task, $user): bool {
            $locked = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'ASSIGNED') {
                return true;
            }
            $oldStatus = $locked->status;
            $cancelUpdates = ['status' => 'CANCELLED'];
            if (QuestionPaperTaskService::hasQaColumns()) {
                $cancelUpdates['qa_review_status'] = 'CANCELLED';
                $cancelUpdates['qa_review_history_json'] = $this->paperService->appendHistory(
                    $locked,
                    'CANCELLED',
                    'CANCELLED',
                    $user,
                    'Question paper task archived (cancelled).',
                );
            }
            $locked->update($cancelUpdates);
            \App\Models\AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'QUESTION_PAPER_TASK',
                'entity_id' => $locked->id,
                'action' => 'CANCEL',
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'CANCELLED'],
                'reason' => "Cancelled question paper task #{$locked->id} ({$locked->title})",
                'created_at' => now('Asia/Kolkata'),
            ]);

            return false;
        });

        if ($cancelBlocked) {
            return response()->json(['success' => false, 'message' => 'Only pending unassigned/unsubmitted tasks can be cancelled.'], 422);
        }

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
            fputcsv($out, ['ID', 'Wing', 'Faculty Code', 'Faculty Name', 'Title', 'Exam Type', 'Batch', 'Subject', 'Questions', 'Due (IST)', 'Submitted (IST)', 'Status', 'Q&A Review Status', 'Finalized?', 'Revisions', 'Q&A Reviewer', 'Q&A Feedback', 'Finalized At (IST)', 'Late By', 'Delay Rule', 'Corrections', 'Correction Rule', 'Linked Notice', 'Submission Note']);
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
                    $safeCsv($r['qa_review_status_label'] ?? ''),
                    ! empty($r['is_final']) ? 'YES' : 'NO',
                    (int) ($r['revision_count'] ?? 0),
                    $safeCsv($r['qa_reviewed_by_name'] ?? ''),
                    $safeCsv($r['qa_review_note'] ?? ''),
                    $safeCsv($r['finalized_at_label'] ?? ''),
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
