<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\OperationalPolicy;
use App\Models\StaffPenaltyEntry;
use App\Models\StaffPenaltyMonthlyLedger;
use App\Models\StaffPenaltyRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StaffPenaltyLedgerService
{
    public static function canManage(User $user): bool
    {
        return $user->isSuperAdmin() || $user->isAcademicHead();
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     */
    public static function isStaffAllowedInWing(User $staff, int|array|null $wingCampusIds): bool
    {
        if ($wingCampusIds === null) {
            return true;
        }
        $ids = array_values(array_unique(array_map('intval', is_array($wingCampusIds) ? $wingCampusIds : [$wingCampusIds])));
        if ($ids === []) {
            return false;
        }
        $staff->loadMissing(['assignedBuilding', 'assignedBuildings']);
        if (in_array((int) ($staff->campus_id ?? 0), $ids, true)) {
            return true;
        }
        if ($staff->assignedBuilding !== null && in_array((int) $staff->assignedBuilding->campus_id, $ids, true)) {
            return true;
        }

        return $staff->assignedBuildings->contains(static fn ($b): bool => in_array((int) $b->campus_id, $ids, true));
    }

    /**
     * @return array{enabled: bool, points_per_half_cl: int, cl_step: float, carry_forward_enabled: bool, cycle_day: int}
     */
    public function policyConfig(?string $billingMonth = null): array
    {
        $policy = $billingMonth !== null
            ? OperationalPolicy::forBillingMonth($billingMonth)
            : OperationalPolicy::current();

        return [
            'enabled' => Schema::hasColumn('operational_policies', 'staff_cl_deduction_enabled')
                ? (bool) ($policy->staff_cl_deduction_enabled ?? false)
                : false,
            'points_per_half_cl' => Schema::hasColumn('operational_policies', 'staff_penalty_points_per_half_cl')
                ? max(1, (int) ($policy->staff_penalty_points_per_half_cl ?? 9))
                : 9,
            'cl_step' => Schema::hasColumn('operational_policies', 'staff_penalty_cl_step')
                ? max(0.25, (float) ($policy->staff_penalty_cl_step ?? 0.50))
                : 0.50,
            'carry_forward_enabled' => Schema::hasColumn('operational_policies', 'staff_penalty_carry_forward_enabled')
                ? (bool) ($policy->staff_penalty_carry_forward_enabled ?? true)
                : true,
            'cycle_day' => Schema::hasColumn('operational_policies', 'staff_penalty_cycle_day')
                ? max(1, min(28, (int) ($policy->staff_penalty_cycle_day ?? 10)))
                : 10,
        ];
    }

    public function recordManualFault(
        User $recipient,
        User $actor,
        string $entryDate,
        int $quantity,
        string $reason,
        ?StaffPenaltyRule $rule = null,
        ?int $pointsOverride = null,
        ?string $customRuleName = null,
        ?int $staffNoticeId = null,
        string $source = 'MANUAL',
        string $status = 'ACTIVE',
    ): StaffPenaltyEntry {
        $recipient->loadMissing(['assignedBuilding', 'assignedBuildings']);
        $primaryBld = $recipient->assignedBuilding ?? $recipient->assignedBuildings->first();
        $campusId = $recipient->campus_id ?? $primaryBld?->campus_id;
        $qty = max(1, min(100, $quantity));
        $unitPts = $pointsOverride !== null
            ? max(1, min(50, $pointsOverride))
            : max(1, (int) ($rule?->default_points ?? 1));
        $billingMonth = substr($entryDate, 0, 7);

        $entry = StaffPenaltyEntry::query()->create([
            'recipient_user_id' => $recipient->id,
            'recipient_role' => $recipient->role?->value ?? 'FLOOR_INCHARGE',
            'campus_id' => $campusId,
            'building_id' => $primaryBld?->id,
            'staff_penalty_rule_id' => $rule?->id,
            'staff_notice_id' => $staffNoticeId,
            'rule_code' => $rule?->code ?: 'STAFF_CUSTOM_FAULT',
            'rule_name' => $rule?->name ?: mb_substr(trim((string) $customRuleName), 0, 140) ?: 'Operational Fault',
            'entry_date' => $entryDate,
            'billing_month' => $billingMonth,
            'quantity' => $qty,
            'points' => $unitPts,
            'total_points' => $qty * $unitPts,
            'source' => $source,
            'status' => $status,
            'reason' => trim($reason),
            'recorded_by_user_id' => $actor->id,
            'approved_by_user_id' => $status === 'ACTIVE' ? $actor->id : null,
            'approved_at' => $status === 'ACTIVE' ? now() : null,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'StaffPenaltyEntry',
            'entity_id' => $entry->id,
            'action' => 'STAFF_PENALTY_RECORDED',
            'old_values' => null,
            'new_values' => $entry->toArray(),
            'reason' => $entry->reason,
        ]);

        $this->refreshDraftMonthlyLedger($recipient->id, $billingMonth);

        return $entry;
    }

    /**
     * Generate or recalculate monthly statements for Floor Incharge, Building Incharge & OCS Scheduler.
     * When staff_cl_deduction_enabled is FALSE (default), points are totaled cleanly with 0 CL deducted.
     *
     * @param  int|list<int>|null  $campusId
     * @return list<array<string, mixed>>
     */
    public function generateMonthlyLedgers(
        string $billingMonth,
        User $actor,
        int|array|null $campusId = null,
    ): array {
        $currentIstMonth = now('Asia/Kolkata')->format('Y-m');
        if ($billingMonth > $currentIstMonth) {
            throw new \InvalidArgumentException("Cannot generate monthly statements for a future month ({$billingMonth}).");
        }

        $cfg = $this->policyConfig($billingMonth);
        $enabled = $cfg['enabled'];
        $threshold = $cfg['points_per_half_cl'];
        $clStep = $cfg['cl_step'];
        $carryEnabled = $enabled && $cfg['carry_forward_enabled'];
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')
            ->subMonth()
            ->format('Y-m');

        $campusIds = is_array($campusId)
            ? array_values(array_unique(array_filter(array_map('intval', $campusId), static fn (int $id): bool => $id > 0)))
            : ($campusId !== null && $campusId > 0 ? [$campusId] : null);
        if (is_array($campusId) && $campusIds === []) {
            $campusIds = [-1];
        }

        $staffUsers = User::query()
            ->with(['campus:id,code,name', 'assignedBuilding:id,code,name,campus_id', 'assignedBuildings:id,code,name,campus_id'])
            ->whereIn('role', [
                UserRole::FLOOR_INCHARGE->value,
                UserRole::BUILDING_INCHARGE->value,
                UserRole::SCHEDULER->value,
                UserRole::QA_MANAGER->value,
            ])
            ->when($campusIds !== null, static function ($q) use ($campusIds): void {
                $q->where(static function ($sub) use ($campusIds): void {
                    $sub->whereIn('campus_id', $campusIds)
                        ->orWhereHas('assignedBuilding', fn ($bq) => $bq->whereIn('campus_id', $campusIds))
                        ->orWhereHas('assignedBuildings', fn ($bq) => $bq->whereIn('campus_id', $campusIds));
                });
            })
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        if ($staffUsers->isEmpty()) {
            return [];
        }

        $userIds = $staffUsers->pluck('id')->all();
        $results = [];

        $hasLedgerRuleCols = Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_step')
            && Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_deduction_enabled')
            && Schema::hasColumn('staff_penalty_monthly_ledgers', 'carry_forward_enabled');
        DB::transaction(function () use ($staffUsers, $userIds, $billingMonth, $prevMonth, $enabled, $threshold, $clStep, $carryEnabled, $hasLedgerRuleCols, $actor, &$results): void {
            $existingByUser = StaffPenaltyMonthlyLedger::query()
                ->whereIn('recipient_user_id', $userIds)
                ->where('billing_month', $billingMonth)
                ->lockForUpdate()
                ->get()
                ->keyBy('recipient_user_id');

            $openingByUser = $carryEnabled
                ? StaffPenaltyMonthlyLedger::query()
                    ->whereIn('recipient_user_id', $userIds)
                    ->where('billing_month', $prevMonth)
                    ->pluck('closing_carry_forward_points', 'recipient_user_id')
                    ->all()
                : [];

            $monthPtsByUser = StaffPenaltyEntry::query()
                ->whereIn('recipient_user_id', $userIds)
                ->where('billing_month', $billingMonth)
                ->where('status', 'ACTIVE')
                ->selectRaw('recipient_user_id, COALESCE(SUM(total_points), 0) AS total_pts')
                ->groupBy('recipient_user_id')
                ->pluck('total_pts', 'recipient_user_id')
                ->all();

            foreach ($staffUsers as $staff) {
                $existing = $existingByUser->get($staff->id);
                if ($existing !== null && in_array(strtoupper((string) $existing->ca_status), ['SENT_TO_CA', 'APPROVED'], true)) {
                    $results[] = $this->serializeLedger($existing, $staff);
                    continue;
                }

                $opening = $carryEnabled ? (int) ($openingByUser[$staff->id] ?? 0) : 0;
                $monthPts = (int) ($monthPtsByUser[$staff->id] ?? 0);

                if ($opening === 0 && $monthPts === 0 && $existing === null) {
                    continue;
                }

                $gross = $opening + $monthPts;
                $halfUnits = $enabled ? intdiv($gross, $threshold) : 0;
                $clDeducted = $enabled ? round($halfUnits * $clStep, 2) : 0.0;
                $closingCarry = $carryEnabled ? ($gross % $threshold) : 0;

                $payload = [
                    'recipient_role' => $staff->role?->value ?? 'FLOOR_INCHARGE',
                    'opening_carry_forward_points' => $opening,
                    'month_fault_points' => $monthPts,
                    'gross_points' => $gross,
                    'points_per_half_cl' => $threshold,
                    'half_cl_units' => $halfUnits,
                    'cl_deducted' => $clDeducted,
                    'closing_carry_forward_points' => $closingCarry,
                    'generated_by_user_id' => $actor->id,
                ];
                if ($hasLedgerRuleCols) {
                    $payload['cl_deduction_enabled'] = $enabled;
                    $payload['cl_step'] = $clStep;
                    $payload['carry_forward_enabled'] = $carryEnabled;
                }

                if ($existing !== null) {
                    $existing->update($payload);
                    $ledger = $existing;
                } else {
                    $ledger = StaffPenaltyMonthlyLedger::query()->create(array_merge([
                        'recipient_user_id' => $staff->id,
                        'billing_month' => $billingMonth,
                        'ca_status' => 'DRAFT',
                    ], $payload));
                }

                $results[] = $this->serializeLedger($ledger, $staff);
            }
        });

        return $results;
    }

    public function refreshDraftMonthlyLedger(int $recipientUserId, string $billingMonth): void
    {
        if (! Schema::hasTable('staff_penalty_monthly_ledgers')) {
            return;
        }
        $ledger = StaffPenaltyMonthlyLedger::query()
            ->where('recipient_user_id', $recipientUserId)
            ->where('billing_month', $billingMonth)
            ->first();
        if ($ledger === null || in_array(strtoupper((string) $ledger->ca_status), ['SENT_TO_CA', 'APPROVED'], true)) {
            return;
        }

        $cfg = $this->policyConfig($billingMonth);
        $enabled = $cfg['enabled'];
        $threshold = $cfg['points_per_half_cl'];
        $clStep = $cfg['cl_step'];
        $carryEnabled = $enabled && $cfg['carry_forward_enabled'];

        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')
            ->subMonth()
            ->format('Y-m');
        $opening = $carryEnabled
            ? (int) (StaffPenaltyMonthlyLedger::query()
                ->where('recipient_user_id', $recipientUserId)
                ->where('billing_month', $prevMonth)
                ->value('closing_carry_forward_points') ?? 0)
            : 0;
        $monthPts = (int) StaffPenaltyEntry::query()
            ->where('recipient_user_id', $recipientUserId)
            ->where('billing_month', $billingMonth)
            ->where('status', 'ACTIVE')
            ->sum('total_points');

        $gross = $opening + $monthPts;
        $halfUnits = $enabled ? intdiv($gross, $threshold) : 0;

        $updatePayload = [
            'opening_carry_forward_points' => $opening,
            'month_fault_points' => $monthPts,
            'gross_points' => $gross,
            'points_per_half_cl' => $threshold,
            'half_cl_units' => $halfUnits,
            'cl_deducted' => $enabled ? round($halfUnits * $clStep, 2) : 0.0,
            'closing_carry_forward_points' => $carryEnabled ? ($gross % $threshold) : 0,
        ];
        if (Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_step')) {
            $updatePayload['cl_deduction_enabled'] = $enabled;
            $updatePayload['cl_step'] = $clStep;
            $updatePayload['carry_forward_enabled'] = $carryEnabled;
        }
        $ledger->update($updatePayload);
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryForUser(User $recipient, ?string $billingMonth = null): array
    {
        $month = $billingMonth ?: now('Asia/Kolkata')->format('Y-m');
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$month}-01", 'Asia/Kolkata')->subMonth()->format('Y-m');
        $cfg = $this->policyConfig($month);
        $enabled = $cfg['enabled'];
        $threshold = $cfg['points_per_half_cl'];
        $clStep = $cfg['cl_step'];
        $carryEnabled = $enabled && $cfg['carry_forward_enabled'];

        if (! Schema::hasTable('staff_penalty_entries')) {
            return [
                'recipient_user_id' => $recipient->id,
                'billing_month' => $month,
                'staff_cl_deduction_enabled' => $enabled,
                'points_per_half_cl' => $threshold,
                'penalty_cl_step' => $clStep,
                'carry_forward_enabled' => $carryEnabled,
                'cycle_day' => $cfg['cycle_day'],
                'opening_carry_forward_points' => 0,
                'month_fault_points' => 0,
                'gross_points' => 0,
                'projected_cl_deduction' => 0.0,
                'projected_carry_forward_points' => 0,
                'entries' => [],
            ];
        }

        $opening = ($carryEnabled && Schema::hasTable('staff_penalty_monthly_ledgers'))
            ? (int) (StaffPenaltyMonthlyLedger::query()
                ->where('recipient_user_id', $recipient->id)
                ->where('billing_month', $prevMonth)
                ->value('closing_carry_forward_points') ?? 0)
            : 0;
        $savedLedger = Schema::hasTable('staff_penalty_monthly_ledgers')
            ? StaffPenaltyMonthlyLedger::query()
                ->where('recipient_user_id', $recipient->id)
                ->where('billing_month', $month)
                ->first()
            : null;
        if ($savedLedger !== null && in_array(strtoupper((string) ($savedLedger->ca_status ?? 'DRAFT')), ['SENT_TO_CA', 'APPROVED'], true)) {
            $threshold = max(1, (int) ($savedLedger->points_per_half_cl ?? $threshold));
            if (Schema::hasColumn('staff_penalty_monthly_ledgers', 'cl_deduction_enabled')) {
                $enabled = (bool) ($savedLedger->cl_deduction_enabled ?? $enabled);
                $clStep = max(0.25, (float) ($savedLedger->cl_step ?? $clStep));
                $carryEnabled = $enabled && (bool) ($savedLedger->carry_forward_enabled ?? $carryEnabled);
            }
            $opening = (int) ($savedLedger->opening_carry_forward_points ?? $opening);
        }

        $entries = StaffPenaltyEntry::query()
            ->where('recipient_user_id', $recipient->id)
            ->where('billing_month', $month)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get();

        $activePts = (int) $entries->where('status', 'ACTIVE')->sum('total_points');
        $gross = $opening + $activePts;
        $halfUnits = $enabled ? intdiv($gross, $threshold) : 0;

        return [
            'recipient_user_id' => $recipient->id,
            'billing_month' => $month,
            'staff_cl_deduction_enabled' => $enabled,
            'points_per_half_cl' => $threshold,
            'penalty_cl_step' => $clStep,
            'carry_forward_enabled' => $carryEnabled,
            'cycle_day' => $cfg['cycle_day'],
            'opening_carry_forward_points' => $opening,
            'month_fault_points' => $activePts,
            'gross_points' => $gross,
            'projected_cl_deduction' => $enabled ? round($halfUnits * $clStep, 2) : 0.0,
            'projected_carry_forward_points' => $carryEnabled ? ($gross % $threshold) : 0,
            'entries' => $entries->whereIn('status', ['ACTIVE', 'WAIVED'])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildNoticePdfData(User $recipient, string $billingMonth, ?StaffPenaltyMonthlyLedger $ledger = null): array
    {
        $recipient->loadMissing(['campus:id,code,name', 'assignedBuilding:id,code,name,campus_id', 'assignedBuildings:id,code,name,campus_id']);
        $cfg = $this->policyConfig($billingMonth);
        $enabled = $cfg['enabled'];
        $threshold = $cfg['points_per_half_cl'];
        $clStep = $cfg['cl_step'];
        $carryEnabled = $enabled && $cfg['carry_forward_enabled'];
        $prevMonth = Carbon::createFromFormat('Y-m-d', "{$billingMonth}-01", 'Asia/Kolkata')->subMonth()->format('Y-m');

        $entries = StaffPenaltyEntry::query()
            ->where('recipient_user_id', $recipient->id)
            ->where('billing_month', $billingMonth)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        if ($ledger !== null) {
            $ledger->loadMissing(['caReviewedBy:id,name']);
            $opening = (int) $ledger->opening_carry_forward_points;
            $monthPts = (int) $ledger->month_fault_points;
            $gross = (int) $ledger->gross_points;
            $clDeducted = (float) $ledger->cl_deducted;
            $closing = (int) $ledger->closing_carry_forward_points;
            $ruleThreshold = (int) $ledger->points_per_half_cl;
            $caStatus = strtoupper((string) ($ledger->ca_status ?: 'DRAFT'));
            // Use ledger-frozen rule settings so future same-month edits never rewrite issued/approved PDFs.
            if ($ledger->getAttribute('cl_step') !== null) {
                $clStep = max(0.25, (float) $ledger->getAttribute('cl_step'));
            }
            if ($ledger->getAttribute('carry_forward_enabled') !== null) {
                $carryEnabled = (bool) $ledger->getAttribute('carry_forward_enabled');
            }
            if ($ledger->getAttribute('cl_deduction_enabled') !== null) {
                $enabled = (bool) $ledger->getAttribute('cl_deduction_enabled');
            }
        } else {
            $opening = $carryEnabled
                ? (int) (StaffPenaltyMonthlyLedger::query()
                    ->where('recipient_user_id', $recipient->id)
                    ->where('billing_month', $prevMonth)
                    ->value('closing_carry_forward_points') ?? 0)
                : 0;
            $monthPts = (int) $entries->where('status', 'ACTIVE')->sum('total_points');
            $gross = $opening + $monthPts;
            $halfUnits = $enabled ? intdiv($gross, $threshold) : 0;
            $clDeducted = $enabled ? round($halfUnits * $clStep, 2) : 0.0;
            $closing = $carryEnabled ? ($gross % $threshold) : 0;
            $ruleThreshold = $threshold;
            $caStatus = $enabled ? 'PROVISIONAL' : 'TRACKING_ONLY';
        }

        $blds = $recipient->assignedBuildings->isNotEmpty()
            ? $recipient->assignedBuildings
            : ($recipient->assignedBuilding ? collect([$recipient->assignedBuilding]) : collect());
        $bldCodes = $blds->pluck('code')->filter()->implode(', ');
        $scopeParts = array_filter([
            $recipient->campus?->code,
            $bldCodes !== '' ? "Bldg: {$bldCodes}" : null,
            $recipient->assigned_floor ? "Floor: {$recipient->assigned_floor}" : null,
        ]);

        return [
            'staff' => [
                'name' => $recipient->name,
                'role_label' => $recipient->role?->label() ?? 'Operational Staff',
                'scope_line' => $scopeParts !== [] ? implode(' · ', $scopeParts) : 'PCP Operations',
                'campus_name' => $recipient->campus?->name ?? 'All Campuses',
            ],
            'billing_month' => $billingMonth,
            'cl_deduction_enabled' => $enabled,
            'opening_carry_forward_points' => $opening,
            'month_fault_points' => $monthPts,
            'gross_points' => $gross,
            'points_per_half_cl' => $ruleThreshold,
            'cl_step' => $clStep,
            'carry_forward_enabled' => $carryEnabled,
            'cl_deducted' => $clDeducted,
            'closing_carry_forward_points' => $closing,
            'ca_status' => $caStatus,
            'ca_reviewed_by' => $ledger?->caReviewedBy?->name,
            'ca_reviewed_at' => $ledger?->ca_reviewed_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A').($ledger?->ca_reviewed_at ? ' IST' : ''),
            'ca_remarks' => $ledger?->ca_remarks,
            'custom_ah_note' => $ledger?->custom_ah_note,
            'entries' => $entries->whereIn('status', ['ACTIVE', 'WAIVED'])->values()->all(),
            'generated_at' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLedger(StaffPenaltyMonthlyLedger $l, User $staff): array
    {
        return [
            'id' => $l->id,
            'recipient_user_id' => $l->recipient_user_id,
            'recipient_name' => $staff->name,
            'recipient_role' => $l->recipient_role,
            'recipient_role_label' => $staff->role?->label() ?? $l->recipient_role,
            'campus_code' => $staff->campus?->code,
            'billing_month' => $l->billing_month,
            'opening_carry_forward_points' => $l->opening_carry_forward_points,
            'month_fault_points' => $l->month_fault_points,
            'gross_points' => $l->gross_points,
            'points_per_half_cl' => $l->points_per_half_cl,
            'half_cl_units' => $l->half_cl_units,
            'cl_deducted' => (float) $l->cl_deducted,
            'closing_carry_forward_points' => $l->closing_carry_forward_points,
            'ca_status' => strtoupper((string) ($l->ca_status ?: 'DRAFT')),
        ];
    }
}
