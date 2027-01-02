<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>PCP Academic Ops — Password Reset OTP</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f8fa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#010440;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f6f8fa;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:540px;background-color:#ffffff;border:1px solid #ccd3d9;border-radius:12px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#010440;padding:22px 24px;color:#ffffff;">
                            <div style="font-size:11px;font-weight:700;letter-spacing:1.2px;color:#99a637;text-transform:uppercase;">
                                Prince Eduhub · Sikar
                            </div>
                            <h1 style="margin:6px 0 0 0;font-size:20px;font-weight:700;color:#ffffff;">
                                PCP Academic Ops
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;">
                            <p style="margin:0 0 12px 0;font-size:15px;font-weight:600;color:#010440;">
                                Hello {{ $user->name ?? 'Team Member' }},
                            </p>
                            <p style="margin:0 0 20px 0;font-size:14px;line-height:1.55;color:#334155;">
                                {{ $introText ?? 'Use the following 6-digit One-Time Password (OTP) to reset your PCP Academic Ops account password. This code is valid for 15 minutes.' }}
                            </p>

                            <div style="background-color:#f6f8fa;border:1px solid #ccd3d9;border-radius:10px;padding:18px;text-align:center;margin-bottom:20px;">
                                <div style="font-size:11px;font-weight:700;letter-spacing:1px;color:#4b71bf;text-transform:uppercase;margin-bottom:8px;">
                                    {{ $codeLabel ?? 'Password Reset Code' }}
                                </div>
                                <div style="font-family:'Courier New',Courier,monospace;font-size:34px;font-weight:700;letter-spacing:10px;color:#010440;">
                                    {{ $otp }}
                                </div>
                            </div>

                            @if (! empty($resetUrl))
                            <div style="text-align:center;margin-bottom:20px;">
                                <a href="{{ $resetUrl }}" target="_blank" style="display:inline-block;background-color:#3b4fbf;color:#ffffff;text-decoration:none;font-size:13px;font-weight:600;padding:10px 22px;border-radius:8px;">
                                    Open Portal
                                </a>
                            </div>
                            @endif

                            <p style="margin:0;font-size:12px;line-height:1.5;color: #334155;">
                                If you did not request this verification code, please ignore this email or notify your Campus Academic Coordinator.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
