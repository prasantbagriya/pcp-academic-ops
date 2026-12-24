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

    public function test_public_ticket_enforces_turnstile_fail_closed_when_configured(): void
    {
        config([
            'services.support_desk.captcha_provider' => 'turnstile',
            'services.support_desk.captcha_site_key' => 'test-site-key',
            'services.support_desk.captcha_secret_key' => 'test-secret-key',
        ]);

        // Public config exposes provider/site_key only — never secret key
        $cfg = $this->getJson('/api/v1/auth/client-config')->assertOk();
        $cfg->assertJsonPath('data.support_captcha.enabled', true);
        $cfg->assertJsonPath('data.support_captcha.provider', 'turnstile');
        $cfg->assertJsonPath('data.support_captcha.site_key', 'test-site-key');
        $this->assertStringNotContainsString('test-secret-key', $cfg->getContent());

        // Missing token fails closed
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'No captcha token',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Provider rejection fails closed
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => false], 200)
                ->push(['success' => true], 200),
        ]);

        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Bad token',
            'captcha_token' => 'bad-tok',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        $this->assertDatabaseCount('support_tickets', 0);

        // Valid token succeeds
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Verified guest ticket',
            'captcha_token' => 'good-tok',
        ])->assertCreated();

        $this->assertDatabaseCount('support_tickets', 1);
    }

    public function test_public_ticket_enforces_recaptcha_min_score_and_upstream_errors(): void
    {
        config([
            'services.support_desk.captcha_provider' => 'recaptcha',
            'services.support_desk.captcha_site_key' => 'rc-site-key',
            'services.support_desk.captcha_secret_key' => 'rc-secret-key',
            'services.support_desk.captcha_min_score' => 0.6,
        ]);

        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
                ->push(['success' => true, 'score' => 0.2], 200)
                ->push('upstream down', 500)
                ->push(['success' => true, 'score' => 0.85], 200),
        ]);

        // Low score fails closed
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Low score bot',
            'captcha_token' => 'tok-1',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Upstream 500 fails closed
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Upstream down',
            'captcha_token' => 'tok-2',
        ])->assertStatus(422)->assertJsonPath('code', 'CAPTCHA_FAILED');

        // Score above threshold passes
        $this->postJson('/api/v1/support-desk/public-tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Valid score ticket',
            'captcha_token' => 'tok-3',
        ])->assertCreated();
    }
}
