<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class FirebasePhoneAuthService
{
    public function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';
        if ($digits === '') {
            return '';
        }

        if (strlen($digits) === 10) {
            return '+91'.$digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+'.$digits;
        }

        if (str_starts_with(trim($raw), '+')) {
            return '+'.$digits;
        }

        return '+'.$digits;
    }

    public function lastTenDigits(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';

        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    /**
     * Verify a Firebase Phone Auth ID Token cryptographically against Google X.509 certs
     * (and/or Identity Toolkit lookup when web API key is configured).
     *
     * @return array{valid: bool, phone_number: ?string, uid: ?string, error: ?string}
     */
    public function verifyIdToken(string $idToken): array
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));
        $webApiKey = trim((string) config('services.firebase.web_api_key', ''));

        if ($projectId === '' && $webApiKey === '') {
            return [
                'valid' => false,
                'phone_number' => null,
                'uid' => null,
                'error' => 'Firebase Web configuration (FIREBASE_PROJECT_ID / FIREBASE_WEB_API_KEY) is not configured yet.',
            ];
        }

        $parts = explode('.', trim($idToken));
        if (count($parts) === 3 && $projectId !== '') {
            $certVerified = $this->verifyJwtAgainstGoogleCerts($parts[0], $parts[1], $parts[2], $projectId);
            if ($certVerified['valid']) {
                return $certVerified;
            }
        }

        if ($webApiKey !== '') {
            try {
                $response = Http::timeout(8)->post(
                    "https://identitytoolkit.googleapis.com/v1/accounts:lookup?key={$webApiKey}",
                    ['idToken' => trim($idToken)],
                );

                if ($response->successful()) {
                    $user = $response->json('users.0');
                    if (is_array($user) && ! empty($user['phoneNumber'])) {
                        return [
                            'valid' => true,
                            'phone_number' => (string) $user['phoneNumber'],
                            'uid' => (string) ($user['localId'] ?? ''),
                            'error' => null,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Firebase identitytoolkit verification failed', ['exception' => $e::class]);

                return [
                    'valid' => false,
                    'phone_number' => null,
                    'uid' => null,
                    'error' => 'Firebase phone verification failed. Please retry SMS OTP.',
                ];
            }
        }

        return [
            'valid' => false,
            'phone_number' => null,
            'uid' => null,
            'error' => 'Invalid or expired Firebase verification token.',
        ];
    }

    /**
     * @return array{valid: bool, phone_number: ?string, uid: ?string, error: ?string}
     */
    private function verifyJwtAgainstGoogleCerts(string $headerB64, string $payloadB64, string $sigB64, string $projectId): array
    {
        $headerJson = json_decode($this->base64UrlDecode($headerB64), true);
        $claims = json_decode($this->base64UrlDecode($payloadB64), true);
        $sig = $this->base64UrlDecode($sigB64);

        if (! is_array($headerJson) || ! is_array($claims) || $sig === '') {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Malformed Firebase JWT.'];
        }

        if (($headerJson['alg'] ?? '') !== 'RS256' || empty($headerJson['kid'])) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Unsupported Firebase token algorithm.'];
        }

        $certs = $this->getGoogleCertificates();
        $pem = $certs[$headerJson['kid']] ?? null;
        if (! is_string($pem) || $pem === '') {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Unknown Firebase signing certificate.'];
        }

        $verified = openssl_verify("{$headerB64}.{$payloadB64}", $sig, $pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase token signature check failed.'];
        }

        $now = time();
        $expectedIss = "https://securetoken.google.com/{$projectId}";
        if (($claims['iss'] ?? '') !== $expectedIss || ($claims['aud'] ?? '') !== $projectId) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase token issuer/audience mismatch.'];
        }

        if ((int) ($claims['exp'] ?? 0) <= $now || empty($claims['sub'])) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase token expired.'];
        }

        if (isset($claims['iat']) && (int) $claims['iat'] > $now + 60) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase token issued in the future.'];
        }

        if (isset($claims['auth_time']) && ($now - (int) $claims['auth_time']) > 3600) {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase OTP verification expired; please request a fresh SMS OTP.'];
        }

        $phone = isset($claims['phone_number']) ? (string) $claims['phone_number'] : null;
        if ($phone === null || $phone === '') {
            return ['valid' => false, 'phone_number' => null, 'uid' => null, 'error' => 'Firebase token does not contain a verified phone number.'];
        }

        return [
            'valid' => true,
            'phone_number' => $phone,
            'uid' => (string) $claims['sub'],
            'error' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function getGoogleCertificates(): array
    {
        return Cache::remember('firebase_securetoken_x509_certs', now()->addMinutes(55), function (): array {
            $res = Http::timeout(8)->get('https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com');
            if (! $res->successful()) {
                return [];
            }
            $json = $res->json();

            return is_array($json) ? $json : [];
        });
    }

    private function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }

        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }
}
