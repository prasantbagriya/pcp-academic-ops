<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP Floor &amp; Building Accountability Report</title>
    <style>
        @page { margin: 8mm 8mm; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 7.5px; color: #010440; margin: 0; line-height: 1.28; }
        .header { background: #010440; color: #ffffff; padding: 9px 12px; border-radius: 4px; margin-bottom: 8px; }
        .header-tag { color: #99a637; font-size: 6.8px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8px; }
        .header-title { font-size: 12px; font-weight: bold; margin: 2px 0; }
        .header-sub { font-size: 7.2px; color: #cbd5e1; margin-top: 2px; }
        .kpi-grid { width: 100%; border-collapse: collapse; margin-bottom: 8px; page-break-inside: avoid; table-layout: fixed; }
        .kpi-grid td { border: 0.8px solid #ccd3d9; background: #f6f8fa; padding: 4px 5px; width: 16.6%; vertical-align: top; word-wrap: break-word; }
        .kpi-lbl { font-size: 6px; color: #4b71bf; text-transform: uppercase; font-weight: bold; }
        .kpi-val { font-size: 9.5px; font-weight: bold; color: #010440; margin-top: 1px; }
        .kpi-sub { font-size: 6.2px; color: #475569; margin-top: 1px; }
        h2 { font-size: 9.2px; color: #010440; border-bottom: 1.2px solid #3b4fbf; padding-bottom: 2px; margin: 9px 0 4px; page-break-after: avoid; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 7px; table-layout: fixed; }
        table.data thead { display: table-header-group; }
        table.data tr { page-break-inside: avoid; }
        table.data th { background: #010440; color: #ffffff; font-size: 6px; text-align: left; padding: 3px 3px; border: 0.7px solid #010440; word-wrap: break-word; overflow-wrap: break-word; }
        table.data td { font-size: 6.2px; padding: 2.5px 3px; border: 0.7px solid #ccd3d9; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        .badge-ok { background: #eef3d3; color: #010440; padding: 1px 4px; font-weight: bold; }
        .badge-warn { background: #fee2e2; color: #7f1d1d; padding: 1px 4px; font-weight: bold; }
        .badge-amber { background: #fef3c7; color: #78350f; padding: 1px 4px; font-weight: bold; }
    </style>
</head>
<body>
    @php($k = $report['kpis'])
    <div class="header">
        <div class="header-tag">PCP Academic Operations · {{ $report['viewer_mode'] === 'FLOOR_INCHARGE_ANONYMOUS' ? 'Floor Manager Accountability' : 'Floor & Building Manager Oversight Report' }}</div>
        <div class="header-title">
            @if(!empty($report['selected_building_incharge']))
                Building Manager Report: {{ $report['selected_building_incharge']['name'] }}
            @elseif(!empty($report['selected_incharge']))
                Floor Manager Report: {{ $report['selected_incharge']['name'] }}
            @else
                Consolidated Floor &amp; Building Accountability Summary
            @endif
        </div>
        <div class="header-sub">
            Period: {{ $report['week_label'] }} ({{ $report['week_start'] }} to {{ $report['week_end'] }}) ·
            Submission Window: {{ $report['floor_submission_window_minutes'] ?? 30 }} min ·
            Teacher Identities Redacted · Generated: {{ $generatedAt }}
        </div>
    </div>

    <table class="kpi-grid">
        <tr>
            <td>
                <div class="kpi-lbl">Assigned Slots</div>
                <div class="kpi-val">{{ $k['total_assigned_slots'] }}</div>
                <div class="kpi-sub">Elapsed: {{ $k['elapsed_slots'] }}</div>
            </td>
            <td>
                <div class="kpi-lbl">Completed Exits</div>
                <div class="kpi-val">{{ $k['completed_submissions_count'] }}</div>
                <div class="kpi-sub">{{ $k['compliance_rate_pct'] }}% Compliance</div>
            </td>
            <td>
                <div class="kpi-lbl">Not Submitted</div>
                <div class="kpi-val">{{ $k['not_submitted_count'] }}</div>
                <div class="kpi-sub">Out Pending: {{ $k['missing_exit_count'] }}</div>
            </td>
            <td>
                <div class="kpi-lbl">Floor Defaults</div>
                <div class="kpi-val">{{ $k['floor_defaults_count'] ?? 0 }}</div>
                <div class="kpi-sub">{{ $k['missed_entry_defaults_count'] ?? 0 }} Entry · {{ $k['missed_exit_defaults_count'] ?? 0 }} Exit</div>
            </td>
            <td>
                <div class="kpi-lbl">Warnings Issued</div>
                <div class="kpi-val">{{ $k['warnings_issued_count'] ?? 0 }}</div>
                <div class="kpi-sub">Late Join Delays: {{ $k['delayed_room_joins_count'] ?? 0 }}</div>
            </td>
            <td>
                <div class="kpi-lbl">Resolutions / Acc</div>
                <div class="kpi-val">{{ $k['resolutions_raised_count'] }} ({{ $k['accuracy_rate_pct'] }}%)</div>
                <div class="kpi-sub">{{ $k['timing_objections_count'] }} Time · {{ $k['approved_corrections_count'] }} Err</div>
            </td>
        </tr>
    </table>

    @if(!empty($report['building_incharges_comparison']))
        <h2>1. Building Manager Supervision Summary</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Building Manager</th>
                    <th>Assigned Buildings</th>
                    <th>Floor Team</th>
                    <th>Assigned</th>
                    <th>Completed</th>
                    <th>Not Sub</th>
                    <th>Out Pending</th>
                    <th>Defaults</th>
                    <th>Warnings</th>
                    <th>Resolutions</th>
                    <th>Compliance</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['building_incharges_comparison'] as $bi)
                    <tr>
                        <td><strong>{{ $bi['incharge']['name'] }}</strong><br />{{ $bi['incharge']['is_active'] ? 'Active' : 'Inactive' }}</td>
                        <td>{{ collect($bi['assigned_buildings'])->pluck('code')->implode(', ') ?: '—' }}</td>
                        <td>{{ $bi['floor_incharges_count'] }}</td>
                        <td>{{ $bi['kpis']['total_assigned_slots'] }}</td>
                        <td>{{ $bi['kpis']['completed_submissions_count'] }}</td>
                        <td>{{ $bi['kpis']['not_submitted_count'] }}</td>
                        <td>{{ $bi['kpis']['missing_exit_count'] }}</td>
                        <td>{{ $bi['kpis']['floor_defaults_count'] ?? 0 }}</td>
                        <td>{{ $bi['kpis']['warnings_issued_count'] ?? 0 }} (Bld: {{ $bi['warnings_received_count'] ?? 0 }})</td>
                        <td>{{ $bi['kpis']['resolutions_raised_count'] }} ({{ $bi['kpis']['timing_objections_count'] }}T)</td>
                        <td><span class="{{ $bi['kpis']['compliance_rate_pct'] >= 85 ? 'badge-ok' : 'badge-warn' }}">{{ $bi['kpis']['compliance_rate_pct'] }}%</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($report['building_summary']))
        <h2>2. Building-Wise Floor Accountability</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Campus · Building</th>
                    <th>Floor Mgrs</th>
                    <th>Assigned</th>
                    <th>Completed</th>
                    <th>Not Sub</th>
                    <th>Out Pending</th>
                    <th>Defaults</th>
                    <th>Warnings</th>
                    <th>Resolutions</th>
                    <th>Compliance</th>
                    <th>Accuracy</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['building_summary'] as $b)
                    <tr>
                        <td><strong>{{ $b['campus_code'] ? $b['campus_code'].' · ' : '' }}{{ $b['building_code'] }}</strong> — {{ $b['building_name'] }}</td>
                        <td>{{ $b['floor_incharges_count'] }}</td>
                        <td>{{ $b['kpis']['total_assigned_slots'] }}</td>
                        <td>{{ $b['kpis']['completed_submissions_count'] }}</td>
                        <td>{{ $b['kpis']['not_submitted_count'] }}</td>
                        <td>{{ $b['kpis']['missing_exit_count'] }}</td>
                        <td>{{ $b['kpis']['floor_defaults_count'] ?? 0 }}</td>
                        <td>{{ $b['kpis']['warnings_issued_count'] ?? 0 }}</td>
                        <td>{{ $b['kpis']['resolutions_raised_count'] }} ({{ $b['kpis']['timing_objections_count'] }}T)</td>
                        <td><span class="{{ $b['kpis']['compliance_rate_pct'] >= 85 ? 'badge-ok' : 'badge-warn' }}">{{ $b['kpis']['compliance_rate_pct'] }}%</span></td>
                        <td>{{ $b['kpis']['accuracy_rate_pct'] }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($report['floor_incharges_comparison']))
        <h2>3. Floor Manager Individual Performance</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Floor Manager</th>
                    <th>Campus · Building · Floor</th>
                    <th>Assigned</th>
                    <th>Completed</th>
                    <th>Not Sub</th>
                    <th>Out Pending</th>
                    <th>Defaults</th>
                    <th>Warnings</th>
                    <th>Resolutions (Time)</th>
                    <th>Compliance</th>
                    <th>Accuracy</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['floor_incharges_comparison'] as $fi)
                    <tr>
                        <td><strong>{{ $fi['incharge']['name'] }}</strong>
                            @if(($fi['kpis']['approved_leave_days'] ?? 0) > 0)
                                <br /><span class="badge-amber">Leave: {{ $fi['kpis']['approved_leave_days'] }}d</span>
                            @endif
                            @if(($fi['kpis']['coverage_days_count'] ?? 0) > 0)
                                <br /><span class="badge-ok">Covered: {{ $fi['kpis']['coverage_days_count'] }}d</span>
                            @endif
                        </td>
                        <td>{{ collect([$fi['incharge']['campus_code'] ?? null, $fi['incharge']['building_code'] ?? null, $fi['incharge']['floor_label'] ?? null])->filter()->implode(' · ') }}</td>
                        <td>{{ $fi['kpis']['total_assigned_slots'] }}</td>
                        <td>{{ $fi['kpis']['completed_submissions_count'] }}</td>
                        <td>{{ $fi['kpis']['not_submitted_count'] }}</td>
                        <td>{{ $fi['kpis']['missing_exit_count'] }}</td>
                        <td>{{ $fi['kpis']['floor_defaults_count'] ?? 0 }}</td>
                        <td>{{ $fi['kpis']['warnings_issued_count'] ?? 0 }}</td>
                        <td>{{ $fi['kpis']['resolutions_raised_count'] }} ({{ $fi['kpis']['timing_objections_count'] }}T)</td>
                        <td><span class="{{ $fi['kpis']['compliance_rate_pct'] >= 85 ? 'badge-ok' : 'badge-warn' }}">{{ $fi['kpis']['compliance_rate_pct'] }}%</span></td>
                        <td>{{ $fi['kpis']['accuracy_rate_pct'] }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>4. Day-Wise Floor Submission &amp; Resolution Trend</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Date</th>
                <th>Assigned</th>
                <th>Submitted</th>
                <th>Not Submitted</th>
                <th>Out-Time Pending</th>
                <th>Floor Defaults</th>
                <th>Late Room Joins</th>
                <th>Resolutions (Time)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['daily_rows'] ?? [] as $d)
                <tr>
                    <td>
                        <strong>{{ $d['day_name'] }} · {{ $d['date'] }}</strong>
                        @if(!empty($d['on_leave']))
                            <br /><span class="badge-amber">ON LEAVE ({{ $d['leave_type'] }})@if(!empty($d['covered_by_name'])) · Covered by {{ $d['covered_by_name'] }}@endif</span>
                        @endif
                        @if(!empty($d['covering_for_names']))
                            <br /><span class="badge-ok">Covering: {{ $d['covering_for_names'] }}</span>
                        @endif
                    </td>
                    <td>{{ $d['assigned_slots'] }}</td>
                    <td>{{ $d['submitted_complete'] }}</td>
                    <td>{{ $d['not_submitted'] }}</td>
                    <td>{{ $d['missing_exit'] }}</td>
                    <td>{{ $d['floor_defaults_count'] ?? 0 }}</td>
                    <td>{{ $d['delayed_room_joins'] ?? 0 }} ({{ \App\Support\DurationFormatter::formatMinutes($d['delayed_room_join_minutes'] ?? 0) }})</td>
                    <td>{{ $d['resolutions_count'] }} ({{ $d['timing_objections_count'] }}T)</td>
                </tr>
            @empty
                <tr><td colspan="8">No daily oversight activity in selected range.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($report['floor_default_events']))
        <h2>5. Floor Manager Missed Windows &amp; Permanent Defaults</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date &amp; Slot</th>
                    <th>Building · Room · Floor</th>
                    <th>Default Type</th>
                    <th>Miss Reason</th>
                    <th>Floor Manager / Fixed By</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['floor_default_events'] as $ev)
                    <tr>
                        <td>{{ $ev['date'] }}<br />{{ $ev['scheduled_slot'] }}</td>
                        <td>{{ $ev['building_code'] }} · {{ $ev['room_no'] }} ({{ $ev['floor_label'] }})</td>
                        <td><span class="badge-warn">{{ $ev['floor_default_type'] }}</span></td>
                        <td>{{ $ev['floor_miss_reason'] ?: 'Window expired' }}</td>
                        <td>{{ $ev['logged_by_name'] }} @if(!empty($ev['corrected_by_name'])) <br />Fixed by: {{ $ev['corrected_by_name'] }} @endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($report['floor_warnings']))
        <h2>6. Issued Floor Manager Warnings</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Category</th>
                    <th>Recipient</th>
                    <th>Building · Issued By</th>
                    <th>Reason</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['floor_warnings'] as $w)
                    <tr>
                        <td>{{ $w['warning_date'] }}</td>
                        <td>{{ $w['category'] }}</td>
                        <td>{{ $report['viewer_mode'] === 'FLOOR_INCHARGE_ANONYMOUS' ? 'You' : ($w['floor_user_name'] ?? 'Floor Incharge') }}</td>
                        <td>{{ $w['building_code'] ?? '—' }} · {{ $w['issued_by_name'] ?? 'Building Head' }}</td>
                        <td>{{ $w['reason'] }}</td>
                        <td><span class="{{ $w['status'] === 'ACKNOWLEDGED' ? 'badge-ok' : 'badge-amber' }}">{{ $w['status'] }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($report['floor_logs_ledger']))
        <h2>7. Floor Submissions &amp; Out-Time Ledger (Redacted of Teacher Identities)</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Date &amp; Slot</th>
                    <th>Building · Room · Floor</th>
                    <th>Batch / Activity</th>
                    <th>Logged By</th>
                    <th>Status &amp; Entry/Exit</th>
                    <th>Delay / Note</th>
                    <th>Objections</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['floor_logs_ledger'] as $row)
                    <tr>
                        <td>{{ $row['date'] }}<br />{{ $row['time'] }}</td>
                        <td>{{ $row['building_code'] }} · {{ $row['room_no'] }} ({{ $row['floor_label'] }})</td>
                        <td>{{ $row['batch_display'] }}</td>
                        <td>{{ $row['logged_by_name'] }}</td>
                        <td>
                            @if($row['status'] === 'NAHI_HUA')
                                <span class="badge-amber">NOT ATTENDED</span>
                            @else
                                {{ $row['exit_pending'] ? 'EXIT PENDING' : $row['status'] }} ({{ $row['actual_in_time'] ?? '--:--' }} -> {{ $row['actual_out_time'] ?? '--:--' }})
                            @endif
                        </td>
                        <td>
                            @if(($row['teacher_arrived_on_time'] ?? false) && ($row['late_room_join_minutes'] ?? 0) > 0)
                                +{{ $row['late_room_join_minutes'] }}m wait ({{ $row['delay_reason'] ?? 'Room wait' }})
                            @elseif($row['missed_before_next_class'])
                                Missed exit before next class
                            @else
                                Within window
                            @endif
                        </td>
                        <td>{{ $row['objections_count'] }} ({{ $row['timing_objections_count'] }}T)</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
