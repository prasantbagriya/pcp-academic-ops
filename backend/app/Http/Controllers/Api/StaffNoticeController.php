<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\NoticeTemplate;
use App\Models\StaffNotice;
use App\Models\StaffPenaltyEntry;
use App\Models\StaffPenaltyRule;
use App\Models\User;
use App\Services\DualNotificationService;
use App\Services\NoticeTemplateService;
use App\Services\ResolutionWindowService;
use App\Services\StaffNoticeDispatchService;
use App\Services\StaffPenaltyLedgerService;
use App\Services\TeacherReportPdfService;
use App\Support\NoticeHtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class StaffNoticeController extends Controller
{
    public function __construct(
        private readonly NoticeTemplateService $templateService,
        private readonly StaffNoticeDispatchService $dispatchService,
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly DualNotificationService $notificationService,
    ) {}

    public function recipients(Request $request): JsonResponse
    {
        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $roleFilter = strtoupper(trim((string) $request->query('role', '')));
        $allowedRoles = NoticeTemplate::STAFF_TARGET_ROLES;
        $roles = in_array($roleFilter, $allowedRoles, true) ? [$roleFilter] : $allowedRoles;

        $users = User::query()
            ->with(['campus:id,code,name', 'assignedBuilding:id,code,name,campus_id', 'assignedBuildings:id,code,name,campus_id'])
            ->where('is_active', true)
            ->whereIn('role', $roles)
            ->when($wingCampusIds !== null, static function ($q) use ($wingCampusIds): void {
                $q->where(static function ($sub) use ($wingCampusIds): void {
                    $sub->whereIn('campus_id', $wingCampusIds)
                        ->orWhereHas('assignedBuilding', fn ($bq) => $bq->whereIn('campus_id', $wingCampusIds))
                        ->orWhereHas('assignedBuildings', fn ($bq) => $bq->whereIn('campus_id', $wingCampusIds));
                });
            })
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $users->map(static function (User $u): array {
                $buildings = $u->assignedBuildings->isNotEmpty()
                    ? $u->assignedBuildings
                    : ($u->assignedBuilding ? collect([$u->assignedBuilding]) : collect());
                $primaryBld = $buildings->first();
                $effectiveCampusId = $u->campus_id ?? $primaryBld?->campus_id;

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role' => $u->role?->value ?? '',
                    'role_label' => $u->role?->label() ?? '',
                    'campus_id' => $effectiveCampusId ? (int) $effectiveCampusId : null,
                    'campus_code' => $u->campus?->code,
                    'campus_name' => $u->campus?->name,
                    'building_id' => $primaryBld?->id ? (int) $primaryBld->id : null,
                    'building_code' => $primaryBld?->code,
                    'building_name' => $primaryBld?->name,
                    'building_codes' => $buildings->pluck('code')->filter()->values()->all(),
                    'assigned_floor' => $u->assigned_floor,
                    'phone' => $u->phone,
                    'email' => $u->email,
                ];
            })->values()->all(),
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if (! Schema::hasTable('staff_notices')) {
            return response()->json([
                'success' => true,
                'active_count' => 0,
                'pending_objections_count' => 0,
                'rejected_count' => 0,
                'data' => [],
            ]);
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $roleFilter = strtoupper(trim((string) $request->query('recipient_role', '')));
        $userId = $request->query('recipient_user_id');
        $replyStatus = $request->query('reply_status');
        $todayIst = now('Asia/Kolkata')->toDateString();

        $baseQuery = StaffNotice::query()
            ->when($wingCampusIds !== null, fn ($q) => $q->visibleInWings($wingCampusIds))
            ->when(in_array($roleFilter, NoticeTemplate::STAFF_TARGET_ROLES, true), fn ($q) => $q->where('recipient_role', $roleFilter))
            ->when(is_numeric($userId), fn ($q) => $q->where('recipient_user_id', (int) $userId));

        $activeCount = (clone $baseQuery)->activeForProfileAndReports()->count();
        $pendingObjectionsCount = (clone $baseQuery)->where('reply_status', 'OBJECTION_PENDING')->count();
        $rejectedCount = (clone $baseQuery)->whereIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED'])->count();

        $query = $baseQuery
            ->with([
                'campus.academicHeadUser',
                'building:id,code,name,campus_id',
                'recipient:id,name,role,assigned_floor,campus_id,phone,email',
                'issuer:id,name',
                'ahReviewer:id,name',
                'template:id,name,slug,target_role',
            ])
            ->orderByRaw("CASE WHEN reply_status = 'OBJECTION_PENDING' THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        if ($replyStatus === 'NOTICE_REJECTED') {
            $query->whereIn('reply_status', ['NOTICE_REJECTED', 'OBJECTION_APPROVED']);
        } elseif ($replyStatus === 'ALL') {
            // Include all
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
            'data' => $query->limit(100)->get()->map(fn (StaffNotice $n): array => $n->serializeForApi($todayIst))->values()->all(),
        ]);
    }

    public function nextReference(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'recipient_role' => ['nullable', 'in:FLOOR_INCHARGE,BUILDING_INCHARGE,SCHEDULER,QA_MANAGER'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'template_id' => ['nullable', 'integer', 'exists:notice_templates,id'],
        ]);

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $recipient = ! empty($data['recipient_user_id'])
            ? User::query()->with(['campus', 'assignedBuilding', 'assignedBuildings'])->find((int) $data['recipient_user_id'])
            : null;
        if ($recipient !== null && ! $this->isStaffAllowedForWing($recipient, $wingCampusIds)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: recipient belongs to another wing.'], 403);
        }
        if ($wingCampusIds !== null && isset($data['campus_id']) && ! in_array((int) $data['campus_id'], $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: campus is outside your assigned wing(s).'], 403);
        }
        $campusId = (isset($data['campus_id']) ? (int) $data['campus_id'] : null)
            ?? $recipient?->campus_id
            ?? $recipient?->assignedBuilding?->campus_id
            ?? ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null);
        $targetRole = (string) ($data['recipient_role'] ?? $recipient?->role?->value ?? 'FLOOR_INCHARGE');

        $tpl = ! empty($data['template_id']) ? NoticeTemplate::query()->find((int) $data['template_id']) : null;
        $defaultPrefix = match ($targetRole) {
            'BUILDING_INCHARGE' => 'No./AHO-BI/',
            'SCHEDULER' => 'No./AHO-OCS/',
            'QA_MANAGER' => 'No./AHO-QA/',
            default => 'No./AHO-FI/',
        };
        $prefix = ($tpl !== null && trim((string) $tpl->reference_prefix) !== '')
            ? trim((string) $tpl->reference_prefix)
            : $defaultPrefix;

        return response()->json([
            'success' => true,
            'data' => $this->templateService->previewReferenceMetaForStaff(
                prefix: $prefix,
                recipientUserId: $recipient?->id,
                campusId: $campusId ? (int) $campusId : null,
                targetRole: $targetRole,
            ),
        ]);
    }

    public function previewPdf(Request $request): Response|JsonResponse
    {
        $data = $this->validateComposePayload($request);
        $targetIds = $this->resolveRecipientIds($data);
        if ($targetIds === []) {
            return response()->json(['success' => false, 'message' => 'Select a staff recipient to preview.'], 422);
        }

        $recipient = User::query()->with(['campus', 'assignedBuilding.campus', 'assignedBuildings.campus'])->findOrFail($targetIds[0]);
        if (! $this->isValidStaffRecipient($recipient)) {
            return response()->json(['success' => false, 'message' => 'Selected user is not a Floor Incharge, Building Incharge, Scheduler, or Q & A Manager.'], 422);
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        if (! $this->isStaffAllowedForWing($recipient, $wingCampusIds)) {
            abort(403, 'Forbidden: Wing Admin can preview notices only for staff in their assigned wing(s).');
        }
        if ($tplError = $this->validateTemplateForStaff(
            isset($data['template_id']) ? (int) $data['template_id'] : null,
            (string) ($recipient->role?->value ?? ''),
            $wingCampusIds,
        )) {
            return $tplError;
        }

        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());
        $window = $this->windowService->windowForDate($noticeDate);
        $buildingId = isset($data['building_id']) && $data['building_id'] !== null ? (int) $data['building_id'] : null;

        $previewNotice = $this->dispatchService->hydrateUnsavedNotice(
            recipient: $recipient,
            issuer: $request->user(),
            noticeDate: $noticeDate,
            weekStartDate: $window['week_start'],
            category: $data['category'],
            severity: $data['severity'],
            title: trim((string) $data['title']),
            message: trim((string) ($data['message'] ?? '')),
            templateId: isset($data['template_id']) ? (int) $data['template_id'] : null,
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
            contextOverrides: is_array($data['context'] ?? null) ? $data['context'] : [],
            campusId: isset($data['campus_id']) ? (int) $data['campus_id'] : ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null),
            buildingId: $buildingId,
            ahContactName: $data['ah_contact_name'] ?? null,
            ahContactPhone: $data['ah_contact_phone'] ?? null,
        );

        $pdfBinary = $this->pdfService->renderStaffNoticePdfBinary($previewNotice);
        $roleCode = preg_replace('/[^A-Za-z0-9]/', '', (string) $previewNotice->recipient_role) ?: 'STAFF';

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"PCP_Staff_Notice_Preview_{$roleCode}.pdf\"",
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateComposePayload($request);
        $targetIds = $this->resolveRecipientIds($data);
        if ($targetIds === []) {
            return response()->json(['success' => false, 'message' => 'Select at least one staff recipient.'], 422);
        }

        $noticeDate = (string) ($data['notice_date'] ?? now('Asia/Kolkata')->toDateString());
        $todayIst = now('Asia/Kolkata')->toDateString();
        if ($noticeDate > $todayIst) {
            return response()->json([
                'success' => false,
                'message' => "Conditional lock: Cannot dispatch notices for a future date ({$noticeDate}).",
            ], 422);
        }

        $bodyHtml = $data['body_html'] ?? null;
        $plainMsg = (string) ($data['message'] ?? '');
        if (NoticeHtmlSanitizer::toPlainText($bodyHtml ?: $plainMsg) === '') {
            return response()->json(['success' => false, 'message' => 'Notice content cannot be empty.'], 422);
        }

        $users = User::query()
            ->with(['pushSubscriptions', 'campus', 'assignedBuilding.campus', 'assignedBuildings.campus'])
            ->whereIn('id', $targetIds)
            ->get()
            ->keyBy('id');

        $orderedRecipients = collect($targetIds)->map(fn (int $id): ?User => $users->get($id))->filter()->values();
        if ($orderedRecipients->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No valid staff recipients found.'], 404);
        }

        $wingCampusIds = $request->user()->wingRestrictedCampusIds();
        $requestedCampusId = isset($data['campus_id']) && $data['campus_id'] !== null ? (int) $data['campus_id'] : null;
        $requestedBuildingId = isset($data['building_id']) && $data['building_id'] !== null ? (int) $data['building_id'] : null;

        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Selected wing is outside your assigned access.'], 403);
        }
        if ($requestedBuildingId !== null) {
            $bCampusId = Building::query()->whereKey($requestedBuildingId)->value('campus_id');
            if ($wingCampusIds !== null && $bCampusId !== null && ! in_array((int) $bCampusId, $wingCampusIds, true)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: Selected building is outside your wing(s).'], 403);
            }
            if ($wingCampusIds === null && $requestedCampusId !== null && $bCampusId !== null && (int) $bCampusId !== $requestedCampusId) {
                return response()->json(['success' => false, 'message' => 'Selected building does not belong to the chosen wing/campus.'], 422);
            }
        }

        foreach ($orderedRecipients as $recipient) {
            if (! $this->isValidStaffRecipient($recipient)) {
                return response()->json([
                    'success' => false,
                    'message' => "User {$recipient->name} is not a Floor Incharge, Building Incharge, OCS Scheduler, or Q & A Manager.",
                ], 422);
            }
            if (! $this->isStaffAllowedForWing($recipient, $wingCampusIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing Admin can issue notices only to staff inside their assigned wing(s).',
                ], 403);
            }
            if ($tplError = $this->validateTemplateForStaff(
                isset($data['template_id']) ? (int) $data['template_id'] : null,
                (string) ($recipient->role?->value ?? ''),
                $wingCampusIds,
            )) {
                return $tplError;
            }
        }

        $applyStaffFault = filter_var($data['apply_fault_points'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $staffPenaltyRule = null;
        if ($applyStaffFault) {
            if (! StaffPenaltyLedgerService::canManage($request->user())) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: only Super Admin or Academic Head can link fault points to a staff notice.',
                ], 403);
            }
            if (! empty($data['staff_penalty_rule_id'])) {
                $staffPenaltyRule = StaffPenaltyRule::query()->find((int) $data['staff_penalty_rule_id']);
                if ($staffPenaltyRule === null || ! $staffPenaltyRule->is_active) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Selected staff fault rule is inactive or not found.',
                    ], 422);
                }
            } elseif (trim((string) ($data['custom_fault_name'] ?? '')) === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Select a staff fault rule or enter a custom fault name.',
                ], 422);
            }
        }

        $staffPenaltyService = $applyStaffFault ? app(StaffPenaltyLedgerService::class) : null;
        if ($applyStaffFault && $staffPenaltyRule !== null) {
            $ruleTarget = strtoupper((string) ($staffPenaltyRule->target_role ?: 'ALL'));
            foreach ($orderedRecipients as $recipient) {
                $recipientRoleVal = strtoupper((string) ($recipient->role?->value ?? ''));
                if ($ruleTarget !== 'ALL' && $ruleTarget !== $recipientRoleVal) {
                    return response()->json([
                        'success' => false,
                        'message' => "Staff fault rule '{$staffPenaltyRule->name}' applies only to {$ruleTarget}, not {$recipientRoleVal}.",
                    ], 422);
                }
            }
        }

        $issued = [];
        $linkedPointsCount = 0;
        foreach ($orderedRecipients as $recipient) {
            $notice = $this->dispatchService->issueNotice(
                recipient: $recipient,
                issuer: $request->user(),
                noticeDate: $noticeDate,
                category: $data['category'],
                severity: $data['severity'],
                title: trim((string) $data['title']),
                message: trim($plainMsg),
                templateId: isset($data['template_id']) ? (int) $data['template_id'] : null,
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
                contextOverrides: is_array($data['context'] ?? null) ? $data['context'] : [],
                campusId: $requestedCampusId ?? ($wingCampusIds !== null && count($wingCampusIds) === 1 ? $wingCampusIds[0] : null),
                buildingId: $requestedBuildingId,
                ahContactName: $data['ah_contact_name'] ?? null,
                ahContactPhone: $data['ah_contact_phone'] ?? null,
            );
            if ($applyStaffFault && $staffPenaltyService !== null && Schema::hasTable('staff_penalty_entries')) {
                $staffPenaltyService->recordManualFault(
                    recipient: $recipient,
                    actor: $request->user(),
                    entryDate: $noticeDate,
                    quantity: (int) ($data['fault_quantity'] ?? 1),
                    reason: "Linked to Staff Notice {$notice->reference_no}: {$notice->title}",
                    rule: $staffPenaltyRule,
                    pointsOverride: isset($data['fault_points_override']) ? (int) $data['fault_points_override'] : null,
                    customRuleName: $data['custom_fault_name'] ?? null,
                    staffNoticeId: $notice->id,
                    source: 'STAFF_NOTICE',
                    status: 'ACTIVE',
                );
                $linkedPointsCount++;
            }
            AuditTrail::query()->create([
                'actor_user_id' => $request->user()->id,
                'entity_type' => 'StaffNotice',
                'entity_id' => $notice->id,
                'action' => 'STAFF_NOTICE_ISSUED',
                'old_values' => null,
                'new_values' => [
                    'recipient_user_id' => $recipient->id,
                    'recipient_role' => $notice->recipient_role,
                    'reference_no' => $notice->reference_no,
                    'title' => $notice->title,
                    'linked_staff_fault' => $applyStaffFault,
                ],
                'reason' => "Formal PCP notice {$notice->reference_no} issued to {$recipient->name} ({$notice->roleLabel()}).",
            ]);
            $issued[] = $notice;
        }

        $count = count($issued);
        $serialized = array_map(static fn (StaffNotice $n): array => $n->serializeForApi($todayIst), $issued);
        $ptsSuffix = $linkedPointsCount > 0 ? " + {$linkedPointsCount} linked staff fault entry(ies) recorded." : '';

        return response()->json([
            'success' => true,
            'message' => ($count === 1
                ? "Official notice filed & sent to {$orderedRecipients[0]->name} ({$issued[0]->roleLabel()}) with A4 PDF."
                : "{$count} personalized official staff notices filed & dispatched with A4 PDFs.").$ptsSuffix,
            'data' => $serialized[0],
            'notices' => $serialized,
            'dispatched_count' => $count,
        ], 201);
    }

    public function reviewReply(Request $request, StaffNotice $staffNotice): JsonResponse
    {
        $admin = $request->user();
        if (! $admin->isAdminHead() && ! $admin->hasPermission('resolutions_approval')) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only Academic Head or authorized approvers can decide notice objections.',
            ], 403);
        }

        $wingCampusIds = $admin->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ! StaffNotice::query()->whereKey($staffNotice->id)->visibleInWings($wingCampusIds)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Cannot review staff notices outside your wing.',
            ], 403);
        }

        $data = $request->validate([
            'decision' => ['required', 'in:NOTICE_APPROVED,NOTICE_REJECTED,APPROVE_NOTICE,REJECT_NOTICE,APPROVE_OBJECTION,REJECT_OBJECTION'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $isNoticeApproved = in_array($data['decision'], ['NOTICE_APPROVED', 'APPROVE_NOTICE', 'REJECT_OBJECTION'], true);
        $nextStatus = $isNoticeApproved ? 'NOTICE_APPROVED' : 'NOTICE_REJECTED';
        $note = trim((string) ($data['review_note'] ?? ''));
        $alreadyDecided = false;

        DB::transaction(function () use ($staffNotice, $admin, $nextStatus, $note, &$alreadyDecided): void {
            $locked = StaffNotice::query()->whereKey($staffNotice->id)->lockForUpdate()->firstOrFail();
            if ($locked->reply_status !== 'OBJECTION_PENDING') {
                $alreadyDecided = true;

                return;
            }
            $locked->update([
                'reply_status' => $nextStatus,
                'ah_reviewed_by_user_id' => $admin->id,
                'ah_review_note' => $note !== '' ? $note : null,
                'ah_reviewed_at' => now(),
            ]);
            AuditTrail::query()->create([
                'actor_user_id' => $admin->id,
                'entity_type' => 'StaffNotice',
                'entity_id' => $locked->id,
                'action' => $nextStatus === 'NOTICE_APPROVED' ? 'STAFF_NOTICE_APPROVED_BY_AH' : 'STAFF_NOTICE_REJECTED_BY_AH',
                'old_values' => ['reply_status' => 'OBJECTION_PENDING'],
                'new_values' => ['reply_status' => $nextStatus, 'ah_review_note' => $note !== '' ? $note : null],
                'reason' => $note !== '' ? $note : "AH decided {$nextStatus} on staff notice.",
            ]);

            if ($nextStatus === 'NOTICE_REJECTED' && Schema::hasTable('staff_penalty_entries')) {
                $linkedEntries = StaffPenaltyEntry::query()
                    ->where('staff_notice_id', $locked->id)
                    ->whereIn('status', ['ACTIVE', 'PENDING_APPROVAL'])
                    ->lockForUpdate()
                    ->get();
                $penaltySvc = app(StaffPenaltyLedgerService::class);
                foreach ($linkedEntries as $pe) {
                    $prevSt = $pe->status;
                    $pe->update([
                        'status' => 'WAIVED',
                        'waived_by_user_id' => $admin->id,
                        'waived_at' => now(),
                        'waived_reason' => "Auto-waived: Staff notice {$locked->reference_no} withdrawn after objection.",
                    ]);
                    AuditTrail::query()->create([
                        'actor_user_id' => $admin->id,
                        'entity_type' => 'StaffPenaltyEntry',
                        'entity_id' => $pe->id,
                        'action' => 'STAFF_PENALTY_AUTO_WAIVED_ON_NOTICE_REJECT',
                        'old_values' => ['status' => $prevSt],
                        'new_values' => ['status' => 'WAIVED'],
                        'reason' => "Auto-waived due to withdrawn notice {$locked->reference_no}.",
                    ]);
                    $penaltySvc->refreshDraftMonthlyLedger((int) $pe->recipient_user_id, (string) $pe->billing_month);
                }
            }
        });

        if ($alreadyDecided) {
            return response()->json([
                'success' => false,
                'message' => 'No pending objection remains on this notice.',
            ], 409);
        }

        $fresh = $staffNotice->fresh(['campus.academicHeadUser', 'building:id,code,name,campus_id', 'recipient', 'issuer:id,name', 'ahReviewer:id,name', 'template:id,name,slug,target_role']);
        if ($fresh?->recipient !== null) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $fresh->recipient,
                scheduleDate: $fresh->notice_date?->toDateString() ?? now('Asia/Kolkata')->toDateString(),
                eventType: 'STAFF_NOTICE_DECISION',
                eventLabel: $isNoticeApproved ? 'Notice Confirmed' : 'Notice Cancelled',
                title: $isNoticeApproved ? "Notice Upheld: {$fresh->title}" : "Notice Withdrawn: {$fresh->title}",
                reason: $note !== '' ? $note : ($isNoticeApproved ? 'Academic Head confirmed this notice after reviewing your reply.' : 'Academic Head accepted your objection and withdrew this notice.'),
                changes: [
                    ['field' => 'Final Status', 'old' => 'Objection Pending', 'new' => $nextStatus],
                ],
                actor: $admin,
                targetUrl: '/profile?section=notices',
            );
        }

        return response()->json([
            'success' => true,
            'message' => $isNoticeApproved ? 'Notice upheld and finalized.' : 'Objection accepted — notice withdrawn from active records.',
            'data' => $fresh?->serializeForApi(now('Asia/Kolkata')->toDateString()),
        ]);
    }

    public function selfIndex(Request $request): JsonResponse
    {
        if (! Schema::hasTable('staff_notices')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $user = $request->user();
        $todayIst = now('Asia/Kolkata')->toDateString();

        $notices = StaffNotice::query()
            ->activeForProfileAndReports()
            ->with([
                'campus.academicHeadUser',
                'building:id,code,name,campus_id',
                'recipient:id,name,role,assigned_floor,campus_id,phone,email',
                'issuer:id,name',
                'ahReviewer:id,name',
                'template:id,name,slug,target_role',
            ])
            ->where('recipient_user_id', $user->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $notices->map(fn (StaffNotice $n): array => $n->serializeForApi($todayIst))->values()->all(),
        ]);
    }

    public function acknowledge(Request $request, StaffNotice $staffNotice): JsonResponse
    {
        $user = $request->user();
        if ((int) $staffNotice->recipient_user_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only the recipient can acknowledge this notice.'], 403);
        }
        if (in_array(strtoupper((string) ($staffNotice->reply_status ?? '')), ['NOTICE_REJECTED', 'OBJECTION_APPROVED'], true)) {
            return response()->json(['success' => false, 'message' => 'Withdrawn/rejected notices cannot be acknowledged.'], 422);
        }

        $updates = [];
        if ($staffNotice->acknowledged_at === null) {
            $updates['acknowledged_at'] = now();
        }
        if (($staffNotice->reply_status ?? 'NONE') === 'NONE') {
            $updates['reply_status'] = 'ACKNOWLEDGED';
            $updates['recipient_replied_at'] = $staffNotice->recipient_replied_at ?? now();
        }
        if ($updates !== []) {
            $oldStatus = $staffNotice->reply_status;
            $staffNotice->update($updates);
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'StaffNotice',
                'entity_id' => $staffNotice->id,
                'action' => 'STAFF_NOTICE_ACKNOWLEDGED',
                'old_values' => ['reply_status' => $oldStatus],
                'new_values' => ['reply_status' => $staffNotice->reply_status],
                'reason' => 'Staff acknowledged official notice',
            ]);
        }

        $fresh = $staffNotice->fresh(['campus.academicHeadUser', 'building:id,code,name,campus_id', 'recipient', 'issuer:id,name', 'ahReviewer:id,name', 'template:id,name,slug,target_role']);

        return response()->json([
            'success' => true,
            'message' => 'Notice acknowledged and confirmed.',
            'data' => $fresh?->serializeForApi(now('Asia/Kolkata')->toDateString()),
        ]);
    }

    public function reply(Request $request, StaffNotice $staffNotice): JsonResponse
    {
        $user = $request->user();
        if ((int) $staffNotice->recipient_user_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden: only the recipient can reply or raise an objection.'], 403);
        }

        $data = $request->validate([
            'action' => ['required', 'in:OBJECTION,ACKNOWLEDGE'],
            'reply_text' => [
                Rule::requiredIf(fn (): bool => $request->input('action') === 'OBJECTION'),
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $action = (string) $data['action'];
        $replyText = trim((string) ($data['reply_text'] ?? ''));
        if ($action === 'OBJECTION' && mb_strlen($replyText) < 5) {
            return response()->json(['success' => false, 'message' => 'Please explain your objection clearly (minimum 5 characters).'], 422);
        }

        $todayIst = now('Asia/Kolkata')->toDateString();
        $conflictMessage = null;
        $deadlineMessage = null;

        DB::transaction(function () use ($staffNotice, $user, $action, $replyText, $todayIst, &$conflictMessage, &$deadlineMessage): void {
            $locked = StaffNotice::query()->whereKey($staffNotice->id)->lockForUpdate()->first();
            if ($locked === null) {
                $conflictMessage = 'Notice not found.';

                return;
            }
            $currentStatus = strtoupper((string) ($locked->reply_status ?: 'NONE'));
            if ($currentStatus === 'NONE' && $locked->acknowledged_at !== null) {
                $currentStatus = 'ACKNOWLEDGED';
            }
            if ($currentStatus !== 'NONE') {
                $conflictMessage = 'A response or objection has already been recorded for this notice.';

                return;
            }
            $timeline = $locked->timelineSummary($todayIst);
            if ($action === 'OBJECTION' && $timeline['is_deadline_expired']) {
                $deadlineMessage = "The reply / objection deadline ({$timeline['effective_reply_deadline_slash']}) has passed.";

                return;
            }
            $oldStatus = $locked->reply_status;
            $nextStatus = $action === 'OBJECTION' ? 'OBJECTION_PENDING' : 'ACKNOWLEDGED';
            $locked->update([
                'acknowledged_at' => $action === 'ACKNOWLEDGE' ? now() : $locked->acknowledged_at,
                'reply_status' => $nextStatus,
                'recipient_reply_text' => $replyText !== '' ? $replyText : null,
                'recipient_replied_at' => now(),
            ]);
            AuditTrail::query()->create([
                'actor_user_id' => $user->id,
                'entity_type' => 'StaffNotice',
                'entity_id' => $locked->id,
                'action' => $action === 'OBJECTION' ? 'STAFF_NOTICE_OBJECTION_SUBMITTED' : 'STAFF_NOTICE_ACKNOWLEDGED',
                'old_values' => ['reply_status' => $oldStatus],
                'new_values' => ['reply_status' => $nextStatus, 'recipient_reply_text' => $replyText !== '' ? $replyText : null],
                'reason' => $replyText !== '' ? $replyText : 'Staff accepted & acknowledged official notice',
            ]);
        });

        if ($conflictMessage !== null) {
            return response()->json(['success' => false, 'message' => $conflictMessage], 409);
        }
        if ($deadlineMessage !== null) {
            return response()->json(['success' => false, 'message' => $deadlineMessage], 422);
        }

        $fresh = $staffNotice->fresh(['campus.academicHeadUser', 'building:id,code,name,campus_id', 'recipient', 'issuer:id,name', 'ahReviewer:id,name', 'template:id,name,slug,target_role']);

        if ($action === 'OBJECTION' && $fresh !== null) {
            $wingId = $fresh->campus_id ?? $fresh->building?->campus_id ?? $fresh->recipient?->campus_id;
            $ahRecipients = User::query()
                ->with('pushSubscriptions')
                ->where('is_active', true)
                ->whereIn('role', [UserRole::ADMIN_HEAD->value, UserRole::ACADEMIC_HEAD->value])
                ->when($wingId !== null, static fn ($q) => $q->where(static fn ($sq) => $sq->where('campus_id', $wingId)->orWhereNull('campus_id')))
                ->get();

            if ($fresh->issuer !== null && $fresh->issuer->is_active && ! $ahRecipients->contains('id', $fresh->issuer->id)) {
                $fresh->issuer->loadMissing('pushSubscriptions');
                $ahRecipients->push($fresh->issuer);
            }

            foreach ($ahRecipients as $recipientUser) {
                $this->notificationService->notifyChange(
                    faculty: null,
                    targetUser: $recipientUser,
                    scheduleDate: $fresh->notice_date?->toDateString() ?? $todayIst,
                    eventType: 'STAFF_NOTICE_OBJECTION',
                    eventLabel: 'Staff Notice Objection Raised',
                    title: "{$fresh->roleLabel()} objected on Notice: {$fresh->title}",
                    reason: $replyText,
                    changes: [
                        ['field' => 'Recipient', 'old' => '—', 'new' => $fresh->recipient?->name ?: $fresh->roleLabel()],
                        ['field' => 'Notice Ref', 'old' => 'ISSUED', 'new' => $fresh->reference_no ?: "#{$fresh->id}"],
                        ['field' => 'Objection Status', 'old' => 'OPEN', 'new' => 'PENDING AH APPROVAL'],
                    ],
                    actor: $user,
                    targetUrl: '/notices',
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => $action === 'OBJECTION' ? 'Objection submitted for Academic Head review.' : 'Notice acknowledged.',
            'data' => $fresh?->serializeForApi($todayIst),
        ]);
    }

    public function downloadPdf(Request $request, StaffNotice $staffNotice): Response
    {
        $user = $request->user();
        $canReviewOrDispatch = $user->hasPermission('notices_dispatch', 'resolutions_approval');

        if (! $canReviewOrDispatch) {
            if ((int) $staffNotice->recipient_user_id !== (int) $user->id) {
                abort(403, 'Forbidden: You can download only your own official notices.');
            }
        } else {
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null && ! StaffNotice::query()->whereKey($staffNotice->id)->visibleInWings($wingCampusIds)->exists()) {
                abort(403, 'Forbidden: Wing Admin cannot download notices outside their assigned wing.');
            }
        }

        $pdfBinary = $this->pdfService->renderStaffNoticePdfBinary($staffNotice);
        $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($staffNotice->reference_no ?? $staffNotice->id)) ?: (string) $staffNotice->id;
        $roleCode = preg_replace('/[^A-Za-z0-9]/', '', (string) $staffNotice->recipient_role) ?: 'STAFF';

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"PCP_Staff_Notice_{$roleCode}_{$safeRef}.pdf\"",
        ]);
    }

    private function isValidStaffRecipient(User $user): bool
    {
        return $user->role !== null && in_array($user->role->value, NoticeTemplate::STAFF_TARGET_ROLES, true);
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     */
    private function isStaffAllowedForWing(User $recipient, int|array|null $wingCampusIds): bool
    {
        if ($wingCampusIds === null) {
            return true;
        }
        $ids = array_values(array_unique(array_map('intval', is_array($wingCampusIds) ? $wingCampusIds : [$wingCampusIds])));
        if ($ids === []) {
            return false;
        }
        if (in_array((int) ($recipient->campus_id ?? 0), $ids, true)) {
            return true;
        }
        if ($recipient->assignedBuilding !== null && in_array((int) $recipient->assignedBuilding->campus_id, $ids, true)) {
            return true;
        }

        return $recipient->assignedBuildings->contains(fn (Building $b): bool => in_array((int) $b->campus_id, $ids, true));
    }

    /**
     * @param  int|list<int>|null  $wingCampusIds
     */
    private function validateTemplateForStaff(?int $templateId, string $recipientRole, int|array|null $wingCampusIds): ?JsonResponse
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
        if (Schema::hasColumn('notice_templates', 'target_role')) {
            $tplRole = strtoupper((string) ($tpl->target_role ?: 'TEACHER'));
            if ($tplRole !== strtoupper($recipientRole)) {
                return response()->json([
                    'success' => false,
                    'message' => "Selected template is for {$tplRole} and cannot be used for {$recipientRole}.",
                ], 422);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateComposePayload(Request $request): array
    {
        return $request->validate([
            'recipient_user_id' => ['nullable', 'integer', 'exists:users,id', 'required_without:recipient_user_ids'],
            'recipient_user_ids' => ['nullable', 'array', 'min:1', 'max:50', 'required_without:recipient_user_id'],
            'recipient_user_ids.*' => ['integer', 'exists:users,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'building_id' => ['nullable', 'integer', 'exists:buildings,id'],
            'notice_date' => ['nullable', 'date_format:Y-m-d'],
            'template_id' => ['nullable', 'integer', 'exists:notice_templates,id'],
            'category' => ['required', 'in:NOTICE,COMPLAINT,COMPLIANCE_WARNING,CUSTOM'],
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
            'send_email' => ['nullable', 'boolean'],
            'send_push' => ['nullable', 'boolean'],
            'apply_fault_points' => ['nullable', 'boolean'],
            'staff_penalty_rule_id' => ['nullable', 'integer', 'exists:staff_penalty_rules,id'],
            'fault_quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'fault_points_override' => ['nullable', 'integer', 'min:1', 'max:50'],
            'custom_fault_name' => ['nullable', 'string', 'max:140'],
            'context' => ['nullable', 'array'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function resolveRecipientIds(array $data): array
    {
        $ids = [];
        if (isset($data['recipient_user_ids']) && is_array($data['recipient_user_ids'])) {
            foreach ($data['recipient_user_ids'] as $id) {
                $ids[] = (int) $id;
            }
        }
        if (isset($data['recipient_user_id'])) {
            $ids[] = (int) $data['recipient_user_id'];
        }

        return array_values(array_unique(array_filter($ids, static fn (int $v): bool => $v > 0)));
    }
}
