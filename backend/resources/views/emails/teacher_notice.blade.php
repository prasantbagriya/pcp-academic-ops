<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{{ $notice->title }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f8fa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#010440;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f6f8fa;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background-color:#ffffff;border:1px solid #ccd3d9;border-radius:10px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#010440;padding:22px 24px 18px;color:#ffffff;border-bottom:4px solid #99a637;">
                            @php
                                $emWingCode = $wingProfile['wing_code'] ?? ($campus?->code ?? 'PCP');
                                $emWingName = $wingProfile['wing_name'] ?? ($campus?->name ?? 'All Campuses');
                                $emWingAddr = $wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)';
                                $emAhName = $notice->ah_contact_name ?: ($wingProfile['academic_head_name'] ?? $issuerName);
                                $emAhPhone = $notice->ah_contact_phone ?: ($wingProfile['academic_head_phone'] ?? null);
                                $emTimeline = $timeline ?? $notice->timelineSummary();
                            @endphp
                            <div style="font-size:10px;font-weight:700;letter-spacing:1.6px;color:#99a637;text-transform:uppercase;">
                                Prince Eduhub · {{ strtoupper($emWingCode) }} Wing
                            </div>
                            <div style="font-size:19px;font-weight:800;letter-spacing:0.3px;color:#ffffff;margin:4px 0 2px 0;">
                                PRINCE CAREER PIONEER (PCP)
                            </div>
                            <div style="font-size:11px;font-weight:600;color:#e2e8f0;">
                                {{ $emWingName }} · {{ $emWingAddr }} · {{ $notice->displayCategoryLabel() }} ({{ $notice->severity }})
                            </div>
                            <div style="margin-top:12px;padding-top:10px;border-top:1px solid #24306e;">
                                <h1 style="margin:0;font-size:16px;font-weight:700;color:#ffffff;line-height:1.35;">
                                    {{ $notice->title }}
                                </h1>
                                @if(!empty($notice->reference_no))
                                    <div style="font-size:11px;color:#cbd5e1;margin-top:4px;">
                                        Ref: {{ $notice->reference_no }} · Date: {{ $notice->notice_date?->format('d/m/Y') }} · Reply Due: {{ $emTimeline['effective_reply_deadline_slash'] }}
                                    </div>
                                @endif
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:22px;">
                            <p style="margin:0 0 12px 0;font-size:13.5px;font-weight:600;color:#010440;">
                                {{ $notice->salutation ?: ('Dear ' . ($recipientName ?? $faculty?->name ?? 'Member') . (!empty($faculty?->faculty_code) ? ' (' . $faculty->faculty_code . ')' : '') . ',') }}
                            </p>

                            <div style="background-color:#f6f8fa;border:1px solid #ccd3d9;border-radius:8px;padding:14px 16px;font-size:13px;line-height:1.6;color:#1e293b;margin-bottom:16px;">
                                {!! $notice->effectiveBodyHtml() !!}
                            </div>

                            @if(!empty($notice->structured_table_json['columns']) && !empty($notice->structured_table_json['rows']))
                                <table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;margin-bottom:16px;font-size:12px;border:1px solid #ccd3d9;">
                                    <thead>
                                        <tr>
                                            @foreach($notice->structured_table_json['columns'] as $col)
                                                <th style="background-color:#010440;color:#ffffff;text-align:left;border:1px solid #010440;font-size:11px;">{{ $col }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($notice->structured_table_json['rows'] as $row)
                                            <tr>
                                                @foreach($row as $cell)
                                                    <td style="border:1px solid #ccd3d9;color:#010440;">{{ $cell }}</td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif

                            @if((int) ($notice->fault_total_points ?? 0) > 0)
                                @php
                                    $emPaperTier = \App\Models\PenaltyRule::isPaperCorrectionTierCode($notice->fault_rule_code);
                                    $emQty = max(1, (int) ($notice->fault_quantity ?? 1));
                                    $emUnit = max(1, (int) ($notice->fault_points_per_unit ?? $notice->fault_total_points));
                                @endphp
                                <div style="background-color:#fef2f2;border:1px solid #fca5a5;border-radius:6px;padding:10px 12px;font-size:12px;color:#7f1d1d;margin-bottom:12px;">
                                    <strong>Linked Fault Credit Point:</strong>
                                    {{ $notice->fault_rule_name ?: 'Discipline Fault' }}
                                    — <strong>+{{ (int) $notice->fault_total_points }} pt</strong>
                                    @if($emPaperTier)
                                        ({{ $emQty }} correction{{ $emQty === 1 ? '' : 's' }} &middot; PDF Tier).
                                    @else
                                        ({{ $emQty }} &times; {{ $emUnit }} pt).
                                    @endif
                                    Counts in Fault Point Ledger &amp; CL only after approval / timeline completion (removed if rejected by Academic Head).
                                </div>
                            @endif

                            @if(!empty($notice->action_required) || !empty($emTimeline['effective_reply_deadline_slash']))
                                <div style="background-color:#fffbeb;border:1px solid #f59e0b;border-radius:6px;padding:10px 12px;font-size:12.5px;color:#78350f;margin-bottom:16px;">
                                    @if(!empty($notice->action_required))
                                        <strong>Action Required:</strong> {{ $notice->action_required }}<br />
                                    @endif
                                    <strong>Reply / Objection Timeline:</strong> Submit acknowledgment or objection by <strong>{{ $emTimeline['effective_reply_deadline_slash'] }}</strong>. If no objection is submitted within timeline, this notice stays Approved in your profile &amp; reports.
                                </div>
                            @endif

                            <p style="margin:0 0 16px 0;font-size:12px;line-height:1.5;color:#334155;">
                                <strong>Attached PDF:</strong> Your formal PCP Official Notice Letterhead PDF{{ !empty($notice->include_daily_report_pdf) ? ' and Complete Daily Report PDF' : '' }} is attached to this email and also visible inside your {{ !empty($isStaffNotice) ? 'Staff Notices Inbox' : 'Teacher Home & Profile' }}.
                            </p>

                            <div style="text-align:center;margin-bottom:16px;">
                                <a href="{{ $portalUrl }}" target="_blank" style="display:inline-block;background-color:#3b4fbf;color:#ffffff;text-decoration:none;font-size:13px;font-weight:600;padding:10px 22px;border-radius:6px;">
                                    {{ !empty($isStaffNotice) ? 'Open Staff Portal & Reply / Acknowledge' : 'Open Teacher Portal & Reply / Acknowledge' }}
                                </a>
                            </div>

                            <p style="margin:0;font-size:11.5px;color:#475569;border-top:1px solid #e2e8f0;padding-top:10px;line-height:1.55;">
                                Best regards, <strong>{{ $notice->signatory_line ?: $emAhName }}</strong>
                                @if(!empty($notice->signatory_designation))
                                    · {{ $notice->signatory_designation }}
                                @endif
                                @if(!empty($notice->cc_line))
                                    <br />CC: {{ $notice->cc_line }}
                                @endif
                                <br /><strong>Academic Head ({{ $emWingCode }} Wing):</strong> {{ $emAhName }}@if(!empty($emAhPhone)) · <strong>Contact:</strong> {{ $emAhPhone }}@endif
                                <br />Issued Date: {{ $notice->notice_date?->toDateString() }}
                                @if(!empty($notice->contact_line))
                                    · {{ $notice->contact_line }}
                                @endif
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
