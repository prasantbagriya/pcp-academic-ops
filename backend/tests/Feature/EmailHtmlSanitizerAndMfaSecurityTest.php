<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Services\EmailHtmlSanitizer;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class EmailHtmlSanitizerAndMfaSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_html_sanitizer_blocks_xss_malformed_svg_and_obfuscated_links(): void
    {
        $payloads = [
            '<script>alert(1)</script><p>Safe</p>',
            '<img src=x onerror="alert(1)" alt="bad">',
            '<svg><script>alert(1)</script><animate onbegin="alert(1)"/></svg><p>Ok</p>',
            '<math><mtext><img src=x onerror=alert(1)></mtext></math>',
            '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
            '<form action="https://evil.example"><input name="pw"><button>Go</button></form>',
            '<a href="javascript:alert(1)">click</a>',
            '<a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;:alert(1)">entity</a>',
            "<a href=\"java\tscript:alert(1)\">tab</a>",
            '<a href="data:text/html,<script>alert(1)</script>">data</a>',
            '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+">',
            '<p style="background:url(javascript:alert(1))" onclick="evil()">hi</p>',
        ];

        foreach ($payloads as $payload) {
            $res = EmailHtmlSanitizer::sanitize($payload);
            $html = strtolower($res['html']);
            $this->assertStringNotContainsString('<script', $html, "Script leaked for: {$payload}");
            $this->assertStringNotContainsString('<svg', $html, "SVG leaked for: {$payload}");
            $this->assertStringNotContainsString('<math', $html, "MathML leaked for: {$payload}");
            $this->assertStringNotContainsString('<iframe', $html, "Iframe leaked for: {$payload}");
            $this->assertStringNotContainsString('<form', $html, "Form leaked for: {$payload}");
            $this->assertStringNotContainsString('onerror', $html, "onerror leaked for: {$payload}");
            $this->assertStringNotContainsString('onclick', $html, "onclick leaked for: {$payload}");
            $this->assertStringNotContainsString('onbegin', $html, "onbegin leaked for: {$payload}");
            $this->assertStringNotContainsString('javascript:', $html, "javascript: leaked for: {$payload}");
            $this->assertStringNotContainsString('data:text/html', $html, "data:text/html leaked for: {$payload}");
            $this->assertStringNotContainsString('data:image/svg+xml', $html, "svg data URI leaked for: {$payload}");
            $this->assertStringNotContainsString('style=', $html, "style attr leaked for: {$payload}");
        }

        // Valid remote image is blocked as data-blocked-src and flagged
        $remote = EmailHtmlSanitizer::sanitize('<img src="https://tracker.example/pixel.png" alt="Logo">');
        $this->assertTrue($remote['has_remote_images']);
        $this->assertStringContainsString('data-blocked-src="https://tracker.example/pixel.png"', $remote['html']);
        $this->assertStringNotContainsString(' src="https://tracker.example/pixel.png"', $remote['html']);

        // Safe link keeps canonicalized URL + noopener/noreferrer/nofollow
        $safeLink = EmailHtmlSanitizer::sanitize('<a href="  https://coachingsinsikar.com/help  ">Help</a>');
        $this->assertStringContainsString('href="https://coachingsinsikar.com/help"', $safeLink['html']);
        $this->assertStringContainsString('rel="noopener noreferrer nofollow"', $safeLink['html']);

        // Oversized (> 512 KB) HTML falls back safely without DOMDocument DoS
        $huge = '<script>alert(1)</script><div>'.str_repeat('A', 600_000).'</div>';
        $hugeRes = EmailHtmlSanitizer::sanitize($huge);
        $this->assertFalse($hugeRes['has_remote_images']);
        $this->assertStringContainsString('exceeded 512 KB HTML limit', $hugeRes['html']);
        $this->assertStringNotContainsString('<script', strtolower($hugeRes['html']));
    }

    public function test_admin_require_mfa_enforces_two_factor_otp_for_admins_and_min_12_password_on_reset(): void
    {
        config([
            'auth.admin_require_mfa' => true,
            'auth.min_password_length' => 12,
        ]);

        $campus = Campus::query()->create(['code' => 'MFAC', 'name' => 'MFA Campus', 'short_name' => 'MC', 'sort_order' => 1]);
        $admin = new User([
            'name' => 'MFA Admin',
            'email' => 'mfa.admin@pcp.local',
            'password' => Hash::make('Legacy8!'),
        ]);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->campus_id = $campus->id;
        $admin->is_super_admin = true;
        $admin->is_active = true;
        $admin->two_factor_otp_enabled = false;
        $admin->save();

        // Login still accepts existing legacy password, but triggers mandatory MFA challenge
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'mfa.admin@pcp.local',
            'password' => 'Legacy8!',
        ])->assertOk()
            ->assertJsonPath('data.requires_2fa', true);
        $this->assertNull($loginRes->json('data.token'));

        // Password change rejects 8-char password when min_password_length is 12
        $token = $admin->createToken('mfa-test')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Legacy8!',
                'password' => 'Short123!',
                'password_confirmation' => 'Short123!',
            ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Legacy8!',
                'password' => 'StrongPass@2026!',
                'password_confirmation' => 'StrongPass@2026!',
            ])->assertOk();
    }

    public function test_legacy_short_password_login_flags_must_change_password_without_locking_out(): void
    {
        config(['auth.min_password_length' => 12, 'auth.admin_require_mfa' => false]);

        $campus = Campus::query()->create(['code' => 'UPGC', 'name' => 'Upgrade Campus', 'short_name' => 'UC', 'sort_order' => 1]);
        $legacyUser = new User([
            'name' => 'Legacy User',
            'email' => 'legacy.user@pcp.local',
            'password' => Hash::make('OldPwd@8'),
        ]);
        $legacyUser->role = UserRole::SCHEDULER;
        $legacyUser->campus_id = $campus->id;
        $legacyUser->is_active = true;
        $legacyUser->must_change_password = false;
        $legacyUser->save();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'legacy.user@pcp.local',
            'password' => 'OldPwd@8',
        ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);
        $this->assertTrue((bool) $legacyUser->fresh()->must_change_password);

        // User with compliant 12+ char password stays must_change_password=false
        $strongUser = new User([
            'name' => 'Strong User',
            'email' => 'strong.user@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $strongUser->role = UserRole::SCHEDULER;
        $strongUser->campus_id = $campus->id;
        $strongUser->is_active = true;
        $strongUser->must_change_password = false;
        $strongUser->save();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'strong.user@pcp.local',
            'password' => 'StrongPass@2026!',
        ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', false);
        $this->assertFalse((bool) $strongUser->fresh()->must_change_password);
    }

    public function test_must_change_password_blocks_protected_apis_server_side_until_updated(): void
    {
        config(['auth.min_password_length' => 12]);
        $campus = Campus::query()->create(['code' => 'ENFC', 'name' => 'Enforce Campus', 'short_name' => 'EC', 'sort_order' => 1]);
        $user = new User([
            'name' => 'Forced User',
            'email' => 'forced.user@pcp.local',
            'password' => Hash::make('Legacy8!'),
        ]);
        $user->role = UserRole::SCHEDULER;
        $user->campus_id = $campus->id;
        $user->permissions = ['ocs_scheduler', 'reports_all_faculty'];
        $user->is_active = true;
        $user->must_change_password = true;
        $user->save();

        $token = $user->createToken('forced-session')->plainTextToken;

        // Allowed endpoints remain reachable
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);

        // Non-auth protected APIs are blocked server-side with 403 PASSWORD_CHANGE_REQUIRED
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/meta/bootstrap')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/reports/overview')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        // After changing password to 12+ chars, access resumes immediately
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Legacy8!',
                'password' => 'NewStrongPass@2026!',
                'password_confirmation' => 'NewStrongPass@2026!',
            ])->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/meta/bootstrap')
            ->assertOk();
    }

    public function test_support_desk_prune_screenshots_clears_only_expired_resolved_files_and_keeps_rows(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('support-screenshots/old-resolved.png', 'old-bytes');
        Storage::disk('local')->put('support-screenshots/recent-resolved.png', 'recent-bytes');
        Storage::disk('local')->put('support-screenshots/old-open.png', 'open-bytes');
        Storage::disk('local')->put('support-screenshots/ancient-open.png', 'ancient-open-bytes');

        $oldResolved = SupportTicket::query()->create([
            'ticket_code' => 'SUP-OLD-001',
            'source_type' => 'MANUAL',
            'error_title' => 'Old resolved ticket',
            'screenshot_path' => 'support-screenshots/old-resolved.png',
            'screenshot_mime' => 'image/png',
            'status' => 'RESOLVED',
            'resolved_at' => now()->subDays(100),
        ]);
        $recentResolved = SupportTicket::query()->create([
            'ticket_code' => 'SUP-NEW-002',
            'source_type' => 'MANUAL',
            'error_title' => 'Recent resolved ticket',
            'screenshot_path' => 'support-screenshots/recent-resolved.png',
            'screenshot_mime' => 'image/png',
            'status' => 'RESOLVED',
            'resolved_at' => now()->subDays(10),
        ]);
        $oldOpen = SupportTicket::query()->create([
            'ticket_code' => 'SUP-OPN-003',
            'source_type' => 'MANUAL',
            'error_title' => 'Old open ticket',
            'screenshot_path' => 'support-screenshots/old-open.png',
            'screenshot_mime' => 'image/png',
            'status' => 'OPEN',
        ]);
        $ancientOpen = SupportTicket::query()->create([
            'ticket_code' => 'SUP-OPN-004',
            'source_type' => 'MANUAL',
            'error_title' => 'Ancient open ticket',
            'screenshot_path' => 'support-screenshots/ancient-open.png',
            'screenshot_mime' => 'image/png',
            'status' => 'OPEN',
        ]);
        SupportTicket::query()->whereKey($ancientOpen->id)->update(['created_at' => now()->subDays(200)]);

        $exitCode = Artisan::call('support-desk:prune-screenshots', ['--days' => 90, '--open-days' => 180]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('1 resolved/closed >90d, 1 open/in-progress >180d', Artisan::output());

        // Expired resolved & ancient open screenshots removed, DB ticket rows preserved
        Storage::disk('local')->assertMissing('support-screenshots/old-resolved.png');
        $this->assertDatabaseHas('support_tickets', ['id' => $oldResolved->id, 'screenshot_path' => null]);
        Storage::disk('local')->assertMissing('support-screenshots/ancient-open.png');
        $this->assertDatabaseHas('support_tickets', ['id' => $ancientOpen->id, 'screenshot_path' => null]);

        // Recent resolved & within-cap open screenshots untouched
        Storage::disk('local')->assertExists('support-screenshots/recent-resolved.png');
        $this->assertSame('support-screenshots/recent-resolved.png', $recentResolved->fresh()->screenshot_path);
        Storage::disk('local')->assertExists('support-screenshots/old-open.png');
        $this->assertSame('support-screenshots/old-open.png', $oldOpen->fresh()->screenshot_path);
    }
}
