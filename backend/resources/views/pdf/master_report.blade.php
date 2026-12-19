<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP Academic Operations Master Report</title>
    <style>
        @page { margin: 8mm 8mm; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 7.5px; color: #010440; margin: 0; line-height: 1.28; }
        .header { background: #010440; color: #ffffff; padding: 9px 12px; border-radius: 4px; margin-bottom: 8px; }
        .header-tag { color: #99a637; font-size: 6.8px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8px; }
        .header-title { font-size: 12px; font-weight: bold; margin: 2px 0; }
        .kpi-grid { width: 100%; border-collapse: collapse; margin-bottom: 8px; page-break-inside: avoid; table-layout: fixed; }
        .kpi-grid td { border: 0.8px solid #ccd3d9; background: #f6f8fa; padding: 4px 5px; width: 16.6%; vertical-align: top; word-wrap: break-word; }
        .kpi-lbl { font-size: 6px; color: #4b71bf; text-transform: uppercase; font-weight: bold; }
        .kpi-val { font-size: 9px; font-weight: bold; color: #010440; margin-top: 1px; }
        h2 { font-size: 9.2px; color: #010440; border-bottom: 1.2px solid #3b4fbf; padding-bottom: 2px; margin: 9px 0 4px; page-break-after: avoid; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 7px; table-layout: fixed; }
        table.data thead { display: table-header-group; }
        table.data tr { page-break-inside: avoid; }
        table.data th { background: #010440; color: #ffffff; font-size: 6px; text-align: left; padding: 3px 3px; border: 0.7px solid #010440; word-wrap: break-word; overflow-wrap: break-word; }
        table.data td { font-size: 6.2px; padding: 2.5px 3px; border: 0.7px solid #ccd3d9; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        .badge-ok { background: #eef3d3; color: #010440; padding: 1px 4px; font-weight: bold; }
        .badge-warn { background: #fee2e2; color: #7f1d1d; padding: 1px 4px; font-weight: bold; }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-tag">PCP Academic Operations · Consolidated Master Report</div>
        <div class="header-title">
            @if($overview['selected_faculty'])
                Individual Faculty Report: {{ $overview['selected_faculty']['faculty_code'] }} — {{ $overview['selected_faculty']['name'] }}
            @else
                All-Faculty Duty, Attendance, EOD &amp; Governance Summary
            @endif
        </div>
        <div>Range: {{ $overview['date_from'] }} to {{ $overview['date_to'] }} · Generated: {{ $generatedAt }}</div>
    </div>

    @php($k = $overview['headline_kpis'])
    <table class="kpi-grid">
        <tr>
            <td><div class="kpi-lbl">Faculty</div><div class="kpi-val">{{ $k['faculty_count'] }}</div></td>
            <td><div class="kpi-lbl">Total Tasks</div><div class="kpi-val">{{ $k['total_tasks'] }}</div></td>
            <td><div class="kpi-lbl">Held / Late</div><div class="kpi-val">{{ $k['held_rate_pct'] }}% · {{ $k['late_arrivals_count'] ?? 0 }}L</div></td>
            <td><div class="kpi-lbl">Scheduled / Credited</div><div class="kpi-val">{{ \App\Support\DurationFormatter::formatMinutes($k['scheduled_minutes'] ?? ($k['scheduled_hours'] * 60)) }} / {{ \App\Support\DurationFormatter::formatMinutes($k['credited_minutes'] ?? ($k['credited_hours'] * 60)) }}</div></td>
            <td><div class="kpi-lbl">EOD Coverage</div><div class="kpi-val">{{ $k['eod_coverage_pct'] }}%</div></td>
            <td><div class="kpi-lbl">Resolutions / Notices</div><div class="kpi-val">{{ $k['resolutions_total'] }} / {{ $k['notices_total'] }}</div></td>
        </tr>
    </table>

    <h2>1. Campus Execution Summary</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Campus</th>
                <th>Faculty</th>
                <th>Tasks</th>
                <th>Held</th>
                <th>Scheduled Duration</th>
                <th>Credited Duration</th>
                <th>Clashes</th>
            </tr>
        </thead>
        <tbody>
            @forelse($overview['visual_series']['campus_comparison'] as $c)
                <tr>
                    <td><strong>{{ $c['campus_code'] }}</strong> — {{ $c['campus_name'] }}</td>
                    <td>{{ $c['faculty_count'] }}</td>
                    <td>{{ $c['tasks_count'] }}</td>
                    <td>{{ $c['held_count'] }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($c['scheduled_hours']) }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($c['credit_hours']) }}</td>
                    <td>{{ $c['clash_count'] }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No campus records in selected range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>2. Faculty Duty, Punctuality &amp; Governance Table</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Code</th>
                <th>EMP</th>
                <th>Name</th>
                <th>Dept</th>
                <th>Campus</th>
                <th>Tasks / Held</th>
                <th>Sched / Cred</th>
                <th>Norm</th>
                <th>EOD</th>
                <th>Clashes</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($overview['tables']['all_faculty_summary'] as $row)
                <tr>
                    <td><strong>{{ $row['faculty_code'] }}</strong></td>
                    <td>{{ $row['emp_code'] ?? '—' }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td>{{ $row['department'] }}</td>
                    <td>{{ $row['home_campus_code'] }}</td>
                    <td>{{ $row['tasks_count'] }} / {{ $row['held_count'] }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($row['scheduled_hours']) }} / {{ \App\Support\DurationFormatter::formatHours($row['credited_hours']) }}</td>
                    <td>{{ \App\Support\DurationFormatter::formatHours($row['norm_hours']) }}</td>
                    <td>{{ $row['eod_count'] }}</td>
                    <td>{{ $row['clash_count'] }}</td>
                    <td>
                        <span class="{{ in_array($row['compliance_status'], ['COMPLIANT', 'EXEMPT', 'ON_LEAVE'], true) ? 'badge-ok' : 'badge-warn' }}">
                            {{ $row['compliance_status'] }}
                        </span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if(!empty($overview['tables']['subject_summary']))
        <h2>3. Subject-Wise Delivery Summary</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Subject</th>
                    <th>Faculty</th>
                    <th>Batches</th>
                    <th>Held / Tasks</th>
                    <th>EOD Coverage</th>
                    <th>Scheduled</th>
                    <th>Credited</th>
                    <th>Attainment</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['subject_summary'] as $sub)
                    <tr>
                        <td><strong>{{ $sub['subject'] }}</strong></td>
                        <td>{{ $sub['faculty_count'] }}</td>
                        <td>{{ $sub['batches_count'] }}</td>
                        <td>{{ $sub['held_count'] }} / {{ $sub['tasks_count'] }}</td>
                        <td>{{ $sub['eod_coverage_pct'] }}%</td>
                        <td>{{ \App\Support\DurationFormatter::formatMinutes($sub['scheduled_minutes']) }}</td>
                        <td>{{ \App\Support\DurationFormatter::formatMinutes($sub['credited_minutes']) }}</td>
                        <td>{{ $sub['attainment_pct'] }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['batch_summary']))
        <h2>4. Batch / Division Execution Summary</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Batch</th>
                    <th>Campuses</th>
                    <th>Subjects</th>
                    <th>Held / Tasks</th>
                    <th>EOD %</th>
                    <th>Scheduled</th>
                    <th>Credited</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['batch_summary'] as $bat)
                    <tr>
                        <td><strong>{{ $bat['batch_display'] }}</strong></td>
                        <td>{{ $bat['campus_codes'] }}</td>
                        <td>{{ $bat['subjects'] }}</td>
                        <td>{{ $bat['held_count'] }} / {{ $bat['tasks_count'] }}</td>
                        <td>{{ $bat['eod_coverage_pct'] }}%</td>
                        <td>{{ \App\Support\DurationFormatter::formatMinutes($bat['scheduled_minutes']) }}</td>
                        <td>{{ \App\Support\DurationFormatter::formatMinutes($bat['credited_minutes']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['punctuality_proxy']))
        <h2>5. Punctuality, Late Arrivals &amp; Proxy Summary (Minutes &lt; 1h in Minutes)</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Faculty</th>
                    <th>Batch / Room</th>
                    <th>Scheduled</th>
                    <th>Actual In / Out</th>
                    <th>Late Delta</th>
                    <th>Proxy / Note</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['punctuality_proxy'] as $p)
                    <tr>
                        <td>{{ $p['date'] }}</td>
                        <td><strong>{{ $p['faculty_code'] ?? '—' }}</strong> {{ $p['faculty_name'] ?? '' }}</td>
                        <td>{{ $p['batch_display'] }} · {{ $p['room_no'] }}</td>
                        <td>{{ $p['scheduled_slot'] }}</td>
                        <td>{{ $p['actual_in'] ?? '—' }} / {{ $p['actual_out'] ?? '—' }}</td>
                        <td>
                            @if($p['late_minutes'] > 0)
                                <span class="badge-warn">+{{ \App\Support\DurationFormatter::formatMinutes($p['late_minutes']) }} late</span>
                            @else
                                <span class="badge-ok">On Time</span>
                            @endif
                        </td>
                        <td>
                            @if($p['is_substitute'])
                                Proxy: {{ $p['substitute_faculty_code'] ?? 'SUB' }}
                            @elseif($p['missed_before_next_class'])
                                Missed Exit Window
                            @else
                                {{ $p['status'] }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @php($flags = array_merge($overview['punctuality_governance']['persisted_flags'] ?? [], $overview['punctuality_governance']['live_candidates'] ?? []))
    @if(!empty($flags))
        <h2>6. Academic Head Late Flags &amp; Threshold Breaches</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Faculty</th>
                    <th>Flag Type</th>
                    <th>Date / Week</th>
                    <th>Breach Detail</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($flags as $flg)
                    <tr>
                        <td><strong>{{ $flg['faculty_code'] ?? '—' }}</strong> {{ $flg['faculty_name'] ?? '' }}</td>
                        <td>{{ $flg['flag_scope'] ?? '' }}</td>
                        <td>{{ $flg['flag_date'] ?? '' }}</td>
                        <td>{{ $flg['trigger_reason'] ?? '' }}</td>
                        <td><span class="{{ ($flg['status'] ?? 'LIVE') === 'OPEN' || empty($flg['status']) ? 'badge-warn' : 'badge-ok' }}">{{ $flg['status'] ?? 'CANDIDATE' }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($floorOversight) && (!empty($floorOversight['building_incharges_comparison']) || !empty($floorOversight['floor_incharges_comparison'])))
        <h2>7. Floor Manager &amp; Building Manager Oversight Summary</h2>
        @if(!empty($floorOversight['building_incharges_comparison']))
            <table class="data">
                <thead>
                    <tr>
                        <th>Building Manager</th>
                        <th>Assigned Buildings</th>
                        <th>Floor Team</th>
                        <th>Assigned / Completed</th>
                        <th>Not Sub / Out Pend</th>
                        <th>Defaults / Warn</th>
                        <th>Compliance</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($floorOversight['building_incharges_comparison'] as $bi)
                        <tr>
                            <td><strong>{{ $bi['incharge']['name'] }}</strong></td>
                            <td>{{ collect($bi['assigned_buildings'])->pluck('code')->implode(', ') ?: '—' }}</td>
                            <td>{{ $bi['floor_incharges_count'] }}</td>
                            <td>{{ $bi['kpis']['total_assigned_slots'] }} / {{ $bi['kpis']['completed_submissions_count'] }}</td>
                            <td>{{ $bi['kpis']['not_submitted_count'] }} / {{ $bi['kpis']['missing_exit_count'] }}</td>
                            <td>{{ $bi['kpis']['floor_defaults_count'] ?? 0 }}D / {{ $bi['kpis']['warnings_issued_count'] ?? 0 }}W</td>
                            <td><span class="{{ $bi['kpis']['compliance_rate_pct'] >= 85 ? 'badge-ok' : 'badge-warn' }}">{{ $bi['kpis']['compliance_rate_pct'] }}%</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if(!empty($floorOversight['floor_incharges_comparison']))
            <table class="data">
                <thead>
                    <tr>
                        <th>Floor Manager</th>
                        <th>Campus · Building · Floor</th>
                        <th>Assigned / Completed</th>
                        <th>Not Sub / Out Pend</th>
                        <th>Defaults / Warnings</th>
                        <th>Resolutions (Time)</th>
                        <th>Compliance / Acc</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($floorOversight['floor_incharges_comparison'] as $fi)
                        <tr>
                            <td><strong>{{ $fi['incharge']['name'] }}</strong></td>
                            <td>{{ collect([$fi['incharge']['campus_code'] ?? null, $fi['incharge']['building_code'] ?? null, $fi['incharge']['floor_label'] ?? null])->filter()->implode(' · ') }}</td>
                            <td>{{ $fi['kpis']['total_assigned_slots'] }} / {{ $fi['kpis']['completed_submissions_count'] }}</td>
                            <td>{{ $fi['kpis']['not_submitted_count'] }} / {{ $fi['kpis']['missing_exit_count'] }}</td>
                            <td>{{ $fi['kpis']['floor_defaults_count'] ?? 0 }}D / {{ $fi['kpis']['warnings_issued_count'] ?? 0 }}W</td>
                            <td>{{ $fi['kpis']['resolutions_raised_count'] }} ({{ $fi['kpis']['timing_objections_count'] }}T)</td>
                            <td>{{ $fi['kpis']['compliance_rate_pct'] }}% / {{ $fi['kpis']['accuracy_rate_pct'] }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif

    @if(!empty($overview['tables']['staff_leave_ledger']))
        <h2>8. Staff Leave &amp; Replacement Coverage Ledger</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Person</th>
                    <th>Role</th>
                    <th>Wing</th>
                    <th>Leave / Scope</th>
                    <th>Status</th>
                    <th>Affected / Replacement Coverage</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['staff_leave_ledger'] as $lv)
                    <tr>
                        <td>{{ $lv['date'] }}</td>
                        <td><strong>{{ $lv['person_name'] }}</strong>{{ !empty($lv['person_code']) ? ' ('.$lv['person_code'].')' : '' }}</td>
                        <td>{{ $lv['role_label'] }}</td>
                        <td>{{ $lv['campus_code'] }}</td>
                        <td>{{ $lv['leave_type'] }} · {{ $lv['scope_label'] }}</td>
                        <td><span class="{{ $lv['status'] === 'APPROVED' ? 'badge-ok' : 'badge-warn' }}">{{ $lv['status'] }}</span></td>
                        <td>
                            <span class="{{ $lv['coverage_status'] === 'UNCOVERED' ? 'badge-warn' : 'badge-ok' }}">
                                {{ $lv['coverage_status'] }}
                            </span>
                            @if(!empty($lv['replacement_summary']) && $lv['replacement_summary'] !== '—')
                                · {{ $lv['replacement_summary'] }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['batch_planned_vs_taken']['rows']))
        <h2>9. Planned vs Taken Lectures (Batch × Subject DPR Reconciliation)</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Batch</th>
                    <th>Wing · Subject</th>
                    <th>Source</th>
                    <th>Planned / OCS</th>
                    <th>DPR Held (Reg/Sub)</th>
                    <th>Not Held / Leave / Pend</th>
                    <th>EOD Done / Mismatch</th>
                    <th>Taken %</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['batch_planned_vs_taken']['rows'] as $bp)
                    <tr>
                        <td><strong>{{ $bp['batch_display'] }}</strong></td>
                        <td>{{ $bp['campus_code'] }} · {{ $bp['subject'] }}</td>
                        <td>{{ $bp['planned_source'] }}</td>
                        <td>{{ $bp['planned_lectures'] }} / {{ $bp['ocs_scheduled_lectures'] }}</td>
                        <td>{{ $bp['dpr_held_count'] }} ({{ $bp['held_regular_count'] }}/{{ $bp['held_substitute_count'] }})</td>
                        <td>{{ $bp['dpr_not_held_count'] }} / {{ $bp['dpr_leave_count'] }} / {{ $bp['dpr_pending_count'] }}</td>
                        <td>
                            {{ $bp['eod_completed_count'] }} /
                            <span class="{{ ($bp['status_mismatch_count'] ?? 0) > 0 ? 'badge-warn' : 'badge-ok' }}">
                                {{ $bp['status_mismatch_count'] ?? 0 }}
                            </span>
                        </td>
                        <td>{{ $bp['taken_pct'] }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['daily_dpr_compliance']['rows']))
        <h2>10. Daily DPR / EOD Compliance (Cutoff: {{ $overview['tables']['daily_dpr_compliance']['summary']['cutoff_label'] ?? '11:59 PM IST' }})</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Faculty</th>
                    <th>Wing</th>
                    <th>Filled / Expected</th>
                    <th>Completed / In Proc</th>
                    <th>Submitted At (IST)</th>
                    <th>Status @ EOD</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($overview['tables']['daily_dpr_compliance']['rows'], 0, 120) as $dc)
                    <tr>
                        <td>{{ $dc['date'] }}</td>
                        <td><strong>{{ $dc['faculty_code'] ?? '—' }}</strong> {{ $dc['faculty_name'] }}</td>
                        <td>{{ $dc['campus_code'] }}</td>
                        <td>{{ $dc['filled_count'] }} / {{ $dc['expected_count'] }} ({{ $dc['filled_pct'] }}%)</td>
                        <td>{{ $dc['completed_count'] }} / {{ $dc['in_process_count'] }}</td>
                        <td>{{ $dc['submitted_at_label'] ?? '—' }}</td>
                        <td>
                            <span class="{{ in_array($dc['compliance_bucket'], ['ON_TIME_FILLED', 'ON_LEAVE'], true) ? 'badge-ok' : 'badge-warn' }}">
                                {{ $dc['bucket_label'] }}
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['penalty_cl_ledger']['rows']))
        <h2>11. Monthly CL Deduction, Fault Reasons &amp; Carry-Forward ({{ $overview['tables']['penalty_cl_ledger']['billing_month'] }})</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Faculty</th>
                    <th>Wing</th>
                    <th>Open Carry</th>
                    <th>Month Pts</th>
                    <th>Gross</th>
                    <th>CL Deducted</th>
                    <th>Next Carry</th>
                    <th>Reasons Breakdown</th>
                    <th>CA Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['penalty_cl_ledger']['rows'] as $cl)
                    <tr>
                        <td><strong>{{ $cl['faculty_code'] }}</strong> {{ $cl['faculty_name'] }}</td>
                        <td>{{ $cl['campus_code'] }}</td>
                        <td>{{ $cl['opening_carry_forward_points'] }}</td>
                        <td>+{{ $cl['month_fault_points'] }}</td>
                        <td><strong>{{ $cl['gross_points'] }}</strong></td>
                        <td style="color: #9f1239; font-weight: bold;">{{ $cl['cl_deducted'] }} CL</td>
                        <td>{{ $cl['closing_carry_forward_points'] }} pts</td>
                        <td>{{ $cl['reasons_summary'] }}</td>
                        <td>
                            <span class="{{ $cl['ca_status'] === 'APPROVED' ? 'badge-ok' : 'badge-warn' }}">
                                {{ $cl['ca_status'] }}
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['dsp_tracking']['weekly_pace']))
        <h2>12. Lecture Plan (DSP) Weekly Pace &amp; Delay Summary</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Week</th>
                    <th>Batch · Subject</th>
                    <th>Teacher</th>
                    <th>Done / Planned</th>
                    <th>Allotted Min</th>
                    <th>Taken Min</th>
                    <th>Variance</th>
                    <th>Flagged</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['dsp_tracking']['weekly_pace'] as $wp)
                    <tr>
                        <td>{{ $wp['week_label'] }}</td>
                        <td><strong>{{ $wp['batch_display'] }}</strong> · {{ $wp['campus_code'] }} · {{ $wp['subject'] }}</td>
                        <td>{{ $wp['owner_faculty_code'] ?? '—' }}</td>
                        <td>{{ $wp['completed_lectures'] }} / {{ $wp['planned_lectures'] }}</td>
                        <td>{{ $wp['planned_minutes'] }}m</td>
                        <td>{{ $wp['actual_minutes'] }}m</td>
                        <td>{{ ($wp['time_variance_minutes'] ?? 0) > 0 ? '+'.($wp['time_variance_minutes'] ?? 0).'m' : ($wp['time_variance_minutes'] ?? 0).'m' }}</td>
                        <td>{{ $wp['flagged_count'] ?? $wp['mismatch_count'] }}</td>
                        <td>
                            <span class="{{ in_array($wp['week_status'], ['COMPLETED', 'ON_TRACK'], true) ? 'badge-ok' : 'badge-warn' }}">
                                {{ $wp['week_status'] }}
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($overview['tables']['dsp_tracking']['teacher_summary']))
        <h2>13. Lecture Plan (DSP) Teacher Pace Analysis</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Teacher</th>
                    <th>Batch · Subject</th>
                    <th>Early</th>
                    <th>On Time</th>
                    <th>Extra Time</th>
                    <th>Days Var</th>
                    <th>Classes Var</th>
                    <th>Min Var</th>
                    <th>Topics With Extra Time</th>
                </tr>
            </thead>
            <tbody>
                @foreach($overview['tables']['dsp_tracking']['teacher_summary'] as $ts)
                    <tr>
                        <td><strong>{{ $ts['teacher_code'] }}</strong> · {{ $ts['teacher_name'] }}</td>
                        <td>{{ $ts['batch_display'] }} · {{ $ts['subject'] }}</td>
                        <td>{{ $ts['early_count'] }}</td>
                        <td>{{ $ts['on_time_count'] }}</td>
                        <td>{{ $ts['extra_time_count'] }}</td>
                        <td>{{ $ts['days_variance'] > 0 ? '+'.$ts['days_variance'].'d' : $ts['days_variance'].'d' }}</td>
                        <td>{{ $ts['classes_variance'] > 0 ? '+'.$ts['classes_variance'].'c' : $ts['classes_variance'].'c' }}</td>
                        <td>{{ $ts['time_variance_minutes'] > 0 ? '+'.$ts['time_variance_minutes'].'m' : $ts['time_variance_minutes'].'m' }}</td>
                        <td>{{ !empty($ts['extra_topics']) ? implode(', ', array_slice($ts['extra_topics'], 0, 4)) : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if(!empty($overview['tables']['holiday_leave_report']['calendar_days']) || !empty($overview['tables']['holiday_leave_report']['staff_summary']))
        @php($hlr = $overview['tables']['holiday_leave_report'])
        <h2>14. Academic Calendar — Holidays &amp; Staff Leave Summary</h2>
        <p style="font-size:8px;color:#475569;margin:0 0 5px 0;">
            Period: {{ $hlr['date_from'] }} to {{ $hlr['date_to'] }} |
            Calendar Days: {{ $hlr['summary']['total_calendar_days'] ?? 0 }} |
            Holidays/Vacations: {{ $hlr['summary']['total_holiday_days'] ?? 0 }}d |
            Sundays Off: {{ $hlr['summary']['sunday_off_days'] ?? 0 }} |
            Sunday Duty Calls: {{ $hlr['summary']['sunday_duty_count'] ?? 0 }} ({{ $hlr['summary']['sunday_duty_hours'] ?? 0 }}h) |
            Exams: {{ $hlr['summary']['exam_days_count'] ?? 0 }} |
            Net Working Days: {{ $hlr['summary']['net_working_days'] ?? 0 }}d |
            Approved Staff Leave Days: {{ $hlr['summary']['total_personal_leave_days'] ?? 0 }}d |
            Preserved Slots on Holidays: {{ $hlr['summary']['preserved_ocs_slots'] ?? 0 }} OCS / {{ $hlr['summary']['preserved_dpr_tasks'] ?? 0 }} DPR
        </p>
        @if(!empty($hlr['calendar_days']))
            <table class="data" style="margin-bottom:8px;">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Wing</th>
                        <th>Type</th>
                        <th>Title</th>
                        <th>Applies To</th>
                        <th>Weight</th>
                        <th>Schedule Lock</th>
                        <th>Preserved (OCS / DPR)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($hlr['calendar_days'] as $cd)
                        <tr>
                            <td>{{ $cd['calendar_date'] }}</td>
                            <td>{{ $cd['campus_code'] }}</td>
                            <td>{{ $cd['day_type'] }}</td>
                            <td><strong>{{ $cd['title'] }}</strong></td>
                            <td>{{ $cd['applies_to'] }}</td>
                            <td>{{ $cd['day_weight'] }}d</td>
                            <td>{{ !empty($cd['blocks_schedule']) ? 'LOCKED' : 'OPEN' }}</td>
                            <td>{{ $cd['preserved_ocs_slots'] }} / {{ $cd['preserved_dpr_tasks'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($hlr['staff_summary']))
            <table class="data">
                <thead>
                    <tr>
                        <th>Staff / Teacher</th>
                        <th>Role · Wing</th>
                        <th>Wing Holidays</th>
                        <th>Approved Leaves</th>
                        <th>CL / SL / EL / OD</th>
                        <th>Pending</th>
                        <th>Total Off</th>
                        <th>Net Working</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($hlr['staff_summary'] as $ps)
                        <tr>
                            <td><strong>{{ $ps['code'] }}</strong> · {{ $ps['name'] }}</td>
                            <td>{{ $ps['role_label'] }} · {{ $ps['campus_code'] }}</td>
                            <td>{{ $ps['wing_holiday_days'] }}d</td>
                            <td>{{ $ps['approved_leave_days'] }}d</td>
                            <td>{{ $ps['cl_days'] }} / {{ $ps['sl_days'] }} / {{ $ps['el_days'] }} / {{ $ps['od_days'] }}</td>
                            <td>{{ $ps['pending_leave_days'] }}d</td>
                            <td><strong>{{ $ps['total_days_off'] }}d</strong></td>
                            <td>{{ $ps['net_working_days'] }}d</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($hlr['sunday_duty_records']))
            <table class="data" style="margin-top:8px;">
                <thead>
                    <tr>
                        <th>Sunday Date</th>
                        <th>Faculty</th>
                        <th>Wing</th>
                        <th>Slots</th>
                        <th>Duty Hours</th>
                        <th>Task Types</th>
                        <th>Note</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($hlr['sunday_duty_records'] as $sd)
                        <tr>
                            <td>{{ $sd['schedule_date'] }}</td>
                            <td><strong>{{ $sd['faculty_code'] }}</strong> · {{ $sd['faculty_name'] }}</td>
                            <td>{{ $sd['campus_code'] }}</td>
                            <td>{{ $sd['slots_count'] }}</td>
                            <td>{{ $sd['duty_hours'] }}h ({{ $sd['duty_minutes'] }}m)</td>
                            <td>{{ $sd['task_types'] }}</td>
                            <td>{{ $sd['override_note'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif
    @if(!empty($overview['tables']['scheduler_submissions']['daily_rows']) || !empty($overview['tables']['scheduler_submissions']['wing_summary']))
        @php($ssr = $overview['tables']['scheduler_submissions'])
        <h2>15. Scheduler Submission Punctuality Report (All Wings — Cutoff {{ $ssr['cutoff_label'] ?? '' }})</h2>
        <p style="font-size:8px;color:#475569;margin:0 0 5px 0;">
            Expected: {{ $ssr['summary']['total_expected'] ?? 0 }} |
            Early: {{ $ssr['summary']['early_count'] ?? 0 }} |
            On Time: {{ $ssr['summary']['on_time_count'] ?? 0 }} |
            Late: {{ $ssr['summary']['late_count'] ?? 0 }} |
            Auto-Only: {{ $ssr['summary']['auto_only_count'] ?? 0 }} |
            Not Submitted: {{ $ssr['summary']['not_submitted_count'] ?? 0 }} |
            Holiday Exempt: {{ $ssr['summary']['holiday_exempt_count'] ?? 0 }} |
            On-Time Rate: {{ $ssr['summary']['on_time_rate_pct'] ?? 0 }}%
        </p>
        @if(!empty($ssr['wing_summary']))
            <table class="data" style="margin-bottom:8px;">
                <thead>
                    <tr>
                        <th>Wing</th>
                        <th>Expected</th>
                        <th>Early</th>
                        <th>On Time</th>
                        <th>Late</th>
                        <th>Auto-Only</th>
                        <th>Not Sub.</th>
                        <th>Avg Var</th>
                        <th>On-Time %</th>
                        <th>Post-Edits</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($ssr['wing_summary'] as $ws)
                        <tr>
                            <td><strong>{{ $ws['campus_code'] }}</strong> · {{ $ws['campus_name'] }}</td>
                            <td>{{ $ws['expected'] }}</td>
                            <td>{{ $ws['early_count'] }}</td>
                            <td>{{ $ws['on_time_count'] }}</td>
                            <td>{{ $ws['late_count'] }}</td>
                            <td>{{ $ws['auto_only_count'] }}</td>
                            <td>{{ $ws['not_submitted_count'] }}</td>
                            <td>{{ $ws['avg_variance_minutes'] > 0 ? '+'.$ws['avg_variance_minutes'].'m' : $ws['avg_variance_minutes'].'m' }}</td>
                            <td>{{ $ws['on_time_rate_pct'] }}%</td>
                            <td>{{ $ws['post_cutoff_edits'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($ssr['daily_rows']))
            <table class="data">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Wing</th>
                        <th>Deadline</th>
                        <th>Submitted At</th>
                        <th>Scheduler</th>
                        <th>Slots</th>
                        <th>Status</th>
                        <th>Early / Late</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(array_slice($ssr['daily_rows'], 0, 120) as $dr)
                        <tr>
                            <td>{{ $dr['schedule_date'] }}</td>
                            <td><strong>{{ $dr['campus_code'] }}</strong></td>
                            <td>{{ $dr['deadline_ist'] }}</td>
                            <td>{{ $dr['submitted_at_ist'] }}</td>
                            <td>{{ $dr['scheduler_name'] }}</td>
                            <td>{{ $dr['slots_count'] }}</td>
                            <td>{{ $dr['status'] }}</td>
                            <td>{{ $dr['variance_label'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif
</body>
</html>
