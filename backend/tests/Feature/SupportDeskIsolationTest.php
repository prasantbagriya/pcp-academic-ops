<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\Support\DurationFormatter;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SupportDeskIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'services.support_desk.owner_name' => 'Support Owner Test',
            'services.support_desk.owner_phone' => '9000000001',
            'services.support_desk.owner_email' => 'owner@support.test',
        ]);
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
    }

    public function test_isolated_support_desk_submission_owner_access_and_institute_admin_block(): void
    {
        $owner = app(SupportDeskService::class)->ensureOwnerAccount();
        $adminHead = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $floorUser = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();

        // Provisioned owner is excluded from institute Admin User listing & Profile Directory
        Sanctum::actingAs($adminHead, [UserRole::ADMIN_HEAD->value]);
        $usersList = $this->getJson('/api/v1/admin/users?per_page=100')->assertOk();
        $userRoles = collect($usersList->json('data.users'))->pluck('role')->all();
        $this->assertNotContains(UserRole::PLATFORM_OWNER->value, $userRoles);

        $dirRes = $this->getJson('/api/v1/profiles')->assertOk();
        $dirRoles = collect($dirRes->json('data.profiles'))->pluck('role')->all();
        $this->assertNotContains(UserRole::PLATFORM_OWNER->value, $dirRoles);

        // Even Super Admin (ADMIN_HEAD) gets 403 on isolated Support Owner routes
        $this->getJson('/api/v1/support-desk/admin/tickets')->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$owner->id}", ['name' => 'Tampered'])->assertStatus(403);

        // Regular user submits a runtime bug + PNG screenshot from the app
        Sanctum::actingAs($floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $png = UploadedFile::fake()->image('bug_screen.png', 640, 360);
        $submitRes = $this->post('/api/v1/support-desk/tickets', [
            'source_type' => 'RUNTIME_BUG',
            'error_title' => 'Server Error (500) on /api/v1/ocs/slots',
            'user_message' => 'Pressed save on room B4-09 and hit error.',
            'page_url' => '/ocs',
            'screenshot' => $png,
        ], ['Accept' => 'application/json'])->assertCreated();

        $ticketId = (int) $submitRes->json('data.ticket.id');
        $submitRes
            ->assertJsonPath('data.ticket.has_screenshot', true)
            ->assertJsonPath('data.owner_contact.name', 'Support Owner Test')
            ->assertJsonPath('data.owner_contact.phone', '9000000001');

        // Same /login page authenticates owner cleanly by phone or email
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => '9000000001',
            'password' => (string) config('services.support_desk.owner_password'),
        ])->assertOk();
        $loginRes->assertJsonPath('data.user.role', 'PLATFORM_OWNER');

        // Owner manages tickets, inspects screenshot data URL, updates status, and cannot be blocked
        Sanctum::actingAs($owner, [UserRole::PLATFORM_OWNER->value]);
        $this->getJson('/api/v1/support-desk/admin/tickets')
            ->assertOk()
            ->assertJsonPath('data.counts.OPEN', 1)
            ->assertJsonPath('data.tickets.0.id', $ticketId);

        $shotRes = $this->getJson("/api/v1/support-desk/admin/tickets/{$ticketId}/screenshot")->assertOk();
        $this->assertStringStartsWith('data:image/png;base64,', (string) $shotRes->json('data.data_url'));

        $this->patchJson("/api/v1/support-desk/admin/tickets/{$ticketId}", [
            'status' => 'RESOLVED',
            'owner_notes' => 'Patched OCS payload serialization.',
        ])->assertOk()->assertJsonPath('data.status', 'RESOLVED');

        // Owner is blocked from institutional routes (strict separation of concerns)
        $this->getJson('/api/v1/admin/users')->assertStatus(403);
        $this->getJson('/api/v1/ocs/matrix?date=2026-12-08')->assertStatus(403);
    }

    public function test_duration_formatter_uses_minutes_under_one_hour_and_hours_otherwise(): void
    {
        $this->assertSame('0m', DurationFormatter::formatMinutes(0));
        $this->assertSame('45m', DurationFormatter::formatMinutes(45));
        $this->assertSame('-15m', DurationFormatter::formatMinutes(-15));
        $this->assertSame('59m', DurationFormatter::formatHours(59 / 60));
        $this->assertSame('1h', DurationFormatter::formatMinutes(60));
        $this->assertSame('1.5h', DurationFormatter::formatMinutes(90));
        $this->assertSame('30m', DurationFormatter::formatHours(0.5));
    }

    public function test_phone_lookup_prefers_active_non_owner_account_when_phone_overlaps_platform_owner(): void
    {
        $owner = app(SupportDeskService::class)->ensureOwnerAccount();
        $this->assertSame(UserRole::PLATFORM_OWNER, $owner->role);

        // Phone belongs ONLY to PLATFORM_OWNER right now -> generic 200 response (no account enumeration),
        // and reset attempt must still fail without touching PLATFORM_OWNER.
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9000000001',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.masked_phone', '+91 ******0001');

        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9000000001',
            'firebase_id_token' => str_repeat('x', 32),
            'password' => 'OwnerAttempt!99',
            'password_confirmation' => 'OwnerAttempt!99',
        ])->assertStatus(422);

        // Now an active institutional ADMIN_HEAD also shares the same mobile number
        $admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $admin->phone = '9000000001';
        $admin->save();

        // Advance past the uniform 60s phone-lookup cooldown before re-checking the same number
        $this->travel(61)->seconds();

        // Phone lookup must skip PLATFORM_OWNER and find the active ADMIN_HEAD account cleanly
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9000000001',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.masked_phone', '+91 ******0001');

        // Both accounts sharing the same mobile number must be able to log in with their own passwords
        $admin->password = 'AdminHeadNewPassword!99';
        $admin->save();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9000000001',
            'password' => 'AdminHeadNewPassword!99',
        ])->assertOk()
            ->assertJsonPath('data.user.id', $admin->id)
            ->assertJsonPath('data.user.role', UserRole::ADMIN_HEAD->value);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9000000001',
            'password' => (string) config('services.support_desk.owner_password'),
        ])->assertOk()
            ->assertJsonPath('data.user.id', $owner->id)
            ->assertJsonPath('data.user.role', UserRole::PLATFORM_OWNER->value);
    }
}
