<?php

declare(strict_types=1);

namespace App\SupportDesk\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class SupportCaptchaService
{
    public function provider(): string
    {
        $provider = strtolower(trim((string) config('services.support_desk.captcha_provider', '')));

        return in_array($provider, ['turnstile', 'recaptcha'], true) ? $provider : '';
    }

    public function siteKey(): string
    {
        return trim((string) config('services.support_desk.captcha_site_key', ''));
    }

    public function isEnabled(): bool
    {
        $secret = trim((string) config('services.support_desk.captcha_secret_key', ''));

        return $this->provider() !== '' && $this->siteKey() !== '' && $secret !== '';
    }

    /**
     * Public non-secret metadata safe to expose via /auth/client-config.
     *
     * @return array{enabled: bool, provider: string, site_key: string}
     */
    public function publicConfig(): array
    {
        $enabled = $this->isEnabled();

        return [
            'enabled' => $enabled,
            'provider' => $enabled ? $this->provider() : '',
            'site_key' => $enabled ? $this->siteKey() : '',
        ];
    }

    public function verify(?string $token, ?string $remoteIp = null): bool
    {
        if (! $this->isEnabled()) {
            return true;
        }

        $cleanToken = trim((string) $token);
        if ($cleanToken === '' || strlen($cleanToken) > 4096) {
            return false;
        }

        $provider = $this->provider();
        $secret = trim((string) config('services.support_desk.captcha_secret_key', ''));
        $endpoint = $provider === 'turnstile'
            ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            : 'https://www.google.com/recaptcha/api/siteverify';

        $payload = [
            'secret' => $secret,
            'response' => $cleanToken,
        ];
        if (is_string($remoteIp) && $remoteIp !== '') {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $response = Http::timeout(5)->asForm()->post($endpoint, $payload);
            if (! $response->successful()) {
                Log::warning('support_captcha_verify_http_error', [
                    'provider' => $provider,
                    'status' => $response->status(),
                ]);

                return false;
            }

            /** @var array<string, mixed> $body */
            $body = $response->json() ?? [];
            if (($body['success'] ?? false) !== true) {
                return false;
            }

            if ($provider === 'recaptcha' && isset($body['score'])) {
                $minScore = (float) config('services.support_desk.captcha_min_score', 0.5);

                return (float) $body['score'] >= $minScore;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('support_captcha_verify_exception', [
                'provider' => $provider,
                'error_class' => $e::class,
            ]);

            return false;
        }
    }
}
