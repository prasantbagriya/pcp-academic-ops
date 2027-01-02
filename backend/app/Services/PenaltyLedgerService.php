<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyPenaltyEntry;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\MonitoringLog;
use App\Models\OperationalPolicy;
use App\Models\PenaltyRule;
use App\Models\TeacherNotice;
use App\Models\User;
use App\Support\DateFilter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PenaltyLedgerService
{
    public function __construct(
        private readonly DualNotificationService $notificationService,
    ) {}

    /**
     * Automatically create or update negative-only late-arrival fault points from verified monitoring logs.
     * Reverses active automated penalty when attendance is corrected on time or objection approved.
     */
    public function syncAutoLatePenalty(FacultyDprTask $task, MonitoringLog $log, int $lateMins, User $actor): ?FacultyPenaltyEntry
    {
        if (! Schema::hasTable('penalty_rules') || ! Schema::hasTable('faculty_penalty_entries')) {
            return null;
        }

        PenaltyRule::ensureDefaults();
        $facultyId = (int) ($log->substitute_faculty_id ?? $task->substitute_faculty_id ?? $task->faculty_id ?? 0);
        if ($facultyId <= 0) {
            return null;
        }

        $createdNewEntry = null;
        $entry = Cache::lock("penalty_auto_late_{$task->id}", 5)->block(3, function () use ($task, $lateMins, $actor, $facultyId, &$createdNewEntry): ?FacultyPenaltyEntry {
            return DB::transaction(function () use ($task, $lateMins, $actor, $facultyId, &$createdNewEntry): ?FacultyPenaltyEntry {
                $activeExisting = FacultyPenaltyEntry::query()
                    ->where('dpr_task_id', $task->id)
                    ->where('source', 'AUTO_LATE')
                    ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
                    ->lockForUpdate()
                    ->first();

                $entryDate = $task->schedule_date->toDateString();
                $billingMonth = substr($entryDate, 0, 7);
                if ($this->waiveLockReasonForMonth($facultyId, $billingMonth) !== null) {
                    return $activeExisting;
                }

                $rule = PenaltyRule::resolveAutoLateRuleForMinutes($lateMins, $entryDate);
                if ($rule === null) {
                    if ($activeExisting !== null) {
                        $waiveReason = 'Auto-reversed after on-time verification, approved resolution, or updated late-minute range.';
                        $oldVals = $activeExisting->toArray();
                        $activeExisting->update([
                            'status' => 'WAIVED',
                            'waived_reason' => $waiveReason,
                            'waived_by_user_id' => $actor->id,
                            'waived_at' => now(),
                        ]);
                        AuditTrail::query()->create([
                            'actor_user_id' => $actor->id,
                            'entity_type' => 'FacultyPenaltyEntry',
                            'entity_id' => $activeExisting->id,
                            'action' => 'AUTO_WAIVE_LATE_PENALTY',
                            'old_values' => $oldVals,
                            'new_values' => $activeExisting->fresh()?->toArray(),
                            'reason' => $waiveReason,
                            'created_at' => now(),
                        ]);
                        $this->withdrawLinkedNoticeForClearedEntry(
                            $activeExisting,
                            $waiveReason,
                            $actor,
                            'AUTO_WITHDRAW_NOTICE_ON_RESOLUTION',
                        );
                        $this->refreshDraftMonthlyLedgerForFaculty($facultyId, $billingMonth);
                    }

                    return null;
                }

                $slotLabel = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
                $reason = "Auto penalty: late by {$lateMins}m on {$slotLabel} ({$rule->name}).";

                if ($activeExisting !== null) {
                    $oldVals = $activeExisting->toArray();
                    $activeExisting->update([
                        'penalty_rule_id' => $rule->id,
                        'rule_code' => $rule->code,
                        'rule_name' => $rule->name,
                        'points' => $rule->default_points,
                        'quantity' => 1,
                        'total_points' => $rule->default_points,
                        'reason' => $reason,
                    ]);
                    AuditTrail::query()->create([
                        'actor_user_id' => $actor->id,
                        'entity_type' => 'FacultyPenaltyEntry',
                        'entity_id' => $activeExisting->id,
                        'action' => 'AUTO_UPDATE_LATE_PENALTY',
                        'old_values' => $oldVals,
                        'new_values' => $activeExisting->fresh()?->toArray(),
                        'reason' => $reason,
                        'created_at' => now(),
                    ]);
                    $this->refreshDraftMonthlyLedgerForFaculty($facultyId, $billingMonth);

                    return $activeExisting;
                }

                $createdNewEntry = FacultyPenaltyEntry::query()->create([
                    'faculty_id' => $facultyId,
                    'campus_id' => $task->campus_id,
                    'penalty_rule_id' => $rule->id,
                    'dpr_task_id' => $task->id,
                    'entry_date' => $entryDate,
                    'billing_month' => $billingMonth,
                    'rule_code' => $rule->code,
                    'rule_name' => $rule->name,
                    'points' => $rule->default_points,
                    'quantity' => 1,
                    'total_points' => $rule->default_points,
                    'source' => 'AUTO_LATE',
                    'status' => 'PENDING_APPROVAL',
                    'reason' => $reason,
                    'recorded_by_user_id' => $actor->id,
                ]);

                return $createdNewEntry;
            });
        });

        if ($createdNewEntry !== null) {
            $penalizedFaculty = Faculty::query()->find($facultyId);
            $taskCampusId = $task->campus_id;
            $ahUsers = User::query()
                ->where('is_active', true)
                ->where(function ($q) use ($taskCampusId): void {
                    $q->where('role', UserRole::ADMIN_HEAD->value)
                        ->orWhere('is_super_admin', true)
                        ->orWhere(function ($aq) use ($taskCampusId): void {
                            $aq->where('role', UserRole::ACADEMIC_HEAD->value)
                                ->when($taskCampusId !== null, fn ($cq) => $cq->where(fn ($w) => $w->whereNull('campus_id')->orWhere('campus_id', $taskCampusId)));
                        });
                })
                ->where('id', '!=', $actor->id)
                ->get();
            $facLabel = $penalizedFaculty?->faculty_code ?: "Faculty #{$facultyId}";
            $entryDate = $task->schedule_date->toDateString();
            foreach ($ahUsers as $ahUser) {
                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $ahUser,
                    scheduleDate: $entryDate,
                    eventType: 'PENALTY_PENDING_APPROVAL',
                    eventLabel: 'Auto-Late Penalty Review',
                    title: "Auto-Late Pending: {$facLabel} (+{$lateMins}m)",
                    reason: $createdNewEntry->reason,
                    changes: [
                        ['field' => 'Date', 'old' => '—', 'new' => $entryDate],
                        ['field' => 'Rule', 'old' => '—', 'new' => "{$createdNewEntry->rule_code} (+{$createdNewEntry->total_points} pt)"],
                        ['field' => 'Delay', 'old' => '0m', 'new' => "+{$lateMins}m"],
                    ],
                    actor: $actor,
                    targetUrl: '/governance',
                );
            }
        }

        return $entry;
    }

    /**
     * Record a manual negative fault entry (Academic Head / Super Admin auto-approves as ACTIVE;
     * Scheduler / DPR Manager submissions enter PENDING_APPROVAL for Academic Head review).
     */
    public function recordManualFault(
        Faculty $faculty,
        ?PenaltyRule $rule,
        int $quantity,
        string $entryDate,
        ?string $reason,
        User $actor,
        ?int $pointsOverride = null,
        ?string $customRuleName = null,
        ?string $sourceOverride = null,
    ): FacultyPenaltyEntry {
        $qty = max(1, min(100, $quantity));
        $unitPts = $pointsOverride !== null
            ? max(1, min(50, $pointsOverride))
            : (int) ($rule?->default_points ?? 2);
        $total = $unitPts * $qty;
        $billingMonth = substr($entryDate, 0, 7);
        $isDirectAh = self::canManagePenalties($actor);
        $status = $isDirectAh ? 'ACTIVE' : 'PENDING_APPROVAL';
        $source = $sourceOverride ?: ($isDirectAh ? 'MANUAL_AH' : 'SCHEDULER_DPR');
        $ruleCode = $rule?->code ?: 'CUSTOM';
        $ruleName = $rule?->name ?: (trim((string) $customRuleName) !== '' ? trim((string) $customRuleName) : 'Custom Discipline Fault');
        $hasApprovalCols = Schema::hasColumn('faculty_penalty_entries', 'approved_by_user_id');

        $attrs = [
            'faculty_id' => $faculty->id,
            'campus_id' => $faculty->home_campus_id,
            'penalty_rule_id' => $rule?->id,
            'entry_date' => $entryDate,
            'billing_month' => $billingMonth,
            'rule_code' => $ruleCode,
            'rule_name' => $ruleName,
            'points' => $unitPts,
            'quantity' => $qty,
            'total_points' => $total,
            'source' => $source,
            'status' => $status,
            'reason' => $reason ? trim($reason) : $ruleName,
            'recorded_by_user_id' => $actor->id,
        ];
        if ($hasApprovalCols && $isDirectAh) {
            $attrs['approved_by_user_id'] = $actor->id;
            $attrs['approved_at'] = now();
        }
        $entry = FacultyPenaltyEntry::query()->create($attrs);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => $isDirectAh ? 'RECORD_PENALTY_FAULT' : 'SUBMIT_PENALTY_FOR_APPROVAL',
            'new_values' => $entry->toArray(),
            'reason' => $entry->reason,
            'created_at' => now(),
        ]);

        if ($isDirectAh) {
            $this->refreshDraftMonthlyLedgerForFaculty($faculty->id, $billingMonth);
            $this->notificationService->notifyChange(
                faculty: $faculty,
                targetUser: $faculty->user,
                scheduleDate: $entryDate,
                eventType: 'PENALTY_POINT_ADDED',
                eventLabel: 'Fault Credit Point',
                title: "Penalty Ledger: +{$total} fault pt(s) — {$ruleName}",
                reason: $entry->reason ?? $ruleName,
                changes: [
                    ['field' => 'Rule', 'old' => '—', 'new' => $ruleName],
                    ['field' => 'Points', 'old' => '0', 'new' => "+{$total} ({$qty} × {$unitPts})"],
                ],
                actor: $actor,
                targetUrl: '/teacher',
            );
        } else {
            // Notify Academic Heads / Super Admins for approval; teacher is NOT alerted until approved.
            $ahUsers = User::query()
                ->where('is_active', true)
                ->where(function ($q): void {
                    $q->where('role', UserRole::ADMIN_HEAD->value)->orWhere('is_super_admin', true);
                })
                ->get();
            foreach ($ahUsers as $ah) {
                $this->notificationService->notifyChange(
                    faculty: $faculty,
                    targetUser: $ah,
                    scheduleDate: $entryDate,
                    eventType: 'PENALTY_PENDING_APPROVAL',
                    eventLabel: 'Fault Point Pending Approval',
                    title: "Approval Needed: +{$total} pt for {$faculty->faculty_code} — {$ruleName}",
                    reason: "Submitted by {$actor->name}: ".($entry->reason ?? $ruleName),
                    changes: [
                        ['field' => 'Faculty', 'old' => '—', 'new' => "{$faculty->faculty_code} · {$faculty->name}"],
                        ['field' => 'Points', 'old' => 'PENDING', 'new' => "+{$total} ({$qty} × {$unitPts})"],
                    ],
                    actor: $actor,
                    targetUrl: '/governance',
                );
            }
        }

        return $entry;
    }

    public function approveEntry(FacultyPenaltyEntry $entry, User $actor, ?string $note = null): FacultyPenaltyEntry
    {
        $entry->loadMissing(['faculty.user.pushSubscriptions', 'recordedBy']);
        $old = $entry->toArray();
        $hasApprovalCols = Schema::hasColumn('faculty_penalty_entries', 'approved_by_user_id');

        $update = ['status' => 'ACTIVE'];
        if ($hasApprovalCols) {
            $update['approved_by_user_id'] = $actor->id;
            $update['approved_at'] = now();
            $update['approval_note'] = $note !== null && trim($note) !== '' ? trim($note) : null;
        }
        $entry->update($update);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'APPROVE_PENALTY_FAULT',
            'old_values' => $old,
            'new_values' => $entry->fresh()->toArray(),
            'reason' => $note ?: 'Approved by Academic Head',
            'created_at' => now(),
        ]);

        $this->refreshDraftMonthlyLedgerForFaculty((int) $entry->faculty_id, (string) $entry->billing_month);

        if ($entry->faculty !== null) {
            $this->notificationService->notifyChange(
                faculty: $entry->faculty,
                targetUser: $entry->faculty->user,
                scheduleDate: $entry->entry_date->toDateString(),
                eventType: 'PENALTY_POINT_ADDED',
                eventLabel: 'Approved Fault Point',
                title: "Penalty Ledger: +{$entry->total_points} fault pt(s) — {$entry->rule_name}",
                reason: $entry->reason ?? $entry->rule_name,
                changes: [
                    ['field' => 'Status', 'old' => 'PENDING_APPROVAL', 'new' => 'APPROVED / ACTIVE'],
                    ['field' => 'Points', 'old' => '0', 'new' => "+{$entry->total_points} ({$entry->quantity} × {$entry->points})"],
                ],
                actor: $actor,
                targetUrl: '/teacher',
            );
        }

        return $entry->fresh();
    }

    /**
     * Issue and link a formal PCP Notice PDF for an existing Fault / Auto-Late entry WITHOUT creating duplicate points.
     */
    public function issueLinkedNoticeForEntry(
        FacultyPenaltyEntry $entry,
        User $actor,
        bool $sendEmail = true,
        bool $sendPush = true,
    ): TeacherNotice {
        $entry->loadMissing(['faculty.homeCampus', 'dprTask.monitoringLog', 'rule']);
        $faculty = $entry->faculty;
        if ($faculty === null) {
            throw new \RuntimeException('Faculty profile not found for this fault entry.');
        }

        $noticeTplService = app(NoticeTemplateService::class);
        $noticeTplService->ensureSystemTemplates();

        $template = null;
        if ($entry->penalty_rule_id !== null && Schema::hasColumn('notice_templates', 'penalty_rule_id')) {
            $template = \App\Models\NoticeTemplate::query()
                ->where('penalty_rule_id', $entry->penalty_rule_id)
                ->where('is_active', true)
                ->orderByDesc('is_system')
                ->orderBy('id')
                ->first();
        }
        if ($template === null) {
            $ruleCodeUpper = strtoupper(trim((string) $entry->rule_code));
            $fallbackSlug = match (true) {
                in_array($ruleCodeUpper, ['LATE_5M', 'LATE_10M', 'LATE_20M'], true) => 'pcp-late-entry-class',
                PenaltyRule::isPaperCorrectionTierCode($ruleCodeUpper) => 'pcp-question-paper-correction',
                default => null,
            };
            if ($fallbackSlug !== null) {
                $template = \App\Models\NoticeTemplate::query()
                    ->where('slug', $fallbackSlug)
                    ->where('is_active', true)
                    ->first();
            }
        }

        $task = $entry->dprTask;
        $ctxOverrides = [];
        if ($task !== null) {
            if ($task->batch_display) {
                $ctxOverrides['batch_name'] = (string) $task->batch_display;
            }
            $s12 = Carbon::createFromFormat('H:i:s', substr((string) $task->start_time, 0, 8))->format('g:i A');
            $e12 = Carbon::createFromFormat('H:i:s', substr((string) $task->end_time, 0, 8))->format('g:i A');
            $ctxOverrides['start_time_12h'] = $s12;
            $ctxOverrides['end_time_12h'] = $e12;
            $ctxOverrides['slot_window'] = "{$s12} - {$e12}";
        }
        if (preg_match('/late by\s+(\d+)\s*m/i', (string) ($entry->reason ?? ''), $matches) === 1) {
            $ctxOverrides['late_minutes'] = $matches[1];
        }

        $noticeDate = $entry->entry_date?->toDateString() ?? now('Asia/Kolkata')->toDateString();
        $todayIst = now('Asia/Kolkata')->toDateString();
        if ($noticeDate > $todayIst) {
            $noticeDate = $todayIst;
        }
        $category = $template?->category ?: 'COMPLIANCE_WARNING';
        $severity = $template?->severity ?: 'WARNING';
        $title = $template?->default_subject ?: "Official Notice: {$entry->rule_name}";
        $bodyHtml = $template?->body_html
            ?: '<p>This is to bring to your attention the following disciplinary / compliance observation recorded on {{notice_date_slash}}:</p><p><strong>'.e($entry->rule_name).'</strong></p><p>'.e((string) ($entry->reason ?: $entry->rule_name)).'</p><p>You are requested to adhere strictly to institutional guidelines going forward. Thank you for your cooperation.</p>';
        $salutation = $template?->default_salutation ?: 'Dear {{faculty_name}},';
        $actionRequired = $template?->default_action_note ?: 'Please acknowledge this notice or submit a formal objection within the reply timeline.';

        $noticeDispatch = app(TeacherNoticeDispatchService::class);
        $notice = $noticeDispatch->issueNotice(
            faculty: $faculty,
            issuer: $actor,
            noticeDate: $noticeDate,
            category: $category,
            severity: $severity,
            title: $title,
            message: (string) ($entry->reason ?: $entry->rule_name),
            templateId: $template?->id,
            referenceNo: null, // Strictly system-generated
            customTypeLabel: $template?->custom_type_label ?: 'Linked Notice',
            salutation: $salutation,
            bodyHtml: $bodyHtml,
            structuredTable: $template?->structured_table_json,
            actionRequired: $actionRequired,
            replyDueDate: null,
            ccLine: $template?->default_cc ?: 'Academic Head / HOD',
            signatoryLine: $template?->default_signatory ?: '{{ah_name}}',
            signatoryDesignation: $template?->default_designation ?: 'Academic Head ({{campus_code}}) Campus',
            contactLine: $template?->default_contact_line ?: '{{wing_website}} · {{wing_email}}',
            sendEmail: $sendEmail,
            sendPush: $sendPush,
            includeDailyReportPdf: false,
            contextOverrides: $ctxOverrides,
            campusId: $entry->campus_id ?? $faculty->home_campus_id,
            applyFaultPoints: false, // Existing entry is linked directly — ZERO duplicate points!
        );

        // Stamp the linked fault summary snapshot onto the notice and bind the existing entry -> notice.
        if (Schema::hasColumn('teacher_notices', 'fault_total_points')) {
            $notice->update([
                'penalty_rule_id' => $entry->penalty_rule_id,
                'fault_rule_code' => $entry->rule_code,
                'fault_rule_name' => $entry->rule_name,
                'fault_points_per_unit' => max(1, (int) $entry->points),
                'fault_quantity' => max(1, (int) $entry->quantity),
                'fault_total_points' => max(1, (int) $entry->total_points),
            ]);
        }

        if (Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')) {
            $entry->update(['teacher_notice_id' => $notice->id]);
        }

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'ISSUE_LINKED_NOTICE_FOR_PENALTY',
            'new_values' => [
                'teacher_notice_id' => $notice->id,
                'reference_no' => $notice->reference_no,
                'total_points' => $entry->total_points,
            ],
            'reason' => "Generated formal notice {$notice->reference_no} for existing fault entry #{$entry->id} (zero duplicate points).",
            'created_at' => now(),
        ]);

        return $notice->fresh(['campus.academicHeadUser', 'faculty.homeCampus.academicHeadUser', 'issuer', 'template', 'penaltyEntries:id,teacher_notice_id,status,total_points']);
    }

    /**
     * Create a linked Fault Point Ledger entry when a Notice with an attached Fault Rule is dispatched.
     * Starts as PENDING_APPROVAL while the notice reply/objection timeline is open or when issued by non-AH staff.
     */
    public function createFromNotice(TeacherNotice $notice, User $issuer): ?FacultyPenaltyEntry
    {
        if (
            ! Schema::hasTable('faculty_penalty_entries')
            || ! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')
        ) {
            return null;
        }

        $totalPoints = (int) ($notice->fault_total_points ?? 0);
        if ($totalPoints <= 0) {
            return null;
        }

        $existing = FacultyPenaltyEntry::query()
            ->where('teacher_notice_id', $notice->id)
            ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
            ->lockForUpdate()
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $notice->loadMissing(['faculty']);
        $todayIst = now('Asia/Kolkata')->toDateString();
        $entryDate = $notice->notice_date?->toDateString() ?? $todayIst;
        $billingMonth = substr($entryDate, 0, 7);
        $timeline = $notice->timelineSummary($todayIst);

        $isAhIssuer = self::canManagePenalties($issuer);
        $startsActive = $isAhIssuer
            && ! $timeline['is_reply_window_open']
            && in_array($timeline['final_validity_status'], ['APPROVED_BY_AH', 'APPROVED_NO_OBJECTION', 'APPROVED_ACKNOWLEDGED'], true);

        $unitPts = max(1, (int) ($notice->fault_points_per_unit ?? $totalPoints));
        $qty = max(1, (int) ($notice->fault_quantity ?? 1));
        $ruleCode = trim((string) ($notice->fault_rule_code ?? '')) ?: 'NOTICE_CUSTOM';
        $ruleName = trim((string) ($notice->fault_rule_name ?? '')) ?: $notice->title;
        $reasonText = trim(($notice->reference_no ? "{$notice->reference_no} — " : '').$notice->title);

        $hasApprovalCols = Schema::hasColumn('faculty_penalty_entries', 'approved_by_user_id');
        $attrs = [
            'faculty_id' => $notice->faculty_id,
            'campus_id' => $notice->campus_id ?? $notice->faculty?->home_campus_id,
            'penalty_rule_id' => $notice->penalty_rule_id,
            'teacher_notice_id' => $notice->id,
            'entry_date' => $entryDate,
            'billing_month' => $billingMonth,
            'rule_code' => $ruleCode,
            'rule_name' => $ruleName,
            'points' => $unitPts,
            'quantity' => $qty,
            'total_points' => $totalPoints,
            'source' => 'NOTICE_LINKED',
            'status' => $startsActive ? 'ACTIVE' : 'PENDING_APPROVAL',
            'reason' => $reasonText,
            'recorded_by_user_id' => $issuer->id,
        ];
        if ($hasApprovalCols && $startsActive) {
            $attrs['approved_by_user_id'] = $issuer->id;
            $attrs['approved_at'] = now();
            $attrs['approval_note'] = 'Auto-activated upon notice dispatch (reply window closed without objection).';
        }

        $entry = FacultyPenaltyEntry::query()->create($attrs);

        AuditTrail::query()->create([
            'actor_user_id' => $issuer->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => $startsActive ? 'RECORD_NOTICE_LINKED_PENALTY' : 'QUEUE_NOTICE_LINKED_PENALTY',
            'new_values' => $entry->toArray(),
            'reason' => $reasonText,
            'created_at' => now(),
        ]);

        $isTieredPaper = PenaltyRule::isPaperCorrectionTierCode($ruleCode);
        $changesText = $isTieredPaper
            ? "+{$totalPoints} ({$qty} correction(s) · PDF tier)"
            : "+{$totalPoints} ({$qty} × {$unitPts})";

        if (! $startsActive && ! $isAhIssuer) {
            $ahUsers = User::query()
                ->where('is_active', true)
                ->where(function ($q): void {
                    $q->where('role', UserRole::ADMIN_HEAD->value)->orWhere('is_super_admin', true);
                })
                ->get();
            foreach ($ahUsers as $ah) {
                $this->notificationService->notifyChange(
                    faculty: $notice->faculty,
                    targetUser: $ah,
                    scheduleDate: $entryDate,
                    eventType: 'PENALTY_PENDING_APPROVAL',
                    eventLabel: 'Notice Fault Point Pending Approval',
                    title: "Approval Needed: +{$totalPoints} pt via {$notice->reference_no} — {$ruleName}",
                    reason: "Issued by {$issuer->name}: {$reasonText}",
                    changes: [
                        ['field' => 'Notice Ref', 'old' => '—', 'new' => $notice->reference_no ?: "#{$notice->id}"],
                        ['field' => 'Points', 'old' => 'PENDING', 'new' => $changesText],
                    ],
                    actor: $issuer,
                    targetUrl: '/governance',
                );
            }
        }

        return $entry;
    }

    /**
     * Keep linked Fault Point Ledger entries aligned whenever a Notice is acknowledged, objected, approved, or rejected.
     */
    public function syncNoticeOutcomeToPenalty(TeacherNotice $notice, User $actor, ?string $note = null): void
    {
        if (
            ! Schema::hasTable('faculty_penalty_entries')
            || ! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')
        ) {
            return;
        }

        $entries = FacultyPenaltyEntry::query()
            ->where('teacher_notice_id', $notice->id)
            ->whereIn('status', ['PENDING_APPROVAL', 'ACTIVE'])
            ->get();
        if ($entries->isEmpty()) {
            return;
        }

        $notice->loadMissing('issuer');
        $timeline = $notice->timelineSummary(now('Asia/Kolkata')->toDateString());
        $validity = $timeline['final_validity_status'];

        if ($validity === 'REJECTED_REMOVED') {
            $reason = $note !== null && trim($note) !== ''
                ? trim($note)
                : 'Linked notice rejected & removed by Academic Head.';
            foreach ($entries as $entry) {
                $this->rejectEntry($entry, $reason, $actor);
            }

            return;
        }

        $shouldActivate = $validity === 'APPROVED_BY_AH'
            || (in_array($validity, ['APPROVED_NO_OBJECTION', 'APPROVED_ACKNOWLEDGED'], true)
                && $notice->issuer !== null
                && self::canManagePenalties($notice->issuer));

        if (! $shouldActivate) {
            return;
        }

        $approver = $validity === 'APPROVED_BY_AH' ? $actor : ($notice->issuer ?? $actor);
        $approvalNote = $note !== null && trim($note) !== ''
            ? trim($note)
            : match ($validity) {
                'APPROVED_ACKNOWLEDGED' => 'Activated on teacher acknowledgment of Academic Head notice.',
                'APPROVED_NO_OBJECTION' => 'Auto-activated after reply timeline ended with no objection.',
                default => 'Approved by Academic Head.',
            };

        foreach ($entries as $entry) {
            if ($entry->status === 'PENDING_APPROVAL') {
                $this->approveEntry($entry, $approver, $approvalNote);
            }
        }
    }

    /**
     * Transition any pending notice-linked fault points whose reply timeline has closed without objection (or AH approved).
     *
     * @param  int|list<int>|null  $campusId
     */
    public function activateExpiredNoticeLinkedEntries(?int $facultyId = null, int|array|null $campusId = null): void
    {
        if (
            ! Schema::hasTable('faculty_penalty_entries')
            || ! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')
        ) {
            return;
        }

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $pending = FacultyPenaltyEntry::query()
            ->with(['notice.issuer', 'faculty.user.pushSubscriptions'])
            ->where('status', 'PENDING_APPROVAL')
            ->whereNotNull('teacher_notice_id')
            ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusIds !== null, fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->get();

        if ($pending->isEmpty()) {
            return;
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        foreach ($pending as $entry) {
            $notice = $entry->notice;
            if ($notice === null) {
                continue;
            }
            $timeline = $notice->timelineSummary($todayIst);
            $validity = $timeline['final_validity_status'];

            if ($validity === 'REJECTED_REMOVED') {
                $actor = $notice->ahReviewer ?? $notice->issuer;
                if ($actor !== null) {
                    $this->rejectEntry($entry, $notice->ah_review_note ?: 'Linked notice rejected & removed.', $actor);
                }
                continue;
            }

            if (
                in_array($validity, ['APPROVED_NO_OBJECTION', 'APPROVED_ACKNOWLEDGED'], true)
                && $notice->issuer !== null
                && self::canManagePenalties($notice->issuer)
            ) {
                $note = $validity === 'APPROVED_ACKNOWLEDGED'
                    ? 'Activated on teacher acknowledgment of Academic Head notice.'
                    : 'Auto-activated after reply timeline ended with no objection.';
                $this->approveEntry($entry, $notice->issuer, $note);
            }
        }
    }

    public function rejectEntry(FacultyPenaltyEntry $entry, string $reason, User $actor): FacultyPenaltyEntry
    {
        $cleanReason = trim($reason);
        $old = $entry->toArray();
        $entry->update([
            'status' => 'REJECTED',
            'waived_reason' => $cleanReason,
            'waived_by_user_id' => $actor->id,
            'waived_at' => now(),
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'REJECT_PENALTY_FAULT',
            'old_values' => $old,
            'new_values' => $entry->fresh()->toArray(),
            'reason' => $cleanReason,
            'created_at' => now(),
        ]);

        $this->withdrawLinkedNoticeForClearedEntry(
            $entry,
            $cleanReason,
            $actor,
            'AUTO_WITHDRAW_NOTICE_ON_FAULT_REJECT',
        );
        $this->refreshDraftMonthlyLedgerForFaculty((int) $entry->faculty_id, (string) $entry->billing_month);

        return $entry->fresh();
    }

    public function waiveLockReasonForMonth(int $facultyId, string $billingMonth, ?string $knownCaStatus = null): ?string
    {
        if (! Schema::hasTable('faculty_penalty_monthly_ledgers') || ! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status')) {
            return null;
        }

        $status = $knownCaStatus;
        if ($status === null) {
            $status = FacultyPenaltyMonthlyLedger::query()
                ->where('faculty_id', $facultyId)
                ->where('billing_month', $billingMonth)
                ->value('ca_status');
        }

        $normalized = strtoupper(trim((string) ($status ?? '')));
        if ($normalized === 'APPROVED') {
            return "Month {$billingMonth} is approved by CA. Waive is locked.";
        }
        if ($normalized === 'SENT_TO_CA') {
            return "Month {$billingMonth} is already sent to CA. Ask CA to return it before waiving.";
        }

        return null;
    }

    public function waiveEntry(FacultyPenaltyEntry $entry, string $reason, User $actor): FacultyPenaltyEntry
    {
        $cleanReason = trim($reason);
        $old = $entry->toArray();
        $entry->update([
            'status' => 'WAIVED',
            'waived_reason' => $cleanReason,
            'waived_by_user_id' => $actor->id,
            'waived_at' => now(),
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'WAIVE_PENALTY_FAULT',
            'old_values' => $old,
            'new_values' => $entry->fresh()->toArray(),
            'reason' => $cleanReason,
            'created_at' => now(),
        ]);

        $this->refreshDraftMonthlyLedgerForFaculty((int) $entry->faculty_id, (string) $entry->billing_month);

        return $entry->fresh();
    }

    /**
     * Safely withdraw (mark NOTICE_REJECTED, preserving history) a linked TeacherNotice once its fault entry
     * is waived, rejected, or auto-reversed — only if no other active/pending fault entry shares that notice.
     */
    public function withdrawLinkedNoticeForClearedEntry(
        FacultyPenaltyEntry $entry,
        string $reason,
        User $actor,
        string $auditAction,
    ): bool {
        if (
            ! Schema::hasTable('teacher_notices')
            || ! Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id')
            || $entry->teacher_notice_id === null
        ) {
            return false;
        }

        $noticeId = (int) $entry->teacher_notice_id;
        $hasOtherOpenEntries = FacultyPenaltyEntry::query()
            ->where('teacher_notice_id', $noticeId)
            ->where('id', '!=', $entry->id)
            ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
            ->exists();
        if ($hasOtherOpenEntries) {
            return false;
        }

        $linkedNotice = TeacherNotice::query()->whereKey($noticeId)->lockForUpdate()->first();
        if (
            $linkedNotice === null
            || in_array(strtoupper((string) $linkedNotice->reply_status), ['NOTICE_REJECTED', 'OBJECTION_APPROVED'], true)
        ) {
            return false;
        }

        $oldValues = [
            'reply_status' => $linkedNotice->reply_status,
            'ah_review_note' => $linkedNotice->ah_review_note,
        ];
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Linked fault cleared after review.';

        $linkedNotice->update([
            'reply_status' => 'NOTICE_REJECTED',
            'ah_reviewed_by_user_id' => $actor->id,
            'ah_review_note' => $cleanReason,
            'ah_reviewed_at' => now(),
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'TeacherNotice',
            'entity_id' => $linkedNotice->id,
            'action' => $auditAction,
            'old_values' => $oldValues,
            'new_values' => [
                'reply_status' => 'NOTICE_REJECTED',
                'ah_review_note' => $cleanReason,
                'cleared_penalty_entry_id' => $entry->id,
            ],
            'reason' => $cleanReason,
            'created_at' => now(),
        ]);

        return true;
    }

    /**
     * Compute monthly negative-point carry-forward statements across faculty (e.g., 17 pts / 9 = 0.5 CL deducted, 8 carry).
     *
     * @return list<array<string, mixed>>
     */
    public function generateMonthlyLedgers(
        string $billingMonth,
        User $actor,
        int|array|null $campusId = null,
        bool $dispatchNotices = false,
        bool $preserveApproved = true,
    ): array {
        $this->activateExpiredNoticeLinkedEntries(null, $campusId);
        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIdsFilter === []) {
            $campusIdsFilter = [-1];
        }
        $policy = OperationalPolicy::forBillingMonth($billingMonth);
        $clDeductionEnabled = Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
            ? (bool) ($policy->cl_deduction_enabled ?? true)
            : true;
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));
        $clStep = max(0.25, (float) ($policy->penalty_cl_step ?? 0.50));
        $carryEnabled = $clDeductionEnabled && (bool) ($policy->penalty_carry_forward_enabled ?? true);
        $hasCaCols = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')
            ->subMonth()
            ->format('Y-m');

        $faculties = Faculty::query()
            ->excludeAdminAccounts()
            ->with(['user', 'homeCampus'])
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereIn('home_campus_id', $campusIdsFilter))
            ->orderBy('faculty_code')
            ->get();

        if ($faculties->isEmpty()) {
            return [];
        }

        $facultyIds = $faculties->pluck('id')->all();
        $results = [];
        $hasLedgerRuleCols = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_step')
            && Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_deduction_enabled')
            && Schema::hasColumn('faculty_penalty_monthly_ledgers', 'carry_forward_enabled');
        DB::transaction(function () use ($faculties, $facultyIds, $billingMonth, $prevMonth, $clDeductionEnabled, $threshold, $clStep, $carryEnabled, $hasCaCols, $hasLedgerRuleCols, $preserveApproved, $actor, $dispatchNotices, &$results): void {
            $existingByFaculty = FacultyPenaltyMonthlyLedger::query()
                ->whereIn('faculty_id', $facultyIds)
                ->where('billing_month', $billingMonth)
                ->lockForUpdate()
                ->get()
                ->keyBy('faculty_id');

            $openingCarryByFaculty = $carryEnabled
                ? FacultyPenaltyMonthlyLedger::query()
                    ->whereIn('faculty_id', $facultyIds)
                    ->where('billing_month', $prevMonth)
                    ->pluck('closing_carry_forward_points', 'faculty_id')
                    ->all()
                : [];

            $monthPointsByFaculty = FacultyPenaltyEntry::query()
                ->whereIn('faculty_id', $facultyIds)
                ->where('billing_month', $billingMonth)
                ->where('status', 'ACTIVE')
                ->selectRaw('faculty_id, COALESCE(SUM(total_points), 0) AS total_pts')
                ->groupBy('faculty_id')
                ->pluck('total_pts', 'faculty_id')
                ->all();

            foreach ($faculties as $faculty) {
                $existing = $existingByFaculty->get($faculty->id);

                if ($preserveApproved && $existing !== null && $hasCaCols && in_array($existing->ca_status ?? 'DRAFT', ['SENT_TO_CA', 'APPROVED'], true)) {
                    $results[] = array_merge($existing->toArray(), [
                        'faculty_code' => $faculty->faculty_code,
                        'faculty_name' => $faculty->name,
                        'campus_code' => $faculty->homeCampus?->code,
                    ]);
                    continue;
                }

                $openingCarry = $carryEnabled
                    ? (int) ($openingCarryByFaculty[$faculty->id] ?? 0)
                    : 0;

                $monthPoints = (int) ($monthPointsByFaculty[$faculty->id] ?? 0);

                if ($openingCarry === 0 && $monthPoints === 0 && $existing === null) {
                    continue;
                }

                $gross = $openingCarry + $monthPoints;
                $halfClUnits = $clDeductionEnabled ? intdiv($gross, $threshold) : 0;
                $clDeducted = $clDeductionEnabled ? round($halfClUnits * $clStep, 2) : 0.0;
                $closingCarry = $carryEnabled ? ($gross % $threshold) : 0;

                $payload = [
                    'opening_carry_forward_points' => $openingCarry,
                    'month_fault_points' => $monthPoints,
                    'gross_points' => $gross,
                    'points_per_half_cl' => $threshold,
                    'half_cl_units' => $halfClUnits,
                    'cl_deducted' => $clDeducted,
                    'closing_carry_forward_points' => $closingCarry,
                    'cc_accounts' => true,
                    'generated_by_user_id' => $actor->id,
                ];
                if ($hasLedgerRuleCols) {
                    $payload['cl_deduction_enabled'] = $clDeductionEnabled;
                    $payload['cl_step'] = $clStep;
                    $payload['carry_forward_enabled'] = $carryEnabled;
                }
                if ($hasCaCols && $existing === null) {
                    $payload['ca_status'] = 'DRAFT';
                }

                if ($existing !== null) {
                    $existing->update($payload);
                    $ledger = $existing;
                } else {
                    $ledger = FacultyPenaltyMonthlyLedger::query()->create(array_merge([
                        'faculty_id' => $faculty->id,
                        'billing_month' => $billingMonth,
                    ], $payload));
                }

                if ($clDeductionEnabled && $dispatchNotices && $halfClUnits > 0 && $ledger->notice_sent_at === null) {
                    $carryLine = $carryEnabled
                        ? "Carry-Forward to Next Month: {$closingCarry} pts\n\n"
                        : "Carry-Forward: Disabled by policy\n\n";
                    $noticeBody = "Monthly Fault Point Statement ({$billingMonth}):\n"
                        ."Opening Carry-Forward: {$openingCarry} pts\n"
                        ."Current Month Fault Points: {$monthPoints} pts\n"
                        ."Gross Total: {$gross} pts (Rule: {$threshold} pts = {$clStep} CL)\n"
                        ."CL Deduction Recommended: {$clDeducted} CL\n"
                        .$carryLine
                        .'CC: Accounts / CA Department (Payroll & CL Deduction Review)';

                    $noticeDateStr = now('Asia/Kolkata')->toDateString();
                    $campusCode = strtoupper(trim((string) ($faculty->homeCampus?->code ?? 'HO'))) ?: 'HO';
                    TeacherNotice::query()->create([
                        'faculty_id' => $faculty->id,
                        'campus_id' => $faculty->home_campus_id,
                        'issued_by_user_id' => $actor->id,
                        'notice_date' => $noticeDateStr,
                        'week_start_date' => Carbon::parse($noticeDateStr, 'Asia/Kolkata')->startOfWeek(Carbon::MONDAY)->toDateString(),
                        'reference_no' => "No./AHO/{$campusCode}/CL-{$billingMonth}-{$faculty->faculty_code}",
                        'category' => 'CL_DEDUCTION_NOTICE',
                        'severity' => 'WARNING',
                        'title' => "CL Deduction Notice — {$billingMonth} ({$clDeducted} CL, CC: CA / Accounts)",
                        'message' => $noticeBody,
                        'email_status' => 'SKIPPED',
                        'push_status' => 'IN_APP_READY',
                    ]);

                    $ledger->update(['notice_sent_at' => now()]);

                    $this->notificationService->notifyChange(
                        faculty: $faculty,
                        targetUser: $faculty->user,
                        scheduleDate: now('Asia/Kolkata')->toDateString(),
                        eventType: 'CL_DEDUCTION_NOTICE',
                        eventLabel: 'Monthly CL Deduction',
                        title: "{$clDeducted} CL Deduction Notice ({$billingMonth})",
                        reason: "Gross {$gross} fault pts ({$threshold} pts = {$clStep} CL). Carry-forward: {$closingCarry} pts. CC: CA / Accounts.",
                        changes: [
                            ['field' => 'Gross Fault Pts', 'old' => (string) $openingCarry, 'new' => (string) $gross],
                            ['field' => 'CL Deducted', 'old' => '0', 'new' => "{$clDeducted} CL"],
                            ['field' => 'Next Carry-Forward', 'old' => '—', 'new' => "{$closingCarry} pts"],
                        ],
                        actor: $actor,
                        targetUrl: '/teacher',
                    );
                }

                $results[] = array_merge($ledger->toArray(), [
                    'faculty_code' => $faculty->faculty_code,
                    'faculty_name' => $faculty->name,
                    'campus_code' => $faculty->homeCampus?->code,
                ]);
            }
        });

        return $results;
    }

    /**
     * Dispatch a billing month's CL deduction & carry-forward statement to CA / Accounts.
     *
    /**
     * @param  int|list<int>|null  $campusId
     * @return array<string, mixed>
     */
    public function dispatchMonthToCa(
        string $billingMonth,
        User $actor,
        int|array|null $campusId = null,
        bool $dispatchNotices = true,
        ?string $customAhNote = null,
    ): array {
        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIdsFilter === []) {
            $campusIdsFilter = [-1];
        }
        $generated = $this->generateMonthlyLedgers(
            billingMonth: $billingMonth,
            actor: $actor,
            campusId: $campusId,
            dispatchNotices: $dispatchNotices,
            preserveApproved: true,
        );

        $hasCaCols = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');
        $dispatchedCount = 0;

        if ($hasCaCols) {
            $ledgerQuery = FacultyPenaltyMonthlyLedger::query()
                ->where('billing_month', $billingMonth)
                ->whereIn('ca_status', ['DRAFT', 'RETURNED'])
                ->when($campusIdsFilter !== null, fn ($q) => $q->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIdsFilter)));

            $nowTs = now();
            foreach ($ledgerQuery->get() as $ledger) {
                $updates = [
                    'ca_status' => 'SENT_TO_CA',
                    'sent_to_ca_at' => $nowTs,
                    'sent_to_ca_by_user_id' => $actor->id,
                    'cc_accounts' => true,
                ];
                if ($customAhNote !== null && trim($customAhNote) !== '') {
                    $updates['custom_ah_note'] = trim($customAhNote);
                }
                $ledger->update($updates);
                $dispatchedCount++;
            }
        }

        $caUsers = User::query()
            ->where('role', UserRole::CA_ACCOUNTS->value)
            ->where('is_active', true)
            ->get();

        $totalCl = round((float) array_sum(array_column($generated, 'cl_deducted')), 2);
        $totalCarry = (int) array_sum(array_column($generated, 'closing_carry_forward_points'));

        $facIds = array_values(array_unique(array_filter(array_map(
            static fn (array $r): int => (int) ($r['faculty_id'] ?? 0),
            $generated,
        ))));
        $monthStart = "{$billingMonth}-01";
        $monthEnd = Carbon::createFromFormat('Y-m-d', $monthStart, 'Asia/Kolkata')->endOfMonth()->toDateString();
        $noticesCount = ($facIds !== [] && Schema::hasTable('teacher_notices'))
            ? DateFilter::range(
                TeacherNotice::query()
                    ->whereIn('faculty_id', $facIds)
                    ->activeForProfileAndReports(),
                'notice_date',
                $monthStart,
                $monthEnd,
            )->count()
            : 0;

        if ($dispatchedCount > 0 && $caUsers->isNotEmpty()) {
            foreach ($caUsers as $caUser) {
                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $caUser,
                    scheduleDate: now('Asia/Kolkata')->toDateString(),
                    eventType: 'CA_MONTHLY_LEDGER_READY',
                    eventLabel: 'Monthly CA Review',
                    title: "CA Review Ready: {$billingMonth} ({$dispatchedCount} faculty · {$totalCl} CL · {$noticesCount} notices)",
                    reason: $customAhNote ? trim($customAhNote) : "Monthly teacher CL deduction, carry-forward statement & {$noticesCount} official notice(s) for {$billingMonth} are ready for verification & approval.",
                    changes: [
                        ['field' => 'Billing Month', 'old' => '—', 'new' => $billingMonth],
                        ['field' => 'Statements Sent', 'old' => '0', 'new' => (string) $dispatchedCount],
                        ['field' => 'Official Notices', 'old' => '0', 'new' => (string) $noticesCount],
                        ['field' => 'Total CL Deducted', 'old' => '0', 'new' => "{$totalCl} CL"],
                    ],
                    actor: $actor,
                    targetUrl: '/ca',
                );
            }
        }

        return [
            'billing_month' => $billingMonth,
            'ledgers_count' => count($generated),
            'dispatched_count' => $dispatchedCount,
            'notices_count' => $noticesCount,
            'ca_users_notified' => $dispatchedCount > 0 ? $caUsers->count() : 0,
            'total_cl_deducted' => $totalCl,
            'total_carry_forward_points' => $totalCarry,
        ];
    }

    /**
     * Build complete monthly CA / Accounts & Reports CL Deduction overview with itemized fault reasons.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  int|list<int>|null  $campusId
     */
    public function buildCaOverview(
        string $billingMonth,
        int|array|null $campusId = null,
        ?string $caStatus = null,
        ?int $facultyId = null,
    ): array {
        $this->activateExpiredNoticeLinkedEntries($facultyId, $campusId);
        $campusIdsFilter = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIdsFilter === []) {
            $campusIdsFilter = [-1];
        }
        if (! Schema::hasTable('faculty_penalty_monthly_ledgers')) {
            return [
                'billing_month' => $billingMonth,
                'summary' => [
                    'total_faculty' => 0,
                    'total_notices' => 0,
                    'total_opening_carry' => 0,
                    'total_month_fault_points' => 0,
                    'total_gross_points' => 0,
                    'total_cl_deducted' => 0,
                    'total_closing_carry' => 0,
                    'draft_count' => 0,
                    'sent_to_ca_count' => 0,
                    'approved_count' => 0,
                    'returned_count' => 0,
                    'points_per_half_cl' => 9,
                    'cl_step' => 0.5,
                    'carry_forward_enabled' => true,
                    'ca_dispatch_day' => 1,
                    'ca_dispatch_time' => '09:00',
                    'auto_send_ca_enabled' => true,
                    'available_months' => [$billingMonth],
                ],
                'rows' => [],
            ];
        }

        $policy = OperationalPolicy::forBillingMonth($billingMonth);
        $hasCaCols = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');

        $ledgersQuery = FacultyPenaltyMonthlyLedger::query()
            ->with([
                'faculty.homeCampus',
                'generatedBy:id,name',
                ...($hasCaCols ? ['sentToCaBy:id,name', 'caReviewedBy:id,name'] : []),
            ])
            ->where('billing_month', $billingMonth)
            ->when($facultyId !== null && $facultyId > 0, fn ($q) => $q->where('faculty_id', $facultyId))
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIdsFilter)))
            ->orderByDesc('cl_deducted')
            ->orderByDesc('gross_points');

        $allMonthLedgers = $ledgersQuery->get();

        $hasNoticeCol = Schema::hasTable('faculty_penalty_entries') && Schema::hasColumn('faculty_penalty_entries', 'teacher_notice_id');
        $facIds = $allMonthLedgers->pluck('faculty_id')->filter()->unique()->values()->all();
        $entriesByFac = $facIds !== [] && Schema::hasTable('faculty_penalty_entries')
            ? FacultyPenaltyEntry::query()
                ->when($hasNoticeCol, fn ($q) => $q->with('notice:id,reference_no'))
                ->whereIn('faculty_id', $facIds)
                ->where('billing_month', $billingMonth)
                ->orderBy('entry_date')
                ->orderBy('id')
                ->get()
                ->groupBy('faculty_id')
            : collect();

        $linkedNoticeIds = [];
        if ($hasNoticeCol) {
            foreach ($entriesByFac as $grp) {
                foreach ($grp as $fe) {
                    if ($fe->teacher_notice_id !== null) {
                        $linkedNoticeIds[] = (int) $fe->teacher_notice_id;
                    }
                }
            }
            $linkedNoticeIds = array_values(array_unique($linkedNoticeIds));
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $monthStart = "{$billingMonth}-01";
        $monthEnd = Carbon::createFromFormat('Y-m-d', $monthStart, 'Asia/Kolkata')->endOfMonth()->toDateString();
        $noticesByFac = ($facIds !== [] && Schema::hasTable('teacher_notices'))
            ? TeacherNotice::query()
                ->with(['campus:id,code', 'penaltyRule:id,code,name'])
                ->whereIn('faculty_id', $facIds)
                ->activeForProfileAndReports()
                ->where(function ($q) use ($monthStart, $monthEnd, $linkedNoticeIds): void {
                    $q->where(function ($dq) use ($monthStart, $monthEnd): void {
                        DateFilter::range($dq, 'notice_date', $monthStart, $monthEnd);
                    });
                    if ($linkedNoticeIds !== []) {
                        $q->orWhereIn('id', $linkedNoticeIds);
                    }
                })
                ->orderByDesc('notice_date')
                ->orderByDesc('id')
                ->get()
                ->groupBy('faculty_id')
            : collect();

        $rows = [];
        foreach ($allMonthLedgers as $ledger) {
            $status = $hasCaCols ? strtoupper((string) ($ledger->ca_status ?: 'DRAFT')) : 'DRAFT';
            if ($caStatus !== null && $caStatus !== '' && $caStatus !== 'ALL' && $status !== strtoupper($caStatus)) {
                continue;
            }

            $fEntries = $entriesByFac->get($ledger->faculty_id, collect());
            $fNotices = $noticesByFac->get($ledger->faculty_id, collect());
            $activeEntries = $fEntries->where('status', 'ACTIVE')->values();
            $reasonSummary = $activeEntries
                ->groupBy('rule_name')
                ->map(static fn ($grp, $ruleName): string => "{$ruleName}: +{$grp->sum('total_points')} pt".($grp->count() > 1 ? " ({$grp->count()}×)" : ''))
                ->values()
                ->implode('; ');

            $rows[] = [
                'id' => $ledger->id,
                'faculty_id' => $ledger->faculty_id,
                'faculty_code' => $ledger->faculty?->faculty_code,
                'emp_code' => $ledger->faculty?->emp_code,
                'faculty_name' => $ledger->faculty?->name ?? "Faculty #{$ledger->faculty_id}",
                'department' => $ledger->faculty?->department ?: ($ledger->faculty?->subject ?: 'General'),
                'campus_id' => $ledger->faculty?->home_campus_id,
                'campus_code' => $ledger->faculty?->homeCampus?->code ?? 'NA',
                'billing_month' => $ledger->billing_month,
                'opening_carry_forward_points' => (int) $ledger->opening_carry_forward_points,
                'month_fault_points' => (int) $ledger->month_fault_points,
                'gross_points' => (int) $ledger->gross_points,
                'points_per_half_cl' => (int) $ledger->points_per_half_cl,
                'half_cl_units' => (int) $ledger->half_cl_units,
                'cl_deducted' => (float) $ledger->cl_deducted,
                'closing_carry_forward_points' => (int) $ledger->closing_carry_forward_points,
                'reasons_summary' => $reasonSummary !== '' ? $reasonSummary : ($ledger->opening_carry_forward_points > 0 ? 'Previous month carry-forward' : '—'),
                'entries_count' => $fEntries->count(),
                'active_entries_count' => $activeEntries->count(),
                'notices_count' => $fNotices->count(),
                'ca_status' => $status,
                'sent_to_ca_at' => $hasCaCols ? $ledger->sent_to_ca_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger->sent_to_ca_at ? ' IST' : '') : null,
                'sent_to_ca_by_name' => $hasCaCols ? $ledger->sentToCaBy?->name : null,
                'ca_reviewed_at' => $hasCaCols ? $ledger->ca_reviewed_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger->ca_reviewed_at ? ' IST' : '') : null,
                'ca_reviewed_by_name' => $hasCaCols ? $ledger->caReviewedBy?->name : null,
                'ca_remarks' => $hasCaCols ? $ledger->ca_remarks : null,
                'custom_ah_note' => $hasCaCols ? $ledger->custom_ah_note : null,
                'notice_sent_at' => $ledger->notice_sent_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger->notice_sent_at ? ' IST' : ''),
                'entries' => $fEntries->map(static fn (FacultyPenaltyEntry $e): array => [
                    'id' => $e->id,
                    'entry_date' => $e->entry_date->toDateString(),
                    'rule_code' => $e->rule_code,
                    'rule_name' => $e->rule_name,
                    'source' => $e->source,
                    'points' => (int) $e->points,
                    'quantity' => (int) $e->quantity,
                    'total_points' => (int) $e->total_points,
                    'status' => $e->status,
                    'reason' => $e->reason,
                    'waived_reason' => $e->waived_reason,
                    'teacher_notice_id' => $hasNoticeCol ? $e->teacher_notice_id : null,
                    'notice_reference_no' => $hasNoticeCol ? $e->notice?->reference_no : null,
                ])->values()->all(),
                'notices' => $fNotices->map(static function (TeacherNotice $n) use ($todayIst): array {
                    $meta = $n->timelineSummary($todayIst);

                    return [
                        'id' => $n->id,
                        'reference_no' => $n->reference_no,
                        'notice_date' => $n->notice_date?->toDateString(),
                        'title' => $n->title,
                        'category' => $n->category,
                        'custom_type_label' => $n->custom_type_label,
                        'severity' => $n->severity,
                        'campus_code' => $n->campus?->code,
                        'reply_status' => $n->reply_status ?: 'NONE',
                        'final_validity_status' => $meta['final_validity_status'],
                        'final_validity_label' => $meta['final_validity_label'],
                        'fault_rule_code' => $n->penaltyRule?->code,
                        'fault_rule_name' => $n->penaltyRule?->name,
                        'fault_total_points' => (int) ($n->fault_total_points ?? 0),
                    ];
                })->values()->all(),
            ];
        }

        $availMonths = FacultyPenaltyMonthlyLedger::query()
            ->select('billing_month')
            ->distinct()
            ->orderByDesc('billing_month')
            ->pluck('billing_month')
            ->all();
        if (! in_array($billingMonth, $availMonths, true)) {
            array_unshift($availMonths, $billingMonth);
        }

        $colAll = $allMonthLedgers;

        return [
            'billing_month' => $billingMonth,
            'summary' => [
                'total_faculty' => count($rows),
                'total_notices' => (int) array_sum(array_column($rows, 'notices_count')),
                'total_opening_carry' => (int) array_sum(array_column($rows, 'opening_carry_forward_points')),
                'total_month_fault_points' => (int) array_sum(array_column($rows, 'month_fault_points')),
                'total_gross_points' => (int) array_sum(array_column($rows, 'gross_points')),
                'total_cl_deducted' => round((float) array_sum(array_column($rows, 'cl_deducted')), 2),
                'total_closing_carry' => (int) array_sum(array_column($rows, 'closing_carry_forward_points')),
                'draft_count' => $hasCaCols ? $colAll->filter(fn ($l): bool => ($l->ca_status ?: 'DRAFT') === 'DRAFT')->count() : $colAll->count(),
                'sent_to_ca_count' => $hasCaCols ? $colAll->where('ca_status', 'SENT_TO_CA')->count() : 0,
                'approved_count' => $hasCaCols ? $colAll->where('ca_status', 'APPROVED')->count() : 0,
                'returned_count' => $hasCaCols ? $colAll->where('ca_status', 'RETURNED')->count() : 0,
                'points_per_half_cl' => (int) ($policy->penalty_points_per_half_cl ?? 9),
                'cl_deduction_enabled' => Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
                    ? (bool) ($policy->cl_deduction_enabled ?? true)
                    : true,
                'cl_step' => (float) ($policy->penalty_cl_step ?? 0.50),
                'carry_forward_enabled' => (bool) ($policy->penalty_carry_forward_enabled ?? true),
                'ca_dispatch_day' => (int) ($policy->ca_dispatch_day ?? 1),
                'ca_dispatch_time' => (string) ($policy->ca_dispatch_time ?? '09:00'),
                'auto_send_ca_enabled' => (bool) ($policy->auto_send_ca_enabled ?? true),
                'available_months' => array_values(array_unique($availMonths)),
            ],
            'rows' => $rows,
        ];
    }

    public function reviewLedgerByCa(
        FacultyPenaltyMonthlyLedger $ledger,
        string $decision,
        ?string $remarks,
        User $actor,
    ): FacultyPenaltyMonthlyLedger {
        $upperDecision = strtoupper(trim($decision));
        if (! in_array($upperDecision, ['APPROVED', 'RETURNED'], true)) {
            throw new \InvalidArgumentException('Invalid CA review decision. Use APPROVED or RETURNED.');
        }

        $txResult = Cache::lock("ca_ledger_review_{$ledger->id}", 10)->block(5, fn (): array => DB::transaction(function () use ($ledger, $upperDecision, $remarks, $actor): array {
            $locked = FacultyPenaltyMonthlyLedger::query()
                ->whereKey($ledger->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = strtoupper((string) ($locked->ca_status ?? 'DRAFT'));
            $allowedCurrent = $upperDecision === 'RETURNED'
                ? ['SENT_TO_CA', 'RETURNED', 'APPROVED']
                : ['SENT_TO_CA', 'RETURNED'];
            if (! in_array($currentStatus, $allowedCurrent, true)) {
                throw new \DomainException("Ledger in status {$currentStatus} cannot transition to {$upperDecision}.");
            }

            $old = $locked->toArray();

            $locked->update([
                'ca_status' => $upperDecision,
                'ca_reviewed_by_user_id' => $actor->id,
                'ca_reviewed_at' => now(),
                'ca_remarks' => $remarks !== null && trim($remarks) !== '' ? trim($remarks) : ($upperDecision === 'APPROVED' ? 'Verified and approved for monthly payroll / CL.' : null),
            ]);

            $fresh = $locked->fresh();
            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'FacultyPenaltyMonthlyLedger',
                'entity_id' => $locked->id,
                'action' => $upperDecision === 'APPROVED' ? 'CA_APPROVE_CL_LEDGER' : 'CA_RETURN_CL_LEDGER',
                'old_values' => $old,
                'new_values' => $fresh->toArray(),
                'reason' => $fresh->ca_remarks,
                'created_at' => now(),
            ]);

            return ['ledger' => $fresh, 'previous_status' => $currentStatus];
        }, 3));

        /** @var FacultyPenaltyMonthlyLedger $ledger */
        $ledger = $txResult['ledger'];
        $previousStatus = (string) $txResult['previous_status'];
        $normalized = $upperDecision;

        $ledger->loadMissing(['faculty.user', 'sentToCaBy']);
        $todayIst = now('Asia/Kolkata')->toDateString();
        $changes = [
            ['field' => 'Billing Month', 'old' => '—', 'new' => $ledger->billing_month],
            ['field' => 'CL Deducted', 'old' => '—', 'new' => "{$ledger->cl_deducted} CL"],
            ['field' => 'Carry-Forward', 'old' => '—', 'new' => "{$ledger->closing_carry_forward_points} pts"],
            ['field' => 'CA Status', 'old' => $previousStatus, 'new' => $normalized],
        ];

        if ($normalized === 'APPROVED') {
            if ($ledger->faculty !== null) {
                $title = "CA Approved CL Statement ({$ledger->billing_month}) — {$ledger->cl_deducted} CL";
                $this->notificationService->notifyChange(
                    faculty: $ledger->faculty,
                    targetUser: $ledger->faculty->user,
                    scheduleDate: $todayIst,
                    eventType: 'CA_CL_APPROVED',
                    eventLabel: 'CA Approved',
                    title: $title,
                    reason: $ledger->ca_remarks ?? $title,
                    changes: $changes,
                    actor: $actor,
                    targetUrl: '/teacher',
                );
            }
        } else {
            $facultyLabel = $ledger->faculty !== null
                ? trim("{$ledger->faculty->faculty_code} — {$ledger->faculty->name}", ' —')
                : "Faculty #{$ledger->faculty_id}";
            $title = "CA Query: {$facultyLabel} ({$ledger->billing_month})";
            $facultyCampusId = (int) ($ledger->faculty?->home_campus_id ?? 0);

            $recipients = User::query()
                ->where('is_active', true)
                ->where(function ($q): void {
                    $q->where('role', UserRole::ADMIN_HEAD->value)
                        ->orWhere('is_super_admin', true);
                })
                ->get();

            if ($ledger->sentToCaBy !== null && $ledger->sentToCaBy->is_active) {
                $recipients->push($ledger->sentToCaBy);
            }

            $recipients = $recipients
                ->unique('id')
                ->filter(function (User $recipient) use ($actor, $facultyCampusId): bool {
                    if ((int) $recipient->id === (int) $actor->id) {
                        return false;
                    }
                    return $facultyCampusId > 0
                        ? $recipient->hasWingAccess($facultyCampusId)
                        : $recipient->wingRestrictedCampusIds() === null;
                });

            foreach ($recipients as $recipient) {
                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $recipient,
                    scheduleDate: $todayIst,
                    eventType: 'CA_CL_RETURNED',
                    eventLabel: 'CA Query',
                    title: $title,
                    reason: $ledger->ca_remarks ?? $title,
                    changes: $changes,
                    actor: $actor,
                    targetUrl: '/ca',
                );
            }
        }

        return $ledger->fresh(['faculty.homeCampus', 'caReviewedBy:id,name', 'sentToCaBy:id,name']);
    }

    /**
     * Build complete DomPDF view data for an individual teacher's CL Deduction & Carry-Forward Notice PDF.
     *
     * @return array<string, mixed>
     */
    public function buildNoticePdfData(Faculty $faculty, string $billingMonth, ?FacultyPenaltyMonthlyLedger $ledger = null): array
    {
        $faculty->loadMissing(['homeCampus']);
        $policy = OperationalPolicy::forBillingMonth($billingMonth);
        $clDeductionEnabled = Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
            ? (bool) ($policy->cl_deduction_enabled ?? true)
            : true;
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));
        $clStep = max(0.25, (float) ($policy->penalty_cl_step ?? 0.50));
        $carryEnabled = $clDeductionEnabled && (bool) ($policy->penalty_carry_forward_enabled ?? true);
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')->subMonth()->format('Y-m');

        $entries = FacultyPenaltyEntry::query()
            ->where('faculty_id', $faculty->id)
            ->where('billing_month', $billingMonth)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        if ($ledger !== null) {
            $ledger->loadMissing(['caReviewedBy:id,name', 'sentToCaBy:id,name', 'generatedBy:id,name']);
            $openingCarry = (int) $ledger->opening_carry_forward_points;
            $monthPts = (int) $ledger->month_fault_points;
            $gross = (int) $ledger->gross_points;
            $clDeducted = (float) $ledger->cl_deducted;
            $closingCarry = (int) $ledger->closing_carry_forward_points;
            $ruleThreshold = (int) $ledger->points_per_half_cl;
            $caStatus = strtoupper((string) ($ledger->ca_status ?? 'DRAFT'));
            // Use ledger-frozen rule settings so future same-month edits never rewrite issued/approved PDFs.
            if ($ledger->getAttribute('cl_step') !== null) {
                $clStep = max(0.25, (float) $ledger->getAttribute('cl_step'));
            }
            if ($ledger->getAttribute('carry_forward_enabled') !== null) {
                $carryEnabled = (bool) $ledger->getAttribute('carry_forward_enabled');
            }
            if ($ledger->getAttribute('cl_deduction_enabled') !== null) {
                $clDeductionEnabled = (bool) $ledger->getAttribute('cl_deduction_enabled');
            }
        } else {
            $openingCarry = $carryEnabled
                ? (int) (FacultyPenaltyMonthlyLedger::query()
                    ->where('faculty_id', $faculty->id)
                    ->where('billing_month', $prevMonth)
                    ->value('closing_carry_forward_points') ?? 0)
                : 0;
            $monthPts = (int) $entries->where('status', 'ACTIVE')->sum('total_points');
            $gross = $openingCarry + $monthPts;
            $halfUnits = $clDeductionEnabled ? intdiv($gross, $threshold) : 0;
            $clDeducted = $clDeductionEnabled ? round($halfUnits * $clStep, 2) : 0.0;
            $closingCarry = $carryEnabled ? ($gross % $threshold) : 0;
            $ruleThreshold = $threshold;
            $caStatus = 'PROVISIONAL';
        }

        return [
            'faculty' => [
                'code' => $faculty->faculty_code,
                'emp_code' => $faculty->emp_code,
                'name' => $faculty->name,
                'subject' => $faculty->subject,
                'department' => $faculty->department ?: $faculty->subject,
                'campus_code' => $faculty->homeCampus?->code ?? 'NA',
                'campus_name' => $faculty->homeCampus?->name ?? 'Main Wing',
            ],
            'billing_month' => $billingMonth,
            'opening_carry_forward_points' => $openingCarry,
            'month_fault_points' => $monthPts,
            'gross_points' => $gross,
            'points_per_half_cl' => $ruleThreshold,
            'cl_step' => $clStep,
            'carry_forward_enabled' => $carryEnabled,
            'cl_deducted' => $clDeducted,
            'closing_carry_forward_points' => $closingCarry,
            'ca_status' => $caStatus,
            'sent_to_ca_at' => $ledger?->sent_to_ca_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger?->sent_to_ca_at ? ' IST' : ''),
            'ca_reviewed_by' => $ledger?->caReviewedBy?->name,
            'ca_reviewed_at' => $ledger?->ca_reviewed_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger?->ca_reviewed_at ? ' IST' : ''),
            'ca_remarks' => $ledger?->ca_remarks,
            'custom_ah_note' => $ledger?->custom_ah_note,
            'entries' => $entries->whereIn('status', ['ACTIVE', 'WAIVED'])->values()->all(),
            'show_emp' => (bool) ($policy->show_emp_in_pdf ?? false),
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ];
    }

    /**
     * Build live penalty summary for a single faculty member (Teacher Portal & Admin view).
     *
     * @return array<string, mixed>
     */
    public function summaryForFaculty(int $facultyId, ?string $billingMonth = null): array
    {
        $this->activateExpiredNoticeLinkedEntries($facultyId);
        $month = $billingMonth ?: now('Asia/Kolkata')->format('Y-m');
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$month}-01", 'Asia/Kolkata')->subMonth()->format('Y-m');
        $policy = OperationalPolicy::forBillingMonth($month);
        $clDeductionEnabled = Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
            ? (bool) ($policy->cl_deduction_enabled ?? true)
            : true;
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));
        $clStep = max(0.25, (float) ($policy->penalty_cl_step ?? 0.50));
        $carryEnabled = $clDeductionEnabled && (bool) ($policy->penalty_carry_forward_enabled ?? true);

        $openingCarry = $carryEnabled
            ? (int) (FacultyPenaltyMonthlyLedger::query()
                ->where('faculty_id', $facultyId)
                ->where('billing_month', $prevMonth)
                ->value('closing_carry_forward_points') ?? 0)
            : 0;

        $entries = FacultyPenaltyEntry::query()
            ->where('faculty_id', $facultyId)
            ->where('billing_month', $month)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get();

        $savedLedger = Schema::hasTable('faculty_penalty_monthly_ledgers')
            ? FacultyPenaltyMonthlyLedger::query()
                ->with(Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status') ? ['caReviewedBy:id,name'] : [])
                ->where('faculty_id', $facultyId)
                ->where('billing_month', $month)
                ->first()
            : null;

        if ($savedLedger !== null && in_array(strtoupper((string) ($savedLedger->ca_status ?? 'DRAFT')), ['SENT_TO_CA', 'APPROVED'], true)) {
            $threshold = max(1, (int) ($savedLedger->points_per_half_cl ?? $threshold));
            if (Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_deduction_enabled')) {
                $clDeductionEnabled = (bool) ($savedLedger->cl_deduction_enabled ?? $clDeductionEnabled);
                $clStep = max(0.25, (float) ($savedLedger->cl_step ?? $clStep));
                $carryEnabled = $clDeductionEnabled && (bool) ($savedLedger->carry_forward_enabled ?? $carryEnabled);
            }
            $openingCarry = (int) ($savedLedger->opening_carry_forward_points ?? $openingCarry);
        }

        $activeMonthPts = (int) $entries->where('status', 'ACTIVE')->sum('total_points');
        $gross = $openingCarry + $activeMonthPts;
        $projectedHalfUnits = $clDeductionEnabled ? intdiv($gross, $threshold) : 0;
        $projectedCl = $clDeductionEnabled ? round($projectedHalfUnits * $clStep, 2) : 0.0;
        $projectedCarry = $carryEnabled ? ($gross % $threshold) : 0;

        $hasCaCols = Schema::hasTable('faculty_penalty_monthly_ledgers')
            && Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');

        return [
            'billing_month' => $month,
            'cl_deduction_enabled' => $clDeductionEnabled,
            'points_per_half_cl' => $threshold,
            'penalty_cl_step' => $clStep,
            'carry_forward_enabled' => $carryEnabled,
            'cycle_day' => (int) ($policy->penalty_cycle_day ?? 10),
            'ca_dispatch_day' => (int) ($policy->ca_dispatch_day ?? 1),
            'opening_carry_forward_points' => $openingCarry,
            'month_fault_points' => $activeMonthPts,
            'gross_points' => $gross,
            'projected_cl_deduction' => $projectedCl,
            'projected_carry_forward_points' => $projectedCarry,
            'monthly_ledger' => $savedLedger ? [
                'id' => $savedLedger->id,
                'ca_status' => $hasCaCols ? ($savedLedger->ca_status ?: 'DRAFT') : 'DRAFT',
                'sent_to_ca_at' => $hasCaCols ? $savedLedger->sent_to_ca_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($savedLedger->sent_to_ca_at ? ' IST' : '') : null,
                'ca_reviewed_at' => $hasCaCols ? $savedLedger->ca_reviewed_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($savedLedger->ca_reviewed_at ? ' IST' : '') : null,
                'ca_reviewed_by_name' => $hasCaCols ? $savedLedger->caReviewedBy?->name : null,
                'ca_remarks' => $hasCaCols ? $savedLedger->ca_remarks : null,
                'notice_sent_at' => $savedLedger->notice_sent_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($savedLedger->notice_sent_at ? ' IST' : ''),
            ] : null,
            'entries' => $entries->whereIn('status', ['ACTIVE', 'WAIVED'])->values()->all(),
        ];
    }

    /**
     * Queue a single idempotent PENDING_APPROVAL DPR_PENDING entry when a teacher submits EOD after midnight.
     * Links with the existing pcp-pending-dpr notice template for Academic Head review (never auto-deducted).
     */
    public function queueLateDprPendingEntry(
        Faculty $faculty,
        string $scheduleDate,
        int $lateByMinutes,
        User $actor,
    ): ?FacultyPenaltyEntry {
        if (! Schema::hasTable('penalty_rules') || ! Schema::hasTable('faculty_penalty_entries')) {
            return null;
        }

        $rule = PenaltyRule::query()
            ->where('code', 'DPR_PENDING')
            ->where('is_active', true)
            ->first();
        if ($rule === null) {
            return null;
        }
        $ruleSnap = OperationalPolicy::penaltyRulesSnapshotForDate($scheduleDate)['DPR_PENDING'] ?? null;
        if (is_array($ruleSnap) && array_key_exists('is_active', $ruleSnap) && ! (bool) $ruleSnap['is_active']) {
            return null;
        }

        $existing = DateFilter::eq(
            FacultyPenaltyEntry::query()
                ->where('faculty_id', $faculty->id)
                ->where('rule_code', 'DPR_PENDING')
                ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
                ->lockForUpdate(),
            'entry_date',
            $scheduleDate,
        )->first();
        if ($existing !== null) {
            return $existing;
        }

        $lateLabel = $lateByMinutes >= 60
            ? sprintf('%dh %dm', intdiv($lateByMinutes, 60), $lateByMinutes % 60)
            : "{$lateByMinutes}m";

        $windowMeta = app(ResolutionWindowService::class)->eodWindowForDate($scheduleDate, null, $faculty->id);
        $cutoffLabel = (string) ($windowMeta['eod_deadline_label'] ?? '11:59 PM IST');

        $pts = max(1, (int) $rule->default_points);
        $entry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $faculty->home_campus_id,
            'penalty_rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'entry_date' => $scheduleDate,
            'billing_month' => substr($scheduleDate, 0, 7),
            'quantity' => 1,
            'points' => $pts,
            'total_points' => $pts,
            'source' => 'AUTO_LATE_DPR',
            'status' => 'PENDING_APPROVAL',
            'reason' => "Late EOD / DPR submission for {$scheduleDate} (+{$lateLabel} after {$cutoffLabel}). Linked to pcp-pending-dpr notice template for AH review.",
            'recorded_by_user_id' => $actor->id,
        ]);

        $ahUsers = User::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->where('role', UserRole::ADMIN_HEAD->value)
                    ->orWhere('is_super_admin', true);
            })
            ->where('id', '!=', $actor->id)
            ->get();

        foreach ($ahUsers as $ahUser) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $ahUser,
                scheduleDate: $scheduleDate,
                eventType: 'PENALTY_PENDING_APPROVAL',
                eventLabel: 'Late EOD / DPR Review',
                title: "Late EOD Submitted: {$faculty->faculty_code} ({$scheduleDate}, +{$lateLabel})",
                reason: "Teacher submitted EOD after {$cutoffLabel}. Review DPR_PENDING (+{$pts} pt) or issue pcp-pending-dpr notice.",
                changes: [
                    ['field' => 'Date', 'old' => '—', 'new' => $scheduleDate],
                    ['field' => 'Delay', 'old' => $cutoffLabel, 'new' => "+{$lateLabel}"],
                    ['field' => 'Rule', 'old' => '—', 'new' => 'DPR_PENDING (pcp-pending-dpr)'],
                ],
                actor: $actor,
                targetUrl: '/governance',
            );
        }

        return $entry;
    }

    /**
     * Keep an already-generated DRAFT or RETURNED monthly ledger synced whenever a fault entry is approved/rejected/waived.
     * Never alters SENT_TO_CA or APPROVED statements locked for payroll.
     */
    private function refreshDraftMonthlyLedgerForFaculty(int $facultyId, string $billingMonth): void
    {
        if (
            $facultyId <= 0
            || preg_match('/^\d{4}-\d{2}$/', $billingMonth) !== 1
            || ! Schema::hasTable('faculty_penalty_monthly_ledgers')
        ) {
            return;
        }

        $ledger = FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $facultyId)
            ->where('billing_month', $billingMonth)
            ->first();
        if ($ledger === null) {
            return;
        }

        $hasCaCols = Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status');
        if ($hasCaCols && in_array(strtoupper((string) ($ledger->ca_status ?: 'DRAFT')), ['SENT_TO_CA', 'APPROVED'], true)) {
            return;
        }

        $policy = OperationalPolicy::forBillingMonth($billingMonth);
        $clDeductionEnabled = Schema::hasColumn('operational_policies', 'cl_deduction_enabled')
            ? (bool) ($policy->cl_deduction_enabled ?? true)
            : true;
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));
        $clStep = max(0.25, (float) ($policy->penalty_cl_step ?? 0.50));
        $carryEnabled = $clDeductionEnabled && (bool) ($policy->penalty_carry_forward_enabled ?? true);

        $openingCarry = $carryEnabled ? (int) $ledger->opening_carry_forward_points : 0;
        $monthPoints = (int) FacultyPenaltyEntry::query()
            ->where('faculty_id', $facultyId)
            ->where('billing_month', $billingMonth)
            ->where('status', 'ACTIVE')
            ->sum('total_points');

        $gross = $openingCarry + $monthPoints;
        $halfClUnits = $clDeductionEnabled ? intdiv($gross, $threshold) : 0;
        $updatePayload = [
            'month_fault_points' => $monthPoints,
            'gross_points' => $gross,
            'points_per_half_cl' => $threshold,
            'half_cl_units' => $halfClUnits,
            'cl_deducted' => $clDeductionEnabled ? round($halfClUnits * $clStep, 2) : 0.0,
            'closing_carry_forward_points' => $carryEnabled ? ($gross % $threshold) : 0,
        ];
        if (Schema::hasColumn('faculty_penalty_monthly_ledgers', 'cl_step')) {
            $updatePayload['cl_deduction_enabled'] = $clDeductionEnabled;
            $updatePayload['cl_step'] = $clStep;
            $updatePayload['carry_forward_enabled'] = $carryEnabled;
        }
        $ledger->update($updatePayload);
    }

    public static function canManagePenalties(User $user): bool
    {
        return $user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD;
    }

    public static function canAccessCaPortal(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->role === UserRole::ADMIN_HEAD
            || $user->isCaAccounts()
            || $user->hasPermission('ca_payroll_approval');
    }

    public static function canViewCaPortal(User $user): bool
    {
        return self::canAccessCaPortal($user)
            || $user->hasPermission('reports_all_faculty');
    }
}
