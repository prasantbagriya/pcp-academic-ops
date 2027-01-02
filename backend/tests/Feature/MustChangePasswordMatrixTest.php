<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class MustChangePasswordMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_PERMISSIONS = [
        'profile_directory',
        'user_access_management',
        'reports_self',
        'reports_all_faculty',
        'floor_manager',
        'building_incharge',
        'ocs_scheduler',
        'faculty_dpr',
        'audit_alerts',
        'resolutions_approval',
        'notices_dispatch',
        'notices_self',
        'resolutions_self',
        'teacher_portal',
        'ca_payroll_approval',
        'ca_accounts',
        'mailbox_management',
        'mail_inbox',
        'support_owner_panel',
    ];

    /**
     * Sensitive API routes across every module that must return 403 PASSWORD_CHANGE_REQUIRED
     * even when the authenticated user holds super-admin / full permissions.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const BLOCKED_ENDPOINTS = [
        ['GET', '/api/v1/meta/bootstrap'],
        ['GET', '/api/v1/notifications'],
        ['GET', '/api/v1/profile'],
        ['PUT', '/api/v1/profile'],
        ['GET', '/api/v1/profiles'],
        ['GET', '/api/v1/my-leaves'],
        ['GET', '/api/v1/reports/overview'],
        ['GET', '/api/v1/reports/export-csv'],
        ['GET', '/api/v1/reports/floor-building'],
        ['GET', '/api/v1/admin/users'],
        ['POST', '/api/v1/admin/users'],
        ['PUT', '/api/v1/admin/settings'],
        ['GET', '/api/v1/admin/deletion-requests'],
        ['POST', '/api/v1/admin/action-otp/challenge'],
        ['GET', '/api/v1/ocs/live-classes'],
        ['GET', '/api/v1/ocs/matrix'],
        ['POST', '/api/v1/ocs/slots'],
        ['GET', '/api/v1/ocs/campuses'],
        ['GET', '/api/v1/ocs/wing-config'],
        ['GET', '/api/v1/broadcasts'],
        ['POST', '/api/v1/broadcasts'],
        ['GET', '/api/v1/teacher/schedule'],
        ['GET', '/api/v1/teacher/penalties'],
        ['POST', '/api/v1/teacher/eod-report'],
        ['GET', '/api/v1/floor/queue'],
        ['GET', '/api/v1/floor/warnings'],
        ['GET', '/api/v1/governance/calendar-days'],
        ['GET', '/api/v1/governance/dsp'],
        ['GET', '/api/v1/governance/penalties'],
        ['POST', '/api/v1/governance/penalties'],
        ['GET', '/api/v1/governance/leaves'],
        ['GET', '/api/v1/ca/ledgers'],
        ['GET', '/api/v1/ca/export-csv'],
        ['GET', '/api/v1/question-papers'],
        ['POST', '/api/v1/question-papers'],
        ['GET', '/api/v1/mail-admin/overview'],
        ['GET', '/api/v1/mail-admin/mailboxes'],
        ['POST', '/api/v1/mail-admin/mailboxes'],
        ['GET', '/api/v1/mail/mailboxes'],
        ['GET', '/api/v1/mail/threads'],
        ['POST', '/api/v1/mail/compose'],
        ['GET', '/api/v1/support-desk/admin/tickets'],
    ];

    /**
     * Public API endpoints and explicit logout endpoint that do not use the `active` middleware.
     *
     * @var array<int, string>
     */
    private const PUBLIC_OR_LOGOUT_URIS = [
        'api/v1/health',
        'api/v1/auth/client-config',
        'api/v1/auth/login',
        'api/v1/auth/login/verify-otp',
        'api/v1/auth/login-otp/send',
        'api/v1/auth/login-otp/verify',
        'api/v1/auth/forgot-password/send-email-otp',
        'api/v1/auth/forgot-password/verify-email-reset',
        'api/v1/auth/forgot-password/phone-lookup',
        'api/v1/auth/forgot-password/firebase-phone-reset',
        'api/v1/auth/passkeys/login/options',
        'api/v1/auth/passkeys/login/verify',
        'api/v1/auth/logout',
        'api/v1/support-desk/public-tickets',
    ];

    public function test_every_protected_api_v1_route_enforces_active_middleware(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }
            if (in_array($uri, self::PUBLIC_OR_LOGOUT_URIS, true)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            if (! in_array('active', $middleware, true)) {
                $missing[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Protected API v1 route(s) missing `active` middleware (must_change_password & active-account enforcement): '.implode(', ', $missing)
        );
    }

    public function test_must_change_password_blocks_all_sensitive_endpoints_for_every_role(): void
    {
        config(['auth.min_password_length' => 12]);
        $campus = Campus::query()->create(['code' => 'PWDM', 'name' => 'Matrix Campus', 'short_name' => 'MX', 'sort_order' => 1]);
        $ticket = SupportTicket::query()->create([
            'ticket_code' => 'SUP-MTX-001',
            'source_type' => 'MANUAL',
            'error_title' => 'Matrix target ticket',
            'status' => 'OPEN',
        ]);
        $endpoints = [
            ...self::BLOCKED_ENDPOINTS,
            ['PATCH', "/api/v1/support-desk/admin/tickets/{$ticket->id}"],
            ['DELETE', "/api/v1/support-desk/admin/tickets/{$ticket->id}"],
            ['PATCH', '/api/v1/support-desk/admin/tickets/999999'],
        ];

        foreach (UserRole::cases() as $index => $role) {
            $user = new User([
                'name' => "Matrix {$role->value}",
                'email' => strtolower($role->value).'.matrix@pcp.local',
                'password' => Hash::make('Legacy8!'),
            ]);
            $user->role = $role;
            $user->campus_id = $campus->id;
            $user->is_super_admin = ($role === UserRole::ADMIN_HEAD);
            $user->permissions = self::ALL_PERMISSIONS;
            $user->is_active = true;
            $user->must_change_password = true;
            $user->save();

            $token = $user->createToken("matrix-{$index}")->plainTextToken;
            $headers = ['Authorization' => "Bearer {$token}"];
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.($index + 1)]);

            // Allowlisted endpoints stay reachable (never return PASSWORD_CHANGE_REQUIRED)
            $this->withHeaders($headers)
                ->getJson('/api/v1/auth/me')
                ->assertOk()
                ->assertJsonPath('data.user.must_change_password', true);

            $this->withHeaders($headers)
                ->getJson('/api/v1/profile/deletion-request')
                ->assertOk();

            $supportResponse = $this->withHeaders($headers)
                ->postJson('/api/v1/support-desk/tickets', []);
            $this->assertNotSame(
                'PASSWORD_CHANGE_REQUIRED',
                $supportResponse->json('code'),
                "Allowlisted support ticket route blocked for role {$role->value}"
            );

            // Every sensitive endpoint across modules must fail closed with 403 PASSWORD_CHANGE_REQUIRED
            foreach ($endpoints as [$method, $uri]) {
                $response = $this->withHeaders($headers)->json($method, $uri, []);
                $response->assertStatus(403);
                $this->assertSame(
                    'PASSWORD_CHANGE_REQUIRED',
                    $response->json('code'),
                    "Expected PASSWORD_CHANGE_REQUIRED on {$method} {$uri} for role {$role->value}"
                );
            }

            // Password change rejects weak password (<12 chars)
            $this->withHeaders($headers)
                ->postJson('/api/v1/auth/change-password', [
                    'current_password' => 'Legacy8!',
                    'password' => 'TooShort8!',
                    'password_confirmation' => 'TooShort8!',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['password']);

            // Logout remains allowed while flagged
            $this->withHeaders($headers)
                ->postJson('/api/v1/auth/logout')
                ->assertOk();

            $this->app['auth']->forgetGuards();
        }
    }

    public function test_must_change_password_blocks_stateful_session_guard_and_unblocks_after_password_update(): void
    {
        config(['auth.min_password_length' => 12]);
        $campus = Campus::query()->create(['code' => 'PWDS', 'name' => 'Session Campus', 'short_name' => 'SC', 'sort_order' => 1]);

        $admin = new User([
            'name' => 'Stateful Admin',
            'email' => 'stateful.admin@pcp.local',
            'password' => Hash::make('Legacy8!'),
        ]);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->campus_id = $campus->id;
        $admin->is_super_admin = true;
        $admin->permissions = self::ALL_PERMISSIONS;
        $admin->is_active = true;
        $admin->must_change_password = true;
        $admin->save();

        // Simulate Sanctum SPA cookie-session authentication via web guard
        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/admin/users')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/mail-admin/mailboxes')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Legacy8!',
                'password' => 'UpdatedStrong@2026!',
                'password_confirmation' => 'UpdatedStrong@2026!',
            ])
            ->assertOk();

        $this->actingAs($admin->fresh(), 'web')
            ->getJson('/api/v1/meta/bootstrap')
            ->assertOk();
    }
}
