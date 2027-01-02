<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\PenaltyRule;
use App\Models\QuestionPaperTask;
use App\Models\TeacherNotice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class QuestionPaperTaskService
{
    public const TZ = 'Asia/Kolkata';

    public const MAX_REPORT_DAYS = 180;

    public function __construct(
        private readonly DualNotificationService $notificationService,
    ) {}

    public static function canAssignOrManage(User $user): bool
    {
        if ($user->isSupportOwner()) {
            return false;
        }

        if ($user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD) {
            return true;
        }

        // Q & A Manager only reviews/approves submitted papers and logs errors; Academic Head/Scheduler assign & manage tasks.
        if ($user->role === UserRole::QA_MANAGER) {
            return false;
        }

        return $user->role === UserRole::SCHEDULER
            || $user->hasPermission('faculty_dpr', 'notices_dispatch', 'ocs_scheduler');
    }

    /**
     * Logging correction errors is permitted for both task managers (Academic Head/Scheduler) and Q & A Manager reviewers.
     * Formal Correction Notices are always dispatched exclusively by Academic Head / Super Admin (notices_dispatch).
     */
    public static function canLogCorrections(User $user): bool
    {
        return self::canAssignOrManage($user) || self::canApproveAndFinalize($user);
    }

    /**
     * Final approval & return-for-revision Authority: strictly Q & A Manager, Academic Head, or Super Admin holding qa_paper_manager.
     */
    public static function canApproveAndFinalize(User $user): bool
    {
        if ($user->isSupportOwner()) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->role === UserRole::ADMIN_HEAD
            || $user->role === UserRole::QA_MANAGER
            || $user->hasPermission('qa_paper_manager');
    }

    public static function canViewReports(User $user): bool
    {
        return self::canAssignOrManage($user)
            || self::canApproveAndFinalize($user)
            || $user->hasPermission('reports_all_faculty', 'reports_self', 'teacher_portal');
    }

    public static function hasQaColumns(): bool
    {
        return Schema::hasTable('question_paper_tasks')
            && Schema::hasColumn('question_paper_tasks', 'qa_review_status');
    }

    /**
     * @return list<string>
     */
    public static function defaultEagerLoads(): array
    {
        return [
            'campus:id,code,name',
            'faculty:id,faculty_code,name,subject,home_campus_id',
            'assignedBy:id,name',
            'verifiedBy:id,name',
            'qaReviewedBy:id,name,role',
            'delayPenaltyEntry:id,rule_code,status,total_points',
            'correctionPenaltyEntry:id,rule_code,status,total_points',
            'linkedNotice:id,reference_no,title,reply_status',
        ];
    }

    /**
     * Append an immutable event to qa_review_history_json (capped cleanly at 50 entries).
     *
     * @return list<array<string, mixed>>
     */
    public function appendHistory(
        QuestionPaperTask $task,
        string $action,
        string $status,
        ?User $actor,
        ?string $note = null,
    ): array {
        $existing = is_array($task->qa_review_history_json) ? $task->qa_review_history_json : [];
        $nowIst = Carbon::now(self::TZ);
        $existing[] = [
            'action' => $action,
            'status' => $status,
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name ?? 'System',
            'actor_role' => $actor?->role?->label() ?? null,
            'at_ist' => $nowIst->format('d M Y, h:i A').' IST',
            'at_iso' => $nowIst->toIso8601String(),
        ];

        return array_slice($existing, -50);
    }

    /**
     * Align an IST Carbon instance to Laravel's configured DB/app storage timezone so Eloquent never shifts timestamps.
     */
    public static function toStorageTz(Carbon $dt): Carbon
    {
        return $dt->copy()->setTimezone((string) config('app.timezone', self::TZ));
    }

    /**
     * Format delay minutes cleanly (e.g., "45m" or "1d 3h 15m").
     */
    public static function formatDelay(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0m';
        }
        $days = intdiv($minutes, 1440);
        $rem = $minutes % 1440;
        $hours = intdiv($rem, 60);
        $mins = $rem % 60;
        $parts = [];
        if ($days > 0) {
            $parts[] = "{$days}d";
        }
        if ($hours > 0) {
            $parts[] = "{$hours}h";
        }
        if ($mins > 0 || $parts === []) {
            $parts[] = "{$mins}m";
        }

        return implode(' ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeTask(QuestionPaperTask $task, ?Carbon $nowIst = null): array
    {
        $now = ($nowIst ? $nowIst->copy() : Carbon::now(self::TZ))->setTimezone(self::TZ);
        $dueIst = $task->due_at->copy()->setTimezone(self::TZ);
        $submittedIst = $task->submitted_at?->copy()->setTimezone(self::TZ);
        $lastSubmittedIst = $task->last_submitted_at?->copy()->setTimezone(self::TZ);
        $qaReviewedIst = $task->qa_reviewed_at?->copy()->setTimezone(self::TZ);
        $finalizedIst = ($task->finalized_at ?? $task->verified_at)?->copy()->setTimezone(self::TZ);

        $isPending = $task->status === 'ASSIGNED';
        $isChangesRequested = $task->status === 'CHANGES_REQUESTED';
        $isOverdue = $isPending && $now->greaterThan($dueIst);
        $liveLateMins = $isOverdue
            ? max(1, (int) ceil($dueIst->diffInSeconds($now) / 60))
            : (int) $task->late_by_minutes;

        $effectiveStatus = match (true) {
            $task->status === 'CANCELLED' => 'CANCELLED',
            $task->status === 'VERIFIED' => 'VERIFIED',
            $isChangesRequested => 'CHANGES_REQUESTED',
            $task->status === 'SUBMITTED_ON_TIME' => 'SUBMITTED_ON_TIME',
            $task->status === 'SUBMITTED_LATE' => 'SUBMITTED_LATE',
            $isOverdue => 'OVERDUE',
            default => 'ASSIGNED',
        };

        $qaReviewStatus = match ($effectiveStatus) {
            'CANCELLED' => 'CANCELLED',
            'VERIFIED' => 'APPROVED_FINAL',
            'CHANGES_REQUESTED' => 'CHANGES_REQUESTED',
            'SUBMITTED_ON_TIME', 'SUBMITTED_LATE' => 'PENDING_QA_REVIEW',
            default => 'PENDING_SUBMISSION',
        };

        $qaReviewStatusLabel = match ($qaReviewStatus) {
            'APPROVED_FINAL' => 'Approved & Final (Q & A Manager)',
            'PENDING_QA_REVIEW' => 'Pending Q & A Manager Approval (Not Final)',
            'CHANGES_REQUESTED' => 'Changes Requested by Q & A Manager',
            'CANCELLED' => 'Cancelled',
            default => $isOverdue ? 'Not Submitted (Overdue)' : 'Awaiting Teacher Submission',
        };

        $effectiveStatusLabel = match ($effectiveStatus) {
            'OVERDUE' => 'Overdue (Not Submitted)',
            'SUBMITTED_ON_TIME' => 'Submitted On Time — Pending Q & A Approval',
            'SUBMITTED_LATE' => 'Submitted Late — Pending Q & A Approval',
            'CHANGES_REQUESTED' => 'Returned by Q & A (Revision Needed)',
            'VERIFIED' => 'Approved & Final (Q & A Manager)',
            'CANCELLED' => 'Cancelled',
            default => 'Assigned (Pending Submission)',
        };

        $delayEntry = $task->relationLoaded('delayPenaltyEntry') ? $task->delayPenaltyEntry : null;
        $corrEntry = $task->relationLoaded('correctionPenaltyEntry') ? $task->correctionPenaltyEntry : null;
        $linkedNotice = $task->relationLoaded('linkedNotice') ? $task->linkedNotice : null;
        $qaReviewerName = $task->relationLoaded('qaReviewedBy') ? $task->qaReviewedBy?->name : null;
        $verifiedByName = $task->relationLoaded('verifiedBy') ? $task->verifiedBy?->name : null;
        $history = is_array($task->qa_review_history_json) ? array_values($task->qa_review_history_json) : [];

        return [
            'id' => $task->id,
            'campus_id' => $task->campus_id,
            'campus_code' => $task->relationLoaded('campus') ? $task->campus?->code : null,
            'faculty_id' => $task->faculty_id,
            'faculty_code' => $task->relationLoaded('faculty') ? $task->faculty?->faculty_code : null,
            'faculty_name' => $task->relationLoaded('faculty') ? $task->faculty?->name : null,
            'assigned_by_name' => $task->relationLoaded('assignedBy') ? $task->assignedBy?->name : null,
            'title' => $task->title,
            'exam_type' => $task->exam_type,
            'batch_label' => $task->batch_label,
            'subject' => $task->subject,
            'question_count' => $task->question_count,
            'instructions' => $task->instructions,
            'due_at' => $dueIst->toIso8601String(),
            'due_at_input' => $dueIst->format('Y-m-d\TH:i'),
            'due_at_label' => $dueIst->format('d M Y, h:i A').' IST',
            'status' => $task->status,
            'effective_status' => $effectiveStatus,
            'effective_status_label' => $effectiveStatusLabel,
            'qa_review_status' => $qaReviewStatus,
            'qa_review_status_label' => $qaReviewStatusLabel,
            'qa_decision' => $task->qa_decision,
            'qa_review_note' => $task->qa_review_note,
            'qa_reviewed_at' => $qaReviewedIst?->toIso8601String(),
            'qa_reviewed_at_label' => $qaReviewedIst ? $qaReviewedIst->format('d M Y, h:i A').' IST' : null,
            'qa_reviewed_by_name' => $qaReviewerName ?: $verifiedByName,
            'is_final' => $effectiveStatus === 'VERIFIED',
            'finalized_at' => $finalizedIst?->toIso8601String(),
            'finalized_at_label' => $finalizedIst ? $finalizedIst->format('d M Y, h:i A').' IST' : null,
            'revision_count' => (int) ($task->revision_count ?? 0),
            'is_overdue' => $isOverdue,
            'is_late' => $effectiveStatus === 'SUBMITTED_LATE' || $isOverdue || ($task->late_by_minutes > 0),
            'late_by_minutes' => $liveLateMins,
            'late_by_label' => $liveLateMins > 0 ? self::formatDelay($liveLateMins) : null,
            'submitted_at' => $submittedIst?->toIso8601String(),
            'submitted_at_label' => $submittedIst ? $submittedIst->format('d M Y, h:i A').' IST' : null,
            'last_submitted_at_label' => $lastSubmittedIst ? $lastSubmittedIst->format('d M Y, h:i A').' IST' : null,
            'submission_note' => $task->submission_note,
            'submission_link' => $task->submission_link,
            'correction_count' => (int) $task->correction_count,
            'correction_note' => $task->correction_note,
            'correction_logged_at' => $task->correction_logged_at?->copy()->setTimezone(self::TZ)->format('d M Y, h:i A').($task->correction_logged_at ? ' IST' : ''),
            'verified_at_label' => $finalizedIst ? $finalizedIst->format('d M Y, h:i A').' IST' : null,
            'verified_by_name' => $verifiedByName ?: $qaReviewerName,
            'delay_penalty' => $delayEntry ? [
                'id' => $delayEntry->id,
                'rule_code' => $delayEntry->rule_code,
                'status' => $delayEntry->status,
                'total_points' => (int) $delayEntry->total_points,
            ] : null,
            'correction_penalty' => $corrEntry ? [
                'id' => $corrEntry->id,
                'rule_code' => $corrEntry->rule_code,
                'status' => $corrEntry->status,
                'total_points' => (int) $corrEntry->total_points,
            ] : null,
            'linked_notice' => $linkedNotice ? [
                'id' => $linkedNotice->id,
                'reference_no' => $linkedNotice->reference_no,
                'title' => $linkedNotice->title,
                'reply_status' => $linkedNotice->reply_status,
            ] : null,
            'suggested_notice_template' => $task->correction_count > 0
                ? 'pcp-question-paper-correction'
                : ($effectiveStatus === 'OVERDUE' || $task->late_by_minutes > 0 ? 'pcp-question-paper-correction' : null),
            'qa_review_history' => $history,
            'created_at' => $task->created_at?->toIso8601String(),
        ];
    }

    /**
     * Create or upgrade the single idempotent PENDING_APPROVAL PAPER_DELAY / PAPER_DELAY_OVER_1D entry for this paper.
     */
    public function queueDelayPenaltyIfNeeded(
        QuestionPaperTask $task,
        int $lateMinutes,
        User $actor,
        bool $isOverdueNotSubmitted = false,
    ): ?FacultyPenaltyEntry {
        if ($lateMinutes <= 0 || ! Schema::hasTable('penalty_rules') || ! Schema::hasTable('faculty_penalty_entries')) {
            return null;
        }

        PenaltyRule::ensureDefaults();
        $ruleCode = $lateMinutes > 1440 ? 'PAPER_DELAY_OVER_1D' : 'PAPER_DELAY';
        $rule = PenaltyRule::query()->where('code', $ruleCode)->where('is_active', true)->first()
            ?? PenaltyRule::query()->where('code', 'PAPER_DELAY')->where('is_active', true)->first();

        if ($rule === null) {
            return null;
        }

        $task->loadMissing('faculty');
        $faculty = $task->faculty;
        if ($faculty === null) {
            return null;
        }

        $delayLabel = self::formatDelay($lateMinutes);
        $entryDate = $task->due_at->copy()->setTimezone(self::TZ)->toDateString();
        $reasonPrefix = $isOverdueNotSubmitted
            ? "Question Paper overdue (not submitted) — \"{$task->title}\" (+{$delayLabel} past deadline)."
            : "Question Paper submitted LATE — \"{$task->title}\" (+{$delayLabel} past deadline).";

        return DB::transaction(function () use ($task, $lateMinutes, $actor, $isOverdueNotSubmitted, $rule, $faculty, $delayLabel, $entryDate, $reasonPrefix): ?FacultyPenaltyEntry {
            $lockedTask = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->first();
            if ($lockedTask === null || $lockedTask->status === 'CANCELLED') {
                return null;
            }

            if ($lockedTask->delay_penalty_entry_id !== null) {
                $existing = FacultyPenaltyEntry::query()->find($lockedTask->delay_penalty_entry_id);
                if ($existing !== null) {
                    if ($existing->status === 'PENDING_APPROVAL' && $existing->rule_code !== $rule->code) {
                        $pts = max(1, (int) $rule->default_points);
                        $existing->update([
                            'penalty_rule_id' => $rule->id,
                            'rule_code' => $rule->code,
                            'rule_name' => $rule->name,
                            'points' => $pts,
                            'total_points' => $pts,
                            'reason' => $reasonPrefix,
                        ]);
                    }

                    return $existing;
                }
            }

            $pts = max(1, (int) $rule->default_points);
            $entry = FacultyPenaltyEntry::query()->create([
                'faculty_id' => $faculty->id,
                'campus_id' => $lockedTask->campus_id ?? $faculty->home_campus_id,
                'penalty_rule_id' => $rule->id,
                'entry_date' => $entryDate,
                'billing_month' => substr($entryDate, 0, 7),
                'rule_code' => $rule->code,
                'rule_name' => $rule->name,
                'points' => $pts,
                'quantity' => 1,
                'total_points' => $pts,
                'source' => 'PAPER_TASK_DELAY',
                'status' => 'PENDING_APPROVAL',
                'reason' => $reasonPrefix,
                'recorded_by_user_id' => $actor->id,
            ]);

            $lockedTask->update([
                'delay_penalty_entry_id' => $entry->id,
                'overdue_flagged_at' => $lockedTask->overdue_flagged_at ?? now(),
            ]);

            $this->notifyAcademicHeads(
                campusId: (int) ($lockedTask->campus_id ?? $faculty->home_campus_id ?? 0),
                excludeUserId: (int) $actor->id,
                scheduleDate: $entryDate,
                eventType: 'PENALTY_PENDING_APPROVAL',
                eventLabel: $isOverdueNotSubmitted ? 'Paper Overdue' : 'Paper Submitted Late',
                title: ($isOverdueNotSubmitted ? 'Overdue Paper: ' : 'Late Paper: ')."{$faculty->faculty_code} — {$lockedTask->title} (+{$delayLabel})",
                reason: $reasonPrefix." Queued {$rule->code} (+{$pts} pt) for AH approval.",
                changes: [
                    ['field' => 'Paper', 'old' => '—', 'new' => $lockedTask->title],
                    ['field' => 'Delay', 'old' => 'Due', 'new' => "+{$delayLabel}"],
                    ['field' => 'Rule', 'old' => '—', 'new' => "{$rule->code} (+{$pts} pt)"],
                ],
                actor: $actor,
                targetUrl: '/governance',
                includeQaManagers: false,
            );

            return $entry;
        });
    }

    /**
     * Log Question Paper correction errors using the official PDF tiered rule (1→2, 2→3, 3→4, 4→5, 5+→10 pts).
     */
    public function recordCorrection(
        QuestionPaperTask $task,
        int $correctionCount,
        string $note,
        User $actor,
    ): QuestionPaperTask {
        $count = max(1, min(100, $correctionCount));
        $rule = PenaltyRule::resolvePaperCorrectionTier($count);
        $task->loadMissing('faculty');
        $faculty = $task->faculty;
        $isDirectAh = PenaltyLedgerService::canManagePenalties($actor);
        $entryDate = now(self::TZ)->toDateString();

        DB::transaction(function () use ($task, $count, $note, $rule, $faculty, $actor, $isDirectAh, $entryDate): void {
            $lockedTask = QuestionPaperTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($lockedTask->status === 'CANCELLED') {
                throw new \InvalidArgumentException('Cannot log corrections on a cancelled question paper task.');
            }
            $corrEntryId = $lockedTask->correction_penalty_entry_id;
            if ($rule !== null && $faculty !== null && Schema::hasTable('faculty_penalty_entries')) {
                $pts = max(1, (int) $rule->default_points);
                $reason = "Question Paper correction(s) ({$count}) on \"{$lockedTask->title}\": ".trim($note);

                $existing = $corrEntryId !== null ? FacultyPenaltyEntry::query()->lockForUpdate()->find($corrEntryId) : null;
                if ($existing !== null && $existing->status === 'PENDING_APPROVAL') {
                    $existing->update([
                        'penalty_rule_id' => $rule->id,
                        'rule_code' => $rule->code,
                        'rule_name' => $rule->name,
                        'points' => $pts,
                        'total_points' => $pts,
                        'reason' => $reason,
                        'status' => $isDirectAh ? 'ACTIVE' : 'PENDING_APPROVAL',
                    ]);
                } elseif ($existing !== null && $existing->status === 'ACTIVE' && $existing->rule_code !== $rule->code) {
                    throw new \DomainException("An approved fault entry already exists at {$existing->rule_code} (+{$existing->total_points} pt). Waive or adjust it in Governance before changing the error tier.");
                } elseif ($existing === null) {
                    $created = FacultyPenaltyEntry::query()->create([
                        'faculty_id' => $faculty->id,
                        'campus_id' => $lockedTask->campus_id ?? $faculty->home_campus_id,
                        'penalty_rule_id' => $rule->id,
                        'entry_date' => $entryDate,
                        'billing_month' => substr($entryDate, 0, 7),
                        'rule_code' => $rule->code,
                        'rule_name' => $rule->name,
                        'points' => $pts,
                        'quantity' => 1,
                        'total_points' => $pts,
                        'source' => 'PAPER_CORRECTION',
                        'status' => $isDirectAh ? 'ACTIVE' : 'PENDING_APPROVAL',
                        'reason' => $reason,
                        'recorded_by_user_id' => $actor->id,
                        'approved_by_user_id' => $isDirectAh ? $actor->id : null,
                        'approved_at' => $isDirectAh ? now() : null,
                    ]);
                    $corrEntryId = $created->id;
                }
            }

            $taskUpdates = [
                'correction_count' => $count,
                'correction_note' => trim($note),
                'correction_logged_at' => now(),
                'correction_penalty_entry_id' => $corrEntryId,
            ];
            if (self::hasQaColumns()) {
                $taskUpdates['qa_review_history_json'] = $this->appendHistory(
                    $lockedTask,
                    'CORRECTION_LOGGED',
                    (string) ($lockedTask->qa_review_status ?: $lockedTask->status),
                    $actor,
                    "{$count} correction(s) logged".($rule ? " ({$rule->code})" : '').': '.trim($note),
                );
            }
            $lockedTask->update($taskUpdates);

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'QuestionPaperTask',
                'entity_id' => $lockedTask->id,
                'action' => 'PAPER_CORRECTION_LOGGED',
                'old_values' => null,
                'new_values' => [
                    'correction_count' => $count,
                    'rule_code' => $rule?->code,
                    'correction_note' => trim($note),
                ],
                'reason' => "Logged {$count} correction error(s) on question paper \"{$lockedTask->title}\".",
                'created_at' => now(),
            ]);
        });

        // Alert Academic Head / Super Admin (never only QA Manager) so formal Correction Notices always go through Academic Head.
        if ($faculty !== null) {
            $ruleLabel = $rule !== null ? "{$rule->code} (+".max(1, (int) $rule->default_points).' pt)' : 'Correction logged';
            $this->notifyAcademicHeads(
                campusId: (int) ($task->campus_id ?? $faculty->home_campus_id ?? 0),
                excludeUserId: (int) $actor->id,
                scheduleDate: $entryDate,
                eventType: 'PAPER_CORRECTION_NOTICE_NEEDED',
                eventLabel: 'Paper Correction Notice Needed',
                title: "Corrections Found: {$faculty->faculty_code} — {$task->title} ({$count} err.)",
                reason: "Logged by {$actor->name}: ".mb_substr(trim($note), 0, 220).'. Please review and issue the formal Correction Notice via Academic Head.',
                changes: [
                    ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                    ['field' => 'Errors', 'old' => '—', 'new' => (string) $count],
                    ['field' => 'Rule', 'old' => '—', 'new' => $ruleLabel],
                ],
                actor: $actor,
                targetUrl: '/qa',
                includeQaManagers: false,
            );
        }

        return $task->fresh(self::defaultEagerLoads());
    }

    /**
     * Find all ASSIGNED tasks past due_at, escalate pending PAPER_DELAY -> PAPER_DELAY_OVER_1D >24h,
     * and record an idempotent once-per-IST-day overdue daily note + alert for teacher & Academic Head.
     */
    public function flagOverdueTasks(?Carbon $referenceNow = null): int
    {
        if (! Schema::hasTable('question_paper_tasks')) {
            return 0;
        }
        $now = ($referenceNow ? $referenceNow->copy() : Carbon::now(self::TZ))->setTimezone(self::TZ);
        $todayStr = $now->toDateString();

        /** @var Collection<int, QuestionPaperTask> $overdue */
        $overdue = QuestionPaperTask::query()
            ->with(['faculty.user', 'campus', 'assignedBy'])
            ->where('status', 'ASSIGNED')
            ->where('due_at', '<', self::toStorageTz($now))
            ->orderBy('due_at')
            ->limit(250)
            ->get();

        if ($overdue->isEmpty()) {
            return 0;
        }

        $systemActor = User::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->where('role', UserRole::ADMIN_HEAD->value)
                    ->orWhere('is_super_admin', true);
            })
            ->orderBy('id')
            ->first()
            ?? User::query()
                ->where('is_active', true)
                ->where('role', UserRole::SCHEDULER->value)
                ->orderBy('id')
                ->first();

        $hasNotifTable = Schema::hasTable('notification_logs');
        $alreadyNotedPairs = [];
        if ($hasNotifTable) {
            $overdueFacultyIds = $overdue->pluck('faculty_id')->filter()->unique()->values()->all();
            if ($overdueFacultyIds !== []) {
                $existingLogs = \App\Models\NotificationLog::query()
                    ->whereIn('faculty_id', $overdueFacultyIds)
                    ->whereIn('event_type', ['QUESTION_PAPER_OVERDUE', 'QUESTION_PAPER_DAILY_OVERDUE'])
                    ->tap(fn ($q) => \App\Support\DateFilter::eq($q, 'schedule_date', $todayStr))
                    ->get(['faculty_id', 'title']);

                foreach ($existingLogs as $log) {
                    if (preg_match('/\[QP#(\d+)\]/', (string) $log->title, $m) === 1) {
                        $alreadyNotedPairs[((int) $log->faculty_id).'|'.((int) $m[1])] = true;
                    }
                }
            }
        }
        $flagged = 0;
        $calendarService = app(AcademicCalendarService::class);

        foreach ($overdue as $task) {
            $taskCampusId = (int) ($task->campus_id ?? $task->faculty?->home_campus_id ?? 0);
            $todayHoliday = $calendarService->activeDayOnDate($todayStr, $taskCampusId > 0 ? $taskCampusId : null);
            if ($todayHoliday !== null && $todayHoliday->blocksOperations()) {
                continue;
            }

            $dueIst = $task->due_at->copy()->setTimezone(self::TZ);
            $lateMins = max(1, (int) ceil($dueIst->diffInSeconds($now) / 60));
            $delayLabel = self::formatDelay($lateMins);
            $actor = $systemActor ?? $task->assignedBy;
            $isFirstFlag = $task->overdue_flagged_at === null;

            if ($actor !== null) {
                $this->queueDelayPenaltyIfNeeded($task, $lateMins, $actor, true);
            } elseif ($isFirstFlag) {
                $task->update(['overdue_flagged_at' => now()]);
            }

            $alreadyNotedToday = $hasNotifTable
                && $task->faculty_id !== null
                && isset($alreadyNotedPairs[((int) $task->faculty_id).'|'.((int) $task->id)]);

            if ($isFirstFlag || ! $alreadyNotedToday) {
                $eventType = $isFirstFlag ? 'QUESTION_PAPER_OVERDUE' : 'QUESTION_PAPER_DAILY_OVERDUE';
                $eventLabel = $isFirstFlag ? 'Question Paper Overdue' : 'Question Paper Daily Overdue Note';

                if ($task->faculty !== null) {
                    $this->notificationService->notifyChange(
                        faculty: $task->faculty,
                        targetUser: $task->faculty->user,
                        scheduleDate: $todayStr,
                        eventType: $eventType,
                        eventLabel: $eventLabel,
                        title: "[QP#{$task->id}] Overdue Paper: {$task->title} (+{$delayLabel})",
                        reason: "Deadline passed ({$dueIst->format('d M Y, h:i A')} IST). Daily note recorded until submitted.",
                        changes: [
                            ['field' => 'Paper', 'old' => '—', 'new' => $task->title],
                            ['field' => 'Deadline', 'old' => '—', 'new' => $dueIst->format('d M Y, h:i A').' IST'],
                            ['field' => 'Delay', 'old' => '—', 'new' => "+{$delayLabel}"],
                        ],
                        actor: $actor,
                        targetUrl: '/teacher',
                    );
                }

                if (! $isFirstFlag && $actor !== null) {
                    $this->notifyAcademicHeads(
                        campusId: (int) ($task->campus_id ?? $task->faculty?->home_campus_id ?? 0),
                        excludeUserId: (int) $actor->id,
                        scheduleDate: $todayStr,
                        eventType: 'QUESTION_PAPER_DAILY_OVERDUE',
                        eventLabel: 'QP Daily Overdue Note',
                        title: "[QP#{$task->id}] Daily Overdue: {$task->faculty?->faculty_code} — {$task->title} (+{$delayLabel})",
                        reason: "Pending Question Paper past deadline ({$dueIst->format('d M Y, h:i A')} IST).",
                        changes: [
                            ['field' => 'Teacher', 'old' => '—', 'new' => $task->faculty?->faculty_code ?? 'Faculty'],
                            ['field' => 'Delay', 'old' => '—', 'new' => "+{$delayLabel}"],
                        ],
                        actor: $actor,
                        targetUrl: '/qa',
                    );
                }

                $flagged++;
            }
        }

        return $flagged;
    }

    /**
     * Daily Question Paper note entries for a teacher DPR date (due that date, submitted that date, or actively overdue as of that date).
     *
     * @return list<array<string, mixed>>
     */
    public function dailyNotesForFaculty(int $facultyId, string $dateYmd): array
    {
        if (! Schema::hasTable('question_paper_tasks') || $facultyId <= 0) {
            return [];
        }

        $nowIst = Carbon::now(self::TZ);
        $todayIst = $nowIst->toDateString();
        $dayStartStorage = self::toStorageTz(Carbon::createFromFormat('Y-m-d H:i:s', "{$dateYmd} 00:00:00", self::TZ));
        $dayEndStorage = self::toStorageTz(Carbon::createFromFormat('Y-m-d H:i:s', "{$dateYmd} 23:59:59", self::TZ));
        $evalIst = $dateYmd === $todayIst
            ? $nowIst
            : Carbon::createFromFormat('Y-m-d H:i:s', "{$dateYmd} 23:59:59", self::TZ);

        $rows = QuestionPaperTask::query()
            ->with(self::defaultEagerLoads())
            ->where('faculty_id', $facultyId)
            ->where('status', '!=', 'CANCELLED')
            ->where(function ($q) use ($dayStartStorage, $dayEndStorage, $dateYmd, $todayIst): void {
                $q->whereBetween('due_at', [$dayStartStorage, $dayEndStorage])
                    ->orWhereBetween('submitted_at', [$dayStartStorage, $dayEndStorage]);
                if ($dateYmd <= $todayIst) {
                    $q->orWhere(function ($oq) use ($dayEndStorage): void {
                        $oq->whereIn('status', ['ASSIGNED', 'CHANGES_REQUESTED'])
                            ->where('due_at', '<', $dayEndStorage);
                    });
                }
            })
            ->orderBy('due_at')
            ->limit(25)
            ->get();

        return $rows->map(fn (QuestionPaperTask $t): array => $this->serializeTask($t, $evalIst))->values()->all();
    }

    /**
     * Build comprehensive standalone Question Paper analytics report.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildReport(User $viewer, array $params = []): array
    {
        if (! Schema::hasTable('question_paper_tasks')) {
            return $this->emptyReport();
        }

        $viewer->loadMissing('faculty');
        $nowIst = Carbon::now(self::TZ);
        $rawTo = trim((string) ($params['date_to'] ?? $nowIst->copy()->addDays(14)->toDateString()));
        $rawFrom = trim((string) ($params['date_from'] ?? $nowIst->copy()->subDays(30)->toDateString()));
        $dateTo = Carbon::canBeCreatedFromFormat($rawTo, 'Y-m-d') ? $rawTo : $nowIst->copy()->addDays(14)->toDateString();
        $dateFrom = Carbon::canBeCreatedFromFormat($rawFrom, 'Y-m-d') ? $rawFrom : $nowIst->copy()->subDays(30)->toDateString();
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $fromC = Carbon::createFromFormat('Y-m-d', $dateFrom, self::TZ);
        $toC = Carbon::createFromFormat('Y-m-d', $dateTo, self::TZ);
        if ($fromC && $toC && $fromC->diffInDays($toC) > self::MAX_REPORT_DAYS) {
            $dateFrom = $toC->copy()->subDays(self::MAX_REPORT_DAYS)->toDateString();
        }

        $wingCampusIds = $viewer->wingRestrictedCampusIds();
        $requestedCampusId = isset($params['campus_id']) && (int) $params['campus_id'] > 0 ? (int) $params['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            abort(403, 'Wing access is restricted to your assigned wing(s).');
        }
        $campusIdsFilter = $requestedCampusId !== null ? [$requestedCampusId] : $wingCampusIds;
        $facultyId = isset($params['faculty_id']) && (int) $params['faculty_id'] > 0 ? (int) $params['faculty_id'] : null;
        if (! self::canAssignOrManage($viewer) && ! self::canApproveAndFinalize($viewer) && ! $viewer->hasPermission('reports_all_faculty')) {
            $facultyId = $viewer->faculty?->id ?? -1;
        }

        $query = QuestionPaperTask::query()
            ->with(self::defaultEagerLoads())
            ->where('status', '!=', 'CANCELLED')
            ->where('due_at', '>=', self::toStorageTz(Carbon::createFromFormat('Y-m-d H:i:s', "{$dateFrom} 00:00:00", self::TZ)))
            ->where('due_at', '<=', self::toStorageTz(Carbon::createFromFormat('Y-m-d H:i:s', "{$dateTo} 23:59:59", self::TZ)))
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('campus_id', $campusIdsFilter))
            ->when($facultyId !== null, fn ($q) => $q->where('faculty_id', $facultyId))
            ->orderByDesc('due_at')
            ->orderByDesc('id');

        $tasks = $query->limit(2000)->get();
        $serialized = $tasks->map(fn (QuestionPaperTask $t): array => $this->serializeTask($t, $nowIst))->values()->all();

        $totalAssigned = count($serialized);
        $onTime = 0;
        $late = 0;
        $overdueNotSubmitted = 0;
        $pendingUpcoming = 0;
        $awaitingQaApproval = 0;
        $changesRequested = 0;
        $verified = 0;
        $totalCorrections = 0;
        $noticesLinked = 0;
        $byFaculty = [];

        foreach ($serialized as $row) {
            $eff = $row['effective_status'];
            $fid = (int) $row['faculty_id'];
            if (! isset($byFaculty[$fid])) {
                $byFaculty[$fid] = [
                    'faculty_id' => $fid,
                    'faculty_code' => $row['faculty_code'] ?? "F{$fid}",
                    'faculty_name' => $row['faculty_name'] ?? 'Unknown',
                    'campus_code' => $row['campus_code'] ?? '—',
                    'assigned' => 0,
                    'on_time' => 0,
                    'late' => 0,
                    'overdue_not_submitted' => 0,
                    'pending_upcoming' => 0,
                    'awaiting_qa_approval' => 0,
                    'changes_requested' => 0,
                    'approved_final' => 0,
                    'verified' => 0,
                    'corrections' => 0,
                    'notices_linked' => 0,
                    'on_time_rate_pct' => 0.0,
                ];
            }
            $byFaculty[$fid]['assigned']++;

            if ($eff === 'SUBMITTED_ON_TIME') {
                $onTime++;
                $awaitingQaApproval++;
                $byFaculty[$fid]['on_time']++;
                $byFaculty[$fid]['awaiting_qa_approval']++;
            } elseif ($eff === 'VERIFIED') {
                $verified++;
                $byFaculty[$fid]['verified']++;
                $byFaculty[$fid]['approved_final']++;
                if (($row['late_by_minutes'] ?? 0) > 0) {
                    $late++;
                    $byFaculty[$fid]['late']++;
                } else {
                    $onTime++;
                    $byFaculty[$fid]['on_time']++;
                }
            } elseif ($eff === 'SUBMITTED_LATE') {
                $late++;
                $awaitingQaApproval++;
                $byFaculty[$fid]['late']++;
                $byFaculty[$fid]['awaiting_qa_approval']++;
            } elseif ($eff === 'CHANGES_REQUESTED') {
                $changesRequested++;
                $byFaculty[$fid]['changes_requested']++;
            } elseif ($eff === 'OVERDUE') {
                $overdueNotSubmitted++;
                $byFaculty[$fid]['overdue_not_submitted']++;
            } else {
                $pendingUpcoming++;
                $byFaculty[$fid]['pending_upcoming']++;
            }

            $corr = (int) ($row['correction_count'] ?? 0);
            $totalCorrections += $corr;
            $byFaculty[$fid]['corrections'] += $corr;

            $hasNotice = $row['linked_notice'] !== null || $row['delay_penalty'] !== null || $row['correction_penalty'] !== null;
            if ($hasNotice) {
                $noticesLinked++;
                $byFaculty[$fid]['notices_linked']++;
            }
        }

        foreach ($byFaculty as &$fRow) {
            $evaluated = $fRow['on_time'] + $fRow['late'] + $fRow['overdue_not_submitted'];
            $fRow['on_time_rate_pct'] = $evaluated > 0 ? round(($fRow['on_time'] / $evaluated) * 100, 1) : 0.0;
        }
        unset($fRow);

        usort($byFaculty, static fn (array $a, array $b): int => ($b['overdue_not_submitted'] + $b['late'] + $b['changes_requested']) <=> ($a['overdue_not_submitted'] + $a['late'] + $a['changes_requested']) ?: $b['assigned'] <=> $a['assigned']);

        $totalEvaluated = $onTime + $late + $overdueNotSubmitted;

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'summary' => [
                'total_assigned' => $totalAssigned,
                'submitted_on_time' => $onTime,
                'submitted_late' => $late,
                'overdue_not_submitted' => $overdueNotSubmitted,
                'pending_upcoming' => $pendingUpcoming,
                'awaiting_qa_approval' => $awaitingQaApproval,
                'changes_requested' => $changesRequested,
                'approved_final' => $verified,
                'verified_count' => $verified,
                'total_corrections' => $totalCorrections,
                'notices_linked' => $noticesLinked,
                'on_time_rate_pct' => $totalEvaluated > 0 ? round(($onTime / $totalEvaluated) * 100, 1) : 0.0,
            ],
            'faculty_summary' => array_values($byFaculty),
            'tasks' => $serialized,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyReport(): array
    {
        $nowIst = Carbon::now(self::TZ);

        return [
            'date_from' => $nowIst->copy()->subDays(30)->toDateString(),
            'date_to' => $nowIst->copy()->addDays(14)->toDateString(),
            'summary' => [
                'total_assigned' => 0,
                'submitted_on_time' => 0,
                'submitted_late' => 0,
                'overdue_not_submitted' => 0,
                'pending_upcoming' => 0,
                'awaiting_qa_approval' => 0,
                'changes_requested' => 0,
                'approved_final' => 0,
                'verified_count' => 0,
                'total_corrections' => 0,
                'notices_linked' => 0,
                'on_time_rate_pct' => 0.0,
            ],
            'faculty_summary' => [],
            'tasks' => [],
        ];
    }

    /**
     * @param  list<array{field: string, old: string, new: string}>  $changes
     */
    public function notifyAcademicHeads(
        int $campusId,
        int $excludeUserId,
        string $scheduleDate,
        string $eventType,
        string $eventLabel,
        string $title,
        string $reason,
        array $changes,
        User $actor,
        string $targetUrl,
        bool $includeQaManagers = true,
    ): void {
        $recipients = User::query()
            ->where('is_active', true)
            ->where('id', '!=', $excludeUserId)
            ->where(function ($q) use ($includeQaManagers): void {
                $q->where('role', UserRole::ADMIN_HEAD->value)
                    ->orWhere('role', UserRole::ACADEMIC_HEAD->value)
                    ->orWhere('is_super_admin', true);
                if ($includeQaManagers) {
                    $q->orWhere('role', UserRole::QA_MANAGER->value);
                }
            })
            ->get()
            ->filter(function (User $u) use ($campusId): bool {
                return $campusId > 0
                    ? $u->hasWingAccess($campusId)
                    : $u->wingRestrictedCampusIds() === null;
            })
            ->unique('id');

        foreach ($recipients as $recipient) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $recipient,
                scheduleDate: $scheduleDate,
                eventType: $eventType,
                eventLabel: $eventLabel,
                title: $title,
                reason: $reason,
                changes: $changes,
                actor: $actor,
                targetUrl: $targetUrl,
            );
        }
    }

    /**
     * Notify Q & A Managers (wing-scoped or global) and Academic Heads when a paper is submitted/resubmitted or needs review.
     *
     * @param  list<array{field: string, old: string, new: string}>  $changes
     */
    public function notifyQaReviewers(
        int $campusId,
        int $excludeUserId,
        string $scheduleDate,
        string $eventType,
        string $eventLabel,
        string $title,
        string $reason,
        array $changes,
        User $actor,
    ): void {
        $recipients = User::query()
            ->where('is_active', true)
            ->where('id', '!=', $excludeUserId)
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value)
            ->where(function ($q): void {
                $q->whereIn('role', [
                    UserRole::ADMIN_HEAD->value,
                    UserRole::ACADEMIC_HEAD->value,
                    UserRole::QA_MANAGER->value,
                ])
                    ->orWhere('is_super_admin', true)
                    ->orWhere('permissions', 'like', '%qa_paper_manager%');
            })
            ->get()
            ->filter(function (User $u) use ($campusId): bool {
                $isQaOrHead = $u->isSuperAdmin()
                    || $u->role === UserRole::ADMIN_HEAD
                    || $u->role === UserRole::ACADEMIC_HEAD
                    || $u->role === UserRole::QA_MANAGER
                    || $u->hasPermission('qa_paper_manager');
                if (! $isQaOrHead) {
                    return false;
                }

                return $campusId > 0
                    ? $u->hasWingAccess($campusId)
                    : $u->wingRestrictedCampusIds() === null;
            })
            ->unique('id');

        foreach ($recipients as $recipient) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $recipient,
                scheduleDate: $scheduleDate,
                eventType: $eventType,
                eventLabel: $eventLabel,
                title: $title,
                reason: $reason,
                changes: $changes,
                actor: $actor,
                targetUrl: '/qa',
            );
        }
    }

    /**
     * Attach an issued TeacherNotice to a QuestionPaperTask (called when AH / Q & A Manager dispatches a paper notice).
     * Also links any matching unlinked PAPER_TASK_DELAY / PAPER_CORRECTION penalty entry (when the notice
     * did not create its own NOTICE_LINKED entry) so rejecting the notice clears the fault entry too.
     */
    public function linkNotice(QuestionPaperTask $task, TeacherNotice $notice, ?User $actor = null, ?string $targetScope = null): void
    {
        $updates = ['linked_notice_id' => $notice->id];
        if (self::hasQaColumns()) {
            $updates['qa_review_history_json'] = $this->appendHistory(
                $task,
                'NOTICE_LINKED',
                (string) ($task->qa_review_status ?: $task->status),
                $actor,
                'Linked official notice '.($notice->reference_no ?: "#{$notice->id}")." — {$notice->title}",
            );
        }
        $task->update($updates);

        if (
            ! Schema::hasTable('faculty_penalty_entries')
            || ! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')
        ) {
            return;
        }

        $hasOwnNoticeLinkedEntry = FacultyPenaltyEntry::query()
            ->where('teacher_notice_id', $notice->id)
            ->where('source', 'NOTICE_LINKED')
            ->whereIn('status', ['PENDING_APPROVAL', 'ACTIVE'])
            ->exists();
        if ($hasOwnNoticeLinkedEntry) {
            return;
        }

        $candidateIds = array_values(array_filter([
            $task->delay_penalty_entry_id,
            $task->correction_penalty_entry_id,
        ]));
        if ($candidateIds === []) {
            return;
        }

        $noticeRuleCode = strtoupper(trim((string) ($notice->fault_rule_code ?? '')));
        if ($noticeRuleCode === '' && $notice->penalty_rule_id !== null) {
            $noticeRuleCode = strtoupper(trim((string) (PenaltyRule::query()->whereKey($notice->penalty_rule_id)->value('code') ?? '')));
        }
        $isCorrectionNoticeRule = PenaltyRule::isPaperCorrectionTierCode($noticeRuleCode);
        $isDelayNoticeRule = in_array($noticeRuleCode, ['PAPER_DELAY', 'PAPER_DELAY_OVER_1D'], true);
        $normalizedScope = $targetScope !== null ? strtoupper(trim($targetScope)) : null;

        $entries = FacultyPenaltyEntry::query()
            ->whereIn('id', $candidateIds)
            ->whereNull('teacher_notice_id')
            ->whereIn('status', ['PENDING_APPROVAL', 'ACTIVE'])
            ->get();

        foreach ($entries as $entry) {
            $exactRuleMatch = $notice->penalty_rule_id !== null
                && (int) $entry->penalty_rule_id === (int) $notice->penalty_rule_id;
            $familyMatch = ($entry->source === 'PAPER_CORRECTION' && $isCorrectionNoticeRule)
                || ($entry->source === 'PAPER_TASK_DELAY' && $isDelayNoticeRule);
            $scopeMatch = ($normalizedScope === 'CORRECTION' && $entry->source === 'PAPER_CORRECTION')
                || ($normalizedScope === 'DELAY' && $entry->source === 'PAPER_TASK_DELAY');

            if ($exactRuleMatch || $familyMatch || $scopeMatch) {
                $entry->update(['teacher_notice_id' => $notice->id]);
            }
        }
    }
}
