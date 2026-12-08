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
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;background-color:#ffffff;border:1px solid #ccd3d9;border-radius:12px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#010440;padding:20px 24px;color:#ffffff;">
                            <div style="font-size:11px;font-weight:700;letter-spacing:1.2px;color:#99a637;text-transform:uppercase;">
                                PCP Academic Ops · {{ $notice->category }} ({{ $notice->severity }})
                            </div>
                            <h1 style="margin:6px 0 0 0;font-size:18px;font-weight:700;color:#ffffff;">
                                {{ $notice->title }}
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;">
                            <p style="margin:0 0 12px 0;font-size:14px;font-weight:600;color:#010440;">
                                Dear {{ $faculty->name }} ({{ $faculty->faculty_code }}),
                            </p>
                            <div style="background-color:#f6f8fa;border:1px solid #ccd3d9;border-radius:10px;padding:16px;font-size:13.5px;line-height:1.6;color:#1e293b;margin-bottom:18px;">
                                {{ $notice->message }}
                            </div>

                            <p style="margin:0 0 16px 0;font-size:12.5px;line-height:1.5;color:#334155;">
                                <strong>Attached PDF Report:</strong> Aapki complete Daily Report ({{ $notice->notice_date?->toDateString() }}), Weekly Summary, Complaints &amp; Resolution history PDF mein attached hai aur app ke Teacher section mein bhi available hai.
                            </p>

                            <div style="text-align:center;margin-bottom:16px;">
                                <a href="{{ $portalUrl }}" target="_blank" style="display:inline-block;background-color:#3b4fbf;color:#ffffff;text-decoration:none;font-size:13px;font-weight:600;padding:10px 22px;border-radius:8px;">
                                    Open Teacher Portal &amp; Notices
                                </a>
                            </div>

                            <p style="margin:0;font-size:11px;color:#64748b;">
                                Issued by: {{ $issuerName }} · Date: {{ $notice->notice_date?->toDateString() }}
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
