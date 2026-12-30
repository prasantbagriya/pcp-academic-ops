<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UserPasskey;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pure-PHP WebAuthn / FIDO2 Passkey verifier (ES256 -7 & RS256 -257) with strict
 * RFC 8949 CBOR decoding, RP-ID hash, Origin allowlist, UP+UV flags, and clone checks.
 */
final class WebAuthnService
{
    public const ALG_ES256 = -7;

    public const ALG_RS256 = -257;

    private const MAX_CBOR_DEPTH = 8;

    private const MAX_CREDENTIAL_ID_BYTES = 1023;

    public function isEnabled(): bool
    {
        return (bool) config('services.webauthn.enabled', true) && function_exists('openssl_verify');
    }

    public function rpName(): string
    {
        $name = trim((string) config('services.webauthn.rp_name', 'PCP Academic Ops'));

        return $name !== '' ? $name : 'PCP Academic Ops';
    }

    public function timeoutMs(): int
    {
        return max(15000, min(120000, (int) config('services.webauthn.timeout_ms', 60000)));
    }

    public function challengeTtlSeconds(): int
    {
        return max(60, min(600, (int) config('services.webauthn.challenge_ttl_seconds', 300)));
    }

    /**
     * Resolve exact allowed WebAuthn origins (never wildcard, always scheme://host[:port]).
     *
     * @return list<string>
     */
    public function allowedOrigins(?Request $request = null): array
    {
        $origins = (array) config('services.webauthn.allowed_origins', []);
        foreach ([config('app.url'), config('services.webauthn.frontend_url')] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $normalized = self::normalizeOrigin($candidate);
                if ($normalized !== null) {
                    $origins[] = $normalized;
                }
            }
        }

