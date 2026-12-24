<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\Services\AdminActionOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ExactE164PhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $user;

    private string $privateKeyPem;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.firebase.allowed_sms_prefixes' => [],
            'services.firebase.web_api_key' => 'test-key',
            'services.firebase.project_id' => 'pcp-e164-proj',
            'services.firebase.app_id' => 'test-app-id',
        ]);

        $this->campus = Campus::query()->create([
            'code' => 'E164A',
            'name' => 'E164 Test Campus',
            'short_name' => 'E164',
            'sort_order' => 1,
        ]);

        $this->user = new User([
            'name' => 'E164 User',
            'email' => 'e164.user@pcp.local',
            'phone' => '+919876543210',
            'password' => Hash::make('OldPass@123'),
        ]);
        $this->user->role = UserRole::ADMIN_HEAD;
        $this->user->campus_id = $this->campus->id;
        $this->user->is_super_admin = true;
        $this->user->is_active = true;
        $this->user->save();

        $sslConfigPath = collect([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/extras/openssl.cnf',
        ])->first(fn (?string $p): bool => is_string($p) && $p !== '' && is_file($p));
        $tempConfig = null;
        if (! is_string($sslConfigPath)) {
            $tempConfig = tempnam(sys_get_temp_dir(), 'pcp_ssl_');
            if ($tempConfig !== false) {
                file_put_contents($tempConfig, "[req]\ndistinguished_name = dn\n[dn]\n");
                $sslConfigPath = $tempConfig;
            }
        }

        try {
            $keyOpts = [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ];
            if (is_string($sslConfigPath) && $sslConfigPath !== '') {
                $keyOpts['config'] = $sslConfigPath;
            }
            $res = openssl_pkey_new($keyOpts);
            $this->assertNotFalse($res);
            openssl_pkey_export($res, $privPem, null, $keyOpts);
            $this->privateKeyPem = (string) $privPem;
            $csr = openssl_csr_new(['commonName' => 'test-firebase-e164'], $res, $keyOpts);
            $this->assertNotFalse($csr);
            $x509 = openssl_csr_sign($csr, null, $res, 1, $keyOpts);
            $this->assertNotFalse($x509);
            openssl_x509_export($x509, $certPem);
        } finally {
            if (is_string($tempConfig) && is_file($tempConfig)) {
                @unlink($tempConfig);
            }
        }

        Cache::put('firebase_securetoken_x509_certs', ['e164-kid-1' => $certPem], now()->addMinutes(10));
    }

    public function test_firebase_phone_reset_rejects_country_code_mismatch_and_revokes_db_sessions(): void
    {
        config(['session.driver' => 'database']);
        $this->user->createToken('test-device');
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->insert([
                'id' => 'sess-e164-reset-test',
                'user_id' => $this->user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'phpunit',
                'payload' => base64_encode('test'),
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        $wrongCountryJwt = $this->signPhoneJwt('+19876543210', 'uid-us');
        $matchingIndiaJwt = $this->signPhoneJwt('+919876543210', 'uid-in');

        // 1. Account lookup by +19876543210 MUST NOT match +919876543210 user
        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '+19876543210',
            'firebase_id_token' => $wrongCountryJwt,
            'password' => 'NewStrongPass@456',
            'password_confirmation' => 'NewStrongPass@456',
        ])->assertStatus(422);
        $this->assertTrue(Hash::check('OldPass@123', $this->user->fresh()->password));

        // 2. Submitting +919876543210 with a Firebase token verified as +19876543210 MUST FAIL (422)
        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '+919876543210',
            'firebase_id_token' => $wrongCountryJwt,
            'password' => 'NewStrongPass@456',
            'password_confirmation' => 'NewStrongPass@456',
        ])->assertStatus(422);
        $this->assertTrue(Hash::check('OldPass@123', $this->user->fresh()->password));
        $this->assertSame(1, $this->user->tokens()->count());
        if (Schema::hasTable('sessions')) {
            $this->assertSame(1, DB::table('sessions')->where('user_id', $this->user->id)->count());
        }

        // 3. Exact E.164 match (+919876543210) succeeds AND revokes both tokens and DB sessions
        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '+919876543210',
            'firebase_id_token' => $matchingIndiaJwt,
            'password' => 'NewStrongPass@456',
            'password_confirmation' => 'NewStrongPass@456',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('NewStrongPass@456', $this->user->fresh()->password));
        $this->assertSame(0, $this->user->tokens()->count());
        if (Schema::hasTable('sessions')) {
            $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count());
        }
    }

    public function test_admin_action_otp_rejects_country_code_mismatch(): void
    {
        $service = app(AdminActionOtpService::class);
        $challengeRes = $service->issueChallenge($this->user, 'DEACTIVATE', 'USER', 999);
        $this->assertSame(200, $challengeRes->getStatusCode());
        $challengeId = (string) ($challengeRes->getData(true)['data']['challenge_id'] ?? '');
        $this->assertNotSame('', $challengeId);

        $wrongCountryJwt = $this->signPhoneJwt('+19876543210', 'uid-admin-us');
        $request = Request::create('/api/v1/admin/users/999/toggle-active', 'PATCH', [
            'otp_challenge_id' => $challengeId,
            'firebase_id_token' => $wrongCountryJwt,
        ]);

        $verifyErr = $service->verifyRequest($request, $this->user, 'DEACTIVATE', 'USER', 999);
        $this->assertNotNull($verifyErr);
        $this->assertSame(422, $verifyErr->getStatusCode());
        $this->assertSame('OTP_INVALID', $verifyErr->getData(true)['code'] ?? null);
    }

    private function signPhoneJwt(string $e164Phone, string $uid): string
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $header = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'e164-kid-1']));
        $payload = $b64((string) json_encode([
            'iss' => 'https://securetoken.google.com/pcp-e164-proj',
            'aud' => 'pcp-e164-proj',
            'sub' => $uid,
            'auth_time' => time() - 10,
            'iat' => time() - 10,
            'exp' => time() + 600,
            'phone_number' => $e164Phone,
            'firebase' => ['sign_in_provider' => 'phone'],
        ]));
        $signingInput = "{$header}.{$payload}";
        openssl_sign($signingInput, $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256);

        return "{$signingInput}.".$b64($signature);
    }
}
