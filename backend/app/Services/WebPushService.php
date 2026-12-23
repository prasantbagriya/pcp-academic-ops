<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OperationalPolicy;
use App\Models\PushSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pure PHP 8.3 RFC 8291 (aes128gcm) + RFC 8292 (VAPID ES256) Web Push dispatcher
 * supporting Android Chrome PWA, iOS 16.4+ Home Screen Safari PWA, Edge, and Firefox.
 */
final class WebPushService
{
    private const ALLOWED_PUSH_HOSTS = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'updates.push.services.mozilla.com',
        'updates-autopush.stage.mozaws.net',
        'updates-autopush.dev.mozaws.net',
        'web.push.apple.com',
    ];

    private const ALLOWED_PUSH_HOST_SUFFIXES = [
        '.push.apple.com',
        '.notify.windows.com',
        '.push.services.mozilla.com',
        '.push.samsungosp.com',
    ];

    /** @var array{public_key: string, private_key_pem: string, subject: string}|null */
    private ?array $cachedKeyPair = null;

    public static function isAllowedPushEndpoint(string $url, bool $resolveDns = true): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\r\n\t\x00-\x1f\x7f]/', $trimmed) === 1) {
            return false;
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        if (isset($parsed['port']) && (int) $parsed['port'] !== 443) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parsed['host'] ?? ''), '.'));
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        if (! self::isAllowedPushHost($host)) {
            return false;
        }

        if (! $resolveDns) {
            return true;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records) || $records === []) {
            // Fail closed in non-testing runtimes when DNS cannot be resolved.
            return app()->environment('testing');
        }

        $ips = [];
        foreach ($records as $record) {
            if (isset($record['ip']) && is_string($record['ip'])) {
                $ips[] = $record['ip'];
            }
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            return app()->environment('testing');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return true;
    }

    private static function isAllowedPushHost(string $host): bool
    {
        if (in_array($host, self::ALLOWED_PUSH_HOSTS, true)) {
            return true;
        }

        foreach (self::ALLOWED_PUSH_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                return true;
            }
        }

        return false;
    }

    public function isConfigured(): bool
    {
        $pair = $this->resolveKeyPair();

        return $pair['public_key'] !== '' && $pair['private_key_pem'] !== '';
    }

    public function getPublicKey(): string
    {
        return $this->resolveKeyPair()['public_key'];
    }

    /**
     * @param  Collection<int, PushSubscription>  $subscriptions
     * @param  array<string, mixed>  $payload
     * @return array{attempted: int, delivered: int, in_app_only: int, status: string, error: ?string}
     */
    public function sendToSubscriptions(Collection $subscriptions, string $title, string $body, array $payload = []): array
    {
        $realSubs = $subscriptions->filter(fn (PushSubscription $sub): bool => $this->isRealWebPushSubscription($sub))->values();
        $inAppOnly = $subscriptions->count() - $realSubs->count();

        if ($realSubs->isEmpty()) {
            return [
                'attempted' => 0,
                'delivered' => 0,
                'in_app_only' => $inAppOnly,
                'status' => $inAppOnly > 0 ? 'IN_APP_ONLY' : 'IN_APP_READY',
                'error' => null,
            ];
        }

        $pair = $this->resolveKeyPair();
        if ($pair['public_key'] === '' || $pair['private_key_pem'] === '') {
            return [
                'attempted' => $realSubs->count(),
                'delivered' => 0,
                'in_app_only' => $inAppOnly,
                'status' => 'FAILED',
                'error' => 'VAPID ECDSA P-256 keypair unavailable on server.',
            ];
        }

        $jsonPayload = json_encode([
            'notification' => [
                'title' => $title,
                'body' => $body,
                'icon' => '/icon-192.png',
                'badge' => '/icon-192.png',
            ],
            'data' => array_merge($payload, [
                'title' => $title,
                'body' => $body,
                'url' => (string) ($payload['url'] ?? '/teacher'),
            ]),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $delivered = 0;
        $lastError = null;

        foreach ($realSubs as $sub) {
            $result = $this->deliverSingle($sub, $jsonPayload, $pair);
            if ($result['ok']) {
                $delivered++;
                $sub->update(['last_used_at' => now()]);
            } else {
                $lastError = $result['error'];
                if ($result['expired']) {
                    $sub->delete();
                }
            }
        }

        return [
            'attempted' => $realSubs->count(),
            'delivered' => $delivered,
            'in_app_only' => $inAppOnly,
            'status' => $delivered > 0 ? 'SENT' : 'FAILED',
            'error' => $delivered > 0 ? null : $lastError,
        ];
    }

    public function isRealWebPushSubscription(PushSubscription $sub): bool
    {
        $endpoint = trim((string) $sub->endpoint);
        $p256dh = trim((string) $sub->public_key);
        $auth = trim((string) $sub->auth_token);

        if ($endpoint === '' || str_contains($endpoint, '/push-device/in-app/')) {
            return false;
        }
        if (strtolower((string) $sub->content_encoding) === 'fcm') {
            return false;
        }
        if ($p256dh === '' || $auth === '' || $auth === 'vapid-registered') {
            return false;
        }

        $uaPub = $this->base64UrlDecode($p256dh);
        $uaAuth = $this->base64UrlDecode($auth);

        return $uaPub !== '' && strlen($uaPub) === 65 && ord($uaPub[0]) === 0x04 && $uaAuth !== '' && strlen($uaAuth) >= 16;
    }

    /**
     * Build encrypted RFC 8291 aes128gcm payload + RFC 8292 VAPID Authorization header.
     *
     * @param  array{public_key: string, private_key_pem: string, subject: string}  $pair
     * @return array{ok: bool, expired: bool, error: ?string}
     */
    private function deliverSingle(PushSubscription $sub, string $jsonPayload, array $pair): array
    {
        if (! self::isAllowedPushEndpoint((string) $sub->endpoint, resolveDns: true)) {
            Log::warning('Blocked disallowed WebPush endpoint host during delivery', [
                'subscription_id' => $sub->id,
            ]);

            return ['ok' => false, 'expired' => true, 'error' => 'Push endpoint is not allowed.'];
        }

        $parsedUrl = parse_url($sub->endpoint);
        if (! is_array($parsedUrl) || empty($parsedUrl['scheme']) || empty($parsedUrl['host'])) {
            return ['ok' => false, 'expired' => true, 'error' => 'Invalid push endpoint URL.'];
        }

        $port = isset($parsedUrl['port']) ? ':'.$parsedUrl['port'] : '';
        $audience = "{$parsedUrl['scheme']}://{$parsedUrl['host']}{$port}";

        $encrypted = $this->encryptPayload(
            plaintext: $jsonPayload,
            uaPublicKeyRaw: $this->base64UrlDecode((string) $sub->public_key),
            uaAuthSecret: $this->base64UrlDecode((string) $sub->auth_token),
        );

        if ($encrypted === null) {
            return ['ok' => false, 'expired' => false, 'error' => 'Web Push payload encryption failed.'];
        }

        $jwt = $this->createVapidJwt($audience, $pair['subject'], $pair['private_key_pem']);
        if ($jwt === null) {
            return ['ok' => false, 'expired' => false, 'error' => 'Unable to sign VAPID JWT token.'];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => "vapid t={$jwt}, k={$pair['public_key']}",
                'Content-Encoding' => 'aes128gcm',
                'TTL' => '86400',
                'Urgency' => 'high',
            ])
                ->withoutRedirecting()
                ->withBody($encrypted, 'application/octet-stream')
                ->timeout(8)
                ->post($sub->endpoint);

            $code = $response->status();
            if ($code >= 200 && $code < 300) {
                return ['ok' => true, 'expired' => false, 'error' => null];
            }

            $expired = in_array($code, [404, 410], true);
            Log::warning('WebPush endpoint rejected delivery', [
                'subscription_id' => $sub->id,
                'host' => strtolower((string) $parsedUrl['host']),
                'status' => $code,
            ]);

            return [
                'ok' => false,
                'expired' => $expired,
                'error' => "Push endpoint rejected delivery (HTTP {$code}).",
            ];
        } catch (\Throwable $e) {
            Log::warning('WebPush HTTP delivery failed', [
                'subscription_id' => $sub->id,
                'host' => strtolower((string) $parsedUrl['host']),
                'exception' => $e::class,
            ]);

            return ['ok' => false, 'expired' => false, 'error' => 'Push delivery failed due to a network or TLS error.'];
        }
    }

    /**
     * Encrypt payload according to RFC 8291 (aes128gcm content encoding).
     */
    public function encryptPayload(string $plaintext, string $uaPublicKeyRaw, string $uaAuthSecret): ?string
    {
        if (strlen($uaPublicKeyRaw) !== 65 || ord($uaPublicKeyRaw[0]) !== 0x04 || strlen($uaAuthSecret) < 16) {
            return null;
        }

        $uaAuth = substr($uaAuthSecret, 0, 16);
        $uaSpkiDer = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$uaPublicKeyRaw;
        $uaPem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($uaSpkiDer), 64, "\n")."-----END PUBLIC KEY-----\n";
        $uaKeyRes = openssl_pkey_get_public($uaPem);
        if ($uaKeyRes === false) {
            return null;
        }

        $asKeyRes = $this->generateEcP256KeyResource();
        if ($asKeyRes === null) {
            return null;
        }

        $asDetails = openssl_pkey_get_details($asKeyRes);
        if (! is_array($asDetails) || empty($asDetails['ec']['x']) || empty($asDetails['ec']['y'])) {
            return null;
        }
        $asPublicRaw = "\x04"
            .str_pad((string) $asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad((string) $asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $sharedSecret = openssl_pkey_derive($uaKeyRes, $asKeyRes, 32);
        if (! is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            return null;
        }

        $prkKey = hash_hmac('sha256', $sharedSecret, $uaAuth, true);
        $keyInfo = "WebPush: info\x00".$uaPublicKeyRaw.$asPublicRaw;
        $ikm = $this->hkdfExpand($prkKey, $keyInfo, 32);

        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = $this->hkdfExpand($prk, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = $this->hkdfExpand($prk, "Content-Encoding: nonce\x00", 12);

        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext."\x02",
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16,
        );
        if (! is_string($ciphertext) || strlen($tag) !== 16) {
            return null;
        }

        // RFC 8291 header: salt (16) || rs (4, uint32BE = 4096) || idlen (1 = 65) || keyid (65)
        $header = $salt.pack('N', 4096).chr(strlen($asPublicRaw)).$asPublicRaw;

        return $header.$ciphertext.$tag;
    }

    /**
     * Sign RFC 8292 VAPID JWT using ECDSA P-256 (ES256).
     */
    public function createVapidJwt(string $audience, string $subject, string $privateKeyPem): ?string
    {
        $pkey = openssl_pkey_get_private($privateKeyPem);
        if ($pkey === false) {
            return null;
        }

        $header = $this->base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']) ?: '{}');
        $claims = $this->base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES) ?: '{}');

        $signingInput = "{$header}.{$claims}";
        $derSig = '';
        if (! openssl_sign($signingInput, $derSig, $pkey, OPENSSL_ALGO_SHA256)) {
            return null;
        }

        $rawSig = $this->derEcdsaToP1363($derSig);
        if ($rawSig === null) {
            return null;
        }

        return $signingInput.'.'.$this->base64UrlEncode($rawSig);
    }

    /**
     * Resolve VAPID public+private keypair from .env or persisted DB policy (auto-generating if absent).
     *
     * @return array{public_key: string, private_key_pem: string, subject: string}
     */
    private function resolveKeyPair(): array
    {
        if ($this->cachedKeyPair !== null) {
            return $this->cachedKeyPair;
        }

        $subject = trim((string) config('services.web_push.subject', 'mailto:noreply@coachingsinsikar.com'));
        $envPub = trim((string) config('services.web_push.public_key', ''));
        $envPriv = $this->normalizePrivateKeyPem((string) config('services.web_push.private_key', ''), $envPub);

        if ($envPub !== '' && $envPriv !== '') {
            return $this->cachedKeyPair = [
                'public_key' => $envPub,
                'private_key_pem' => $envPriv,
                'subject' => $subject,
            ];
        }

        try {
            if (Schema::hasTable('operational_policies') && Schema::hasColumn('operational_policies', 'web_push_vapid_public_key')) {
                $policy = OperationalPolicy::current();
                $dbPub = trim((string) ($policy->web_push_vapid_public_key ?? ''));
                $dbPriv = trim((string) ($policy->web_push_vapid_private_key ?? ''));
                if ($dbPub !== '' && $dbPriv !== '') {
                    return $this->cachedKeyPair = [
                        'public_key' => $dbPub,
                        'private_key_pem' => $dbPriv,
                        'subject' => $subject,
                    ];
                }

                $generated = $this->generateP256KeyPair();
                if ($generated !== null) {
                    $policy->forceFill([
                        'web_push_vapid_public_key' => $generated['public_key'],
                        'web_push_vapid_private_key' => $generated['private_key_pem'],
                    ])->save();

                    return $this->cachedKeyPair = [
                        'public_key' => $generated['public_key'],
                        'private_key_pem' => $generated['private_key_pem'],
                        'subject' => $subject,
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Unable to persist VAPID keys in OperationalPolicy: {$e->getMessage()}");
        }

        $fallbackGen = $this->generateP256KeyPair();
        if ($fallbackGen !== null) {
            return $this->cachedKeyPair = [
                'public_key' => $fallbackGen['public_key'],
                'private_key_pem' => $fallbackGen['private_key_pem'],
                'subject' => $subject,
            ];
        }

        return ['public_key' => '', 'private_key_pem' => '', 'subject' => $subject];
    }

    /**
     * @return array{public_key: string, private_key_pem: string}|null
     */
    private function generateP256KeyPair(): ?array
    {
        $configArgs = [];
        $fallbackCfg = null;
        try {
            $res = $this->generateEcP256KeyResource($configArgs, keepTempConfig: true);
            if ($res === null) {
                return null;
            }

            $privPem = '';
            $exported = @openssl_pkey_export($res, $privPem, null, $configArgs);
            if (! $exported) {
                $fallbackCfg = $this->createMinimalOpenSslConfigPath();
                if ($fallbackCfg !== null) {
                    $exported = @openssl_pkey_export($res, $privPem, null, ['config' => $fallbackCfg]);
                }
            }
            if (! $exported || $privPem === '') {
                return null;
            }

            $details = openssl_pkey_get_details($res);
            if (! is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) {
                return null;
            }

            $pubRaw = "\x04"
                .str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
                .str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

            return [
                'public_key' => $this->base64UrlEncode($pubRaw),
                'private_key_pem' => $privPem,
            ];
        } finally {
            if (isset($configArgs['config']) && is_string($configArgs['config'])) {
                @unlink($configArgs['config']);
            }
            if ($fallbackCfg !== null) {
                @unlink($fallbackCfg);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $usedConfigArgs
     */
    private function generateEcP256KeyResource(array &$usedConfigArgs = [], bool $keepTempConfig = false): ?\OpenSSLAsymmetricKey
    {
        $usedConfigArgs = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $res = @openssl_pkey_new($usedConfigArgs);
        if ($res !== false) {
            return $res;
        }

        // Clear errors triggered by missing OS default openssl.cnf (common on Windows Herd / minimal PHP).
        while (openssl_error_string() !== false) {
        }

        $cnfPath = $this->createMinimalOpenSslConfigPath();
        if ($cnfPath === null) {
            return null;
        }

        $usedConfigArgs['config'] = $cnfPath;
        $res = @openssl_pkey_new($usedConfigArgs);
        if ($res === false) {
            @unlink($cnfPath);
            unset($usedConfigArgs['config']);
            while (openssl_error_string() !== false) {
            }

            return null;
        }

        if (! $keepTempConfig) {
            @unlink($cnfPath);
            unset($usedConfigArgs['config']);
        }

        return $res;
    }

    private function createMinimalOpenSslConfigPath(): ?string
    {
        $path = @tempnam(sys_get_temp_dir(), 'pcp_wp_');
        if ($path === false) {
            return null;
        }

        @chmod($path, 0600);
        $ok = @file_put_contents($path, "openssl_conf = openssl_init\n[openssl_init]\n");
        if ($ok === false) {
            @unlink($path);

            return null;
        }

        return $path;
    }

    private function normalizePrivateKeyPem(string $rawPrivate, string $rawPublic): string
    {
        $trimmed = trim(str_replace('\n', "\n", $rawPrivate));
        if ($trimmed === '') {
            return '';
        }
        if (str_contains($trimmed, 'BEGIN') && openssl_pkey_get_private($trimmed) !== false) {
            return $trimmed;
        }

        $d = $this->base64UrlDecode($trimmed);
        $pub = $this->base64UrlDecode($rawPublic);
        if (strlen($d) !== 32 || strlen($pub) !== 65) {
            return '';
        }

        // RFC 5915 ECPrivateKey DER for prime256v1 with embedded 65-byte uncompressed public key
        $der = "\x30\x77\x02\x01\x01\x04\x20".$d
            ."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
            ."\xa1\x44\x03\x42\x00".$pub;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";

        return openssl_pkey_get_private($pem) !== false ? $pem : '';
    }

    private function derEcdsaToP1363(string $der): ?string
    {
        if (strlen($der) < 8 || ord($der[0]) !== 0x30) {
            return null;
        }

        $pos = 2;
        if (ord($der[1]) > 0x80) {
            $pos += ord($der[1]) & 0x7F;
        }
        if (! isset($der[$pos]) || ord($der[$pos]) !== 0x02) {
            return null;
        }
        $rLen = ord($der[$pos + 1]);
        $r = substr($der, $pos + 2, $rLen);
        $pos += 2 + $rLen;

        if (! isset($der[$pos]) || ord($der[$pos]) !== 0x02) {
            return null;
        }
        $sLen = ord($der[$pos + 1]);
        $s = substr($der, $pos + 2, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        if (strlen($r) > 32 || strlen($s) > 32) {
            return null;
        }

        return str_pad($r, 32, "\x00", STR_PAD_LEFT).str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    private function hkdfExpand(string $prk, string $info, int $length): string
    {
        return substr(hash_hmac('sha256', $info."\x01", $prk, true), 0, $length);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $pad = (4 - (strlen($data) % 4)) % 4;
        $decoded = base64_decode(strtr($data.str_repeat('=', $pad), '-_', '+/'), true);

        return is_string($decoded) ? $decoded : '';
    }
}
