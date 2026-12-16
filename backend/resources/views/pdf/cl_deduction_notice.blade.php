<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>CL Deduction &amp; Carry-Forward Notice</title>
    <style>
        @page { margin: 14mm 14mm; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 9.5px; color: #010440; margin: 0; line-height: 1.45; }
        .header { background: #010440; color: #ffffff; padding: 14px 16px; border-radius: 4px; margin-bottom: 12px; }
        .tag { color: #99a637; font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; }
        .title { font-size: 15px; font-weight: bold; margin: 3px 0; }
        .meta { font-size: 8.5px; color: #ccd3d9; }
        .grid { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .grid td { border: 1px solid #ccd3d9; padding: 7px 9px; background: #f6f8fa; vertical-align: top; }
        .lbl { font-size: 7.5px; color: #4b71bf; text-transform: uppercase; font-weight: bold; }
        .val { font-size: 12px; font-weight: bold; color: #010440; margin-top: 2px; }
        .val-danger { color: #9f1239; }
        h2 { font-size: 10.5px; color: #010440; border-bottom: 1.5px solid #3b4fbf; padding-bottom: 3px; margin: 12px 0 6px; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.data th { background: #010440; color: #ffffff; font-size: 8px; text-align: left; padding: 5px 7px; border: 1px solid #010440; }
        table.data td { font-size: 8.5px; padding: 5px 7px; border: 1px solid #ccd3d9; vertical-align: top; }
        .badge-ok { background: #eef3d3; color: #010440; padding: 2px 6px; font-weight: bold; border: 1px solid #99a637; font-size: 8px; }
        .badge-warn { background: #fee2e2; color: #7f1d1d; padding: 2px 6px; font-weight: bold; border: 1px solid #fca5a5; font-size: 8px; }
        .badge-info { background: #e0e7ff; color: #1e3a8a; padding: 2px 6px; font-weight: bold; border: 1px solid #a5b4fc; font-size: 8px; }
        .note-box { border: 1px solid #ccd3d9; background: #f8fafc; padding: 8px 10px; border-radius: 3px; margin-top: 10px; font-size: 8.5px; }
        .sign-table { width: 100%; border-collapse: collapse; margin-top: 22px; }
        .sign-table td { width: 33.3%; padding: 8px; vertical-align: bottom; font-size: 8.5px; }
        .sign-line { border-top: 1px solid #64748b; padding-top: 4px; color: #334155; }
    </style>
</head>
<body>
    <div class="header">
        <div class="tag">PCP – Prince Eduhub, Sikar · Official HR / Payroll Notice</div>
        <div class="title">Monthly CL Deduction &amp; Fault Point Notice ({{ $notice['billing_month'] }})</div>
        <div class="meta">
            CC: Chartered Accountant / Accounts Department &nbsp;|&nbsp;
            Generated: {{ $notice['generated_at'] }}
        </div>
    </div>

    <table class="grid">
        <tr>
            <td style="width: 34%;">
                <div class="lbl">Faculty Name</div>
                <div class="val" style="font-size: 11px;">{{ $notice['faculty']['name'] }}</div>
                <div style="font-size: 8px; color: #475569;">
                    Code: <strong>{{ $notice['faculty']['code'] }}</strong>
                    @if(!empty($notice['show_emp']) && !empty($notice['faculty']['emp_code']))
                        · EMP: {{ $notice['faculty']['emp_code'] }}
                    @endif
                </div>
            </td>
            <td style="width: 33%;">
                <div class="lbl">Wing &amp; Department</div>
                <div class="val" style="font-size: 10.5px;">{{ $notice['faculty']['campus_code'] }} — {{ $notice['faculty']['department'] }}</div>
                <div style="font-size: 8px; color: #475569;">{{ $notice['faculty']['campus_name'] }}</div>
            </td>
            <td style="width: 33%;">
                <div class="lbl">CA / Accounts Status</div>
                <div style="margin-top: 4px;">
                    <span class="{{ $notice['ca_status'] === 'APPROVED' ? 'badge-ok' : ($notice['ca_status'] === 'RETURNED' ? 'badge-warn' : 'badge-info') }}">
                        {{ $notice['ca_status'] }}
                    </span>
                </div>
                @if(!empty($notice['ca_reviewed_at']))
                    <div style="font-size: 7.5px; color: #475569; margin-top: 3px;">
                        By {{ $notice['ca_reviewed_by'] ?? 'CA' }} · {{ $notice['ca_reviewed_at'] }}
                    </div>
                @endif
            </td>
        </tr>
    </table>

    <table class="grid">
        <tr>
            <td>
                <div class="lbl">Opening Carry-Forward</div>
                <div class="val">{{ $notice['opening_carry_forward_points'] }} pts</div>
            </td>
            <td>
                <div class="lbl">Month Fault Points</div>
                <div class="val">+{{ $notice['month_fault_points'] }} pts</div>
            </td>
            <td>
                <div class="lbl">Gross Total</div>
                <div class="val">{{ $notice['gross_points'] }} pts</div>
                <div style="font-size: 7.5px; color: #64748b;">Rule: {{ $notice['points_per_half_cl'] }} pts = {{ $notice['cl_step'] }} CL</div>
            </td>
            <td>
                <div class="lbl">CL Deduction</div>
                <div class="val val-danger">{{ $notice['cl_deducted'] }} CL</div>
            </td>
            <td>
                <div class="lbl">Next Month Carry</div>
                <div class="val">{{ $notice['closing_carry_forward_points'] }} pts</div>
                <div style="font-size: 7.5px; color: #64748b;">{{ !empty($notice['carry_forward_enabled']) ? 'Carried forward' : 'Disabled' }}</div>
            </td>
        </tr>
    </table>

    <h2>Itemized Fault Point Breakdown ({{ count($notice['entries']) }} entries)</h2>
    <table class="data">
        <thead>
            <tr>
                <th style="width: 12%;">Date</th>
                <th style="width: 24%;">Rule / Source</th>
                <th style="width: 38%;">Exact Reason</th>
                <th style="width: 10%;">Qty × Pt</th>
                <th style="width: 8%;">Total</th>
                <th style="width: 8%;">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($notice['entries'] as $entry)
                <tr>
                    <td>{{ $entry->entry_date?->toDateString() ?? $entry->entry_date }}</td>
                    <td>
                        <strong>{{ $entry->rule_name }}</strong><br />
                        <span style="font-size: 7.5px; color: #64748b;">{{ $entry->source }}</span>
                    </td>
                    <td>
                        {{ $entry->reason ?? '—' }}
                        @if($entry->status === 'WAIVED' && !empty($entry->waived_reason))
                            <br /><span style="color: #0f766e; font-size: 7.5px;">Waived: {{ $entry->waived_reason }}</span>
                        @endif
                    </td>
                    <td>{{ $entry->quantity }} × {{ $entry->points }}</td>
                    <td><strong>+{{ $entry->total_points }}</strong></td>
                    <td>
                        <span class="{{ $entry->status === 'ACTIVE' ? 'badge-warn' : 'badge-ok' }}">
                            {{ $entry->status }}
                        </span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" style="text-align: center; color: #64748b;">
                        No fault entries recorded in {{ $notice['billing_month'] }} (balance reflects carry-forward only).
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($notice['custom_ah_note']) || !empty($notice['ca_remarks']))
        <div class="note-box">
            @if(!empty($notice['custom_ah_note']))
                <div><strong>Academic Head Note:</strong> {{ $notice['custom_ah_note'] }}</div>
            @endif
            @if(!empty($notice['ca_remarks']))
                <div style="margin-top: 3px;"><strong>CA / Accounts Remark:</strong> {{ $notice['ca_remarks'] }}</div>
            @endif
        </div>
    @endif

    <table class="sign-table">
        <tr>
            <td><div class="sign-line"><strong>Faculty Signature</strong><br />{{ $notice['faculty']['name'] }}</div></td>
            <td><div class="sign-line"><strong>Academic Head</strong><br />PCP Academic Operations</div></td>
            <td><div class="sign-line"><strong>CA / Accounts Approval</strong><br />{{ $notice['ca_reviewed_by'] ?? 'Pending Verification' }}</div></td>
        </tr>
    </table>
</body>
</html>
