<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\WebAuthnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WebAuthnPasskeyTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:3000';

    private const RP_ID = 'localhost';

    private User $userA;

    private User $userB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.webauthn.enabled' => true,
            'services.webauthn.rp_id' => self::RP_ID,
            'services.webauthn.allowed_origins' => [self::ORIGIN],
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        $this->userA = $this->makeUser('Teacher A', 'teachera.pk@pcp.edu', '9800001001', UserRole::TEACHER);
        $this->userB = $this->makeUser('Teacher B', 'teacherb.pk@pcp.edu', '9800001002', UserRole::TEACHER);
        $this->admin = $this->makeUser('Super Admin', 'admin.pk@pcp.edu', '9800001003', UserRole::ADMIN_HEAD, true);
    }

    private function makeUser(string $name, string $email, string $phone, UserRole $role, bool $isSuperAdmin = false): User
    {
        $u = new User([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('StrongPass@1234'),
        ]);
        $u->role = $role;
        $u->is_super_admin = $isSuperAdmin;
        $u->visibility_mode = 'GLOBAL';
        $u->is_active = true;
        $u->save();

        return $u;
    }

    /**
     * Minimal CBOR encoder for constructing authentic test attestation objects & COSE keys.
     */
    private function encodeCbor(mixed $value): string
    {
        if (is_int($value)) {
            if ($value >= 0) {
                return $this->cborHead(0, $value);
            }

            return $this->cborHead(1, -1 - $value);
        }
        if (is_string($value)) {
            return $this->cborHead(3, strlen($value)).$value;
        }
        if (is_array($value)) {
            $isList = array_is_list($value);
            if ($isList) {
                $out = $this->cborHead(4, count($value));
                foreach ($value as $item) {
                    $out .= $this->encodeCbor($item);
                }

                return $out;
            }
            $out = $this->cborHead(5, count($value));
            foreach ($value as $k => $v) {
                $out .= $this->encodeCbor($k).$this->encodeCbor($v);
            }

            return $out;
        }
        if (is_bool($value)) {
            return $value ? "\xF5" : "\xF4";
        }
        if ($value === null) {
            return "\xF6";
        }
        throw new \RuntimeException('Unsupported test CBOR type.');
    }

    private function cborBytes(string $bytes): string
    {
        return $this->cborHead(2, strlen($bytes)).$bytes;
    }

    private function cborMapRaw(array $pairs): string
    {
        $out = $this->cborHead(5, count($pairs));
        foreach ($pairs as [$kEncoded, $vEncoded]) {
            $out .= $kEncoded.$vEncoded;
        }

        return $out;
    }

    private function cborHead(int $major, int $len): string
    {
        $prefix = $major << 5;
        if ($len < 24) {
            return chr($prefix | $len);
        }
        if ($len < 256) {
            return chr($prefix | 24).chr($len);
        }
        if ($len < 65536) {
            return chr($prefix | 25).pack('n', $len);
        }

        return chr($prefix | 26).pack('N', $len);
    }

    /**
     * @return array<string, mixed>
     */
    private function opensslConfig(): array
    {
        $candidates = [
            getenv('OPENSSL_CONF') ?: '',
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
        ];
        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path)) {
                return ['config' => $path];
            }
        }

        return [];
    }

    /**
     * @return array{private_key: \OpenSSLAsymmetricKey, cred_id: string, cose_raw: string, alg: int}
     */
    private function generateAuthenticator(string $type = 'ES256'): array
    {
        $credId = random_bytes(32);
        $baseCfg = $this->opensslConfig();

        if ($type === 'ES256') {
            $key = openssl_pkey_new($baseCfg + [
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            $this->assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
            $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

            $coseRaw = $this->cborMapRaw([
                [$this->encodeCbor(1), $this->encodeCbor(2)],
                [$this->encodeCbor(3), $this->encodeCbor(WebAuthnService::ALG_ES256)],
                [$this->encodeCbor(-1), $this->encodeCbor(1)],
                [$this->encodeCbor(-2), $this->cborBytes($x)],
                [$this->encodeCbor(-3), $this->cborBytes($y)],
            ]);

            return ['private_key' => $key, 'cred_id' => $credId, 'cose_raw' => $coseRaw, 'alg' => WebAuthnService::ALG_ES256];
        }

        $key = openssl_pkey_new($baseCfg + [
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);

        $coseRaw = $this->cborMapRaw([
            [$this->encodeCbor(1), $this->encodeCbor(3)],
            [$this->encodeCbor(3), $this->encodeCbor(WebAuthnService::ALG_RS256)],
            [$this->encodeCbor(-1), $this->cborBytes($details['rsa']['n'])],
            [$this->encodeCbor(-2), $this->cborBytes($details['rsa']['e'])],
        ]);

        return ['private_key' => $key, 'cred_id' => $credId, 'cose_raw' => $coseRaw, 'alg' => WebAuthnService::ALG_RS256];
    }

    /**
     * @param  array{private_key: \OpenSSLAsymmetricKey, cred_id: string, cose_raw: string, alg: int}  $auth
     * @return array<string, mixed>
     */
    private function buildRegistrationCredential(
        array $auth,
        string $challengeB64u,
        string $origin = self::ORIGIN,
        int $flags = 0x45, // UP | UV | AT
        int $signCount = 0,
        bool $crossOrigin = false,
    ): array {
        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challengeB64u,
            'origin' => $origin,
            'crossOrigin' => $crossOrigin,
        ], JSON_THROW_ON_ERROR);

        $aaguid = str_repeat("\x00", 16);
        $authData = hash('sha256', self::RP_ID, true)
            .chr($flags)
            .pack('N', $signCount)
            .$aaguid
            .pack('n', strlen($auth['cred_id']))
            .$auth['cred_id']
            .$auth['cose_raw'];

        $attObj = $this->cborMapRaw([
            [$this->encodeCbor('fmt'), $this->encodeCbor('none')],
            [$this->encodeCbor('attStmt'), $this->cborMapRaw([])],
            [$this->encodeCbor('authData'), $this->cborBytes($authData)],
        ]);

        $credIdB64u = WebAuthnService::b64uEncode($auth['cred_id']);

        return [
            'id' => $credIdB64u,
            'rawId' => $credIdB64u,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthnService::b64uEncode($clientData),
                'attestationObject' => WebAuthnService::b64uEncode($attObj),
                'transports' => ['internal', 'hybrid'],
            ],
        ];
    }

    /**
     * @param  array{private_key: \OpenSSLAsymmetricKey, cred_id: string, cose_raw: string, alg: int}  $auth
     * @return array<string, mixed>
     */
    private function buildAssertionCredential(
        array $auth,
        string $challengeB64u,
        int $userId,
        int $signCount = 1,
        string $origin = self::ORIGIN,
        int $flags = 0x05, // UP | UV
        bool $tamperSig = false,
    ): array {
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challengeB64u,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $authData = hash('sha256', self::RP_ID, true)
            .chr($flags)
            .pack('N', $signCount);

        $signedData = $authData.hash('sha256', $clientData, true);
        $signature = '';
        openssl_sign($signedData, $signature, $auth['private_key'], OPENSSL_ALGO_SHA256);
        if ($tamperSig) {
            $signature[0] = chr(ord($signature[0]) ^ 0xFF);
        }

        $credIdB64u = WebAuthnService::b64uEncode($auth['cred_id']);

        return [
            'id' => $credIdB64u,
            'rawId' => $credIdB64u,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthnService::b64uEncode($clientData),
                'authenticatorData' => WebAuthnService::b64uEncode($authData),
                'signature' => WebAuthnService::b64uEncode($signature),
                'userHandle' => WebAuthnService::b64uEncode((string) $userId),
            ],
        ];
    }

    public function test_client_config_reports_webauthn_ready(): void
    {
        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.webauthn_ready', true);
    }

    public function test_es256_passkey_register_list_login_and_audit(): void
    {
        $auth = $this->generateAuthenticator('ES256');

        Sanctum::actingAs($this->userA);
        $regOpt = $this->postJson('/api/v1/auth/passkeys/register/options', [
            'device_name' => 'Android Pixel',
            'current_password' => 'StrongPass@1234',
        ])->assertOk();

        $cred = $this->buildRegistrationCredential($auth, (string) $regOpt->json('data.options.challenge'));

        $regRes = $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $regOpt->json('data.challenge_id'),
            'device_name' => 'Android Pixel',
            'credential' => $cred,
        ])->assertCreated();

        $passkeyId = (int) $regRes->json('data.passkey.id');
        $this->assertSame('ES256', $regRes->json('data.passkey.algorithm'));

        // List must not expose raw public_key_pem or credential_id_hash.
        $listRes = $this->getJson('/api/v1/auth/passkeys')->assertOk();
        $row = $listRes->json('data.passkeys.0');
        $this->assertArrayNotHasKey('public_key_pem', $row);
        $this->assertArrayNotHasKey('credential_id_hash', $row);

        // Replay of registration challenge must fail.
        $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $regOpt->json('data.challenge_id'),
            'credential' => $cred,
        ])->assertStatus(422);

        // Duplicate credential registration by another user must be rejected (409).
        Sanctum::actingAs($this->userB);
        $regOptB = $this->postJson('/api/v1/auth/passkeys/register/options', [
            'current_password' => 'StrongPass@1234',
        ])->assertOk();
        $credB = $this->buildRegistrationCredential($auth, (string) $regOptB->json('data.options.challenge'));
        $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $regOptB->json('data.challenge_id'),
            'credential' => $credB,
        ])->assertStatus(409);

        // Discoverable login (no user identifier -> zero enumeration).
        $loginOpt = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $this->assertSame([], $loginOpt->json('data.options.allowCredentials'));

        $assertion = $this->buildAssertionCredential($auth, (string) $loginOpt->json('data.options.challenge'), $this->userA->id, 1);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $loginOpt->json('data.challenge_id'),
            'credential' => $assertion,
        ])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->userA->id);

        // Replay of login challenge must fail.
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $loginOpt->json('data.challenge_id'),
            'credential' => $assertion,
        ])->assertStatus(422);

        $pk = UserPasskey::query()->findOrFail($passkeyId);
        $this->assertSame(1, $pk->sign_count);
        $this->assertNotNull($pk->last_used_at);
        $this->assertSame(1, DB::table('audit_trails')->where('action', 'PASSKEY_REGISTERED')->where('entity_id', $passkeyId)->count());
        $this->assertSame(1, DB::table('audit_trails')->where('action', 'PASSKEY_LOGIN')->where('entity_id', $passkeyId)->count());
    }

    public function test_rs256_passkey_register_and_login(): void
    {
        $auth = $this->generateAuthenticator('RS256');

        Sanctum::actingAs($this->userA);
        $regOpt = $this->postJson('/api/v1/auth/passkeys/register/options', [
            'device_name' => 'Windows Hello TPM',
            'current_password' => 'StrongPass@1234',
        ])->assertOk();

        $cred = $this->buildRegistrationCredential($auth, (string) $regOpt->json('data.options.challenge'));
        $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $regOpt->json('data.challenge_id'),
            'credential' => $cred,
        ])->assertCreated()->assertJsonPath('data.passkey.algorithm', 'RS256');

        $loginOpt = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $assertion = $this->buildAssertionCredential($auth, (string) $loginOpt->json('data.options.challenge'), $this->userA->id, 0);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $loginOpt->json('data.challenge_id'),
            'credential' => $assertion,
        ])->assertOk()->assertJsonPath('data.user.id', $this->userA->id);
    }

    public function test_security_rejects_evil_origin_missing_uv_tampered_sig_and_clone(): void
    {
        $auth = $this->generateAuthenticator('ES256');

        Sanctum::actingAs($this->userA);

        // Evil origin rejected.
        $opt1 = $this->postJson('/api/v1/auth/passkeys/register/options', ['current_password' => 'StrongPass@1234'])->assertOk();
        $badOriginCred = $this->buildRegistrationCredential($auth, (string) $opt1->json('data.options.challenge'), 'https://evil.example');
        $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $opt1->json('data.challenge_id'),
            'credential' => $badOriginCred,
        ])->assertStatus(422);

        // Missing UV flag (only UP+AT = 0x41) rejected.
        $opt2 = $this->postJson('/api/v1/auth/passkeys/register/options', ['current_password' => 'StrongPass@1234'])->assertOk();
        $noUvCred = $this->buildRegistrationCredential($auth, (string) $opt2->json('data.options.challenge'), self::ORIGIN, 0x41);
        $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $opt2->json('data.challenge_id'),
            'credential' => $noUvCred,
        ])->assertStatus(422);

        // Valid register with sign_count=5.
        $opt3 = $this->postJson('/api/v1/auth/passkeys/register/options', ['current_password' => 'StrongPass@1234'])->assertOk();
        $validCred = $this->buildRegistrationCredential($auth, (string) $opt3->json('data.options.challenge'), self::ORIGIN, 0x45, 5);
        $reg = $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $opt3->json('data.challenge_id'),
            'credential' => $validCred,
        ])->assertCreated();
        $pkId = (int) $reg->json('data.passkey.id');

        // Tampered signature rejected (401).
        $login1 = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $badSig = $this->buildAssertionCredential($auth, (string) $login1->json('data.options.challenge'), $this->userA->id, 6, self::ORIGIN, 0x05, true);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $login1->json('data.challenge_id'),
            'credential' => $badSig,
        ])->assertStatus(401);

        // Counter rollback (sign_count=2 <= stored 5) triggers clone detection & auto-revokes.
        $login2 = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $cloneAssertion = $this->buildAssertionCredential($auth, (string) $login2->json('data.options.challenge'), $this->userA->id, 2);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $login2->json('data.challenge_id'),
            'credential' => $cloneAssertion,
        ])->assertStatus(401);

        $pk = UserPasskey::query()->findOrFail($pkId);
        $this->assertFalse($pk->is_active);
        $this->assertSame('CLONE_DETECTED', $pk->revoked_reason);
    }

    public function test_idor_delete_blocked_and_admin_deactivation_soft_revokes(): void
    {
        $auth = $this->generateAuthenticator('ES256');
        Sanctum::actingAs($this->userA);
        $opt = $this->postJson('/api/v1/auth/passkeys/register/options', ['current_password' => 'StrongPass@1234'])->assertOk();
        $cred = $this->buildRegistrationCredential($auth, (string) $opt->json('data.options.challenge'));
        $pkId = (int) $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $opt->json('data.challenge_id'),
            'credential' => $cred,
        ])->assertCreated()->json('data.passkey.id');

        // User B cannot delete User A's passkey (returns 404 to prevent ID enumeration).
        Sanctum::actingAs($this->userB);
        $this->deleteJson("/api/v1/auth/passkeys/{$pkId}")->assertNotFound();

        // Admin deactivating User A (with Action OTP) soft-revokes passkey (row preserved).
        Sanctum::actingAs($this->admin);
        $ch = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->userA->id,
        ])->assertOk();
        $this->postJson("/api/v1/admin/users/{$this->userA->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => (string) $ch->json('data.challenge_id'),
            'action_otp' => (string) $ch->json('data.debug_otp'),
        ])->assertOk();

        $this->assertDatabaseHas('user_passkeys', [
            'id' => $pkId,
            'is_active' => false,
            'revoked_reason' => 'ACCOUNT_DEACTIVATED',
        ]);

        // Revoked passkey cannot sign in.
        $loginOpt = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $assertion = $this->buildAssertionCredential($auth, (string) $loginOpt->json('data.options.challenge'), $this->userA->id, 1);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $loginOpt->json('data.challenge_id'),
            'credential' => $assertion,
        ])->assertStatus(401);
    }

    public function test_cbor_decoder_rejects_indefinite_length(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WebAuthnService::decodeCbor("\xBF\xFF"); // indefinite-length map
    }

    public function test_passkey_requires_password_on_register_enforces_mfa_and_revokes_on_password_change(): void
    {
        $auth = $this->generateAuthenticator('ES256');
        Sanctum::actingAs($this->userA);

        // Wrong or missing current_password rejected.
        $this->postJson('/api/v1/auth/passkeys/register/options', [
            'device_name' => 'No Pass',
            'current_password' => 'WrongPassword!',
        ])->assertStatus(422);

        $opt = $this->postJson('/api/v1/auth/passkeys/register/options', [
            'device_name' => 'Verified Phone',
            'current_password' => 'StrongPass@1234',
        ])->assertOk();
        $cred = $this->buildRegistrationCredential($auth, (string) $opt->json('data.options.challenge'));
        $pkId = (int) $this->postJson('/api/v1/auth/passkeys/register/verify', [
            'challenge_id' => $opt->json('data.challenge_id'),
            'credential' => $cred,
        ])->assertCreated()->json('data.passkey.id');

        // Invalid signature on a locked account returns 401 (no pre-verification lock oracle).
        $this->userA->forceFill(['locked_until' => now()->addMinutes(15)])->save();
        $lockOpt = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $badSig = $this->buildAssertionCredential($auth, (string) $lockOpt->json('data.options.challenge'), $this->userA->id, 1, self::ORIGIN, 0x05, true);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $lockOpt->json('data.challenge_id'),
            'credential' => $badSig,
        ])->assertStatus(401);
        $this->userA->forceFill(['locked_until' => null])->save();

        // When 2FA OTP is enabled, passkey login requires OTP step-up rather than bypassing MFA.
        $this->userA->forceFill(['two_factor_otp_enabled' => true])->save();
        $mfaOpt = $this->postJson('/api/v1/auth/passkeys/login/options')->assertOk();
        $mfaAssertion = $this->buildAssertionCredential($auth, (string) $mfaOpt->json('data.options.challenge'), $this->userA->id, 1);
        $this->postJson('/api/v1/auth/passkeys/login/verify', [
            'challenge_id' => $mfaOpt->json('data.challenge_id'),
            'credential' => $mfaAssertion,
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true);

        // Changing password revokes all active passkeys.
        Sanctum::actingAs($this->userA);
        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'StrongPass@1234',
            'password' => 'NewStrongPass@5678',
            'password_confirmation' => 'NewStrongPass@5678',
        ])->assertOk();

        $this->assertDatabaseHas('user_passkeys', [
            'id' => $pkId,
            'is_active' => false,
            'revoked_reason' => 'PASSWORD_CHANGED',
        ]);
    }
}
