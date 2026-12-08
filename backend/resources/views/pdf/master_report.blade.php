<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>PCP Academic Operations Master Report</title>
    <style>
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 9.5px; color: #010440; margin: 16px 18px; }
        .header { background: #010440; color: #ffffff; padding: 12px 16px; border-radius: 4px; margin-bottom: 12px; }
        .header-tag { color: #99a637; font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; }
        .header-title { font-size: 15px; font-weight: bold; margin: 3px 0; }
        .kpi-grid { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .kpi-grid td { border: 1px solid #ccd3d9; background: #f6f8fa; padding: 7px 9px; width: 16.6%; }
        .kpi-lbl { font-size: 7.5px; color: #4b71bf; text-transform: uppercase; font-weight: bold; }
        .kpi-val { font-size: 12px; font-weight: bold; color: #010440; margin-top: 2px; }
        h2 { font-size: 11px; color: #010440; border-bottom: 1.5px solid #3b4fbf; padding-bottom: 3px; margin: 12px 0 6px; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.data th { background: #010440; color: #ffffff; font-size: 8px; text-align: left; padding: 5px 6px; border: 1px solid #010440; }
        table.data td { font-size: 8.5px; padding: 4px 6px; border: 1px solid #ccd3d9; }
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
            <td><div class="kpi-lbl">Held Rate</div><div class="kpi-val">{{ $k['held_rate_pct'] }}%</div></td>
            <td><div class="kpi-lbl">Scheduled / Credited</div><div class="kpi-val">{{ $k['scheduled_hours'] }}h / {{ $k['credited_hours'] }}h</div></td>
            <td><div class="kpi-lbl">EOD Coverage</div><div class="kpi-val">{{ $k['eod_coverage_pct'] }}%</div></td>
            <td><div class="kpi-lbl">Resolutions / Notices</div><div class="kpi-val">{{ $k['resolutions_total'] }} / {{ $k['notices_total'] }}</div></td>
        </tr>
    </table>

    <h2>Campus Execution Summary</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Campus</th>
                <th>Faculty</th>
                <th>Tasks</th>
                <th>Held</th>
                <th>Scheduled Hours</th>
                <th>Credited Hours</th>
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
                    <td>{{ $c['scheduled_hours'] }}h</td>
                    <td>{{ $c['credit_hours'] }}h</td>
                    <td>{{ $c['clash_count'] }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No campus records in selected range.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Faculty Duty, Punctuality &amp; Governance Table</h2>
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
            @foreach(array_slice($overview['tables']['all_faculty_summary'], 0, 120) as $row)
                <tr>
                    <td><strong>{{ $row['faculty_code'] }}</strong></td>
                    <td>{{ $row['emp_code'] ?? '—' }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td>{{ $row['department'] }}</td>
                    <td>{{ $row['home_campus_code'] }}</td>
                    <td>{{ $row['tasks_count'] }} / {{ $row['held_count'] }}</td>
                    <td>{{ $row['scheduled_hours'] }}h / {{ $row['credited_hours'] }}h</td>
                    <td>{{ $row['norm_hours'] }}h</td>
                    <td>{{ $row['eod_count'] }}</td>
                    <td>{{ $row['clash_count'] }}</td>
                    <td>
                        <span class="{{ $row['compliance_status'] === 'COMPLIANT' || $row['compliance_status'] === 'EXEMPT' ? 'badge-ok' : 'badge-warn' }}">
                            {{ $row['compliance_status'] }}
                        </span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
