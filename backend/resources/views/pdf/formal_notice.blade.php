<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>{{ $notice->reference_no ? $notice->reference_no . ' — ' : '' }}{{ $notice->title }}</title>
    <style>
        @page { margin: 13mm 14mm; }
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            font-size: 10.5px;
            color: #010440;
            margin: 0;
            line-height: 1.52;
        }
        .letterhead {
            background: #010440;
            color: #ffffff;
            padding: 20px 24px 17px;
            border-bottom: 4px solid #99a637;
            border-radius: 4px 4px 0 0;
        }
        .lh-table { width: 100%; border-collapse: collapse; }
        .lh-table td { vertical-align: middle; }
        .logo-box {
            width: 68px;
            padding-right: 16px;
        }
        .logo-box img {
            width: 56px;
            height: 56px;
            background: #ffffff;
            padding: 3px;
            border-radius: 4px;
            border: 1.5px solid #99a637;
        }
        .crest-seal {
            width: 56px;
            background: #0b1259;
            border: 2px solid #99a637;
            border-radius: 4px;
            padding: 8px 4px 7px;
            text-align: center;
        }
        .crest-main {
            font-size: 17px;
            font-weight: bold;
            color: #ffffff;
            letter-spacing: 1.5px;
            line-height: 1.05;
        }
        .crest-sub {
            font-size: 7.5px;
            font-weight: bold;
            color: #99a637;
            letter-spacing: 2px;
            border-top: 1px solid #3b4fbf;
            padding-top: 3px;
            margin-top: 3px;
            line-height: 1.05;
        }
        .brand-tag {
            font-size: 9px;
            font-weight: bold;
            color: #99a637;
            text-transform: uppercase;
            letter-spacing: 1.5px;
        }
        .brand-title {
            font-size: 20px;
            font-weight: bold;
            color: #ffffff;
            margin: 4px 0 2px;
            letter-spacing: 0.4px;
            line-height: 1.15;
        }
        .brand-dept {
            font-size: 10.5px;
            font-weight: bold;
            color: #e2e8f0;
        }
        .brand-sub {
            font-size: 8.5px;
            color: #cbd5e1;
            border-top: 1px solid #24306e;
            margin-top: 7px;
            padding-top: 5px;
        }
        .doc-strip {
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            border-top: 0;
            border-bottom: 2px solid #3b4fbf;
            padding: 8px 24px;
            margin-bottom: 13px;
            border-radius: 0 0 4px 4px;
        }
        .doc-strip-table { width: 100%; border-collapse: collapse; }
        .doc-strip-table td { vertical-align: middle; }
        .doc-strip-label {
            font-size: 10px;
            font-weight: bold;
            color: #010440;
            text-transform: uppercase;
            letter-spacing: 1.2px;
        }
        .ref-bar {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            border-bottom: 1.5px solid #3b4fbf;
        }
        .ref-bar td {
            padding: 5px 2px 7px;
            font-size: 9.5px;
        }
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 3px;
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .badge-info { background: #eef2ff; color: #1e3a8a; border: 1px solid #a5b4fc; }
        .badge-warning { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .badge-urgent { background: #fee2e2; color: #9f1239; border: 1px solid #fca5a5; }
        .to-block {
            background: #f6f8fa;
            border: 1px solid #ccd3d9;
            border-left: 3px solid #3b4fbf;
            padding: 9px 12px;
            margin-bottom: 12px;
            font-size: 10px;
        }
        .subject-bar {
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            padding: 7px 11px;
            font-size: 11px;
            font-weight: bold;
            color: #010440;
            margin-bottom: 12px;
        }
        .salutation {
            font-weight: bold;
            margin-bottom: 8px;
        }
        .notice-body p {
            margin: 0 0 8px 0;
        }
        .notice-body h3, .notice-body h4 {
            font-size: 11px;
            color: #010440;
            margin: 10px 0 5px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 2px;
        }
        .notice-body ul, .notice-body ol {
            margin: 4px 0 9px 18px;
            padding: 0;
        }
        .notice-body li {
            margin-bottom: 3px;
        }
        .notice-body blockquote {
            margin: 8px 0;
            padding: 7px 10px;
            background: #f8fafc;
            border-left: 3px solid #99a637;
            color: #1e293b;
        }
        .notice-body hr {
            border: 0;
            border-top: 1px solid #cbd5e1;
            margin: 9px 0;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
            margin: 10px 0 12px;
        }
        table.data th {
            background: #010440;
            color: #ffffff;
            font-size: 8.5px;
            text-align: left;
            padding: 5px 7px;
            border: 1px solid #010440;
        }
        table.data td {
            font-size: 9px;
            padding: 5px 7px;
            border: 1px solid #ccd3d9;
            vertical-align: top;
        }
        .action-box {
            margin-top: 10px;
            padding: 8px 11px;
            border: 1px solid #f59e0b;
            background: #fffbeb;
            color: #78350f;
            font-size: 9.5px;
        }
        .sign-footer {
            width: 100%;
            border-collapse: collapse;
            margin-top: 22px;
        }
        .sign-footer td {
            vertical-align: bottom;
            font-size: 9.5px;
        }
        .ack-box {
            border: 1px dashed #94a3b8;
            background: #f8fafc;
            padding: 6px 9px;
            font-size: 8.5px;
            color: #334155;
            display: inline-block;
        }
        .bottom-strip {
            margin-top: 18px;
            padding-top: 6px;
            border-top: 1px solid #ccd3d9;
            font-size: 8px;
            color: #475569;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="letterhead">
        <table class="lh-table">
            <tr>
                <td class="logo-box">
                    @if(!empty($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="PCP Logo" />
                    @else
                        <div class="crest-seal">
                            <div class="crest-main">PCP</div>
                            <div class="crest-sub">SIKAR</div>
                        </div>
                    @endif
                </td>
                <td>
                    <div class="brand-tag">
                        Prince Eduhub · {{ strtoupper($wingProfile['wing_code'] ?? ($campus?->code ?? 'PCP')) }} Wing
                    </div>
                    <div class="brand-title">PRINCE CAREER PIONEER (PCP)</div>
                    <div class="brand-dept">
                        Office of Academic Operations · {{ $wingProfile['wing_name'] ?? ($campus?->name ?? 'All Campuses') }} · {{ $wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)' }}
                    </div>
                    <div class="brand-sub">
                        {{ $notice->contact_line ?: (($wingProfile['wing_website'] ?? 'www.pcpsikar.com') . ' · ' . ($wingProfile['wing_contact_email'] ?? 'pcpsikar@gmail.com')) }}
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <div class="doc-strip">
        <table class="doc-strip-table">
            <tr>
                <td class="doc-strip-label">
                    Official {{ !empty($isStaffNotice) ? 'Staff' : 'Faculty' }} Notice / Memorandum ({{ strtoupper($wingProfile['wing_code'] ?? ($campus?->code ?? 'PCP')) }})
                </td>
                <td style="text-align: right;">
                    <span class="badge {{ $notice->severity === 'URGENT' ? 'badge-urgent' : ($notice->severity === 'WARNING' ? 'badge-warning' : 'badge-info') }}">
                        {{ $notice->displayCategoryLabel() }} · {{ $notice->severity }}
                    </span>
                </td>
            </tr>
        </table>
    </div>

    <table class="ref-bar">
        <tr>
            <td>
                <strong>Ref:</strong> {{ $notice->reference_no ?: ('No./AHO/' . $notice->id) }}
            </td>
            <td style="text-align: right;">
                <strong>Date:</strong> {{ $noticeDateFormatted }}
            </td>
        </tr>
    </table>

    <div class="to-block">
        <strong>To,</strong><br />
        @if(!empty($isStaffNotice) && !empty($staffRecipient))
            <strong>{{ $staffRecipient->name }}</strong>
            @if(!empty($staffRoleLabel))
                ({{ $staffRoleLabel }})
            @endif
            <br />
            @if(!empty($staffScopeLine))
                {{ $staffScopeLine }}<br />
            @endif
            PCP, {{ $wingProfile['wing_name'] ?? ($campus?->name ?? 'Academic Wing') }}, {{ $wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)' }}
        @else
            <strong>{{ $faculty->name }}</strong>
            @if(!empty($faculty->faculty_code))
                ({{ $faculty->faculty_code }}@if($showEmp && !empty($faculty->emp_code)) · EMP {{ $faculty->emp_code }}@endif)
            @endif
            <br />
            Educator, Department of {{ $faculty->department ?: ($faculty->subject ?: 'Academic') }}<br />
            PCP, {{ $wingProfile['wing_name'] ?? ($campus?->name ?? 'Academic Wing') }}, {{ $wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)' }}
        @endif
    </div>

    <div class="subject-bar">
        Subject: {{ $notice->title }}
    </div>

    @if(!empty($notice->salutation))
        <div class="salutation">{{ $notice->salutation }}</div>
    @endif

    <div class="notice-body">
        {!! $bodyHtml !!}
    </div>

    @if(!empty($structuredTable) && !empty($structuredTable['columns']) && !empty($structuredTable['rows']))
        <table class="data">
            <thead>
                <tr>
                    @foreach($structuredTable['columns'] as $col)
                        <th>{{ $col }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($structuredTable['rows'] as $row)
                    <tr>
                        @foreach($row as $cell)
                            <td>{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @php
        $resolvedTimeline = $timeline ?? $notice->timelineSummary();
        $pdfWingCode = $wingProfile['wing_code'] ?? ($campus?->code ?? 'PCP');
        $pdfWingName = $wingProfile['wing_name'] ?? ($campus?->name ?? 'Academic Wing');
        $pdfWingAddr = $wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)';
        $pdfAhName = $notice->ah_contact_name ?: ($wingProfile['academic_head_name'] ?? 'Academic Head');
        $pdfAhPhone = $notice->ah_contact_phone ?: ($wingProfile['academic_head_phone'] ?? null);
    @endphp

    @if((int) ($notice->fault_total_points ?? 0) > 0)
        @php
            $isPaperTier = \App\Models\PenaltyRule::isPaperCorrectionTierCode($notice->fault_rule_code);
            $fQty = max(1, (int) ($notice->fault_quantity ?? 1));
            $fUnit = max(1, (int) ($notice->fault_points_per_unit ?? $notice->fault_total_points));
        @endphp
        <div class="action-box" style="background: #fef2f2; border-color: #fca5a5; color: #7f1d1d; margin-top: 8px;">
            <strong>Linked Fault Credit Point:</strong>
            {{ $notice->fault_rule_name ?: 'Discipline Fault' }}
            — <strong>+{{ (int) $notice->fault_total_points }} pt</strong>
            @if($isPaperTier)
                ({{ $fQty }} correction{{ $fQty === 1 ? '' : 's' }} · PDF Tier)
            @else
                ({{ $fQty }} × {{ $fUnit }} pt)
            @endif
            <span style="font-size: 9px;"> · Applied to Fault Point Ledger &amp; monthly CL only after notice approval / reply window completion (removed if rejected by Academic Head).</span>
        </div>
    @endif

    @if(!empty($notice->action_required) || !empty($resolvedTimeline['effective_reply_deadline_slash']))
        <div class="action-box">
            @if(!empty($notice->action_required))
                <strong>Action Required:</strong> {{ $notice->action_required }}<br />
            @endif
            <strong>Reply / Objection Timeline:</strong>
            Submit acknowledgment or formal objection by <strong>{{ $resolvedTimeline['effective_reply_deadline_slash'] }}</strong>.
            If no objection is filed within the timeline, this notice stays Approved in your profile and reports.
        </div>
    @endif

    <table class="sign-footer">
        <tr>
            <td style="width: 55%;">
                @if(!empty($notice->cc_line))
                    <div style="margin-bottom: 8px; font-size: 9px; color: #334155;">
                        <strong>CC:</strong> {{ $notice->cc_line }}
                    </div>
                @endif
                <div class="ack-box">
                    <strong>Status:</strong> {{ $resolvedTimeline['final_validity_label'] }}
                    @if($notice->acknowledged_at !== null)
                        <br /><strong>Acknowledged:</strong> {{ $notice->acknowledged_at->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A') }} IST
                    @endif
                    @if(!empty($notice->teacher_reply_text))
                        <br /><strong>Teacher Objection / Reply:</strong> {{ $notice->teacher_reply_text }}
                    @elseif(!empty($notice->recipient_reply_text))
                        <br /><strong>Staff Objection / Reply:</strong> {{ $notice->recipient_reply_text }}
                    @endif
                    @if(!empty($notice->ah_review_note))
                        <br /><strong>AH Review ({{ $notice->ahReviewer?->name ?? 'Academic Head' }}):</strong> {{ $notice->ah_review_note }}
                    @endif
                </div>
            </td>
            <td style="width: 45%; text-align: right;">
                <div style="margin-bottom: 4px;">Best regards,</div>
                <strong style="font-size: 11px;">{{ $notice->signatory_line ?: $pdfAhName }}</strong><br />
                <span>{{ $notice->signatory_designation ?: ('Academic Head (' . $pdfWingCode . ') Campus') }}</span><br />
                <span style="font-size: 8.5px; color: #475569;">PCP, {{ $pdfWingName }} ({{ $pdfWingCode }})</span>
            </td>
        </tr>
    </table>

    <div class="bottom-strip">
        <div style="font-weight: bold; color: #010440; font-size: 8.5px; margin-bottom: 3px;">
            Academic Head ({{ $pdfWingCode }} Wing): {{ $pdfAhName }}@if(!empty($pdfAhPhone)) · Contact No: {{ $pdfAhPhone }}@endif
        </div>
        <div>
            PCP Official Record ({{ $pdfWingName }}) · {{ $notice->contact_line ?: 'www.pcpsikar.com · pcpsikar@gmail.com' }} · Generated {{ $generatedAtIst }}
        </div>
    </div>
</body>
</html>
