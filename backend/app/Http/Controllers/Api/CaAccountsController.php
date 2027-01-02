<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Services\PenaltyLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CaAccountsController extends Controller
{
    public function __construct(
        private readonly PenaltyLedgerService $penaltyService,
    ) {}

    public function indexLedgers(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canViewCaPortal($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: CA / Accounts or Academic Head permission required.',
            ], 403);
        }

        $billingMonth = trim((string) $request->query('billing_month', now('Asia/Kolkata')->subMonth()->format('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $billingMonth) !== 1) {
            $billingMonth = now('Asia/Kolkata')->format('Y-m');
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }

        $campusId = ($requestedCampusId !== null && $requestedCampusId > 0) ? $requestedCampusId : $wingCampusIds;
        $caStatus = $request->filled('ca_status') ? strtoupper(trim((string) $request->query('ca_status'))) : null;
        $facultyId = $request->filled('faculty_id') ? (int) $request->query('faculty_id') : null;

        return response()->json([
            'success' => true,
            'data' => $this->penaltyService->buildCaOverview($billingMonth, $campusId, $caStatus, $facultyId),
        ]);
    }

    public function reviewLedger(Request $request, FacultyPenaltyMonthlyLedger $ledger): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canAccessCaPortal($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only CA / Accounts or Super Admin can approve or return CL statements.',
            ], 403);
        }

        $ledger->loadMissing('faculty');
        $wingCampusIds = $user->wingRestrictedCampusIds();
        if ($wingCampusIds !== null && ($ledger->faculty === null || ! in_array((int) $ledger->faculty->home_campus_id, $wingCampusIds, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Wing restriction prevents reviewing statements outside your assigned wing.',
            ], 403);
        }

        if (! Schema::hasColumn('faculty_penalty_monthly_ledgers', 'ca_status')) {
            return response()->json([
                'success' => false,
                'message' => 'CA workflow columns are pending migration. Please run php artisan migrate.',
            ], 422);
        }

        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(['APPROVED', 'RETURNED'])],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        if ($data['decision'] === 'RETURNED' && empty(trim((string) ($data['remarks'] ?? '')))) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a remark explaining the query before returning to Academic Head.',
            ], 422);
        }

        try {
            $updated = $this->penaltyService->reviewLedgerByCa(
                ledger: $ledger,
                decision: $data['decision'],
                remarks: $data['remarks'] ?? null,
                actor: $user,
            );
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $data['decision'] === 'APPROVED'
                ? "Statement approved for {$updated->faculty?->name} ({$updated->billing_month})."
                : "Query sent back to Academic Head for {$updated->faculty?->name}.",
            'data' => $updated,
        ]);
    }

    public function approveMonth(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canAccessCaPortal($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only CA / Accounts or Super Admin can approve monthly statements.',
            ], 403);
        }

        $data = $request->validate([
            'billing_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        $campusIdsFilter = $requestedCampusId !== null ? [$requestedCampusId] : $wingCampusIds;

        $ledgers = FacultyPenaltyMonthlyLedger::query()
            ->where('billing_month', $data['billing_month'])
            ->where('ca_status', 'SENT_TO_CA')
            ->when($campusIdsFilter !== null, fn ($q) => $q->whereHas('faculty', fn ($fq) => $fq->whereIn('home_campus_id', $campusIdsFilter)))
            ->get();

        $approvedCount = 0;
        foreach ($ledgers as $ledger) {
            try {
                $this->penaltyService->reviewLedgerByCa(
                    ledger: $ledger,
                    decision: 'APPROVED',
                    remarks: $data['remarks'] ?? 'Bulk approved by CA / Accounts for monthly payroll.',
                    actor: $user,
                );
                $approvedCount++;
            } catch (\DomainException) {
                // Skip ledgers concurrently transitioned out of reviewable state.
                continue;
            }
        }

        return response()->json([
            'success' => true,
            'message' => $approvedCount > 0
                ? "Approved {$approvedCount} statement(s) for {$data['billing_month']}."
                : "No pending 'Sent to CA' statements found for {$data['billing_month']}.",
            'data' => ['approved_count' => $approvedCount],
        ]);
    }

    public function downloadNoticePdf(Request $request, FacultyPenaltyMonthlyLedger $ledger): Response|JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        $isOwnerTeacher = $user->faculty !== null && (int) $user->faculty->id === (int) $ledger->faculty_id;

        if (! $isOwnerTeacher && ! PenaltyLedgerService::canAccessCaPortal($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only the teacher, Academic Head, or CA / Accounts can download this notice PDF.',
            ], 403);
        }

        $ledger->loadMissing('faculty');
        if ($ledger->faculty === null) {
            return response()->json(['success' => false, 'message' => 'Faculty record not found.'], 404);
        }

        if (! $isOwnerTeacher) {
            $wingCampusIds = $user->wingRestrictedCampusIds();
            if ($wingCampusIds !== null && ! in_array((int) $ledger->faculty->home_campus_id, $wingCampusIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Wing restriction prevents downloading notice PDFs outside your assigned wing.',
                ], 403);
            }
        }

        $data = $this->penaltyService->buildNoticePdfData($ledger->faculty, $ledger->billing_month, $ledger);
        $pdf = Pdf::loadView('pdf.cl_deduction_notice', ['notice' => $data])->setPaper('a4', 'portrait');
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $ledger->faculty->faculty_code) ?: 'faculty';

        return $pdf->download("PCP_CL_Notice_{$safeCode}_{$ledger->billing_month}.pdf");
    }

    public function downloadSummaryPdf(Request $request): Response|JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canViewCaPortal($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $billingMonth = trim((string) $request->query('billing_month', now('Asia/Kolkata')->format('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $billingMonth) !== 1) {
            $billingMonth = now('Asia/Kolkata')->format('Y-m');
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        $campusId = ($requestedCampusId !== null && $requestedCampusId > 0) ? $requestedCampusId : $wingCampusIds;
        $caStatus = $request->filled('ca_status') ? strtoupper(trim((string) $request->query('ca_status'))) : null;
        $includeReasons = filter_var($request->query('include_reasons', '1'), FILTER_VALIDATE_BOOLEAN);
        $includeCarry = filter_var($request->query('include_carry', '1'), FILTER_VALIDATE_BOOLEAN);
        $includeRemarks = filter_var($request->query('include_remarks', '1'), FILTER_VALIDATE_BOOLEAN);
        $customTitle = mb_substr(trim((string) $request->query('title', 'Monthly CL Deduction & Carry-Forward Statement')), 0, 120);

        $overview = $this->penaltyService->buildCaOverview($billingMonth, $campusId, $caStatus);
        $pdf = Pdf::loadView('pdf.ca_monthly_summary', [
            'overview' => $overview,
            'title' => $customTitle !== '' ? $customTitle : 'Monthly CL Deduction & Carry-Forward Statement',
            'includeReasons' => $includeReasons,
            'includeCarry' => $includeCarry,
            'includeRemarks' => $includeRemarks,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])->setPaper('a4', 'portrait');

        return $pdf->download("PCP_CA_CL_Statement_{$billingMonth}.pdf");
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if (! PenaltyLedgerService::canViewCaPortal($user)) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $billingMonth = trim((string) $request->query('billing_month', now('Asia/Kolkata')->format('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $billingMonth) !== 1) {
            $billingMonth = now('Asia/Kolkata')->format('Y-m');
        }

        $wingCampusIds = $user->wingRestrictedCampusIds();
        $requestedCampusId = $request->filled('campus_id') ? (int) $request->query('campus_id') : null;
        if ($wingCampusIds !== null && $requestedCampusId !== null && $requestedCampusId > 0 && ! in_array($requestedCampusId, $wingCampusIds, true)) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Wing restriction active.'], 403);
        }
        $campusId = ($requestedCampusId !== null && $requestedCampusId > 0) ? $requestedCampusId : $wingCampusIds;
        $caStatus = $request->filled('ca_status') ? strtoupper(trim((string) $request->query('ca_status'))) : null;
        $includeReasons = filter_var($request->query('include_reasons', '1'), FILTER_VALIDATE_BOOLEAN);
        $includeCarry = filter_var($request->query('include_carry', '1'), FILTER_VALIDATE_BOOLEAN);

        $overview = $this->penaltyService->buildCaOverview($billingMonth, $campusId, $caStatus);
        $rows = array_map(static function (array $r) use ($includeReasons, $includeCarry): array {
            $out = [
                'billing_month' => $r['billing_month'],
                'campus_code' => $r['campus_code'],
                'faculty_code' => $r['faculty_code'] ?? '',
                'emp_code' => $r['emp_code'] ?? '',
                'faculty_name' => $r['faculty_name'],
                'department' => $r['department'],
            ];
            if ($includeCarry) {
                $out['opening_carry_pts'] = $r['opening_carry_forward_points'];
            }
            $out['month_fault_pts'] = $r['month_fault_points'];
            $out['gross_pts'] = $r['gross_points'];
            $out['cl_deducted'] = $r['cl_deducted'];
            if ($includeCarry) {
                $out['closing_carry_pts'] = $r['closing_carry_forward_points'];
            }
            if ($includeReasons) {
                $out['reasons_summary'] = $r['reasons_summary'];
            }
            $out['ca_status'] = $r['ca_status'];
            $out['ca_reviewed_by'] = $r['ca_reviewed_by_name'] ?? '';
            $out['ca_reviewed_at'] = $r['ca_reviewed_at'] ?? '';
            $out['ca_remarks'] = $r['ca_remarks'] ?? '';

            return $out;
        }, $overview['rows']);

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            if ($rows === []) {
                fputcsv($handle, ['message']);
                fputcsv($handle, ['No CL deduction statements found for this filter.']);
                fclose($handle);

                return;
            }
            fputcsv($handle, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($handle, array_map(static function ($v): string {
                    $str = (string) ($v ?? '');
                    $trimmed = ltrim($str, " \t\r\n");
                    if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
                        return "'".$str;
                    }
                    if ($str !== '' && in_array($str[0], ["\t", "\r", "\n"], true)) {
                        return "'".$str;
                    }

                    return $str;
                }, array_values($row)));
            }
            fclose($handle);
        }, "PCP_CA_CL_Statement_{$billingMonth}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