        if (! app()->environment('production')) {
            $origins[] = 'http://localhost:3000';
            $origins[] = 'http://127.0.0.1:3000';
            $origins[] = 'http://localhost:3010';
            $origins[] = 'http://127.0.0.1:3010';
            $origins[] = 'http://localhost';
            if ($request !== null) {
                $reqOrigin = self::normalizeOrigin($request->getSchemeAndHttpHost());
                if ($reqOrigin !== null && in_array($request->getHost(), ['localhost', '127.0.0.1'], true)) {
                    $origins[] = $reqOrigin;
                }
            }
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): ?string => is_string($v) ? self::normalizeOrigin($v) : null,
            $origins
        ))));
    }

    public function resolveRpId(?Request $request = null): string
    {
        $configured = strtolower(trim((string) config('services.webauthn.rp_id', '')));
        if ($configured !== '') {
            return $configured;
        }

        if ($request !== null) {
            $originHeader = trim((string) $request->headers->get('Origin', ''));
            $allowedOrigins = $this->allowedOrigins($request);
            $normOrigin = self::normalizeOrigin($originHeader);
            if ($normOrigin !== null && in_array($normOrigin, $allowedOrigins, true)) {
                $host = parse_url($normOrigin, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    return strtolower($host);
                }
            }
        }

        foreach ([config('services.webauthn.frontend_url'), config('app.url')] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $host = parse_url($candidate, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    return strtolower($host);
                }
            }
        }

        return 'localhost';
    }

    public function generateChallenge(): string
    {
        return self::b64uEncode(random_bytes(32));
    }

    /**
     * Validate a WebAuthn registration response (`navigator.credentials.create`).
     *
     * @param  array<string, mixed>  $credential
     * @param  list<string>  $allowedOrigins
     * @return array{
     *   ok: bool,
     *   error?: string,
     *   credential_id?: string,
     *   credential_id_hash?: string,
     *   public_key_pem?: string,
     *   cose_algorithm?: int,
     *   sign_count?: int,
     *   aaguid?: ?string,
     *   transports?: list<string>
     * }
     */
    public function verifyRegistration(
        array $credential,
        string $expectedChallengeB64u,
        string $expectedRpId,
        array $allowedOrigins,
    ): array {
        try {
            $response = is_array($credential['response'] ?? null) ? $credential['response'] : [];
            $clientDataJsonRaw = self::b64uDecode((string) ($response['clientDataJSON'] ?? ''));
            $attestationObjRaw = self::b64uDecode((string) ($response['attestationObject'] ?? ''));

            if ($clientDataJsonRaw === '' || $attestationObjRaw === '') {
                return ['ok' => false, 'error' => 'Missing WebAuthn registration payload fields.'];
            }

            $clientCheck = $this->validateClientData($clientDataJsonRaw, 'webauthn.create', $expectedChallengeB64u, $allowedOrigins);
            if (! $clientCheck['ok']) {
                return $clientCheck;
            }

            $attOffset = 0;
            $attObj = self::decodeCbor($attestationObjRaw, $attOffset);
            if ($attOffset !== strlen($attestationObjRaw) || ! is_array($attObj)) {
                return ['ok' => false, 'error' => 'Malformed WebAuthn attestationObject.'];
            }

            $authData = $attObj['authData'] ?? null;
            if (! is_string($authData) || strlen($authData) < 55) {
                return ['ok' => false, 'error' => 'Malformed WebAuthn authenticator data.'];
            }

            $rpIdHash = substr($authData, 0, 32);
            if (! hash_equals(hash('sha256', strtolower($expectedRpId), true), $rpIdHash)) {
                return ['ok' => false, 'error' => 'Passkey RP ID mismatch.'];
            }

            $flags = ord($authData[32]);
            if (($flags & 0x01) === 0) {
                return ['ok' => false, 'error' => 'Authenticator did not confirm user presence.'];
            }
            if (($flags & 0x04) === 0) {
                return ['ok' => false, 'error' => 'Biometric or device PIN verification is required to register a passkey.'];
            }
            if (($flags & 0x40) === 0) {
                return ['ok' => false, 'error' => 'Attested credential data missing from authenticator response.'];
            }

            $signCount = unpack('N', substr($authData, 33, 4))[1] ?? 0;
            $aaguidRaw = substr($authData, 37, 16);
            $aaguidHex = bin2hex($aaguidRaw);
            $aaguid = strlen($aaguidHex) === 32
                ? sprintf(
                    '%s-%s-%s-%s-%s',
                    substr($aaguidHex, 0, 8),
                    substr($aaguidHex, 8, 4),
                    substr($aaguidHex, 12, 4),
                    substr($aaguidHex, 16, 4),
                    substr($aaguidHex, 20, 12)
                )
                : null;

            $credIdLen = unpack('n', substr($authData, 53, 2))[1] ?? 0;
            if ($credIdLen <= 0 || $credIdLen > self::MAX_CREDENTIAL_ID_BYTES || strlen($authData) < 55 + $credIdLen + 1) {
                return ['ok' => false, 'error' => 'Invalid credential ID length in authenticator data.'];
            }

            $credIdRaw = substr($authData, 55, $credIdLen);
            $idInput = trim((string) ($credential['id'] ?? ''));
            if ($idInput !== '') {
                $idDecoded = self::b64uDecode($idInput);
                if ($idDecoded === '' || ! hash_equals($credIdRaw, $idDecoded)) {
                    return ['ok' => false, 'error' => 'Credential ID mismatch.'];
                }
            }
            $rawIdInput = trim((string) ($credential['rawId'] ?? ''));
            if ($rawIdInput !== '') {
                $rawIdDecoded = self::b64uDecode($rawIdInput);
                if ($rawIdDecoded === '' || ! hash_equals($credIdRaw, $rawIdDecoded)) {
                    return ['ok' => false, 'error' => 'Credential rawId mismatch.'];
                }
            }

            $coseBytes = substr($authData, 55 + $credIdLen);
            $coseOffset = 0;
            $coseKey = self::decodeCbor($coseBytes, $coseOffset);
            if (! is_array($coseKey)) {
                return ['ok' => false, 'error' => 'Malformed COSE public key.'];
            }

            // If ED (bit 7) is unset, there must be no unexpected trailing bytes.
            if (($flags & 0x80) === 0 && $coseOffset !== strlen($coseBytes)) {
                return ['ok' => false, 'error' => 'Unexpected trailing bytes in authenticator data.'];
            }

            $converted = self::coseKeyToPem($coseKey);

            $allowedTransports = ['usb', 'nfc', 'ble', 'hybrid', 'internal', 'smart-card'];
            $transportsInput = is_array($response['transports'] ?? null) ? $response['transports'] : [];
            $transports = array_values(array_unique(array_filter(
                array_map(static fn (mixed $t): string => strtolower(trim((string) $t)), $transportsInput),
                static fn (string $t): bool => in_array($t, $allowedTransports, true)
            )));

            return [
                'ok' => true,
                'credential_id' => self::b64uEncode($credIdRaw),
                'credential_id_hash' => hash('sha256', $credIdRaw),
                'public_key_pem' => $converted['pem'],
                'cose_algorithm' => $converted['alg'],
                'sign_count' => (int) $signCount,
                'aaguid' => $aaguid,
                'transports' => $transports,
            ];
        } catch (InvalidArgumentException|RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Validate a WebAuthn authentication assertion (`navigator.credentials.get`).
     *
     * @param  array<string, mixed>  $credential
     * @param  list<string>  $allowedOrigins
     * @return array{ok: bool, error?: string, code?: string, sign_count?: int}
     */
    public function verifyAssertion(
        UserPasskey $passkey,
        array $credential,
        string $expectedChallengeB64u,
        string $expectedRpId,
        array $allowedOrigins,
    ): array {
        try {
            $response = is_array($credential['response'] ?? null) ? $credential['response'] : [];
            $clientDataJsonRaw = self::b64uDecode((string) ($response['clientDataJSON'] ?? ''));
            $authData = self::b64uDecode((string) ($response['authenticatorData'] ?? ''));
            $signature = self::b64uDecode((string) ($response['signature'] ?? ''));

            if ($clientDataJsonRaw === '' || strlen($authData) < 37 || $signature === '') {
                return ['ok' => false, 'error' => 'Missing WebAuthn assertion fields.'];
            }

            $clientCheck = $this->validateClientData($clientDataJsonRaw, 'webauthn.get', $expectedChallengeB64u, $allowedOrigins);
            if (! $clientCheck['ok']) {
                return $clientCheck;
            }

            $rpIdHash = substr($authData, 0, 32);
            if (! hash_equals(hash('sha256', strtolower($expectedRpId), true), $rpIdHash)) {
                return ['ok' => false, 'error' => 'Passkey RP ID mismatch.'];
            }

            $flags = ord($authData[32]);
            if (($flags & 0x01) === 0) {
                return ['ok' => false, 'error' => 'Authenticator did not confirm user presence.'];
            }
            if (($flags & 0x04) === 0) {
                return ['ok' => false, 'error' => 'Biometric or device PIN verification is required.'];
            }

            $userHandleB64u = isset($response['userHandle']) && is_string($response['userHandle'])
                ? trim($response['userHandle'])
                : '';
            if ($userHandleB64u !== '') {
                $userHandleRaw = self::b64uDecode($userHandleB64u);
                if (! hash_equals((string) $passkey->user_id, $userHandleRaw)) {
                    return ['ok' => false, 'error' => 'Passkey user handle mismatch.'];
                }
            }

            $pubKey = openssl_pkey_get_public($passkey->public_key_pem);
            if ($pubKey === false) {
                return ['ok' => false, 'error' => 'Stored passkey public key could not be loaded.'];
            }

            $signedData = $authData.hash('sha256', $clientDataJsonRaw, true);
            $verified = openssl_verify($signedData, $signature, $pubKey, OPENSSL_ALGO_SHA256);
            if ($verified !== 1) {
                return ['ok' => false, 'error' => 'Passkey cryptographic signature verification failed.'];
            }

            $newSignCount = (int) (unpack('N', substr($authData, 33, 4))[1] ?? 0);
            $storedSignCount = (int) $passkey->sign_count;
            if (($storedSignCount > 0 || $newSignCount > 0) && $newSignCount <= $storedSignCount) {
                return [
                    'ok' => false,
                    'code' => 'CLONE_DETECTED',
                    'error' => 'Passkey signature counter check failed. For security, please sign in with password and re-register this passkey.',
                ];
            }

            return [
                'ok' => true,
                'sign_count' => $newSignCount,
            ];
        } catch (InvalidArgumentException|RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  list<string>  $allowedOrigins
     * @return array{ok: bool, error?: string}
     */
    private function validateClientData(
        string $clientDataJsonRaw,
        string $expectedType,
        string $expectedChallengeB64u,
        array $allowedOrigins,
    ): array {
        $data = json_decode($clientDataJsonRaw, true);
        if (! is_array($data)) {
            return ['ok' => false, 'error' => 'Malformed WebAuthn clientDataJSON.'];
        }

        if (($data['type'] ?? '') !== $expectedType) {
            return ['ok' => false, 'error' => 'Unexpected WebAuthn ceremony type.'];
        }

        $challenge = (string) ($data['challenge'] ?? '');
        if ($challenge === '' || ! hash_equals($expectedChallengeB64u, $challenge)) {
            return ['ok' => false, 'error' => 'Passkey challenge mismatch or expired.'];
        }

        $rawOrigin = trim((string) ($data['origin'] ?? ''));
        $originParts = parse_url($rawOrigin);
        if (
            ! is_array($originParts)
            || ! empty($originParts['user'])
            || ! empty($originParts['pass'])
            || ! empty($originParts['query'])
            || ! empty($originParts['fragment'])
            || (! empty($originParts['path']) && $originParts['path'] !== '')
        ) {
            return ['ok' => false, 'error' => 'Malformed WebAuthn origin format.'];
        }
        $origin = self::normalizeOrigin($rawOrigin);
        if ($origin === null || ! in_array($origin, $allowedOrigins, true)) {
            return ['ok' => false, 'error' => 'Origin is not permitted for WebAuthn passkeys.'];
        }

        if (isset($data['crossOrigin']) && $data['crossOrigin'] === true) {
            return ['ok' => false, 'error' => 'Cross-origin WebAuthn ceremonies are not allowed.'];
        }

        return ['ok' => true];
    }

    /**
     * Convert a COSE_Key map (ES256 -7 or RS256 -257) into an OpenSSL-validated SPKI PEM string.
     *
     * @param  array<int|string, mixed>  $coseKey
     * @return array{pem: string, alg: int}
     */
    public static function coseKeyToPem(array $coseKey): array
    {
        $kty = $coseKey[1] ?? null;
        $alg = $coseKey[3] ?? null;

        if ($alg === self::ALG_ES256 || ($alg === null && $kty === 2)) {
            if ($kty !== 2 || ($coseKey[-1] ?? null) !== 1) {
                throw new InvalidArgumentException('Only P-256 EC keys are supported for ES256 passkeys.');
            }
            $x = $coseKey[-2] ?? null;
            $y = $coseKey[-3] ?? null;
            if (! is_string($x) || ! is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new InvalidArgumentException('Invalid ES256 public key coordinates.');
            }
            $derPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004');
            if ($derPrefix === false) {
                throw new RuntimeException('Failed to construct EC SPKI header.');
            }
            $pem = self::derToPem($derPrefix.$x.$y);
            if (openssl_pkey_get_public($pem) === false) {
                throw new InvalidArgumentException('Invalid ES256 public key.');
            }

            return ['pem' => $pem, 'alg' => self::ALG_ES256];
        }

        if ($alg === self::ALG_RS256 || ($alg === null && $kty === 3)) {
            if ($kty !== 3) {
                throw new InvalidArgumentException('Unsupported RSA COSE key type.');
            }
            $n = $coseKey[-1] ?? null;
            $e = $coseKey[-2] ?? null;
            $nTrim = ltrim($n, "\x00");
            $eTrim = ltrim($e, "\x00");
            if (! is_string($n) || ! is_string($e) || strlen($nTrim) < 256 || $eTrim === '' || (ord($eTrim[strlen($eTrim) - 1]) & 1) === 0 || (strlen($eTrim) === 1 && ord($eTrim[0]) < 3)) {
                throw new InvalidArgumentException('Invalid RS256 public key parameters (minimum 2048-bit key and valid odd exponent required).');
            }
            $rsaPubKey = self::derSequence(self::derInteger($n).self::derInteger($e));
            $algId = hex2bin('300d06092a864886f70d0101010500');
            if ($algId === false) {
                throw new RuntimeException('Failed to construct RSA SPKI header.');
            }
            $spki = self::derSequence($algId.self::derBitString($rsaPubKey));
            $pem = self::derToPem($spki);
            $pubKeyRes = openssl_pkey_get_public($pem);
            $details = $pubKeyRes !== false ? openssl_pkey_get_details($pubKeyRes) : false;
            if ($pubKeyRes === false || ! is_array($details) || (int) ($details['bits'] ?? 0) < 2048) {
                throw new InvalidArgumentException('Invalid RS256 public key (minimum 2048 bits required).');
            }

            return ['pem' => $pem, 'alg' => self::ALG_RS256];
        }

        throw new InvalidArgumentException('Unsupported passkey algorithm. Use ES256 or RS256.');
    }

    /**
     * Strict RFC 8949 CBOR decoder (rejects indefinite lengths, reserved info, excessive depth).
     */
    public static function decodeCbor(string $bytes, int &$offset = 0, int $depth = 0): mixed
    {
        if ($depth > self::MAX_CBOR_DEPTH) {
            throw new InvalidArgumentException('CBOR nesting depth exceeded.');
        }

        $len = strlen($bytes);
        if ($offset >= $len) {
            throw new InvalidArgumentException('Unexpected end of CBOR input.');
        }

        $initial = ord($bytes[$offset++]);
        $major = $initial >> 5;
        $addInfo = $initial & 0x1F;

        if ($addInfo === 31) {
            throw new InvalidArgumentException('Indefinite-length CBOR items are not permitted.');
        }

        $value = self::readCborLength($bytes, $offset, $addInfo);

        return match ($major) {
            0 => $value,
            1 => self::readCborNegative($value),
            2 => self::readCborBytes($bytes, $offset, $value),
            3 => self::readCborText($bytes, $offset, $value),
            4 => self::readCborArray($bytes, $offset, $value, $depth + 1),
            5 => self::readCborMap($bytes, $offset, $value, $depth + 1),
            7 => match ($addInfo) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new InvalidArgumentException('Unsupported CBOR simple/float value.'),
            },
            default => throw new InvalidArgumentException('Unsupported CBOR major type.'),
        };
    }

    private static function readCborNegative(int $value): int
    {
        if ($value === PHP_INT_MAX) {
            throw new InvalidArgumentException('CBOR negative integer overflow.');
        }

        return -1 - $value;
    }

    private static function readCborText(string $bytes, int &$offset, int $count): string
    {
        $slice = self::readCborBytes($bytes, $offset, $count);
        if (! mb_check_encoding($slice, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid UTF-8 in CBOR text string.');
        }

        return $slice;
    }

    private static function readCborLength(string $bytes, int &$offset, int $addInfo): int
    {
        if ($addInfo < 24) {
            return $addInfo;
        }
        $len = strlen($bytes);
        if ($addInfo === 24) {
            if ($offset + 1 > $len) {
                throw new InvalidArgumentException('Truncated CBOR uint8.');
            }

            return ord($bytes[$offset++]);
        }
        if ($addInfo === 25) {
            if ($offset + 2 > $len) {
                throw new InvalidArgumentException('Truncated CBOR uint16.');
            }
            $val = unpack('n', substr($bytes, $offset, 2))[1];
            $offset += 2;

            return (int) $val;
        }
        if ($addInfo === 26) {
            if ($offset + 4 > $len) {
                throw new InvalidArgumentException('Truncated CBOR uint32.');
            }
            $val = unpack('N', substr($bytes, $offset, 4))[1];
            $offset += 4;

            return (int) $val;
        }
        if ($addInfo === 27) {
            if ($offset + 8 > $len) {
                throw new InvalidArgumentException('Truncated CBOR uint64.');
            }
            $hi = unpack('N', substr($bytes, $offset, 4))[1];
            $lo = unpack('N', substr($bytes, $offset + 4, 4))[1];
            $offset += 8;
            if ($hi > 0x7FFFFFFF) {
                throw new InvalidArgumentException('CBOR uint64 exceeds signed integer range.');
            }

            return ($hi << 32) | $lo;
        }

        throw new InvalidArgumentException('Invalid CBOR additional info.');
    }

    private static function readCborBytes(string $bytes, int &$offset, int $count): string
    {
        if ($count < 0 || $count > 1048576 || $offset + $count > strlen($bytes)) {
            throw new InvalidArgumentException('Invalid or truncated CBOR string length.');
        }
        $slice = substr($bytes, $offset, $count);
        $offset += $count;

        return $slice;
    }

    /**
     * @return list<mixed>
     */
    private static function readCborArray(string $bytes, int &$offset, int $count, int $depth): array
    {
        if ($count > 256) {
            throw new InvalidArgumentException('CBOR array exceeds maximum length.');
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = self::decodeCbor($bytes, $offset, $depth);
        }

        return $out;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function readCborMap(string $bytes, int &$offset, int $count, int $depth): array
    {
        if ($count > 256) {
            throw new InvalidArgumentException('CBOR map exceeds maximum size.');
        }
        $out = [];
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            $k = self::decodeCbor($bytes, $offset, $depth);
            if (! is_int($k) && ! is_string($k)) {
                throw new InvalidArgumentException('Unsupported CBOR map key type.');
            }
            $typedKey = gettype($k).':'.$k;
            if (isset($seen[$typedKey]) || array_key_exists($k, $out)) {
                throw new InvalidArgumentException('Duplicate or colliding CBOR map key.');
            }
            $seen[$typedKey] = true;
            $out[$k] = self::decodeCbor($bytes, $offset, $depth);
        }

        return $out;
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        if ($len < 0x100) {
            return "\x81".chr($len);
        }
        if ($len < 0x10000) {
            return "\x82".pack('n', $len);
        }

        return "\x83".substr(pack('N', $len), 1);
    }

    private static function derSequence(string $body): string
    {
        return "\x30".self::derLength(strlen($body)).$body;
    }

    private static function derBitString(string $body): string
    {
        return "\x03".self::derLength(strlen($body) + 1)."\x00".$body;
    }

    private static function derInteger(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00".$trimmed;
        }

        return "\x02".self::derLength(strlen($trimmed)).$trimmed;
    }

    public static function normalizeOrigin(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'http' && app()->environment('production') && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $portSuffix = ($port !== null && $port !== $defaultPort) ? ':'.$port : '';

        return "{$scheme}://{$host}{$portSuffix}";
    }

    public static function b64uEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $b64u): string
    {
        $clean = trim($b64u);
        if ($clean === '' || preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $clean) !== 1) {
            return '';
        }
        if (str_contains($clean, '=') && strlen($clean) % 4 !== 0) {
            return '';
        }
        $pad = strlen($clean) % 4;
        if ($pad > 0) {
            $clean .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($clean, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
