<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FloorAccountabilityReportService;
use App\Services\ReportBuilderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController extends Controller
{
    public function __construct(
        private readonly ReportBuilderService $reportService,
        private readonly FloorAccountabilityReportService $floorReportService,
    ) {}

    public function floorBuildingOversight(Request $request): JsonResponse
    {
        $user = $request->user();
        $date = $request->filled('week_start')
            ? (string) $request->query('week_start')
            : ($request->filled('date') ? (string) $request->query('date') : null);
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        $floorUserId = $request->filled('floor_user_id') ? (int) $request->query('floor_user_id') : null;

        if ($user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->hasPermission('reports_all_faculty', 'audit_alerts')) {
            if ($buildingId !== null && ! in_array($buildingId, $user->assignedBuildingIds(), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can inspect only their assigned building(s).',
                ], 403);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $this->floorReportService->buildWeeklyReport(
                viewer: $user,
                referenceDate: $date,
                targetFloorUserId: $floorUserId,
                dateFrom: $dateFrom,
                dateTo: $dateTo,
                buildingFilterId: $buildingId,
            ),
        ]);
    }

    public function overview(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        if ($this->isPureOversightUser($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor and Building Oversight users can only access Floor & Building Accountability reports.',
            ], 403);
        }

        $data = $this->reportService->buildOverview($user, $request->only([
            'scope',
            'faculty_id',
            'campus_id',
            'date_from',
            'date_to',
        ]));

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user()->loadMissing('faculty');
        if ($this->isPureOversightUser($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Floor and Building Oversight users cannot export teacher faculty reports.',
            ], 403);
        }

        $reportType = strtolower(trim((string) $request->query('report_type', 'daily')));
        $overview = $this->reportService->buildOverview($user, $request->only([
            'scope',
            'faculty_id',
            'campus_id',
            'date_from',
            'date_to',
        ]));

        $tables = $overview['tables'];
        $rows = match ($reportType) {
            'all_faculty' => $tables['all_faculty_summary'],
            'weekly' => $tables['weekly_summary'],
            'monthly' => $tables['monthly_summary'],
            'yearly' => $tables['yearly_summary'],
            'subject_summary', 'subjects' => $tables['subject_summary'] ?? [],
            'batch_summary', 'batches' => $tables['batch_summary'] ?? [],
            'room_utilization', 'rooms' => $tables['room_utilization'] ?? [],
            'punctuality_proxy', 'punctuality' => $tables['punctuality_proxy'] ?? [],
            'wing_breaks', 'wing_break_analysis' => array_map(
                static fn (array $r): array => [
                    'faculty_code' => $r['faculty_code'],
                    'faculty_name' => $r['faculty_name'],
                    'home_campus' => $r['home_campus_code'],
                    'wings_covered' => $r['wings_covered'],
                    'multi_wing' => $r['is_multi_wing'],
                    'cross_wing_hops' => $r['cross_wing_hops'],
                    'days_count' => $r['days_count'],
                    'pure_class_minutes' => $r['pure_class_minutes'],
                    'mid_break_working_minutes' => $r['mid_break_working_minutes'],
                    'excluded_pre_lunch_minutes' => $r['excluded_pre_lunch_minutes'],
                    'excess_uncredited_minutes' => $r['excess_uncredited_minutes'],
                    'admin_working_minutes' => $r['admin_working_minutes'],
                ],
                $tables['wing_break_analysis']['rows'] ?? []
            ),
            'eod' => $tables['eod_coverage'],
            'governance' => $tables['governance_log'],
            default => $tables['daily_attendance'],
        };

        $filename = sprintf(
            'PCP_Report_%s_%s_to_%s.csv',
            preg_replace('/[^a-z0-9_-]/i', '', $reportType) ?: 'report',
            $overview['date_from'],
            $overview['date_to'],
        );

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            if ($rows === []) {
                fputcsv($handle, ['message']);
                fputcsv($handle, ['No matching report records found for the selected filters.']);
                fclose($handle);

                return;
            }

            fputcsv($handle, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($handle, array_map(
                    static function ($v): string {
                        if (is_bool($v)) {
                            return $v ? 'YES' : 'NO';
                        }
                        $str = (string) ($v ?? '');
                        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                            return "'".$str;
                        }

                        return $str;
                    },
                    array_values($row),
                ));
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function masterPdf(Request $request): Response
    {
        $user = $request->user();
        if (! $user->hasPermission('reports_all_faculty')) {
            abort(403, 'Only permitted managers or Academic Head can generate consolidated master PDF.');
        }

        $overview = $this->reportService->buildOverview($user, $request->only([
            'scope',
            'faculty_id',
            'campus_id',
            'date_from',
            'date_to',
        ]));

        $pdf = Pdf::loadView('pdf.master_report', [
            'overview' => $overview,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])->setPaper('a4', 'landscape');

        $filename = "PCP_Master_Operations_Report_{$overview['date_from']}_to_{$overview['date_to']}.pdf";

        return $pdf->download($filename);
    }

    private function isPureOversightUser(User $user): bool
    {
        return ! $user->hasPermission('reports_all_faculty')
            && ($user->hasPermission('floor_manager') || $user->hasPermission('building_incharge'))
            && $user->faculty === null;
    }
}
