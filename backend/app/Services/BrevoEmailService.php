<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Faculty;
use App\Models\StaffNotice;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class BrevoEmailService
{
    public function isConfigured(): bool
    {
        $apiKey = trim((string) config('services.brevo.api_key', ''));
        if ($apiKey !== '') {
            return true;
        }

        $mailer = trim((string) config('mail.default', 'log'));
        if ($mailer === 'smtp') {
            $host = trim((string) config('mail.mailers.smtp.host', ''));
            $username = trim((string) config('mail.mailers.smtp.username', ''));
            $password = trim((string) config('mail.mailers.smtp.password', ''));

            return $host !== '' && ! in_array($host, ['127.0.0.1', 'localhost'], true) && $username !== '' && $password !== '';
        }

        return $mailer === 'failover';
    }

    /**
     * Send password reset 6-digit OTP email using Brevo Transactional Email API, falling back to Laravel Mail.
     *
     * @return array{success: bool, provider: string, message: string}
     */
    public function sendPasswordResetOtp(User $user, string $otp): array
    {
        $toEmail = trim((string) $user->email);
        if ($toEmail === '') {
            return [
                'success' => false,
                'provider' => 'none',
                'message' => 'Registered email address missing on account.',
            ];
        }

        $frontendUrl = rtrim((string) config('app.url', 'https://scheduler.coachingsinsikar.com'), '/');
        $resetUrl = $frontendUrl.'/login?identifier='.urlencode($toEmail);

        $html = view('emails.otp', [
            'user' => $user,
            'otp' => $otp,
            'resetUrl' => $resetUrl,
        ])->render();

        $brevoApiKey = trim((string) config('services.brevo.api_key', ''));
        if ($brevoApiKey !== '' && ! app()->environment('testing')) {
            try {
                $senderEmail = trim((string) config('services.brevo.sender_email', 'noreply@coachingsinsikar.com'));
                $senderName = trim((string) config('services.brevo.sender_name', 'PCP Academic Ops'));

                $response = Http::withHeaders([
                    'api-key' => $brevoApiKey,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ])->timeout(10)->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => [
                        'name' => $senderName !== '' ? $senderName : 'PCP Academic Ops',
                        'email' => $senderEmail !== '' ? $senderEmail : 'noreply@coachingsinsikar.com',
                    ],
                    'to' => [
                        [
                            'email' => $toEmail,
                            'name' => $user->name,
                        ],
                    ],
                    'subject' => 'PCP Academic Ops Password Reset Verification Code',
                    'htmlContent' => $html,
                    'textContent' => "Hello {$user->name}, your PCP Academic Ops password reset OTP is {$otp}. Valid for 15 minutes. Open reset page: {$resetUrl}",
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'provider' => 'brevo_api',
                        'message' => 'OTP email dispatched via Brevo.',
                    ];
                }

                Log::warning("Brevo SMTP API failed for user #{$user->id}: HTTP {$response->status()}");
            } catch (\Throwable $e) {
                Log::warning("Brevo SMTP API exception for user #{$user->id}: ".$e::class);
            }
        }

        try {
            Mail::send('emails.otp', [
                'user' => $user,
                'otp' => $otp,
                'resetUrl' => $resetUrl,
            ], function ($msg) use ($user, $toEmail): void {
                $msg->to($toEmail, $user->name)
                    ->subject('PCP Academic Ops Password Reset Verification Code');
            });

            return [
                'success' => true,
                'provider' => 'laravel_mail',
                'message' => 'OTP email dispatched.',
            ];
        } catch (\Throwable $e) {
            Log::warning("Laravel mail OTP fallback failed for user #{$user->id}: ".$e::class);

            return [
                'success' => false,
                'provider' => 'failed',
                'message' => 'Unable to send OTP email right now.',
            ];
        }
    }

    /**
     * Send a 6-digit verification OTP email for passwordless sign-in or Super Admin 2FA.
     *
     * @return array{success: bool, provider: string, message: string}
     */
    public function sendVerificationOtp(User $user, string $otp, string $purpose = 'LOGIN'): array
    {
        $toEmail = trim((string) $user->email);
        if ($toEmail === '') {
            return [
                'success' => false,
                'provider' => 'none',
                'message' => 'Registered email address missing on account.',
            ];
        }

        $is2fa = strtoupper($purpose) === 'TWO_FACTOR';
        $subject = $is2fa
            ? 'PCP Staff Portal — Two-Factor Sign-In Verification Code'
            : 'PCP Staff Portal — One-Time Sign-In Code';
        $codeLabel = $is2fa ? 'Two-Factor Verification Code' : 'Sign-In OTP Code';
        $introText = $is2fa
            ? 'Use the following 6-digit verification code to complete your Super Admin sign-in to the PCP Staff Portal. This code is valid for 10 minutes.'
            : 'Use the following 6-digit One-Time Password (OTP) to sign in to the PCP Staff Portal. This code is valid for 10 minutes.';

        $html = view('emails.otp', [
            'user' => $user,
            'otp' => $otp,
            'codeLabel' => $codeLabel,
            'introText' => $introText,
            'resetUrl' => null,
        ])->render();

        $brevoApiKey = trim((string) config('services.brevo.api_key', ''));
        if ($brevoApiKey !== '' && ! app()->environment('testing')) {
            try {
                $senderEmail = trim((string) config('services.brevo.sender_email', 'noreply@coachingsinsikar.com'));
                $senderName = trim((string) config('services.brevo.sender_name', 'PCP Academic Ops'));

                $response = Http::withHeaders([
                    'api-key' => $brevoApiKey,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ])->timeout(10)->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => [
                        'name' => $senderName !== '' ? $senderName : 'PCP Academic Ops',
                        'email' => $senderEmail !== '' ? $senderEmail : 'noreply@coachingsinsikar.com',
                    ],
                    'to' => [
                        [
                            'email' => $toEmail,
                            'name' => $user->name,
                        ],
                    ],
                    'subject' => $subject,
                    'htmlContent' => $html,
                    'textContent' => "Hello {$user->name}, your PCP Staff Portal {$codeLabel} is {$otp}. Valid for 10 minutes.",
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'provider' => 'brevo_api',
                        'message' => 'Verification OTP email sent.',
                    ];
                }

                Log::warning("Brevo verification OTP failed for user #{$user->id}: HTTP {$response->status()}");
            } catch (\Throwable $e) {
                Log::warning("Brevo verification OTP exception for user #{$user->id}: ".$e::class);
            }
        }

        try {
            Mail::send('emails.otp', [
                'user' => $user,
                'otp' => $otp,
                'codeLabel' => $codeLabel,
                'introText' => $introText,
                'resetUrl' => null,
            ], function ($msg) use ($user, $toEmail, $subject): void {
                $msg->to($toEmail, $user->name)
                    ->subject($subject);
            });

            return [
                'success' => true,
                'provider' => 'laravel_mail',
                'message' => 'Verification OTP email dispatched.',
            ];
        } catch (\Throwable $e) {
            Log::warning("Laravel mail verification OTP fallback failed for user #{$user->id}: ".$e::class);

            return [
                'success' => false,
                'provider' => 'failed',
                'message' => 'Unable to send verification OTP right now.',
            ];
        }
    }

    /**
     * Dispatch a formal Teacher Notice / Complaint / Resolution decision email via Brevo API
     * (or Laravel Mail fallback) with the formatted Formal Notice PDF (and optional Daily Report PDF) attached.
     *
     * @param  list<array{name: string, binary: string}>  $extraAttachments
     * @return array{success: bool, provider: string, message: string}
     */
    public function sendTeacherNoticeEmail(
        ?User $user,
        Faculty $faculty,
        TeacherNotice $notice,
        string $pdfBinary,
        string $pdfFilename,
        string $issuerName,
        array $extraAttachments = [],
    ): array {
        $toEmail = trim((string) ($user?->email ?? $faculty->email ?? ''));
        if ($toEmail === '') {
            return [
                'success' => false,
                'provider' => 'none',
                'message' => 'No email registered for faculty.',
            ];
        }

        $frontendUrl = rtrim((string) config('app.url', 'https://scheduler.coachingsinsikar.com'), '/');
        $portalUrl = $frontendUrl.'/teacher';
        $notice->loadMissing(['campus.academicHeadUser', 'faculty.homeCampus.academicHeadUser', 'issuer', 'ahReviewer']);
        $campus = $notice->effectiveCampus();
        $wingProfile = $campus?->effectiveNoticeProfile();
        $timeline = $notice->timelineSummary();

        $html = view('emails.teacher_notice', [
            'faculty' => $faculty,
            'notice' => $notice,
            'campus' => $campus,
            'wingProfile' => $wingProfile,
            'timeline' => $timeline,
            'portalUrl' => $portalUrl,
            'issuerName' => $issuerName,
        ])->render();

        $subject = "[PCP {$notice->displayCategoryLabel()}] {$notice->title}";
        $allAttachments = [
            ['name' => $pdfFilename, 'binary' => $pdfBinary],
            ...$extraAttachments,
        ];
        $brevoApiKey = trim((string) config('services.brevo.api_key', ''));

        if ($brevoApiKey !== '' && ! app()->environment('testing')) {
            try {
                $senderEmail = trim((string) config('services.brevo.sender_email', 'noreply@coachingsinsikar.com'));
                $senderName = trim((string) config('services.brevo.sender_name', 'PCP Academic Ops'));

                $response = Http::withHeaders([
                    'api-key' => $brevoApiKey,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ])->timeout(12)->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => [
                        'name' => $senderName !== '' ? $senderName : 'PCP Academic Ops',
                        'email' => $senderEmail !== '' ? $senderEmail : 'noreply@coachingsinsikar.com',
                    ],
                    'to' => [
                        [
                            'email' => $toEmail,
                            'name' => $faculty->name,
                        ],
                    ],
                    'subject' => $subject,
                    'htmlContent' => $html,
                    'textContent' => "{$notice->title}\n\n{$notice->message}\n\nIssued by: {$issuerName}\nPortal: {$portalUrl}",
                    'attachment' => array_map(static fn (array $att): array => [
                        'name' => $att['name'],
                        'content' => base64_encode($att['binary']),
                    ], $allAttachments),
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'provider' => 'brevo_api',
                        'message' => 'Notice email + PDF report sent via Brevo.',
                    ];
                }

                Log::warning("Brevo Notice API failed for user #{$user?->id} faculty #{$faculty->id}: HTTP {$response->status()}");
            } catch (\Throwable $e) {
                Log::warning("Brevo Notice API exception for user #{$user?->id} faculty #{$faculty->id}: ".$e::class);
            }
        }

        try {
            Mail::send('emails.teacher_notice', [
                'faculty' => $faculty,
                'notice' => $notice,
                'campus' => $campus,
                'wingProfile' => $wingProfile,
                'timeline' => $timeline,
                'portalUrl' => $portalUrl,
                'issuerName' => $issuerName,
            ], function ($msg) use ($faculty, $toEmail, $subject, $allAttachments): void {
                $msg->to($toEmail, $faculty->name)
                    ->subject($subject);
                foreach ($allAttachments as $att) {
                    $msg->attachData($att['binary'], $att['name'], ['mime' => 'application/pdf']);
                }
            });

            return [
                'success' => true,
                'provider' => 'laravel_mail',
                'message' => 'Notice email + PDF report dispatched.',
            ];
        } catch (\Throwable $e) {
            Log::warning("Laravel mail notice fallback failed for user #{$user?->id} faculty #{$faculty->id}: ".$e::class);

            return [
                'success' => false,
                'provider' => 'failed',
                'message' => 'Notice email delivery failed.',
            ];
        }
    }

    /**
     * Dispatch a formal Staff Notice PDF (Floor Incharge / Building Incharge / OCS Scheduler).
     *
     * @return array{success: bool, provider: string, message: string}
     */
    public function sendStaffNoticeEmail(
        User $recipient,
        StaffNotice $notice,
        string $pdfBinary,
        string $pdfFilename,
        string $issuerName,
    ): array {
        $toEmail = trim((string) ($recipient->email ?? ''));
        if ($toEmail === '') {
            return [
                'success' => false,
                'provider' => 'none',
                'message' => 'No email registered for staff account.',
            ];
        }

        $frontendUrl = rtrim((string) config('app.url', 'https://scheduler.coachingsinsikar.com'), '/');
        $portalUrl = $frontendUrl.'/profile?section=notices';
        $notice->loadMissing(['campus.academicHeadUser', 'building.campus.academicHeadUser', 'issuer', 'ahReviewer']);
        $campus = $notice->effectiveCampus();
        $wingProfile = $campus?->effectiveNoticeProfile();
        $timeline = $notice->timelineSummary();

        $viewData = [
            'isStaffNotice' => true,
            'recipientName' => $recipient->name,
            'faculty' => null,
            'notice' => $notice,
            'campus' => $campus,
            'wingProfile' => $wingProfile,
            'timeline' => $timeline,
            'portalUrl' => $portalUrl,
            'issuerName' => $issuerName,
        ];

        $html = view('emails.teacher_notice', $viewData)->render();
        $subject = "[PCP {$notice->displayCategoryLabel()}] {$notice->title}";
        $brevoApiKey = trim((string) config('services.brevo.api_key', ''));

        if ($brevoApiKey !== '' && ! app()->environment('testing')) {
            try {
                $senderEmail = trim((string) config('services.brevo.sender_email', 'noreply@coachingsinsikar.com'));
                $senderName = trim((string) config('services.brevo.sender_name', 'PCP Academic Ops'));

                $response = Http::withHeaders([
                    'api-key' => $brevoApiKey,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ])->timeout(12)->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => [
                        'name' => $senderName !== '' ? $senderName : 'PCP Academic Ops',
                        'email' => $senderEmail !== '' ? $senderEmail : 'noreply@coachingsinsikar.com',
                    ],
                    'to' => [['email' => $toEmail, 'name' => $recipient->name]],
                    'subject' => $subject,
                    'htmlContent' => $html,
                    'textContent' => "{$notice->title}\n\n{$notice->message}\n\nIssued by: {$issuerName}\nPortal: {$portalUrl}",
                    'attachment' => [
                        ['name' => $pdfFilename, 'content' => base64_encode($pdfBinary)],
                    ],
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'provider' => 'brevo_api',
                        'message' => 'Staff notice email + PDF sent via Brevo.',
                    ];
                }

                Log::warning("Brevo Staff Notice API failed for user #{$recipient->id}: HTTP {$response->status()}");
            } catch (\Throwable $e) {
                Log::warning("Brevo Staff Notice API exception for user #{$recipient->id}: ".$e::class);
            }
        }

        try {
            Mail::send('emails.teacher_notice', $viewData, function ($msg) use ($recipient, $toEmail, $subject, $pdfBinary, $pdfFilename): void {
                $msg->to($toEmail, $recipient->name)
                    ->subject($subject)
                    ->attachData($pdfBinary, $pdfFilename, ['mime' => 'application/pdf']);
            });

            return [
                'success' => true,
                'provider' => 'laravel_mail',
                'message' => 'Staff notice email + PDF dispatched.',
            ];
        } catch (\Throwable $e) {
            Log::warning("Laravel mail staff notice fallback failed for user #{$recipient->id}: ".$e::class);

            return [
                'success' => false,
                'provider' => 'failed',
                'message' => 'Staff notice email delivery failed.',
            ];
        }
    }
}
