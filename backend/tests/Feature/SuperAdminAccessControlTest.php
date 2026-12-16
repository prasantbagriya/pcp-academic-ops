<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SuperAdminAccessControlTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private User $superAdmin;

    private User $teacherUser;

    private Faculty $rsz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);

        $this->superAdmin = User::query()->create([
            'name' => 'Main Super Admin',
            'email' => 'rkr@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->campus_id = $this->parc->id;
        $this->superAdmin->save();

        $this->teacherUser = User::query()->create([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Mr. Rajendra Sewada',
            'subject' => 'Biology',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    public function test_teacher_isolated_from_meta_faculty_directory_and_admin_users(): void
    {
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        // Meta bootstrap leaks zero peer faculty rows to teacher
        $meta = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertCount(0, $meta->json('data.faculty'));

        // Strictly blocked from Super Admin user management, OCS, floor, and directory
        $this->getJson('/api/v1/admin/users')->assertStatus(403);
        $this->getJson('/api/v1/profiles')->assertStatus(403);
        $this->getJson('/api/v1/floor/queue')->assertStatus(403);
        $this->getJson('/api/v1/admin/resolutions')->assertStatus(403);
        $this->getJson('/api/v1/admin/notices')->assertStatus(403);
    }

    public function test_super_admin_creates_scheduler_updates_permissions_and_removes_user(): void
    {
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        // Create Scheduler with custom restricted permissions (e.g., ocs_scheduler + reports_all_faculty, no user management)
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Timetable Coordinator',
            'email' => 'scheduler1@pcp.edu',
            'phone' => '9829000111',
            'password' => 'Sched@2026',
            'role' => 'SCHEDULER',
            'campus_id' => $this->parc->id,
            'employee_code' => 'SCH-01',
            'use_role_defaults' => false,
            'permissions' => ['ocs_scheduler', 'reports_all_faculty'],
        ]);
        $createRes->assertCreated()
            ->assertJsonPath('data.user.role', 'SCHEDULER')
            ->assertJsonPath('data.user.custom_permissions_active', true);

        $schedulerId = (int) $createRes->json('data.user.id');
        $schedulerUser = User::query()->findOrFail($schedulerId);

        // Scheduler can view reports & OCS meta, but cannot view floor queue, resolutions, or user management
        Sanctum::actingAs($schedulerUser);
        $this->getJson('/api/v1/reports/overview?scope=ALL')->assertOk();
        $this->getJson('/api/v1/floor/queue')->assertStatus(403);
        $this->getJson('/api/v1/admin/users')->assertStatus(403);

        // Super Admin grants floor_manager + audit_alerts to that same user dynamically
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson("/api/v1/admin/users/{$schedulerId}", [
            'use_role_defaults' => false,
            'permissions' => ['ocs_scheduler', 'reports_all_faculty', 'floor_manager', 'audit_alerts'],
        ])->assertOk();

        $schedulerUser->refresh();
        Sanctum::actingAs($schedulerUser);
        $this->getJson('/api/v1/floor/queue?date=2026-12-08')->assertOk();
        $this->getJson('/api/v1/analytics/daily?date=2026-12-08')->assertOk();

        // Super Admin cannot delete self or last active Super Admin
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->deleteJson(
            "/api/v1/admin/users/{$this->superAdmin->id}",
            $this->issueActionOtp('DELETE', 'USER', $this->superAdmin->id, $this->superAdmin),
        )->assertStatus(422);

        // Super Admin removes the scheduler user cleanly
        $this->deleteJson(
            "/api/v1/admin/users/{$schedulerId}",
            $this->issueActionOtp('DELETE', 'USER', $schedulerId, $this->superAdmin),
        )->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $schedulerId]);
    }

    /**
     * @return array{otp_challenge_id: string, action_otp: string}
     */
    private function issueActionOtp(string $actionType, string $entityType, int $entityId, ?User $actor = null): array
    {
        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        if ($actor && strlen(preg_replace('/\D+/', '', (string) $actor->phone)) < 10) {
            $actor->phone = '9829011223';
            $actor->save();
        }

        $res = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ])->assertOk();

        return [
            'otp_challenge_id' => (string) $res->json('data.challenge_id'),
            'action_otp' => (string) $res->json('data.debug_otp'),
        ];
    }
}
