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
        ])->setPaper('a4', 'portrait');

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

        if ($isAnonSelf && in_array($subType, ['floor_incharges', 'building_incharges', 'building_summary', 'floor_logs', 'floor_defaults', 'room_delays'], true)) {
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
            'include_drafts',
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
        if (
            in_array($reportType, ['scheduler_submissions', 'scheduler_wing_summary'], true)
            && ! $user->hasPermission('ocs_scheduler', 'reports_all_faculty', 'audit_alerts', 'user_access_management')
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: scheduler compliance exports require manager or scheduler permission.',
            ], 403);
        }
        $overview = $this->reportService->buildOverview($user, $request->only([
            'scope',
            'faculty_id',
            'campus_id',
            'date_from',
            'date_to',
            'include_drafts',
        ]));

        $tables = $overview['tables'];
        $rows = match ($reportType) {
            'all_faculty' => $tables['all_faculty_summary'],
            'weekly' => $tables['weekly_summary'],
            'monthly' => $tables['monthly_summary'],
            'yearly' => $tables['yearly_summary'],
            'subject_summary', 'subjects' => $tables['subject_summary'] ?? [],
            'batch_summary', 'batches' => $tables['batch_summary'] ?? [],
            'batch_planned_vs_taken', 'planned_vs_taken', 'batch_lectures' => $this->flattenBatchPlannedVsTakenForCsv(
                $tables['batch_planned_vs_taken'] ?? [],
                trim((string) $request->query('batch_display', '')),
            ),
            'daily_dpr_compliance', 'dpr_compliance' => $this->flattenDailyDprComplianceForCsv(
                $tables['daily_dpr_compliance'] ?? [],
                trim((string) $request->query('compliance_date', '')),
                strtoupper(trim((string) $request->query('bucket', ''))),
            ),
            'penalty_cl_ledger', 'cl_ledger' => $this->flattenPenaltyClLedgerForCsv($tables['penalty_cl_ledger'] ?? []),
            'dsp_weekly_pace' => $this->flattenDspWeeklyForCsv($tables['dsp_tracking']['weekly_pace'] ?? []),
            'dsp_topic_drift' => $this->flattenDspTopicsForCsv($tables['dsp_tracking']['topics'] ?? []),
            'dsp_teacher_pace' => $this->flattenDspTeacherPaceForCsv($tables['dsp_tracking']['teacher_summary'] ?? []),
            'holiday_register' => $this->flattenHolidayRegisterForCsv($tables['holiday_leave_report']['calendar_days'] ?? []),
            'holiday_leave_summary', 'holidays_leaves' => $this->flattenHolidayLeaveSummaryForCsv($tables['holiday_leave_report']['staff_summary'] ?? []),
            'sunday_duty_log' => $this->flattenSundayDutyForCsv($tables['holiday_leave_report']['sunday_duty_records'] ?? []),
            'scheduler_submissions' => $this->flattenSchedulerSubmissionsForCsv($tables['scheduler_submissions']['daily_rows'] ?? []),
            'scheduler_wing_summary' => $this->flattenSchedulerWingSummaryForCsv($tables['scheduler_submissions']['wing_summary'] ?? []),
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
                    'live_class_minutes' => $r['pure_class_minutes'],
                    'lunch_transfer_minutes' => $r['lunch_travel_minutes'] ?? 0,
                    'direct_wing_transfer_minutes' => $r['direct_travel_minutes'] ?? 0,
                    'total_wing_transfer_minutes' => $r['cross_wing_transit_minutes'] ?? 0,
                    'total_duty_minutes' => $r['admin_working_minutes'],
                    'free_gap_minutes' => $r['free_gap_minutes'] ?? 0,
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
            'include_drafts',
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
        ])->setPaper('a4', 'portrait');

        $filename = "PCP_Master_Operations_Report_{$overview['date_from']}_to_{$overview['date_to']}.pdf";

        return $pdf->download($filename);
    }

    private function enforceOversightBuildingAccess(Request $request): ?JsonResponse
    {
        $user = $request->user();
        $buildingId = $request->filled('building_id') ? (int) $request->query('building_id') : null;
        if ($user->isBuildingIncharge() && ! $user->isAdminHead() && ! $user->hasPermission('reports_all_faculty', 'audit_alerts')) {
            $date = $request->filled('date')
                ? (string) $request->query('date')
                : ($request->filled('week_start') ? (string) $request->query('week_start') : now('Asia/Kolkata')->toDateString());
            $coveringIds = app(\App\Services\LeaveAndCoverageService::class)
                ->coveringBuildingIdsForIncharge($user, $date);
            $allowed = array_values(array_unique(array_merge($user->effectiveAccessibleBuildingIds(), $coveringIds)));
            if ($buildingId !== null && ! in_array($buildingId, $allowed, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: Building Incharge can inspect only their assigned or covered building(s).',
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
        $maxRows = max(100, (int) config('services.exports.max_csv_rows', 10000));
        $truncated = count($rows) > $maxRows;
        $boundedRows = $truncated ? array_slice($rows, 0, $maxRows) : $rows;

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'X-Export-Row-Limit' => (string) $maxRows,
            'X-Export-Truncated' => $truncated ? 'true' : 'false',
        ];

        return response()->streamDownload(function () use ($boundedRows, $truncated, $maxRows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            if ($boundedRows === []) {
                fputcsv($handle, ['message']);
                fputcsv($handle, ['No matching report records found for the selected filters.']);
                fclose($handle);

                return;
            }

            fputcsv($handle, array_keys($boundedRows[0]));
            foreach ($boundedRows as $row) {
                fputcsv($handle, array_map(
                    static function ($v): string {
                        if (is_bool($v)) {
                            return $v ? 'YES' : 'NO';
                        }
                        if (is_array($v)) {
                            $v = json_encode($v, JSON_UNESCAPED_UNICODE) ?: '';
                        }
                        $str = (string) ($v ?? '');
                        $trimmed = ltrim($str, " \t\r\n");
                        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
                            return "'".$str;
                        }
                        if ($str !== '' && in_array($str[0], ["\t", "\r", "\n"], true)) {
                            return "'".$str;
                        }

                        return $str;
                    },
                    array_values($row),
                ));
            }
            if ($truncated) {
                fputcsv($handle, ["[TRUNCATED] Export capped at {$maxRows} rows. Narrow your date/campus filters to export remaining records."]);
            }
            fclose($handle);
        }, $filename, $headers);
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

    /**
     * @param  array<string, mixed>  $report
     * @return list<array<string, mixed>>
     */
    private function flattenBatchPlannedVsTakenForCsv(array $report, string $batchFilter): array
    {
        $rows = [];
        $needle = strtolower($batchFilter);
        foreach ($report['rows'] ?? [] as $r) {
            if ($needle !== '' && strtolower((string) ($r['batch_display'] ?? '')) !== $needle) {
                continue;
            }
            $rows[] = [
                'campus_code' => $r['campus_code'] ?? 'NA',
                'batch_display' => $r['batch_display'] ?? '',
                'subject' => $r['subject'] ?? '',
                'planned_source' => $r['planned_source'] ?? 'OCS',
                'dsp_total_lectures' => $r['dsp_total_lectures'] ?? 0,
                'dsp_planned_in_range' => $r['dsp_planned_in_range'] ?? 0,
                'ocs_scheduled_lectures' => $r['ocs_scheduled_lectures'] ?? 0,
                'planned_lectures' => $r['planned_lectures'] ?? 0,
                'dpr_held_count' => $r['dpr_held_count'] ?? 0,
                'held_regular_count' => $r['held_regular_count'] ?? 0,
                'held_substitute_count' => $r['held_substitute_count'] ?? 0,
                'dpr_not_held_count' => $r['dpr_not_held_count'] ?? 0,
                'dpr_leave_count' => $r['dpr_leave_count'] ?? 0,
                'dpr_pending_count' => $r['dpr_pending_count'] ?? 0,
                'dpr_reconciled' => (bool) ($r['dpr_reconciled'] ?? true),
                'eod_completed_count' => $r['eod_completed_count'] ?? 0,
                'eod_in_process_count' => $r['eod_in_process_count'] ?? 0,
                'eod_not_completed_count' => $r['eod_not_completed_count'] ?? 0,
                'eod_not_submitted_count' => $r['eod_not_submitted_count'] ?? 0,
                'held_without_eod_count' => $r['held_without_eod_count'] ?? 0,
                'eod_without_held_count' => $r['eod_without_held_count'] ?? 0,
                'status_mismatch_count' => $r['status_mismatch_count'] ?? 0,
                'variance_lectures' => $r['variance_lectures'] ?? 0,
                'taken_pct' => $r['taken_pct'] ?? 0,
                'dsp_target_lecture_no' => $r['dsp_target_lecture_no'] ?? 0,
                'dsp_completed_lecture_no' => $r['dsp_completed_lecture_no'] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array<string, mixed>>
     */
    private function flattenDailyDprComplianceForCsv(array $report, string $dateFilter, string $bucketFilter): array
    {
        $rows = [];
        foreach ($report['rows'] ?? [] as $r) {
            if ($dateFilter !== '' && (string) ($r['date'] ?? '') !== $dateFilter) {
                continue;
            }
            if ($bucketFilter !== '' && $bucketFilter !== 'ALL' && strtoupper((string) ($r['compliance_bucket'] ?? '')) !== $bucketFilter) {
                continue;
            }
            $rows[] = [
                'date' => $r['date'] ?? '',
                'campus_code' => $r['campus_code'] ?? 'NA',
                'faculty_code' => $r['faculty_code'] ?? '',
                'faculty_name' => $r['faculty_name'] ?? '',
                'expected_tasks' => $r['expected_count'] ?? 0,
                'offline_classes' => $r['offline_classes_count'] ?? 0,
                'filled_entries' => $r['filled_count'] ?? 0,
                'missing_entries' => $r['missing_count'] ?? 0,
                'completed_entries' => $r['completed_count'] ?? 0,
                'in_process_entries' => $r['in_process_count'] ?? 0,
                'not_completed_entries' => $r['not_completed_count'] ?? 0,
                'filled_pct' => $r['filled_pct'] ?? 0,
                'daily_signoff_submitted' => (bool) ($r['daily_signoff_submitted'] ?? false),
                'submitted_at_ist' => $r['submitted_at_label'] ?? '—',
                'cutoff_ist' => $r['cutoff_label'] ?? '11:59 PM IST',
                'late_by_minutes' => $r['late_by_minutes'] ?? 0,
                'status_at_eod' => $r['bucket_label'] ?? '',
                'bucket_code' => $r['compliance_bucket'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $ledgerReport
     * @return list<array<string, mixed>>
     */
    private function flattenPenaltyClLedgerForCsv(array $ledgerReport): array
    {
        $rows = [];
        foreach ($ledgerReport['rows'] ?? [] as $r) {
            $rows[] = [
                'billing_month' => $r['billing_month'] ?? '',
                'campus_code' => $r['campus_code'] ?? 'NA',
                'faculty_code' => $r['faculty_code'] ?? '',
                'faculty_name' => $r['faculty_name'] ?? '',
                'opening_carry_pts' => $r['opening_carry_forward_points'] ?? 0,
                'month_fault_pts' => $r['month_fault_points'] ?? 0,
                'gross_pts' => $r['gross_points'] ?? 0,
                'cl_deducted' => $r['cl_deducted'] ?? 0,
                'closing_carry_pts' => $r['closing_carry_forward_points'] ?? 0,
                'reasons_summary' => $r['reasons_summary'] ?? '',
                'ca_status' => $r['ca_status'] ?? 'DRAFT',
                'ca_reviewed_by' => $r['ca_reviewed_by_name'] ?? '',
                'ca_reviewed_at' => $r['ca_reviewed_at'] ?? '',
                'ca_remarks' => $r['ca_remarks'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $weeklyRows
     * @return list<array<string, mixed>>
     */
    private function flattenDspWeeklyForCsv(array $weeklyRows): array
    {
        return array_map(static fn (array $w): array => [
            'week' => $w['week_label'] ?? '',
            'campus_code' => $w['campus_code'] ?? 'NA',
            'batch_display' => $w['batch_display'] ?? '',
            'subject' => $w['subject'] ?? '',
            'teacher_code' => $w['owner_faculty_code'] ?? '',
            'teacher_name' => $w['owner_faculty_name'] ?? '',
            'lectures_done' => $w['completed_lectures'] ?? 0,
            'lectures_planned' => $w['planned_lectures'] ?? 0,
            'classes_taken' => $w['actual_sessions'] ?? 0,
            'classes_planned' => $w['planned_sessions'] ?? 0,
            'actual_minutes' => $w['actual_minutes'] ?? 0,
            'allotted_minutes' => $w['planned_minutes'] ?? 0,
            'time_variance_min' => $w['time_variance_minutes'] ?? 0,
            'max_delay_days' => $w['delay_days_max'] ?? 0,
            'flagged_count' => $w['flagged_count'] ?? 0,
            'status' => $w['week_status'] ?? 'ON_TRACK',
        ], $weeklyRows);
    }

    /**
     * @param  list<array<string, mixed>>  $topicRows
     * @return list<array<string, mixed>>
     */
    private function flattenDspTopicsForCsv(array $topicRows): array
    {
        return array_map(function (array $t): array {
            $topicSummary = is_array($t['topics'] ?? null) && $t['topics'] !== []
                ? implode(' | ', $this->flattenTopicNamesForCsv($t['topics']))
                : (string) ($t['topic_name'] ?? '');

            return [
                'week_no' => $t['week_no'] ?? 1,
                'lecture_no' => $t['lecture_no'] ?? 1,
                'lecture_name' => $t['lecture_name'] ?? '',
                'campus_code' => $t['campus_code'] ?? 'NA',
                'batch_display' => $t['batch_display'] ?? '',
                'subject' => $t['subject'] ?? '',
                'teacher_code' => $t['owner_faculty_code'] ?? '',
                'taught_by' => $t['taught_by'] ?? '',
                'topics_tree' => $topicSummary,
                'planned_days' => $t['planned_days'] ?? 1,
                'actual_days' => $t['actual_days'] ?? 0,
                'days_variance' => $t['days_variance'] ?? 0,
                'planned_classes' => $t['planned_sessions'] ?? 1,
                'ocs_scheduled_classes' => $t['ocs_scheduled_classes'] ?? 0,
                'actual_classes' => $t['actual_sessions'] ?? 0,
                'classes_variance' => $t['classes_variance'] ?? 0,
                'allotted_minutes' => $t['planned_minutes'] ?? 0,
                'taken_minutes' => $t['actual_minutes'] ?? 0,
                'time_variance_min' => $t['time_variance_minutes'] ?? 0,
                'completion_pct' => $t['completion_pct'] ?? 0,
                'pace_verdict' => $t['pace_verdict'] ?? 'PENDING',
                'verify_status' => $t['verify_status'] ?? 'PENDING',
                'flag_reason' => $t['flag_reason'] ?? '',
                'delay_reason' => $t['delay_reason_label'] ?? '',
            ];
        }, $topicRows);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function flattenTopicNamesForCsv(array $nodes, string $prefix = ''): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                continue;
            }
            $label = trim((string) ($n['topic'] ?? ''));
            if ($label === '') {
                continue;
            }
            $full = $prefix !== '' ? "{$prefix} > {$label}" : $label;
            $kids = [];
            if (is_array($n['children'] ?? null) && $n['children'] !== []) {
                $kids = $n['children'];
            } elseif (is_array($n['subtopics'] ?? null) && $n['subtopics'] !== []) {
                $kids = array_map(static fn ($s): array => is_array($s) ? $s : ['topic' => (string) $s], $n['subtopics']);
            }
            if ($kids === []) {
                $out[] = $full;
            } else {
                array_push($out, ...$this->flattenTopicNamesForCsv($kids, $full));
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $teacherRows
     * @return list<array<string, mixed>>
     */
    private function flattenDspTeacherPaceForCsv(array $teacherRows): array
    {
        return array_map(static fn (array $r): array => [
            'campus_code' => $r['campus_code'] ?? 'NA',
            'teacher_code' => $r['teacher_code'] ?? '',
            'teacher_name' => $r['teacher_name'] ?? '',
            'batch_display' => $r['batch_display'] ?? '',
            'subject' => $r['subject'] ?? '',
            'total_lectures' => $r['total_lectures'] ?? 0,
            'early_count' => $r['early_count'] ?? 0,
            'on_time_count' => $r['on_time_count'] ?? 0,
            'extra_time_count' => $r['extra_time_count'] ?? 0,
            'in_progress_count' => $r['in_progress_count'] ?? 0,
            'days_variance' => $r['days_variance'] ?? 0,
            'classes_variance' => $r['classes_variance'] ?? 0,
            'time_variance_min' => $r['time_variance_minutes'] ?? 0,
            'mismatch_count' => $r['mismatch_count'] ?? 0,
            'extra_time_topics' => is_array($r['extra_topics'] ?? null) ? implode('; ', $r['extra_topics']) : '',
        ], $teacherRows);
    }

    /**
     * @param  list<array<string, mixed>>  $calendarRows
     * @return list<array<string, mixed>>
     */
    private function flattenHolidayRegisterForCsv(array $calendarRows): array
    {
        return array_map(static fn (array $d): array => [
            'calendar_date' => $d['calendar_date'] ?? '',
            'end_date' => $d['end_date'] ?? '',
            'wing' => $d['campus_code'] ?? 'ALL WINGS',
            'day_type' => $d['day_type'] ?? '',
            'title' => $d['title'] ?? '',
            'applies_to' => $d['applies_to'] ?? 'ALL',
            'half_day' => ! empty($d['is_half_day']) ? 'YES' : 'NO',
            'day_weight' => $d['day_weight'] ?? 0,
            'schedule_locked' => ! empty($d['blocks_schedule']) ? 'LOCKED' : 'OPEN',
            'preserved_ocs_slots' => $d['preserved_ocs_slots'] ?? 0,
            'preserved_dpr_tasks' => $d['preserved_dpr_tasks'] ?? 0,
            'status' => ! empty($d['is_active']) ? 'ACTIVE' : 'ARCHIVED',
            'description' => $d['description'] ?? '',
        ], $calendarRows);
    }

    /**
     * @param  list<array<string, mixed>>  $staffRows
     * @return list<array<string, mixed>>
     */
    private function flattenHolidayLeaveSummaryForCsv(array $staffRows): array
    {
        return array_map(static fn (array $r): array => [
            'code' => $r['code'] ?? '',
            'name' => $r['name'] ?? '',
            'role' => $r['role_label'] ?? '',
            'wing' => $r['campus_code'] ?? '—',
            'wing_holiday_days' => $r['wing_holiday_days'] ?? 0,
            'approved_leave_days' => $r['approved_leave_days'] ?? 0,
            'cl_days' => $r['cl_days'] ?? 0,
            'sl_days' => $r['sl_days'] ?? 0,
            'el_days' => $r['el_days'] ?? 0,
            'od_days' => $r['od_days'] ?? 0,
            'other_leave_days' => $r['other_leave_days'] ?? 0,
            'half_days' => $r['half_days_count'] ?? 0,
            'pending_leave_days' => $r['pending_leave_days'] ?? 0,
            'rejected_leave_days' => $r['rejected_leave_days'] ?? 0,
            'total_days_off' => $r['total_days_off'] ?? 0,
            'net_working_days' => $r['net_working_days'] ?? 0,
            'covered_leaves' => $r['covered_count'] ?? 0,
            'uncovered_leaves' => $r['uncovered_count'] ?? 0,
            'sunday_off_days' => $r['sunday_off_days'] ?? 0,
            'sunday_duty_days' => $r['sunday_duty_days'] ?? 0,
            'sunday_duty_minutes' => $r['sunday_duty_minutes'] ?? 0,
            'leave_dates' => is_array($r['leave_dates'] ?? null) ? implode(', ', $r['leave_dates']) : '',
        ], $staffRows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function flattenSundayDutyForCsv(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'sunday_date' => $r['schedule_date'] ?? '',
            'faculty_code' => $r['faculty_code'] ?? '',
            'faculty_name' => $r['faculty_name'] ?? '',
            'wing' => $r['campus_code'] ?? '',
            'slots_count' => $r['slots_count'] ?? 0,
            'duty_minutes' => $r['duty_minutes'] ?? 0,
            'duty_hours' => $r['duty_hours'] ?? 0,
            'task_types' => $r['task_types'] ?? '',
            'note' => $r['override_note'] ?? '',
        ], $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function flattenSchedulerSubmissionsForCsv(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'schedule_date' => $r['schedule_date'] ?? '',
            'wing' => $r['campus_code'] ?? '',
            'deadline_ist' => $r['deadline_ist'] ?? '',
            'submitted_at_ist' => $r['submitted_at_ist'] ?? '',
            'scheduler_name' => $r['scheduler_name'] ?? '',
            'slots_count' => $r['slots_count'] ?? 0,
            'status' => $r['status'] ?? '',
            'variance_minutes' => $r['variance_minutes'] ?? '',
            'variance_label' => $r['variance_label'] ?? '',
            'post_cutoff_edits' => $r['post_cutoff_edits_count'] ?? 0,
        ], $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function flattenSchedulerWingSummaryForCsv(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'wing' => $r['campus_code'] ?? '',
            'wing_name' => $r['campus_name'] ?? '',
            'expected_days' => $r['expected'] ?? 0,
            'early_count' => $r['early_count'] ?? 0,
            'on_time_count' => $r['on_time_count'] ?? 0,
            'late_count' => $r['late_count'] ?? 0,
            'auto_only_count' => $r['auto_only_count'] ?? 0,
            'not_submitted_count' => $r['not_submitted_count'] ?? 0,
            'holiday_exempt_count' => $r['holiday_exempt_count'] ?? 0,
            'avg_variance_minutes' => $r['avg_variance_minutes'] ?? 0,
            'on_time_rate_pct' => $r['on_time_rate_pct'] ?? 0,
            'post_cutoff_edits' => $r['post_cutoff_edits'] ?? 0,
        ], $rows);
    }

    private function isPureOversightUser(User $user): bool
    {
        return ! $user->hasPermission('reports_all_faculty')
            && ($user->hasPermission('floor_manager') || $user->hasPermission('building_incharge'))
            && $user->faculty === null;
    }
}
