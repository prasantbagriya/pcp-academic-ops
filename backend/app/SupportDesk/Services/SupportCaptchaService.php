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

        return in_array($provider, ['turnstile', 'recaptcha', 'recaptcha_enterprise'], true) ? $provider : '';
    }

    public function projectId(): string
    {
        return trim((string) config('services.support_desk.captcha_project_id', ''));
    }

    public function siteKey(): string
    {
        return trim((string) config('services.support_desk.captcha_site_key', ''));
    }

    public function isRequired(): bool
    {
        return (bool) config('services.support_desk.captcha_required', false);
    }

    public function isAuthEnabled(): bool
    {
        return (bool) config('services.support_desk.captcha_auth_enabled', false);
    }

    public function isEnabled(): bool
    {
        $secret = trim((string) config('services.support_desk.captcha_secret_key', ''));
        $provider = $this->provider();
        if ($provider === '' || $this->siteKey() === '' || $secret === '') {
            return false;
        }
        if ($provider === 'recaptcha_enterprise') {
            return preg_match('/^[a-z][a-z0-9-]{4,29}$/', $this->projectId()) === 1;
        }

        return true;
    }

    public function expectedAction(): string
    {
        return trim((string) config('services.support_desk.captcha_expected_action', 'support_ticket'));
    }

    /**
     * Allowed hostnames for Turnstile/reCAPTCHA Siteverify response validation.
     *
     * @return list<string>
     */
    public function allowedHostnames(): array
    {
        $configured = config('services.support_desk.captcha_allowed_hostnames', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map(
                static fn (mixed $h): string => strtolower(trim((string) $h)),
                $configured,
            ))));
        }

        $hosts = [];
        $candidates = array_merge(
            [(string) config('app.url', '')],
            (array) config('cors.allowed_origins', []),
        );
        foreach ($candidates as $url) {
            $host = parse_url(trim((string) $url), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Public non-secret metadata safe to expose via /auth/client-config.
     *
     * @return array{enabled: bool, required: bool, auth_enabled: bool, misconfigured: bool, provider: string, site_key: string, action: string}
     */
    public function publicConfig(): array
    {
        $enabled = $this->isEnabled();
        $required = $this->isRequired();
        $authRequested = $this->isAuthEnabled();

        return [
            'enabled' => $enabled,
            'required' => $required,
            'auth_enabled' => $enabled && $authRequested,
            'misconfigured' => ($required || $authRequested) && ! $enabled,
            'provider' => $enabled ? $this->provider() : '',
            'site_key' => $enabled ? $this->siteKey() : '',
            'action' => $this->expectedAction(),
        ];
    }

    public function verify(?string $token, ?string $remoteIp = null): bool
    {
        return $this->verifyForAction($token, $this->expectedAction(), $remoteIp);
    }

    public function verifyForAction(?string $token, string $expectedAction, ?string $remoteIp = null): bool
    {
        if (! $this->isEnabled()) {
            if ($this->isRequired()) {
                Log::error('support_captcha_misconfigured_fail_closed', [
                    'provider_configured' => $this->provider() !== '',
                    'site_key_configured' => $this->siteKey() !== '',
                ]);

                return false;
            }

            return true;
        }

        $cleanToken = trim((string) $token);
        if ($cleanToken === '' || strlen($cleanToken) > 4096) {
            return false;
        }

        $expectedAction = trim($expectedAction);
        $provider = $this->provider();
        $secret = trim((string) config('services.support_desk.captcha_secret_key', ''));
        if ($provider === 'recaptcha_enterprise') {
            return $this->verifyRecaptchaEnterprise($cleanToken, $secret, $expectedAction, $remoteIp);
        }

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

            $allowedHosts = $this->allowedHostnames();
            if ($allowedHosts !== []) {
                $responseHost = is_string($body['hostname'] ?? null)
                    ? strtolower(trim($body['hostname']))
                    : '';
                if ($responseHost === '' || ! in_array($responseHost, $allowedHosts, true)) {
                    Log::warning('support_captcha_hostname_mismatch', [
                        'provider' => $provider,
                        'hostname' => $responseHost !== '' ? $responseHost : 'missing',
                    ]);

                    return false;
                }
            }

            if ($expectedAction !== '') {
                $responseAction = is_string($body['action'] ?? null)
                    ? trim($body['action'])
                    : '';
                if ($responseAction === '' || ! hash_equals($expectedAction, $responseAction)) {
                    Log::warning('support_captcha_action_mismatch', [
                        'provider' => $provider,
                        'action' => $responseAction !== '' ? $responseAction : 'missing',
                    ]);

                    return false;
                }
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

    private function verifyRecaptchaEnterprise(string $cleanToken, string $apiKey, string $expectedAction, ?string $remoteIp): bool
    {
        $projectId = $this->projectId();
        if (preg_match('/^[a-z][a-z0-9-]{4,29}$/', $projectId) !== 1) {
            Log::error('support_captcha_enterprise_invalid_project_id');

            return false;
        }

        $endpoint = "https://recaptchaenterprise.googleapis.com/v1/projects/{$projectId}/assessments?key=".rawurlencode($apiKey);
        $event = [
            'token' => $cleanToken,
            'siteKey' => $this->siteKey(),
        ];
        if ($expectedAction !== '') {
            $event['expectedAction'] = $expectedAction;
        }
        if (is_string($remoteIp) && $remoteIp !== '') {
            $event['userIpAddress'] = $remoteIp;
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->asJson()
                ->post($endpoint, ['event' => $event]);

            if (! $response->successful()) {
                Log::warning('support_captcha_verify_http_error', [
                    'provider' => 'recaptcha_enterprise',
                    'status' => $response->status(),
                ]);

                return false;
            }

            /** @var array<string, mixed> $body */
            $body = $response->json() ?? [];
            $tokenProps = is_array($body['tokenProperties'] ?? null) ? $body['tokenProperties'] : [];
            if (($tokenProps['valid'] ?? false) !== true) {
                return false;
            }

            $allowedHosts = $this->allowedHostnames();
            if ($allowedHosts !== []) {
                $responseHost = is_string($tokenProps['hostname'] ?? null)
                    ? strtolower(trim($tokenProps['hostname']))
                    : '';
                if ($responseHost === '' || ! in_array($responseHost, $allowedHosts, true)) {
                    Log::warning('support_captcha_hostname_mismatch', [
                        'provider' => 'recaptcha_enterprise',
                        'hostname' => $responseHost !== '' ? $responseHost : 'missing',
                    ]);

                    return false;
                }
            }

            if ($expectedAction !== '') {
                $responseAction = is_string($tokenProps['action'] ?? null)
                    ? trim($tokenProps['action'])
                    : '';
                if ($responseAction === '' || ! hash_equals($expectedAction, $responseAction)) {
                    Log::warning('support_captcha_action_mismatch', [
                        'provider' => 'recaptcha_enterprise',
                        'action' => $responseAction !== '' ? $responseAction : 'missing',
                    ]);

                    return false;
                }
            }

            $risk = is_array($body['riskAnalysis'] ?? null) ? $body['riskAnalysis'] : [];
            if (! isset($risk['score']) || ! is_numeric($risk['score'])) {
                return false;
            }
            $minScore = (float) config('services.support_desk.captcha_min_score', 0.5);

            return (float) $risk['score'] >= $minScore;
        } catch (\Throwable $e) {
            Log::warning('support_captcha_verify_exception', [
                'provider' => 'recaptcha_enterprise',
                'error_class' => $e::class,
            ]);

            return false;
        }
    }
}
