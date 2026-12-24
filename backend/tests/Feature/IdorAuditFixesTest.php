<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class IdorAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private Building $buildingA;

    private Building $buildingB;

    private User $superAdmin;

    private User $wingAdminA;

    private User $schedA;

    private User $schedA2;

    private User $schedB;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campusA = Campus::query()->create(['code' => 'IDORA', 'name' => 'Wing A', 'short_name' => 'WA', 'sort_order' => 1]);
        $this->campusB = Campus::query()->create(['code' => 'IDORB', 'name' => 'Wing B', 'short_name' => 'WB', 'sort_order' => 2]);

        $this->buildingA = Building::query()->create(['campus_id' => $this->campusA->id, 'code' => 'BA', 'name' => 'Block A', 'sort_order' => 1]);
        $this->buildingB = Building::query()->create(['campus_id' => $this->campusB->id, 'code' => 'BB', 'name' => 'Block B', 'sort_order' => 1]);

        $this->superAdmin = $this->makeUser('super@idor.test', UserRole::ADMIN_HEAD, $this->campusA->id, true, ['user_access_management', 'ocs_scheduler', 'ca_payroll_approval']);
        $this->owner = $this->makeUser('owner@idor.test', UserRole::PLATFORM_OWNER, null, false, ['support_owner_panel']);
        $this->wingAdminA = $this->makeUser('winga@idor.test', UserRole::ACADEMIC_HEAD, $this->campusA->id, false, ['user_access_management', 'ocs_scheduler', 'ca_payroll_approval', 'reports_all_faculty']);
        $this->schedA = $this->makeUser('scheda@idor.test', UserRole::SCHEDULER, $this->campusA->id, false, ['ocs_scheduler']);
        $this->schedA2 = $this->makeUser('scheda2@idor.test', UserRole::SCHEDULER, $this->campusA->id, false, ['ocs_scheduler']);
        $this->schedB = $this->makeUser('schedb@idor.test', UserRole::SCHEDULER, $this->campusB->id, false, ['ocs_scheduler']);
    }

    private function makeUser(string $email, UserRole $role, ?int $campusId, bool $super, array $perms): User
    {
        $u = new User([
            'name' => $email,
            'email' => $email,
            'phone' => '9000000'.random_int(100, 999),
            'password' => Hash::make('StrongPass@123'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->visibility_mode = $super ? 'GLOBAL' : 'WING_SCOPED';
        $u->is_super_admin = $super;
        $u->is_active = true;
        $u->permissions = $perms;
        $u->save();

        return $u;
    }

    public function test_staff_coverage_blocks_mismatched_building_and_cross_wing_users(): void
    {
        Sanctum::actingAs($this->wingAdminA);

        // Wing A Admin passing Wing B building under Wing A campus_id -> 422
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28',
            'role_type' => 'BUILDING_INCHARGE',
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingB->id,
            'original_user_id' => $this->schedA->id,
            'replacement_user_id' => $this->schedA2->id,
        ])->assertStatus(422);

        // Wing A Admin targeting Wing B user -> 403
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28',
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingA->id,
            'original_user_id' => $this->schedB->id,
            'replacement_user_id' => $this->schedA2->id,
        ])->assertStatus(403);

        // Wing A Admin targeting PLATFORM_OWNER -> 422
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28',
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingA->id,
            'original_user_id' => $this->owner->id,
            'replacement_user_id' => $this->schedA2->id,
        ])->assertStatus(422);

        // Valid same-wing delegation succeeds
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28',
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingA->id,
            'original_user_id' => $this->schedA->id,
            'replacement_user_id' => $this->schedA2->id,
        ])->assertCreated();

        // Super Admin also blocked from mismatched building/campus
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28',
            'role_type' => 'BUILDING_INCHARGE',
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingB->id,
            'original_user_id' => $this->schedA->id,
            'replacement_user_id' => $this->schedA2->id,
        ])->assertStatus(422);
    }

    public function test_cross_wing_matrix_export_slot_delete_and_ca_ledgers_are_blocked(): void
    {
        $roomB = Room::query()->create([
            'campus_id' => $this->campusB->id,
            'building_id' => $this->buildingB->id,
            'room_no' => '201',
            'floor_number' => 2,
            'capacity' => 50,
        ]);
        $divB = OcsDivision::query()->create([
            'campus_id' => $this->campusB->id,
            'code' => 'DIVB',
            'name' => 'Div B',
            'stream' => 'NEET',
            'sort_order' => 1,
        ]);
        $slotB = OcsSlot::query()->create([
            'ocs_division_id' => $divB->id,
            'schedule_date' => '2026-12-28',
            'weekday' => 1,
            'campus_id' => $this->campusB->id,
            'building_id' => $this->buildingB->id,
            'room_id' => $roomB->id,
            'batch_display' => 'N-1',
            'task_type' => 'CLASS',
            'execution_campus_id' => $this->campusB->id,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'day_rule' => 'DAILY',
            'status' => 'DRAFT',
        ]);

        Sanctum::actingAs($this->wingAdminA);

        $this->getJson("/api/v1/ca/ledgers?campus_id={$this->campusB->id}")->assertStatus(403);
        $this->getJson("/api/v1/ocs/master-pdf?campus_id={$this->campusB->id}&date=2026-12-28")->assertStatus(403);
        $this->deleteJson("/api/v1/ocs/slots/{$slotB->id}")->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$this->schedB->id}", ['name' => 'Tampered'])->assertStatus(403);
    }

    public function test_admin_user_destroy_runs_atomically_under_lock_with_otp(): void
    {
        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        $unused = $this->makeUser('unused@idor.test', UserRole::SCHEDULER, $this->campusA->id, false, []);

        Sanctum::actingAs($this->superAdmin);
        $challengeResp = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DELETE',
            'entity_type' => 'USER',
            'entity_id' => $unused->id,
        ])->assertOk();
        $challengeId = (string) $challengeResp->json('data.challenge_id');
        $debugOtp = (string) $challengeResp->json('data.debug_otp');

        $this->deleteJson("/api/v1/admin/users/{$unused->id}", [
            'otp_challenge_id' => $challengeId,
            'action_otp' => $debugOtp,
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $unused->id]);

        // Replaying the same OTP challenge against another unused user must fail
        $unused2 = $this->makeUser('unused2@idor.test', UserRole::SCHEDULER, $this->campusA->id, false, []);
        $this->deleteJson("/api/v1/admin/users/{$unused2->id}", [
            'otp_challenge_id' => $challengeId,
            'action_otp' => $debugOtp,
        ])->assertStatus(422);
        $this->assertDatabaseHas('users', ['id' => $unused2->id]);
    }
}
