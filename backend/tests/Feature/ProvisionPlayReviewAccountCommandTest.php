<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProvisionPlayReviewAccountCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisions_isolated_non_2fa_teacher_demo_account_and_is_idempotent(): void
    {
        $campus = Campus::query()->create([
            'code' => 'DEMO_C',
            'name' => 'Demo Campus',
            'short_name' => 'DEMO',
            'is_active' => true,
        ]);
        Building::query()->create([
            'campus_id' => $campus->id,
            'code' => 'DEMO_B',
            'name' => 'Demo Building',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->artisan('pcp:provision-play-review-account', [
            '--phone' => '9000000099',
            '--email' => 'play.reviewer@coachingsinsikar.com',
            '--password' => 'StrongReviewPass123',
            '--date' => '2026-12-30',
            '--days' => 2,
        ])->assertExitCode(0);

        $user = User::query()->where('phone', '9000000099')->firstOrFail();
        $this->assertSame(UserRole::TEACHER, $user->role);
        $this->assertFalse((bool) $user->is_super_admin);
        $this->assertFalse((bool) $user->two_factor_otp_enabled);
        $this->assertFalse((bool) $user->must_change_password);
        $this->assertTrue((bool) $user->is_active);

        $faculty = Faculty::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('PLAYREV', $faculty->faculty_code);
        $this->assertFalse((bool) $faculty->monitoring_enabled);
        $this->assertFalse((bool) $faculty->include_in_low_duty_audit);
        $this->assertTrue((bool) $faculty->is_hod_excluded);

        $this->assertSame(4, FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->where('source', 'PLAY_REVIEW_DEMO')
            ->count());

        // Login via mobile number succeeds immediately without 2FA OTP challenge.
        $login = $this->postJson('/api/v1/auth/login', [
            'identifier' => '9000000099',
            'password' => 'StrongReviewPass123',
            'device_name' => 'phpunit-play-review',
        ]);
        $login->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('data.requires_otp');
        $token = (string) $login->json('data.token');
        $this->assertNotSame('', $token);

        // Demo teacher sees sample published tasks on the active date.
        $schedule = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/teacher/schedule?date=2026-12-30');
        $schedule->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.tasks');

        // Re-running command is idempotent (no duplicate tasks).
        $this->artisan('pcp:provision-play-review-account', [
            '--phone' => '9000000099',
            '--email' => 'play.reviewer@coachingsinsikar.com',
            '--date' => '2026-12-30',
            '--days' => 2,
        ])->assertExitCode(0);

        $this->assertSame(4, FacultyDprTask::query()
            ->where('faculty_id', $faculty->id)
            ->where('source', 'PLAY_REVIEW_DEMO')
            ->count());
    }

    public function test_refuses_to_overwrite_existing_non_demo_user(): void
    {
        $existing = new User([
            'name' => 'Real Staff',
            'email' => 'real.staff@coachingsinsikar.com',
            'phone' => '9876543210',
            'password' => 'RealStrongPass123',
        ]);
        $existing->role = UserRole::ADMIN_HEAD;
        $existing->is_super_admin = true;
        $existing->is_active = true;
        $existing->save();

        $this->artisan('pcp:provision-play-review-account', [
            '--phone' => '9876543210',
            '--email' => 'play.reviewer@coachingsinsikar.com',
            '--password' => 'StrongReviewPass123',
        ])->assertExitCode(1);

        $existing->refresh();
        $this->assertSame(UserRole::ADMIN_HEAD, $existing->role);
        $this->assertTrue((bool) $existing->is_super_admin);
    }
}
