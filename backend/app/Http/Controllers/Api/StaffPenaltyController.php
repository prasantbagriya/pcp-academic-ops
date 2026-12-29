<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\StaffPenaltyEntry;
use App\Models\StaffPenaltyMonthlyLedger;
use App\Models\StaffPenaltyRule;
use App\Models\User;
use App\Services\StaffPenaltyLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class StaffPenaltyController extends Controller
{
    public function __construct(
        private readonly StaffPenaltyLedgerService $penaltyService,
    ) {}

    public function rulesIndex(Request $request): JsonResponse
    {
        if (! Schema::hasTable('staff_penalty_rules')) {
            return response()->json(['success' => true, 'data' => []]);
        }
        StaffPenaltyRule::ensureDefaults();
        $role = strtoupper(trim((string) $request->query('target_role', '')));

        $rules = StaffPenaltyRule::query()
            ->when(
                in_array($role, ['FLOOR_INCHARGE', 'BUILDING_INCHARGE', 'SCHEDULER', 'ALL'], true),
                static fn ($q) => $q->where(static fn ($sq) => $sq->where('target_role', $role)->orWhere('target_role', 'ALL')),
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json(['success' => true, 'data' => $rules]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only Super Admin can create staff fault rules.'], 403);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_]+$/', 'unique:staff_penalty_rules,code'],
            'name' => ['required', 'string', 'min:3', 'max:140'],
            'target_role' => ['required', Rule::in(['FLOOR_INCHARGE', 'BUILDING_INCHARGE', 'SCHEDULER', 'ALL'])],
            'default_points' => ['required', 'integer', 'min:1', 'max:50'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $rule = StaffPenaltyRule::query()->create([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'target_role' => $data['target_role'],
            'default_points' => (int) $data['default_points'],
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'is_active' => true,
            'sort_order' => 200,
        ]);

        return response()->json(['success' => true, 'message' => 'Staff fault rule created.', 'data' => $rule], 201);
    }

    public function updateRule(Request $request, StaffPenaltyRule $rule): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only Super Admin can edit staff fault rules.'], 403);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:140'],
            'target_role' => ['sometimes', Rule::in(['FLOOR_INCHARGE', 'BUILDING_INCHARGE', 'SCHEDULER', 'ALL'])],
            'default_points' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $rule->update($data);

        return response()->json(['success' => true, 'message' => 'Staff fault rule updated.', 'data' => $rule->fresh()]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! StaffPenaltyLedgerService::canManage($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only Academic Head or Super Admin can manage staff fault entries.'], 403);
        }

        $rawMonth = trim((string) ($request->query('billing_month') ?: now('Asia/Kolkata')->format('Y-m')));
        if (! $this->isValidBillingMonth($rawMonth)) {
            return response()->json(['success' => false, 'message' => 'Invalid billing_month format. Use YYYY-MM (01–12).'], 422);
        }
        $billingMonth = $rawMonth;
        $wingCampusId = $user->wingRestrictedCampusId();
        $cfg = $this->penaltyService->policyConfig($billingMonth);

        if (! Schema::hasTable('staff_penalty_entries')) {
            return response()->json([
                'success' => true,
                'data' => ['entries' => [], 'monthly_ledgers' => [], 'policy' => $cfg],
            ]);
        }

        $entries = StaffPenaltyEntry::query()
            ->with([
                'recipient:id,name,role,campus_id,assigned_floor',
                'campus:id,code,name',
                'building:id,code,name',
                'recordedBy:id,name',
                'waivedBy:id,name',
                'staffNotice:id,reference_no,reply_status',
            ])
            ->where('billing_month', $billingMonth)
            ->when($wingCampusId !== null, static function ($q) use ($wingCampusId): void {
                $q->where(static function ($sub) use ($wingCampusId): void {
                    $sub->where('campus_id', $wingCampusId)
                        ->orWhereHas('building', fn ($bq) => $bq->where('campus_id', $wingCampusId))
                        ->orWhereHas('recipient', fn ($rq) => $rq->where('campus_id', $wingCampusId)
                            ->orWhereHas('assignedBuilding', fn ($bq) => $bq->where('campus_id', $wingCampusId))
                            ->orWhereHas('assignedBuildings', fn ($bq) => $bq->where('campus_id', $wingCampusId)));
                });
            })
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(static fn (StaffPenaltyEntry $e): array => [
                'id' => $e->id,
                'recipient_user_id' => $e->recipient_user_id,
                'recipient_name' => $e->recipient?->name,
                'recipient_role' => $e->recipient_role,
                'recipient_role_label' => $e->recipient?->role?->label() ?? $e->recipient_role,
                'campus_code' => $e->campus?->code,
                'building_code' => $e->building?->code,
                'entry_date' => $e->entry_date?->toDateString(),
                'billing_month' => $e->billing_month,
                'rule_code' => $e->rule_code,
                'rule_name' => $e->rule_name,
                'points' => $e->points,
                'quantity' => $e->quantity,
                'total_points' => $e->total_points,
                'source' => $e->source,
                'status' => $e->status,
                'reason' => $e->reason,
                'waived_reason' => $e->waived_reason,
                'notice_reference_no' => $e->staffNotice?->reference_no,
                'recorded_by_name' => $e->recordedBy?->name,
                'waived_by_name' => $e->waivedBy?->name,
            ])
            ->values()
            ->all();

        $ledgers = Schema::hasTable('staff_penalty_monthly_ledgers')
            ? StaffPenaltyMonthlyLedger::query()
                ->with(['recipient:id,name,role,campus_id', 'recipient.campus:id,code'])
                ->where('billing_month', $billingMonth)
                ->when($wingCampusId !== null, static function ($q) use ($wingCampusId): void {
                    $q->whereHas('recipient', static function ($uq) use ($wingCampusId): void {
                        $uq->where('campus_id', $wingCampusId)
                            ->orWhereHas('assignedBuilding', fn ($bq) => $bq->where('campus_id', $wingCampusId))
                            ->orWhereHas('assignedBuildings', fn ($bq) => $bq->where('campus_id', $wingCampusId));
                    });
                })
                ->orderBy('recipient_role')
                ->get()
                ->map(static fn (StaffPenaltyMonthlyLedger $l): array => [
                    'id' => $l->id,
                    'recipient_user_id' => $l->recipient_user_id,
                    'recipient_name' => $l->recipient?->name,
                    'recipient_role' => $l->recipient_role,
                    'recipient_role_label' => $l->recipient?->role?->label() ?? $l->recipient_role,
                    'campus_code' => $l->recipient?->campus?->code,
                    'billing_month' => $l->billing_month,
                    'opening_carry_forward_points' => $l->opening_carry_forward_points,
                    'month_fault_points' => $l->month_fault_points,
                    'gross_points' => $l->gross_points,
                    'points_per_half_cl' => $l->points_per_half_cl,
                    'half_cl_units' => $l->half_cl_units,
                    'cl_deducted' => (float) $l->cl_deducted,
                    'closing_carry_forward_points' => $l->closing_carry_forward_points,
                    'ca_status' => strtoupper((string) ($l->ca_status ?: 'DRAFT')),
                ])
                ->values()
                ->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'entries' => $entries,
                'monthly_ledgers' => $ledgers,
                'policy' => $cfg,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! StaffPenaltyLedgerService::canManage($actor)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'recipient_user_id' => ['required', 'integer', 'exists:users,id'],
            'staff_penalty_rule_id' => ['nullable', 'integer', 'exists:staff_penalty_rules,id'],
            'custom_rule_name' => ['nullable', 'string', 'max:140'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'points_override' => ['nullable', 'integer', 'min:1', 'max:50'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $recipient = User::query()->with(['assignedBuilding', 'assignedBuildings'])->findOrFail((int) $data['recipient_user_id']);
        if (! in_array($recipient->role, [UserRole::FLOOR_INCHARGE, UserRole::BUILDING_INCHARGE, UserRole::SCHEDULER], true)) {
            return response()->json(['success' => false, 'message' => 'Staff fault points apply only to Floor Incharge, Building Incharge, or OCS Scheduler accounts.'], 422);
        }

        $wingCampusId = $actor->wingRestrictedCampusId();
        if (! StaffPenaltyLedgerService::isStaffAllowedInWing($recipient, $wingCampusId)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing Admin can log staff faults only inside their assigned wing.'], 403);
        }

        $rule = ! empty($data['staff_penalty_rule_id'])
            ? StaffPenaltyRule::query()->find((int) $data['staff_penalty_rule_id'])
            : null;
        if ($rule === null && trim((string) ($data['custom_rule_name'] ?? '')) === '') {
            return response()->json(['success' => false, 'message' => 'Select a staff fault rule or enter a custom fault name.'], 422);
        }

        $entry = $this->penaltyService->recordManualFault(
            recipient: $recipient,
            actor: $actor,
            entryDate: (string) $data['entry_date'],
            quantity: (int) ($data['quantity'] ?? 1),
            reason: (string) $data['reason'],
            rule: $rule,
            pointsOverride: isset($data['points_override']) ? (int) $data['points_override'] : null,
            customRuleName: $data['custom_rule_name'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Staff fault point entry saved.',
            'data' => $entry,
        ], 201);
    }

    public function waive(Request $request, StaffPenaltyEntry $entry): JsonResponse
    {
        $actor = $request->user();
        if (! StaffPenaltyLedgerService::canManage($actor)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        $wingCampusId = $actor->wingRestrictedCampusId();
        $entry->loadMissing(['recipient.assignedBuilding', 'recipient.assignedBuildings', 'building']);
        $allowedInWing = $wingCampusId === null
            || (int) ($entry->campus_id ?? 0) === $wingCampusId
            || (int) ($entry->building?->campus_id ?? 0) === $wingCampusId
            || ($entry->recipient !== null && StaffPenaltyLedgerService::isStaffAllowedInWing($entry->recipient, $wingCampusId));
        if (! $allowedInWing) {
            return response()->json(['success' => false, 'message' => 'Forbidden: entry belongs to another wing.'], 403);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $waiveReason = trim($data['reason']);
        $errorResponse = null;

        DB::transaction(function () use ($entry, $actor, $waiveReason, &$errorResponse): void {
            $locked = StaffPenaltyEntry::query()->whereKey($entry->id)->lockForUpdate()->first();
            if ($locked === null) {
                $errorResponse = response()->json(['success' => false, 'message' => 'Staff fault entry not found.'], 404);

                return;
            }
            if (strtoupper((string) $locked->status) === 'WAIVED') {
                $errorResponse = response()->json(['success' => false, 'message' => 'This staff fault entry has already been waived.'], 409);

                return;
            }
            if (Schema::hasTable('staff_penalty_monthly_ledgers')) {
                $isLockedByCa = StaffPenaltyMonthlyLedger::query()
                    ->where('recipient_user_id', $locked->recipient_user_id)
                    ->where('billing_month', $locked->billing_month)
                    ->whereIn('ca_status', ['SENT_TO_CA', 'APPROVED'])
                    ->exists();
                if ($isLockedByCa) {
                    $errorResponse = response()->json(['success' => false, 'message' => 'Cannot waive: monthly statement for this staff member is already sent to CA or approved.'], 422);

                    return;
                }
            }

            $oldStatus = $locked->status;
            $locked->update([
                'status' => 'WAIVED',
                'waived_by_user_id' => $actor->id,
                'waived_at' => now(),
                'waived_reason' => $waiveReason,
            ]);

            AuditTrail::query()->create([
                'actor_user_id' => $actor->id,
                'entity_type' => 'StaffPenaltyEntry',
                'entity_id' => $locked->id,
                'action' => 'STAFF_PENALTY_WAIVED',
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'WAIVED', 'waived_reason' => $waiveReason],
                'reason' => $waiveReason,
            ]);

            $this->penaltyService->refreshDraftMonthlyLedger($locked->recipient_user_id, $locked->billing_month);
        });

        if ($errorResponse !== null) {
            return $errorResponse;
        }

        return response()->json(['success' => true, 'message' => 'Staff fault entry waived.', 'data' => $entry->fresh()]);
    }

    public function generateMonthly(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! StaffPenaltyLedgerService::canManage($actor)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'billing_month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        try {
            $results = $this->penaltyService->generateMonthlyLedgers(
                billingMonth: (string) $data['billing_month'],
                actor: $actor,
                campusId: $actor->wingRestrictedCampusId(),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        $cfg = $this->penaltyService->policyConfig();

        return response()->json([
            'success' => true,
            'message' => $cfg['enabled']
                ? 'Staff monthly CL deduction statements generated.'
                : 'Staff monthly point statements generated (CL Deduction is OFF — 0 CL deducted).',
            'data' => $results,
            'policy' => $cfg,
        ]);
    }

    public function selfSummary(Request $request): JsonResponse
    {
        $month = trim((string) ($request->query('billing_month') ?: now('Asia/Kolkata')->format('Y-m')));
        if (! $this->isValidBillingMonth($month)) {
            return response()->json(['success' => false, 'message' => 'Invalid billing_month format. Use YYYY-MM (01–12).'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $this->penaltyService->summaryForUser($request->user(), $month),
        ]);
    }

    public function downloadNoticePdf(Request $request, User $user): Response
    {
        $actor = $request->user();
        $isSelf = (int) $actor->id === (int) $user->id;
        $canManage = StaffPenaltyLedgerService::canManage($actor) || $actor->hasPermission('ca_payroll_approval');
        if (! $isSelf && ! $canManage) {
            abort(403, 'Forbidden: cannot access another staff member statement.');
        }

        $user->loadMissing(['assignedBuilding', 'assignedBuildings']);
        $wingCampusId = $actor->wingRestrictedCampusId();
        if (! $isSelf && ! StaffPenaltyLedgerService::isStaffAllowedInWing($user, $wingCampusId)) {
            abort(403, 'Forbidden: staff member belongs to another wing.');
        }

        $month = trim((string) ($request->query('billing_month') ?: now('Asia/Kolkata')->format('Y-m')));
        if (! $this->isValidBillingMonth($month)) {
            abort(422, 'Invalid billing_month format. Use YYYY-MM (01–12).');
        }
        $ledger = Schema::hasTable('staff_penalty_monthly_ledgers')
            ? StaffPenaltyMonthlyLedger::query()
                ->where('recipient_user_id', $user->id)
                ->where('billing_month', $month)
                ->first()
            : null;

        $noticeData = $this->penaltyService->buildNoticePdfData($user, $month, $ledger);
        $pdf = Pdf::loadView('pdf.staff_cl_deduction_notice', ['notice' => $noticeData])
            ->setPaper('a4', 'portrait');

        $roleCode = preg_replace('/[^A-Za-z0-9]/', '', (string) ($user->role?->value ?? 'STAFF')) ?: 'STAFF';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"PCP_Staff_CL_Statement_{$roleCode}_{$user->id}_{$month}.pdf\"",
        ]);
    }

    private function isValidBillingMonth(string $month): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1;
    }
}
