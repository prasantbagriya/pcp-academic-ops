<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>CA Monthly CL Deduction Statement</title>
    <style>
        @page { margin: 8mm 8mm; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 7.5px; color: #010440; margin: 0; line-height: 1.3; }
        .header { background: #010440; color: #ffffff; padding: 9px 12px; border-radius: 4px; margin-bottom: 8px; }
        .tag { color: #99a637; font-size: 6.8px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8px; }
        .title { font-size: 12px; font-weight: bold; margin: 2px 0; }
        .kpi { width: 100%; border-collapse: collapse; margin-bottom: 8px; table-layout: fixed; }
        .kpi td { border: 0.8px solid #ccd3d9; background: #f6f8fa; padding: 4px 6px; word-wrap: break-word; }
        .lbl { font-size: 6.2px; color: #4b71bf; text-transform: uppercase; font-weight: bold; }
        .val { font-size: 9.5px; font-weight: bold; margin-top: 1px; }
        table.data { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.data thead { display: table-header-group; }
        table.data tr { page-break-inside: avoid; }
        table.data th { background: #010440; color: #ffffff; font-size: 6.3px; text-align: left; padding: 3.5px 3.5px; border: 0.7px solid #010440; word-wrap: break-word; overflow-wrap: break-word; }
        table.data td { font-size: 6.4px; padding: 3px 3.5px; border: 0.7px solid #ccd3d9; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        .badge-ok { background: #eef3d3; color: #010440; padding: 1px 4px; font-weight: bold; }
        .badge-warn { background: #fee2e2; color: #7f1d1d; padding: 1px 4px; font-weight: bold; }
        .badge-info { background: #e0e7ff; color: #1e3a8a; padding: 1px 4px; font-weight: bold; }
    </style>
</head>
<body>
    @php($s = $overview['summary'])
    <div class="header">
        <div class="tag">PCP Academic Operations · CA / Accounts Payroll Review</div>
        <div class="title">{{ $title }} — {{ $overview['billing_month'] }}</div>
        <div>Rule: {{ $s['points_per_half_cl'] }} pts = {{ $s['cl_step'] }} CL · Carry-Forward: {{ $s['carry_forward_enabled'] ? 'ON' : 'OFF' }} · Generated: {{ $generatedAt }}</div>
    </div>

    <table class="kpi">
        <tr>
            <td><div class="lbl">Faculty Statements</div><div class="val">{{ $s['total_faculty'] }}</div></td>
            <td><div class="lbl">Opening Carry</div><div class="val">{{ $s['total_opening_carry'] }} pts</div></td>
            <td><div class="lbl">Month Fault Pts</div><div class="val">+{{ $s['total_month_fault_points'] }} pts</div></td>
            <td><div class="lbl">Total CL Deducted</div><div class="val" style="color: #9f1239;">{{ $s['total_cl_deducted'] }} CL</div></td>
            <td><div class="lbl">Next Carry-Forward</div><div class="val">{{ $s['total_closing_carry'] }} pts</div></td>
            <td><div class="lbl">Approved / Sent / Returned</div><div class="val">{{ $s['approved_count'] }} / {{ $s['sent_to_ca_count'] }} / {{ $s['returned_count'] }}</div></td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th>Faculty</th>
                <th>Wing · Dept</th>
                @if($includeCarry)<th>Open Carry</th>@endif
                <th>Month Pts</th>
                <th>Gross</th>
                <th>CL Deducted</th>
                @if($includeCarry)<th>Next Carry</th>@endif
                @if($includeReasons)<th>Reasons Breakdown</th>@endif
                <th>CA Status</th>
                @if($includeRemarks)<th>Remarks / Reviewed By</th>@endif
            </tr>
        </thead>
        <tbody>
            @forelse($overview['rows'] as $row)
                <tr>
                    <td><strong>{{ $row['faculty_code'] }}</strong> — {{ $row['faculty_name'] }}</td>
                    <td>{{ $row['campus_code'] }} · {{ $row['department'] }}</td>
                    @if($includeCarry)<td>{{ $row['opening_carry_forward_points'] }}</td>@endif
                    <td>+{{ $row['month_fault_points'] }}</td>
                    <td><strong>{{ $row['gross_points'] }}</strong></td>
                    <td style="color: #9f1239; font-weight: bold;">{{ $row['cl_deducted'] }} CL</td>
                    @if($includeCarry)<td>{{ $row['closing_carry_forward_points'] }} pts</td>@endif
                    @if($includeReasons)<td>{{ $row['reasons_summary'] }}</td>@endif
                    <td>
                        <span class="{{ $row['ca_status'] === 'APPROVED' ? 'badge-ok' : ($row['ca_status'] === 'RETURNED' ? 'badge-warn' : 'badge-info') }}">
                            {{ $row['ca_status'] }}
                        </span>
                    </td>
                    @if($includeRemarks)
                        <td>
                            {{ $row['ca_remarks'] ?? ($row['custom_ah_note'] ?? '—') }}
                            @if(!empty($row['ca_reviewed_by_name']))
                                <br /><span style="color: #64748b;">({{ $row['ca_reviewed_by_name'] }})</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="10" style="text-align: center; color: #64748b;">No statements available for {{ $overview['billing_month'] }}.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
