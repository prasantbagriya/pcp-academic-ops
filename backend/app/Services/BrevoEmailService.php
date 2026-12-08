<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class BrevoEmailService
{
    public function isConfigured(): bool
    {
        $apiKey = trim((string) config('services.brevo.api_key', ''));
        $mailer = trim((string) config('mail.default', 'log'));

        return $apiKey !== '' || in_array($mailer, ['smtp', 'failover'], true);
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
        $resetUrl = $frontendUrl.'/login?reset_otp='.urlencode($otp).'&identifier='.urlencode($toEmail);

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
                    'subject' => "PCP Academic Ops Password Reset OTP: {$otp}",
                    'htmlContent' => $html,
                    'textContent' => "Hello {$user->name}, your PCP Academic Ops password reset OTP is {$otp}. Valid for 15 minutes. Reset link: {$resetUrl}",
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'provider' => 'brevo_api',
                        'message' => 'OTP email dispatched via Brevo.',
                    ];
                }

                Log::warning("Brevo SMTP API failed for {$toEmail}: HTTP {$response->status()} ".$response->body());
            } catch (\Throwable $e) {
                Log::warning("Brevo SMTP API exception for {$toEmail}: ".$e->getMessage());
            }
        }

        try {
            Mail::send('emails.otp', [
                'user' => $user,
                'otp' => $otp,
                'resetUrl' => $resetUrl,
            ], function ($msg) use ($user, $toEmail, $otp): void {
                $msg->to($toEmail, $user->name)
                    ->subject("PCP Academic Ops Password Reset OTP: {$otp}");
            });

            return [
                'success' => true,
                'provider' => 'laravel_mail',
                'message' => 'OTP email dispatched.',
            ];
        } catch (\Throwable $e) {
            Log::warning("Laravel mail OTP fallback failed for {$toEmail}: ".$e->getMessage());

            return [
                'success' => false,
                'provider' => 'failed',
                'message' => 'Unable to send OTP email right now.',
            ];
        }
    }
}
