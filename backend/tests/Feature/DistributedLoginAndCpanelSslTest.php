<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Services\CpanelUapiMailboxDriver;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\Services\AuthSecurityStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class DistributedLoginAndCpanelSslTest extends TestCase
{
    use RefreshDatabase;

    public function test_distributed_failed_logins_trigger_otp_step_up_and_global_throttle(): void
    {
        config(['auth.admin_require_mfa' => false]);
        $campus = Campus::query()->create(['code' => 'DIST', 'name' => 'Dist Campus', 'short_name' => 'DC', 'sort_order' => 1]);
        $teacher = new User([
            'name' => 'Spray Target',
            'email' => 'target.spray@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $campus->id;
        $teacher->is_active = true;
        $teacher->two_factor_otp_enabled = false;
        $teacher->save();

        // Simulate 20 wrong-password attempts from 20 distinct IPs
        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/auth/login', [
                    'identifier' => 'target.spray@pcp.local',
                    'password' => 'WrongPassword#'.$i,
                ])
                ->assertStatus(401);
        }

        $this->assertTrue(app(AuthSecurityStateService::class)->requiresDistributedStepUp($teacher));

        // Even with the CORRECT password from a 21st IP, login demands Email OTP step-up instead of issuing a token
        $stepUpRes = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'target.spray@pcp.local',
                'password' => 'StrongPass@2026!',
            ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.step_up_reason', 'DISTRIBUTED_ATTACK');

        $this->assertNull($stepUpRes->json('data.token'));
        $challengeToken = (string) $stepUpRes->json('data.challenge_token');
        $debugOtp = (string) $stepUpRes->json('data.debug_otp');

        // Legitimate user completes OTP verification and signs in cleanly (no permanent DoS lockout)
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.22'])
            ->postJson('/api/v1/auth/login/verify-otp', [
                'challenge_token' => $challengeToken,
                'otp' => $debugOtp,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Global per-identifier cap (30/min across distinct IPs) throttles the 31st attempt
        // Used so far on /auth/login: 20 wrong + 1 step-up = 21 attempts. Send 9 more, then 31st -> 429.
        for ($i = 23; $i <= 31; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/auth/login', [
                    'identifier' => 'target.spray@pcp.local',
                    'password' => 'WrongAgain#'.$i,
                ])
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.40'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'target.spray@pcp.local',
                'password' => 'WrongAgain#40',
            ])
            ->assertStatus(429);

        Cache::forget("auth_login_stepup_{$teacher->id}");
    }

    public function test_cpanel_driver_forces_ssl_verification_for_remote_hosts_in_production(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        config([
            'services.mail_ops.cpanel.scheme' => 'https',
            'services.mail_ops.cpanel.host' => 'cpanel.remote.example',
            'services.mail_ops.cpanel.port' => 2083,
            'services.mail_ops.cpanel.username' => 'opsuser',
            'services.mail_ops.cpanel.api_token' => 'tok-test-only',
            'services.mail_ops.cpanel.verify_ssl' => false,
            'services.mail_ops.cpanel.use_cli_fallback' => false,
        ]);

        try {
            $capturedVerifyOption = null;
            Http::fake(function ($request, array $options) use (&$capturedVerifyOption) {
                $capturedVerifyOption = $options['verify'] ?? null;

                return Http::response(['status' => 1, 'data' => []], 200);
            });

            $driver = app(CpanelUapiMailboxDriver::class);
            $ref = new \ReflectionMethod($driver, 'executeViaHttp');
            $ref->setAccessible(true);
            $result = $ref->invoke($driver, 'Email', 'list_pops', []);

            $this->assertTrue($result['success']);
            $this->assertNotFalse(
                $capturedVerifyOption,
                'TLS verification must stay enabled (not false) for remote cPanel hosts in production.'
            );
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_missing_email_fails_closed_when_mfa_or_distributed_step_up_is_required(): void
    {
        $campus = Campus::query()->create(['code' => 'NOEM', 'name' => 'No Email Wing', 'short_name' => 'NE', 'sort_order' => 1]);

        // 1) Privileged admin with blank email when ADMIN_REQUIRE_MFA=true -> 403 MFA_EMAIL_REQUIRED
        config(['auth.admin_require_mfa' => true]);
        $admin = new User([
            'name' => 'No Email Admin',
            'email' => '',
            'phone' => '9829099001',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $admin->role = UserRole::ACADEMIC_HEAD;
        $admin->campus_id = $campus->id;
        $admin->is_active = true;
        $admin->save();

        $resAdmin = $this->postJson('/api/v1/auth/login', [
            'identifier' => '9829099001',
            'password' => 'StrongPass@2026!',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'MFA_EMAIL_REQUIRED');
        $this->assertNull($resAdmin->json('data.token'));

        // 2) Regular teacher with blank email under distributed-attack step-up -> 403 MFA_EMAIL_REQUIRED
        config(['auth.admin_require_mfa' => false]);
        $teacher = new User([
            'name' => 'No Email Teacher',
            'email' => '   ',
            'phone' => '9829099002',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $campus->id;
        $teacher->is_active = true;
        $teacher->save();

        Cache::put(app(AuthSecurityStateService::class)->distributedStepUpKey($teacher->id), 1, now()->addMinutes(15));

        $resTeacher = $this->postJson('/api/v1/auth/login', [
            'identifier' => '9829099002',
            'password' => 'StrongPass@2026!',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'MFA_EMAIL_REQUIRED');
        $this->assertNull($resTeacher->json('data.token'));
    }

    public function test_otp_mail_outage_fails_closed_with_502_during_distributed_step_up(): void
    {
        config([
            'auth.admin_require_mfa' => false,
            'services.brevo.api_key' => '',
        ]);
        $campus = Campus::query()->create(['code' => 'MOUT', 'name' => 'Outage Wing', 'short_name' => 'MO', 'sort_order' => 1]);
        $teacher = new User([
            'name' => 'Outage Teacher',
            'email' => 'outage.teacher@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $campus->id;
        $teacher->is_active = true;
        $teacher->save();

        Cache::put(app(AuthSecurityStateService::class)->distributedStepUpKey($teacher->id), 1, now()->addMinutes(15));

        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP outage'));

        $res = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'outage.teacher@pcp.local',
            'password' => 'StrongPass@2026!',
        ])->assertStatus(502);

        $this->assertNull($res->json('data.token'));
        $this->assertNull($res->json('data.challenge_token'));
    }
}
