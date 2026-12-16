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
use Carbon\Carbon;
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
        $facultyId = (int) ($task->faculty_id ?? 0);
        if ($facultyId <= 0) {
            return null;
        }

        $activeExisting = FacultyPenaltyEntry::query()
            ->where('dpr_task_id', $task->id)
            ->where('source', 'AUTO_LATE')
            ->where('status', 'ACTIVE')
            ->first();

        if ($lateMins < 5) {
            if ($activeExisting !== null) {
                $activeExisting->update([
                    'status' => 'WAIVED',
                    'waived_reason' => 'Auto-reversed after on-time verification or approved resolution.',
                    'waived_by_user_id' => $actor->id,
                    'waived_at' => now(),
                ]);
            }

            return null;
        }

        $ruleCode = match (true) {
            $lateMins >= 20 => 'LATE_20M',
            $lateMins >= 10 => 'LATE_10M',
            default => 'LATE_5M',
        };
        $rule = PenaltyRule::query()->where('code', $ruleCode)->first();
        if ($rule === null || ! $rule->is_active) {
            return null;
        }

        $entryDate = $task->schedule_date->toDateString();
        $billingMonth = substr($entryDate, 0, 7);
        $slotLabel = substr((string) $task->start_time, 0, 5).'–'.substr((string) $task->end_time, 0, 5);
        $reason = "Auto penalty: late by {$lateMins}m on {$slotLabel} ({$rule->name}).";

        if ($activeExisting !== null) {
            $activeExisting->update([
                'penalty_rule_id' => $rule->id,
                'rule_code' => $rule->code,
                'rule_name' => $rule->name,
                'points' => $rule->default_points,
                'quantity' => 1,
                'total_points' => $rule->default_points,
                'reason' => $reason,
            ]);

            return $activeExisting;
        }

        return FacultyPenaltyEntry::query()->create([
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
            'status' => 'ACTIVE',
            'reason' => $reason,
            'recorded_by_user_id' => $actor->id,
        ]);
    }

    /**
     * Record a manual negative fault entry (strictly Academic Head / Super Admin only).
     */
    public function recordManualFault(
        Faculty $faculty,
        PenaltyRule $rule,
        int $quantity,
        string $entryDate,
        ?string $reason,
        User $actor,
        ?int $pointsOverride = null,
    ): FacultyPenaltyEntry {
        $qty = max(1, min(100, $quantity));
        $unitPts = $pointsOverride !== null ? max(1, min(50, $pointsOverride)) : (int) $rule->default_points;
        $total = $unitPts * $qty;
        $billingMonth = substr($entryDate, 0, 7);

        $entry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $faculty->home_campus_id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => $entryDate,
            'billing_month' => $billingMonth,
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => $unitPts,
            'quantity' => $qty,
            'total_points' => $total,
            'source' => 'MANUAL_AH',
            'status' => 'ACTIVE',
            'reason' => $reason ? trim($reason) : $rule->name,
            'recorded_by_user_id' => $actor->id,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'FacultyPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'RECORD_PENALTY_FAULT',
            'new_values' => $entry->toArray(),
            'reason' => $entry->reason,
            'created_at' => now(),
        ]);

        $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $entryDate,
            eventType: 'PENALTY_POINT_ADDED',
            eventLabel: 'Fault Credit Point',
            title: "Penalty Ledger: +{$total} fault pt(s) — {$rule->name}",
            reason: $entry->reason ?? $rule->name,
            changes: [
                ['field' => 'Rule', 'old' => '—', 'new' => $rule->name],
                ['field' => 'Points', 'old' => '0', 'new' => "+{$total} ({$qty} × {$unitPts})"],
            ],
            actor: $actor,
            targetUrl: '/teacher',
        );

        return $entry;
    }

    public function waiveEntry(FacultyPenaltyEntry $entry, string $reason, User $actor): FacultyPenaltyEntry
    {
        $old = $entry->toArray();
        $entry->update([
            'status' => 'WAIVED',
            'waived_reason' => trim($reason),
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
            'reason' => trim($reason),
            'created_at' => now(),
        ]);

        return $entry->fresh();
    }

    /**
     * Compute monthly negative-point carry-forward statements across faculty (e.g., 17 pts / 9 = 0.5 CL deducted, 8 carry).
     *
     * @return list<array<string, mixed>>
     */
    public function generateMonthlyLedgers(
        string $billingMonth,
        User $actor,
        ?int $campusId = null,
        bool $dispatchNotices = false,
    ): array {
        $policy = OperationalPolicy::current();
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')
            ->subMonth()
            ->format('Y-m');

        $faculties = Faculty::query()
            ->with(['user', 'homeCampus'])
            ->when($campusId !== null && $campusId > 0, fn ($q) => $q->where('home_campus_id', $campusId))
            ->orderBy('faculty_code')
            ->get();

        $results = [];
        DB::transaction(function () use ($faculties, $billingMonth, $prevMonth, $threshold, $actor, $dispatchNotices, &$results): void {
            foreach ($faculties as $faculty) {
                $openingCarry = (int) (FacultyPenaltyMonthlyLedger::query()
                    ->where('faculty_id', $faculty->id)
                    ->where('billing_month', $prevMonth)
                    ->value('closing_carry_forward_points') ?? 0);

                $monthPoints = (int) FacultyPenaltyEntry::query()
                    ->where('faculty_id', $faculty->id)
                    ->where('billing_month', $billingMonth)
                    ->where('status', 'ACTIVE')
                    ->sum('total_points');

                if ($openingCarry === 0 && $monthPoints === 0) {
                    continue;
                }

                $gross = $openingCarry + $monthPoints;
                $halfClUnits = intdiv($gross, $threshold);
                $clDeducted = round($halfClUnits * 0.5, 2);
                $closingCarry = $gross % $threshold;

                $ledger = FacultyPenaltyMonthlyLedger::query()->updateOrCreate(
                    [
                        'faculty_id' => $faculty->id,
                        'billing_month' => $billingMonth,
                    ],
                    [
                        'opening_carry_forward_points' => $openingCarry,
                        'month_fault_points' => $monthPoints,
                        'gross_points' => $gross,
                        'points_per_half_cl' => $threshold,
                        'half_cl_units' => $halfClUnits,
                        'cl_deducted' => $clDeducted,
                        'closing_carry_forward_points' => $closingCarry,
                        'cc_accounts' => true,
                        'generated_by_user_id' => $actor->id,
                    ],
                );

                if ($dispatchNotices && $halfClUnits > 0 && $ledger->notice_sent_at === null) {
                    $noticeBody = "Monthly Fault Point Statement ({$billingMonth}):\n"
                        ."Opening Carry-Forward: {$openingCarry} pts\n"
                        ."Current Month Fault Points: {$monthPoints} pts\n"
                        ."Gross Total: {$gross} pts (Rule: {$threshold} pts = 0.5 CL)\n"
                        ."CL Deduction Recommended: {$clDeducted} CL\n"
                        ."Carry-Forward to Next Month: {$closingCarry} pts\n\n"
                        ."CC: Accounts Department (Payroll / CL Deduction Record)";

                    $noticeDateStr = now('Asia/Kolkata')->toDateString();
                    TeacherNotice::query()->create([
                        'faculty_id' => $faculty->id,
                        'issued_by_user_id' => $actor->id,
                        'notice_date' => $noticeDateStr,
                        'week_start_date' => Carbon::parse($noticeDateStr, 'Asia/Kolkata')->startOfWeek(Carbon::MONDAY)->toDateString(),
                        'category' => 'CL_DEDUCTION_NOTICE',
                        'severity' => 'WARNING',
                        'title' => "Half-CL Deduction Notice — {$billingMonth} ({$clDeducted} CL, CC: Accounts)",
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
                        reason: "Gross {$gross} fault pts ({$threshold} pts = 0.5 CL). Carry-forward: {$closingCarry} pts. CC: Accounts.",
                        changes: [
                            ['field' => 'Gross Fault Pts', 'old' => (string) $openingCarry, 'new' => (string) $gross],
                            ['field' => 'CL Deducted', 'old' => '0', 'new' => "{$clDeducted} CL"],
                            ['field' => 'Next Carry-Forward', 'old' => '—', 'new' => "{$closingCarry} pts"],
                        ],
                        actor: $actor,
                        targetUrl: '/notices',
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
     * Build live penalty summary for a single faculty member (Teacher Portal & Admin view).
     *
     * @return array<string, mixed>
     */
    public function summaryForFaculty(int $facultyId, ?string $billingMonth = null): array
    {
        $month = $billingMonth ?: now('Asia/Kolkata')->format('Y-m');
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$month}-01", 'Asia/Kolkata')->subMonth()->format('Y-m');
        $policy = OperationalPolicy::current();
        $threshold = max(1, (int) ($policy->penalty_points_per_half_cl ?? 9));

        $openingCarry = (int) (FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $facultyId)
            ->where('billing_month', $prevMonth)
            ->value('closing_carry_forward_points') ?? 0);

        $entries = FacultyPenaltyEntry::query()
            ->where('faculty_id', $facultyId)
            ->where('billing_month', $month)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get();

        $activeMonthPts = (int) $entries->where('status', 'ACTIVE')->sum('total_points');
        $gross = $openingCarry + $activeMonthPts;
        $projectedHalfUnits = intdiv($gross, $threshold);
        $projectedCl = round($projectedHalfUnits * 0.5, 2);
        $projectedCarry = $gross % $threshold;

        return [
            'billing_month' => $month,
            'points_per_half_cl' => $threshold,
            'cycle_day' => (int) ($policy->penalty_cycle_day ?? 10),
            'opening_carry_forward_points' => $openingCarry,
            'month_fault_points' => $activeMonthPts,
            'gross_points' => $gross,
            'projected_cl_deduction' => $projectedCl,
            'projected_carry_forward_points' => $projectedCarry,
            'entries' => $entries->values()->all(),
        ];
    }

    public static function canManagePenalties(User $user): bool
    {
        return $user->isSuperAdmin() || $user->role === UserRole::ADMIN_HEAD;
    }
}
