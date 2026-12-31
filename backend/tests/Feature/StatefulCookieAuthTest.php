<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class StatefulCookieAuthTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'session.driver' => 'database',
            'sanctum.stateful' => ['localhost'],
        ]);

        $campus = Campus::query()->create([
            'code' => 'CKA',
            'name' => 'Cookie Wing A',
            'short_name' => 'CA',
            'sort_order' => 1,
        ]);

        $this->user = new User([
            'name' => 'Cookie User',
            'email' => 'cookie@pcp.local',
            'phone' => '9829112233',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->user->role = UserRole::SCHEDULER;
        $this->user->campus_id = $campus->id;
        $this->user->is_active = true;
        $this->user->permissions = ['ocs_scheduler'];
        $this->user->save();
    }

    public function test_non_stateful_api_login_keeps_bearer_token_mode(): void
    {
        $res = $this->postJson('/api/v1/auth/login', [
            'identifier' => '9829112233',
            'password' => 'StrongPass@123',
        ])->assertOk()
            ->assertJsonPath('data.auth_mode', 'bearer');

        $this->assertNotEmpty($res->json('data.token'));
    }

    public function test_stateful_spa_login_uses_httponly_cookie_without_exposing_token(): void
    {
        $headers = ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/login'];

        $csrfRes = $this->withHeaders($headers)->get('/sanctum/csrf-cookie')->assertNoContent();
        $xsrfCookie = collect($csrfRes->headers->getCookies())
            ->first(fn ($c): bool => $c->getName() === 'XSRF-TOKEN');
        $this->assertNotNull($xsrfCookie);

        $loginRes = $this->withHeaders($headers)
            ->postJson('/api/v1/auth/login', [
                'identifier' => '9829112233',
                'password' => 'StrongPass@123',
            ])->assertOk()
            ->assertJsonPath('data.auth_mode', 'cookie')
            ->assertJsonPath('data.token', null);

        $sessionCookie = collect($loginRes->headers->getCookies())
            ->first(fn ($c): bool => $c->getName() === config('session.cookie'));
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());

        // Subsequent authenticated request works solely via cookie (zero Authorization header)
        $this->withHeaders($headers)
            ->withCookie($sessionCookie->getName(), $sessionCookie->getValue())
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'cookie@pcp.local');

        // Insert a second DB session and verify change-password revokes the other session while keeping current
        DB::table('sessions')->insert([
            'id' => 'other-browser-session-id',
            'user_id' => $this->user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'OtherBrowser',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);

        $this->withHeaders($headers)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'StrongPass@123',
                'password' => 'NewStrongPass@456',
                'password_confirmation' => 'NewStrongPass@456',
            ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-session-id']);

        // Logout invalidates session
        $this->withHeaders($headers)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_remember_me_is_allowed_for_teacher_and_floor_but_denied_for_admin_head(): void
    {
        $headers = ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/login'];
        $campusId = $this->user->campus_id;

        $teacher = new User([
            'name' => 'Remember Teacher',
            'email' => 'rem-teacher@pcp.local',
            'phone' => '9829001122',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $campusId;
        $teacher->is_active = true;
        $teacher->save();

        $this->withHeaders($headers)->get('/sanctum/csrf-cookie')->assertNoContent();
        $teacherLogin = $this->withHeaders($headers)
            ->postJson('/api/v1/auth/login', [
                'identifier' => '9829001122',
                'password' => 'StrongPass@123',
                'remember_me' => true,
            ])->assertOk()
            ->assertJsonPath('data.remembered', true);

        $rememberCookie = collect($teacherLogin->headers->getCookies())
            ->first(fn ($c): bool => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($rememberCookie);
        $this->assertTrue($rememberCookie->isHttpOnly());

        // Logout rotates remember_token so the old remember cookie stops working.
        $oldRememberToken = $teacher->fresh()->getRememberToken();
        $this->assertNotEmpty($oldRememberToken);
        $this->withHeaders($headers)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertNotSame($oldRememberToken, $teacher->fresh()->getRememberToken());

        // Admin accounts must never receive a persistent remember cookie even if requested.
        $admin = new User([
            'name' => 'Admin No Remember',
            'email' => 'admin-norem@pcp.local',
            'phone' => '9829003344',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->is_super_admin = true;
        $admin->is_active = true;
        $admin->save();

        $this->withHeaders($headers)->get('/sanctum/csrf-cookie')->assertNoContent();
        $adminLogin = $this->withHeaders($headers)
            ->postJson('/api/v1/auth/login', [
                'identifier' => '9829003344',
                'password' => 'StrongPass@123',
                'remember_me' => true,
            ])->assertOk()
            ->assertJsonPath('data.remembered', false);

        $adminRememberCookie = collect($adminLogin->headers->getCookies())
            ->first(fn ($c): bool => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNull($adminRememberCookie);
    }
}
