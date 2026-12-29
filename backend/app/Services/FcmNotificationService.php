<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class FcmNotificationService
{
    /** @var array<string, mixed>|null */
    private ?array $cachedServiceAccount = null;

    private string $cachedServiceAccountRaw = '';

    public function __construct(private readonly WebPushService $webPushService) {}

    public function isFcmConfigured(): bool
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));
        $sa = $this->parseServiceAccount();

        return ($projectId !== '' || ! empty($sa['project_id']))
            && ! empty($sa['client_email'])
            && ! empty($sa['private_key']);
    }

    public function isPhoneAuthConfigured(): bool
    {
        $apiKey = trim((string) config('services.firebase.web_api_key', ''));
        $projectId = trim((string) config('services.firebase.project_id', ''));

        return $apiKey !== '' && $projectId !== '';
    }

    /**
     * Dispatch FCM HTTP v1 notification to all registered FCM tokens of a user.
     *
     * @param  array<string, mixed>  $payload
     * @return array{attempted: int, delivered: int, status: string, error: ?string}
     */
    public function sendToUser(User $user, string $title, string $body, string $eventType, array $payload = []): array
    {
        $allSubs = $user->relationLoaded('pushSubscriptions')
            ? $user->pushSubscriptions
            : $user->pushSubscriptions()->get();

        if ($allSubs->isEmpty()) {
            return [
                'attempted' => 0,
                'delivered' => 0,
                'status' => 'IN_APP_READY',
                'error' => null,
            ];
        }

        $fcmSubs = $allSubs->where('content_encoding', 'fcm')->values();
        $webSubs = $allSubs->where('content_encoding', '!=', 'fcm')->values();

        $attempted = 0;
        $delivered = 0;
        $errors = [];

        // 1. Direct RFC 8291 (aes128gcm) + VAPID ES256 Web Push for Android Chrome PWA, iOS Safari PWA, Desktop browsers
        if ($webSubs->isNotEmpty()) {
            $webRes = $this->webPushService->sendToSubscriptions(
                $webSubs,
                $title,
                $body,
                array_merge($payload, ['event_type' => $eventType]),
            );
            $attempted += $webRes['attempted'];
            $delivered += $webRes['delivered'];
            if (! empty($webRes['error'])) {
                $errors[] = $webRes['error'];
            }
        }

        // 2. Firebase Cloud Messaging HTTP v1 if FCM tokens exist and service account is configured
        if ($fcmSubs->isNotEmpty() && $this->isFcmConfigured()) {
            $fcmRes = $this->sendFcmV1($user, $fcmSubs, $title, $body, $eventType, $payload);
            $attempted += $fcmRes['attempted'];
            $delivered += $fcmRes['delivered'];
            if (! empty($fcmRes['error'])) {
                $errors[] = $fcmRes['error'];
            }
        } elseif ($fcmSubs->isNotEmpty() && $webSubs->isEmpty() && ! $this->isFcmConfigured()) {
            return [
                'attempted' => $fcmSubs->count(),
                'delivered' => 0,
                'status' => 'QUEUED_NO_SA',
                'error' => null,
            ];
        }

        if ($attempted === 0) {
            return [
                'attempted' => 0,
                'delivered' => 0,
                'status' => 'IN_APP_ONLY',
                'error' => null,
            ];
        }

        return [
            'attempted' => $attempted,
            'delivered' => $delivered,
            'status' => $delivered > 0 ? 'SENT' : 'FAILED',
            'error' => $delivered > 0 ? null : ($errors[0] ?? 'Push delivery failed.'),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PushSubscription>  $subscriptions
     * @param  array<string, mixed>  $payload
     * @return array{attempted: int, delivered: int, status: string, error: ?string}
     */
    private function sendFcmV1(
        User $user,
        \Illuminate\Support\Collection $subscriptions,
        string $title,
        string $body,
        string $eventType,
        array $payload = [],
    ): array {
        $accessToken = $this->getAccessToken();
        $sa = $this->parseServiceAccount();
        $projectId = trim((string) (config('services.firebase.project_id') ?: ($sa['project_id'] ?? '')));

        if ($accessToken === null || $projectId === '') {
            return [
                'attempted' => $subscriptions->count(),
                'delivered' => 0,
                'status' => 'FAILED',
                'error' => 'Unable to mint Firebase OAuth2 access token.',
            ];
        }

        $delivered = 0;
        $lastError = null;
        $endpointUrl = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        foreach ($subscriptions as $sub) {
            $fcmToken = $this->extractFcmToken($sub);
            if ($fcmToken === '') {
                continue;
            }

            try {
                $response = Http::withToken($accessToken)
                    ->timeout(6)
                    ->post($endpointUrl, [
                        'message' => [
                            'token' => $fcmToken,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => [
                                'event_type' => $eventType,
                                'event_label' => (string) ($payload['event_label'] ?? $eventType),
                                'reason' => (string) ($payload['reason'] ?? ''),
                                'actor_name' => (string) ($payload['actor_name'] ?? 'System'),
                                'schedule_date' => (string) ($payload['schedule_date'] ?? ''),
                                'url' => (string) ($payload['url'] ?? '/'),
                                'changes_json' => json_encode($payload['changes'] ?? [], JSON_UNESCAPED_UNICODE) ?: '[]',
                            ],
                            'webpush' => [
                                'fcm_options' => [
                                    'link' => str_starts_with((string) ($payload['url'] ?? '/'), 'http')
                                        ? (string) $payload['url']
                                        : rtrim((string) config('app.url', 'https://scheduler.coachingsinsikar.com'), '/').'/'.ltrim((string) ($payload['url'] ?? '/'), '/'),
                                ],
                            ],
                        ],
                    ]);

                if ($response->successful()) {
                    $delivered++;
                    $sub->update(['last_used_at' => now()]);
                } else {
                    $errBody = $response->json('error.details.0.errorCode')
                        ?? $response->json('error.status')
                        ?? ('HTTP '.$response->status());
                    $lastError = (string) $errBody;

                    if (in_array($lastError, ['UNREGISTERED', 'NOT_FOUND'], true)) {
                        $sub->delete();
                    }
                }
            } catch (\Throwable $e) {
                $lastError = $e::class;
                Log::warning("FCM v1 push error for user {$user->id}: {$lastError}");
            }
        }

        return [
            'attempted' => $subscriptions->count(),
            'delivered' => $delivered,
            'status' => $delivered > 0 ? 'SENT' : 'FAILED',
            'error' => $delivered > 0 ? null : $lastError,
        ];
    }

    private function extractFcmToken(PushSubscription $sub): string
    {
        if (is_string($sub->public_key) && $sub->public_key !== '') {
            return $sub->public_key;
        }
        $prefix = 'https://fcm.googleapis.com/fcm/send/';
        if (str_starts_with($sub->endpoint, $prefix)) {
            return substr($sub->endpoint, strlen($prefix));
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function parseServiceAccount(): array
    {
        $raw = trim((string) config('services.firebase.service_account_json', ''));
        if ($raw === '') {
            return [];
        }

        if ($this->cachedServiceAccount !== null && $this->cachedServiceAccountRaw === $raw) {
            return $this->cachedServiceAccount;
        }

        $parsed = [];
        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
            $parsed = is_array($decoded) ? $decoded : [];
        } else {
            $path = str_starts_with($raw, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $raw)
                ? $raw
                : base_path($raw);

            if (is_file($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                $parsed = is_array($decoded) ? $decoded : [];
            }
        }

        $this->cachedServiceAccountRaw = $raw;
        $this->cachedServiceAccount = $parsed;

        return $parsed;
    }

    private function getAccessToken(): ?string
    {
        $sa = $this->parseServiceAccount();
        $clientEmail = (string) ($sa['client_email'] ?? '');
        $privateKey = (string) ($sa['private_key'] ?? '');

        if ($clientEmail === '' || $privateKey === '') {
            return null;
        }

        $cacheKey = 'fcm_oauth_token_'.md5($clientEmail);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($clientEmail, $privateKey): ?string {
            $now = time();
            $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
            $claims = $this->base64UrlEncode(json_encode([
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]) ?: '');

            $signature = '';
            $signed = openssl_sign("{$header}.{$claims}", $signature, $privateKey, OPENSSL_ALGO_SHA256);
            if (! $signed) {
                return null;
            }

            $jwt = "{$header}.{$claims}.".$this->base64UrlEncode($signature);

            $response = Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if (! $response->successful()) {
                Log::warning("FCM OAuth token exchange failed: HTTP {$response->status()}");

                return null;
            }

            $token = $response->json('access_token');

            return is_string($token) && $token !== '' ? $token : null;
        });
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
