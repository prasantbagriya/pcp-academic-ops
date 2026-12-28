<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SupportCaptchaAndHoneypotTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_ticket_rejects_filled_honeypot_field(): void
    {
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Spam bot report',
            'website' => 'https://spam.example',
        ])->assertStatus(422);

        $this->assertDatabaseCount('support_tickets', 0);
    }

    public function test_public_ticket_fails_closed_when_required_but_unconfigured(): void
    {
        config([
            'services.support_desk.captcha_required' => true,
            'services.support_desk.captcha_provider' => '',
            'services.support_desk.captcha_site_key' => '',
            'services.support_desk.captcha_secret_key' => '',
        ]);

        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.support_captcha.enabled', false)
            ->assertJsonPath('data.support_captcha.required', true);

        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Must fail closed when required',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        $this->assertDatabaseCount('support_tickets', 0);
    }

    public function test_public_ticket_enforces_turnstile_hostname_action_and_fail_closed(): void
    {
        config([
            'services.support_desk.captcha_provider' => 'turnstile',
            'services.support_desk.captcha_site_key' => 'test-site-key',
            'services.support_desk.captcha_secret_key' => 'test-secret-key',
            'services.support_desk.captcha_expected_action' => 'support_ticket',
            'services.support_desk.captcha_allowed_hostnames' => ['scheduler.coachingsinsikar.com'],
        ]);

        // Public config exposes non-secret metadata only
        $cfg = $this->getJson('/api/v1/auth/client-config')->assertOk();
        $cfg->assertJsonPath('data.support_captcha.enabled', true);
        $cfg->assertJsonPath('data.support_captcha.provider', 'turnstile');
        $cfg->assertJsonPath('data.support_captcha.site_key', 'test-site-key');
        $cfg->assertJsonPath('data.support_captcha.action', 'support_ticket');
        $this->assertStringNotContainsString('test-secret-key', $cfg->getContent());

        // Missing token fails closed
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'No captcha token',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => false], 200)
                ->push(['success' => true, 'hostname' => 'evil.example', 'action' => 'support_ticket'], 200)
                ->push(['success' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'login'], 200)
                ->push(['success' => true, 'hostname' => 'SCHEDULER.coachingsinsikar.com', 'action' => 'support_ticket'], 200),
        ]);

        // Provider rejection
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Bad token',
            'captcha_token' => 'bad-tok',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Wrong hostname rejected
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Wrong host',
            'captcha_token' => 'wrong-host',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Wrong action rejected
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.12'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Wrong action',
            'captcha_token' => 'wrong-action',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        $this->assertDatabaseCount('support_tickets', 0);

        // Matching hostname (case-insensitive) + matching action succeeds
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.13'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Verified guest ticket',
            'captcha_token' => 'good-tok',
        ])->assertCreated();

        $this->assertDatabaseCount('support_tickets', 1);
    }

    public function test_public_ticket_enforces_recaptcha_min_score_hostname_action_and_upstream_errors(): void
    {
        config([
            'services.support_desk.captcha_provider' => 'recaptcha',
            'services.support_desk.captcha_site_key' => 'rc-site-key',
            'services.support_desk.captcha_secret_key' => 'rc-secret-key',
            'services.support_desk.captcha_min_score' => 0.6,
            'services.support_desk.captcha_expected_action' => 'support_ticket',
            'services.support_desk.captcha_allowed_hostnames' => ['scheduler.coachingsinsikar.com'],
        ]);

        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
                ->push(['success' => true, 'score' => 0.2, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 200)
                ->push(['success' => true, 'score' => 0.9], 200)
                ->push('upstream down', 500)
                ->push(['success' => true, 'score' => 0.85, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 200),
        ]);

        // Low score fails closed
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Low score bot',
            'captcha_token' => 'tok-1',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Missing hostname & action fails closed
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.21'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Missing host/action',
            'captcha_token' => 'tok-2',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Upstream 500 fails closed
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Upstream down',
            'captcha_token' => 'tok-3',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Score above threshold + matching host + action passes
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.23'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Valid score ticket',
            'captcha_token' => 'tok-4',
        ])->assertCreated();
    }

    public function test_recaptcha_enterprise_validates_assessment_and_fails_closed(): void
    {
        config([
            'app.url' => 'https://scheduler.coachingsinsikar.com',
            'services.support_desk.captcha_provider' => 'recaptcha_enterprise',
            'services.support_desk.captcha_project_id' => 'peh-management',
            'services.support_desk.captcha_site_key' => 'ent-site-key',
            'services.support_desk.captcha_secret_key' => 'ent-api-key',
            'services.support_desk.captcha_expected_action' => 'support_ticket',
            'services.support_desk.captcha_allowed_hostnames' => ['scheduler.coachingsinsikar.com'],
            'services.support_desk.captcha_min_score' => 0.5,
            'services.support_desk.captcha_required' => true,
        ]);

        Http::fake([
            'https://recaptchaenterprise.googleapis.com/v1/projects/peh-management/assessments*' => Http::sequence()
                ->push(['tokenProperties' => ['valid' => false, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 'riskAnalysis' => ['score' => 0.9]], 200)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'evil.example', 'action' => 'support_ticket'], 'riskAnalysis' => ['score' => 0.9]], 200)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'LOGIN'], 'riskAnalysis' => ['score' => 0.9]], 200)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 'riskAnalysis' => ['score' => 0.2]], 200)
                ->push('upstream down', 500)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 'riskAnalysis' => ['score' => 0.9]], 200),
        ]);

        foreach (['tok-invalid', 'tok-bad-host', 'tok-bad-action', 'tok-low-score', 'tok-down'] as $idx => $tok) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(40 + $idx)])->postJson('/api/v1/support-desk/public-tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => "Enterprise fail {$tok}",
                'captcha_token' => $tok,
            ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Enterprise valid ticket',
            'captcha_token' => 'tok-ok',
        ])->assertCreated();

        Http::assertSent(function ($request): bool {
            return str_starts_with($request->url(), 'https://recaptchaenterprise.googleapis.com/v1/projects/peh-management/assessments?key=ent-api-key')
                && ($request['event']['token'] ?? null) === 'tok-ok'
                && ($request['event']['siteKey'] ?? null) === 'ent-site-key'
                && ($request['event']['expectedAction'] ?? null) === 'support_ticket';
        });

        // Missing project_id fails closed when captcha_required=true
        config(['services.support_desk.captcha_project_id' => '']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Missing project id',
            'captcha_token' => 'tok-ok',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');
    }

    public function test_auth_endpoints_enforce_per_action_recaptcha_enterprise_when_enabled(): void
    {
        config([
            'app.url' => 'https://scheduler.coachingsinsikar.com',
            'services.support_desk.captcha_provider' => 'recaptcha_enterprise',
            'services.support_desk.captcha_project_id' => 'peh-management',
            'services.support_desk.captcha_site_key' => 'ent-site-key',
            'services.support_desk.captcha_secret_key' => 'ent-api-key',
            'services.support_desk.captcha_expected_action' => 'support_ticket',
            'services.support_desk.captcha_allowed_hostnames' => ['scheduler.coachingsinsikar.com'],
            'services.support_desk.captcha_min_score' => 0.5,
            'services.support_desk.captcha_required' => true,
            'services.support_desk.captcha_auth_enabled' => false,
        ]);

        // Disabled flag must NOT lock out /auth/login even when captcha_required=true for support tickets
        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.support_captcha.provider', 'recaptcha_enterprise')
            ->assertJsonPath('data.support_captcha.auth_enabled', false);
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9999999999',
            'password' => 'wrong-pass-123',
        ])->assertStatus(401);

        // Enable auth enforcement
        config(['services.support_desk.captcha_auth_enabled' => true]);
        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.support_captcha.auth_enabled', true);

        Http::fake([
            'https://recaptchaenterprise.googleapis.com/v1/projects/peh-management/assessments*' => Http::sequence()
                // Replay of support_ticket token on /auth/login fails closed
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'support_ticket'], 'riskAnalysis' => ['score' => 0.9]], 200)
                // Valid login action passes captcha gate (reaches auth check -> 401)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'login'], 'riskAnalysis' => ['score' => 0.9]], 200)
                // Wrong action on phone-lookup fails closed
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'login'], 'riskAnalysis' => ['score' => 0.9]], 200)
                // Valid phone_lookup action passes captcha gate (200 generic response)
                ->push(['tokenProperties' => ['valid' => true, 'hostname' => 'scheduler.coachingsinsikar.com', 'action' => 'phone_lookup'], 'riskAnalysis' => ['score' => 0.9]], 200),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9999999999',
            'password' => 'wrong-pass-123',
            'captcha_token' => 'tok-replay',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9999999999',
            'password' => 'wrong-pass-123',
            'captcha_token' => 'tok-login-ok',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9876543210',
            'captcha_token' => 'tok-wrong-act',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9876543210',
            'captcha_token' => 'tok-phone-ok',
        ])->assertOk();
    }
}
