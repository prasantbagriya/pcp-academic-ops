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
        if ($denied = $this->enforceOversightBuildingAccess($request)) {
            return $denied;
        }

        return response()->json([
            'success' => true,
            'data' => $this->buildOversightReportFromRequest($request, false),
        ]);
    }

    public function floorBuildingPdf(Request $request): Response|JsonResponse
    {
        if ($denied = $this->enforceOversightBuildingAccess($request)) {
            return $denied;
        }

        $report = $this->buildOversightReportFromRequest($request, true);
        $pdf = Pdf::loadView('pdf.floor_building_report', [
            'report' => $report,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])->setPaper('a4', 'landscape');

        $filename = sprintf(
            'PCP_Floor_Building_Oversight_%s_to_%s.pdf',
            $report['week_start'],
            $report['week_end'],
        );

        return $pdf->download($filename);
    }

    public function floorBuildingCsv(Request $request): StreamedResponse|JsonResponse
    {
        if ($denied = $this->enforceOversightBuildingAccess($request)) {
            return $denied;
        }

        $report = $this->buildOversightReportFromRequest($request, true);
        $isAnonSelf = ($report['viewer_mode'] ?? '') === 'FLOOR_INCHARGE_ANONYMOUS';
        $subType = strtolower(trim((string) $request->query('sub_type', $isAnonSelf ? 'daily_rows' : 'floor_incharges')));

        if ($isAnonSelf && in_array($subType, ['floor_incharges', 'building_incharges', 'building_summary', 'floor_logs'], true)) {
            $subType = 'daily_rows';
        }

        $rows = match ($subType) {
            'building_incharges' => array_map(static fn (array $r): array => [
                'building_manager' => $r['incharge']['name'] ?? '',
                'active' => (bool) ($r['incharge']['is_active'] ?? true),
                'assigned_buildings' => implode(', ', array_column($r['assigned_buildings'] ?? [], 'code')),
                'floor_team_count' => $r['floor_incharges_count'] ?? 0,
                'assigned_slots' => $r['kpis']['total_assigned_slots'] ?? 0,
                'completed_exits' => $r['kpis']['completed_submissions_count'] ?? 0,
                'not_submitted' => $r['kpis']['not_submitted_count'] ?? 0,
                'missing_exit' => $r['kpis']['missing_exit_count'] ?? 0,
                'floor_defaults' => $r['kpis']['floor_defaults_count'] ?? 0,
                'warnings_issued' => $r['kpis']['warnings_issued_count'] ?? 0,
                'buildings_warnings' => $r['warnings_received_count'] ?? 0,
                'resolutions' => $r['kpis']['resolutions_raised_count'] ?? 0,
                'timing_objections' => $r['kpis']['timing_objections_count'] ?? 0,
                'compliance_pct' => $r['kpis']['compliance_rate_pct'] ?? 100,
                'accuracy_pct' => $r['kpis']['accuracy_rate_pct'] ?? 100,
            ], $report['building_incharges_comparison'] ?? []),
            'building_summary' => array_map(static fn (array $r): array => [
                'campus_code' => $r['campus_code'] ?? '',
                'building_code' => $r['building_code'] ?? '',
                'building_name' => $r['building_name'] ?? '',
                'floor_incharges_count' => $r['floor_incharges_count'] ?? 0,
                'assigned_slots' => $r['kpis']['total_assigned_slots'] ?? 0,
                'completed_exits' => $r['kpis']['completed_submissions_count'] ?? 0,
                'not_submitted' => $r['kpis']['not_submitted_count'] ?? 0,
                'missing_exit' => $r['kpis']['missing_exit_count'] ?? 0,
                'floor_defaults' => $r['kpis']['floor_defaults_count'] ?? 0,
                'warnings_issued' => $r['kpis']['warnings_issued_count'] ?? 0,
                'resolutions' => $r['kpis']['resolutions_raised_count'] ?? 0,
                'compliance_pct' => $r['kpis']['compliance_rate_pct'] ?? 100,
                'accuracy_pct' => $r['kpis']['accuracy_rate_pct'] ?? 100,
            ], $report['building_summary'] ?? []),
            'daily_rows' => $report['daily_rows'] ?? [],
            'floor_logs' => $report['floor_logs_ledger'] ?? [],
            'room_delays' => $report['room_delay_events'] ?? [],
            'floor_defaults' => $report['floor_default_events'] ?? [],
            'floor_warnings' => array_map(static fn (array $w): array => [
                'warning_date' => $w['warning_date'] ?? '',
                'category' => $w['category'] ?? '',
                'floor_user_name' => $isAnonSelf ? 'Self' : ($w['floor_user_name'] ?? ''),
                'building_code' => $w['building_code'] ?? '',
                'issued_by_name' => $w['issued_by_name'] ?? '',
                'reason' => $w['reason'] ?? '',
                'status' => $w['status'] ?? '',
                'acknowledged_at' => $w['acknowledged_at'] ?? '',
            ], $report['floor_warnings'] ?? []),
            default => array_map(static fn (array $r): array => [
                'floor_manager' => $r['incharge']['name'] ?? '',
                'campus_code' => $r['incharge']['campus_code'] ?? '',
                'building_code' => $r['incharge']['building_code'] ?? '',
                'floor_label' => $r['incharge']['floor_label'] ?? '',
                'active' => (bool) ($r['incharge']['is_active'] ?? true),
                'assigned_slots' => $r['kpis']['total_assigned_slots'] ?? 0,
                'completed_exits' => $r['kpis']['completed_submissions_count'] ?? 0,
                'not_submitted' => $r['kpis']['not_submitted_count'] ?? 0,
                'missing_exit' => $r['kpis']['missing_exit_count'] ?? 0,
                'floor_defaults' => $r['kpis']['floor_defaults_count'] ?? 0,
                'warnings_issued' => $r['kpis']['warnings_issued_count'] ?? 0,
                'resolutions' => $r['kpis']['resolutions_raised_count'] ?? 0,
                'timing_objections' => $r['kpis']['timing_objections_count'] ?? 0,
                'approved_errors' => $r['kpis']['approved_corrections_count'] ?? 0,
                'compliance_pct' => $r['kpis']['compliance_rate_pct'] ?? 100,
                'accuracy_pct' => $r['kpis']['accuracy_rate_pct'] ?? 100,
            ], $report['floor_incharges_comparison'] ?? []),
        };

        $filename = sprintf(
            'PCP_Floor_Oversight_%s_%s_to_%s.csv',
            preg_replace('/[^a-z0-9_-]/i', '', $subType) ?: 'floor_incharges',
            $report['week_start'],
            $report['week_end'],
        );

        return $this->streamCsvDownload($rows, $filename);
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
            'room_utilization', 'rooms' => array_map(
                static fn (array $r): array => [
                    'campus_code' => $r['campus_code'],
                    'building_code' => $r['building_code'],
                    'floor_label' => $r['floor_label'],
                    'room_no' => $r['room_no'],
                    'configured_breaks' => $r['configured_breaks'] ?? '—',
                    'break_minutes_per_day' => $r['break_minutes_per_day'] ?? 0,
                    'break_overlap_count' => $r['break_overlap_count'] ?? 0,
                    'faculty_count' => $r['faculty_count'],
                    'tasks_count' => $r['tasks_count'],
                    'held_count' => $r['held_count'],
                    'not_held_count' => $r['not_held_count'],
                    'substitute_count' => $r['substitute_count'],
                    'scheduled_minutes' => $r['scheduled_minutes'],
                    'credited_minutes' => $r['credited_minutes'],
                    'utilization_pct' => $r['utilization_pct'],
                ],
                $tables['room_utilization'] ?? []
            ),
            'room_breaks', 'room_break_report' => $this->flattenRoomBreaksForCsv($tables['room_breaks_report'] ?? []),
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
            'late_flags', 'punctuality_flags' => $this->flattenPunctualityFlagsForCsv($overview['punctuality_governance'] ?? []),
            'staff_leaves', 'leaves' => $tables['staff_leave_ledger'] ?? [],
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

        return $this->streamCsvDownload($rows, $filename);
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

        $floorOversight = empty($overview['selected_faculty'])
            ? $this->floorReportService->buildWeeklyReport(
                viewer: $user,
                dateFrom: $overview['date_from'],
                dateTo: $overview['date_to'],
                campusFilterId: $request->filled('campus_id') ? (int) $request->query('campus_id') : null,
            )
            : null;

        $pdf = Pdf::loadView('pdf.master_report', [
            'overview' => $overview,
            'floorOversight' => $floorOversight,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ])->setPaper('a4', 'landscape');

        $filename = "PCP_Master_Operations_Report_{$overview['date_from']}_to_{$overview['date_to']}.pdf";

        return $pdf->download($filename);
    }

    private function enforceOversightBuildingAccess(Request $request): ?JsonResponse
    {
        $user = $request->user();
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        if ($user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->hasPermission('reports_all_faculty', 'audit_alerts')) {
            if ($buildingId !== null && ! in_array($buildingId, $user->assignedBuildingIds(), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can inspect only their assigned building(s).',
                ], 403);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOversightReportFromRequest(Request $request, bool $fullLedger): array
    {
        $date = $request->filled('week_start')
            ? (string) $request->query('week_start')
            : ($request->filled('date') ? (string) $request->query('date') : null);

        return $this->floorReportService->buildWeeklyReport(
            viewer: $request->user(),
            referenceDate: $date,
            targetFloorUserId: $request->filled('floor_user_id') ? (int) $request->query('floor_user_id') : null,
            dateFrom: $request->filled('date_from') ? (string) $request->query('date_from') : null,
            dateTo: $request->filled('date_to') ? (string) $request->query('date_to') : null,
            buildingFilterId: $request->filled('building_id') ? (int) $request->query('building_id') : null,
            campusFilterId: $request->filled('campus_id') ? (int) $request->query('campus_id') : null,
            buildingInchargeUserId: $request->filled('building_incharge_user_id') ? (int) $request->query('building_incharge_user_id') : null,
            fullLedger: $fullLedger,
        );
    }

    /**
     * @param  array<string, mixed>  $governance
     * @return list<array<string, mixed>>
     */
    private function flattenPunctualityFlagsForCsv(array $governance): array
    {
        $rows = [];
        foreach (($governance['persisted_flags'] ?? []) as $f) {
            $rows[] = [
                'source' => 'PERSISTED_FLAG',
                'faculty_code' => $f['faculty_code'] ?? '',
                'faculty_name' => $f['faculty_name'] ?? '',
                'flag_scope' => $f['flag_scope'] ?? '',
                'flag_date' => $f['flag_date'] ?? '',
                'late_days_count' => $f['late_days_count'] ?? 1,
                'late_minutes_total' => $f['late_minutes_total'] ?? 0,
                'status' => $f['status'] ?? 'OPEN',
                'reason' => $f['trigger_reason'] ?? '',
            ];
        }
        foreach (($governance['live_candidates'] ?? []) as $c) {
            $rows[] = [
                'source' => 'LIVE_CANDIDATE',
                'faculty_code' => $c['faculty_code'] ?? '',
                'faculty_name' => $c['faculty_name'] ?? '',
                'flag_scope' => $c['flag_scope'] ?? '',
                'flag_date' => $c['flag_date'] ?? '',
                'late_days_count' => $c['late_days_count'] ?? 1,
                'late_minutes_total' => $c['late_minutes_total'] ?? 0,
                'status' => 'CANDIDATE',
                'reason' => $c['trigger_reason'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function streamCsvDownload(array $rows, string $filename): StreamedResponse
    {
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

    /**
     * @param  array<string, mixed>  $roomBreaksReport
     * @return list<array<string, mixed>>
     */
    private function flattenRoomBreaksForCsv(array $roomBreaksReport): array
    {
        $rows = [];
        foreach ($roomBreaksReport['rooms'] ?? [] as $room) {
            $breaksText = implode(' | ', array_map(
                static fn (array $b): string => "{$b['label']} ({$b['window']}, {$b['duration_minutes']}m, {$b['scope']})",
                $room['break_slots'] ?? [],
            ));
            $rows[] = [
                'campus_code' => $room['campus_code'] ?? '—',
                'building_code' => $room['building_code'] ?? '—',
                'floor_label' => $room['floor_label'] ?? '—',
                'room_no' => $room['room_no'] ?? '—',
                'room_type' => $room['room_type'] ?? '—',
                'break_slots_count' => $room['break_slots_count'] ?? 0,
                'break_minutes_per_day' => $room['break_minutes_per_day'] ?? 0,
                'break_windows' => $breaksText !== '' ? $breaksText : 'None',
                'tasks_count' => $room['tasks_count'] ?? 0,
                'held_count' => $room['held_count'] ?? 0,
                'not_held_count' => $room['not_held_count'] ?? 0,
                'late_count' => $room['late_count'] ?? 0,
                'break_overlap_count' => $room['break_overlap_count'] ?? 0,
                'scheduled_minutes' => $room['scheduled_minutes'] ?? 0,
                'credited_minutes' => $room['credited_minutes'] ?? 0,
                'utilization_pct' => $room['utilization_pct'] ?? 0,
            ];
        }

        return $rows;
    }

    private function isPureOversightUser(User $user): bool
    {
        return ! $user->hasPermission('reports_all_faculty')
            && ($user->hasPermission('floor_manager') || $user->hasPermission('building_incharge'))
            && $user->faculty === null;
    }
}
