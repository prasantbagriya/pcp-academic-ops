<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportBuilderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController extends Controller
{
    public function __construct(private readonly ReportBuilderService $reportService) {}

    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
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

    public function exportCsv(Request $request): StreamedResponse
    {
        $user = $request->user();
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
                    static fn ($v): string => is_bool($v) ? ($v ? 'YES' : 'NO') : (string) ($v ?? ''),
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
        if (! $user->hasPermission('reports_all_faculty', 'floor_manager')) {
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
}
