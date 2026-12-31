<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyLeave;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SeniorAuditBatchOneFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campusA = Campus::query()->create([
            'code' => 'WINGA',
            'name' => 'Wing A Campus',
            'short_name' => 'WA',
            'sort_order' => 1,
        ]);
        $this->campusB = Campus::query()->create([
            'code' => 'WINGB',
            'name' => 'Wing B Campus',
            'short_name' => 'WB',
            'sort_order' => 2,
        ]);

        $this->superAdmin = new User([
            'name' => 'Super Audit Admin',
            'email' => 'super.audit@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->campus_id = $this->campusA->id;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->is_active = true;
        $this->superAdmin->permissions = ['user_access_management', 'ocs_scheduler', 'resolutions_approval', 'audit_alerts'];
        $this->superAdmin->save();
    }

    public function test_admin_user_create_and_update_enforce_min_12_char_password(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/v1/admin/users', [
            'name' => 'Short Pass User',
            'email' => 'shortpass@pcp.local',
            'password' => 'ShortPass@1',
            'role' => UserRole::SCHEDULER->value,
            'campus_id' => $this->campusA->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $created = $this->postJson('/api/v1/admin/users', [
            'name' => 'Valid Pass User',
            'email' => 'validpass@pcp.local',
            'password' => 'ValidPass@2026!',
            'role' => UserRole::SCHEDULER->value,
            'campus_id' => $this->campusA->id,
        ])->assertCreated();

        $userId = (int) $created->json('data.user.id');

        $this->putJson("/api/v1/admin/users/{$userId}", [
            'password' => 'ShortPass@2',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->putJson("/api/v1/admin/users/{$userId}", [
            'password' => 'UpdatedPass@2026!',
        ])->assertOk();
    }

    public function test_admin_user_index_filters_and_paginates_in_sql_preserving_scope(): void
    {
        $wingAdminA = new User([
            'name' => 'Wing Admin A',
            'email' => 'winga.mgr@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $wingAdminA->role = UserRole::ACADEMIC_HEAD;
        $wingAdminA->campus_id = $this->campusA->id;
        $wingAdminA->visibility_mode = 'WING_SCOPED';
        $wingAdminA->is_active = true;
        $wingAdminA->permissions = ['user_access_management'];
        $wingAdminA->save();

        $sharedScheduler = new User([
            'name' => 'Shared Scheduler',
            'email' => 'shared.sched@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $sharedScheduler->role = UserRole::SCHEDULER;
        $sharedScheduler->campus_id = $this->campusB->id;
        $sharedScheduler->visibility_mode = 'WING_SCOPED';
        $sharedScheduler->visible_campus_ids = [$this->campusA->id, $this->campusB->id];
        $sharedScheduler->is_active = true;
        $sharedScheduler->save();

        $wingBOnly = new User([
            'name' => 'Wing B Scheduler',
            'email' => 'wingb.sched@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $wingBOnly->role = UserRole::SCHEDULER;
        $wingBOnly->campus_id = $this->campusB->id;
        $wingBOnly->visibility_mode = 'WING_SCOPED';
        $wingBOnly->is_active = false;
        $wingBOnly->save();

        $globalStaff = new User([
            'name' => 'Global Academic Head',
            'email' => 'global.head@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $globalStaff->role = UserRole::ACADEMIC_HEAD;
        $globalStaff->campus_id = $this->campusB->id;
        $globalStaff->visibility_mode = 'GLOBAL';
        $globalStaff->is_active = true;
        $globalStaff->save();

        $teacherUserA = new User([
            'name' => 'Alpha Physics Teacher',
            'email' => 'alpha.t@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $teacherUserA->role = UserRole::TEACHER;
        $teacherUserA->campus_id = $this->campusA->id;
        $teacherUserA->is_active = true;
        $teacherUserA->save();

        Faculty::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_code' => 'APHY',
            'emp_code' => '9101',
            'name' => 'Alpha Physics Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->campusA->id,
            'is_active' => true,
        ]);

        // Wing-restricted actor cannot see super admin or Wing B-only user,
        // but CAN see Wing A, JSON visible_campus_ids shared user, and GLOBAL user.
        Sanctum::actingAs($wingAdminA);
        $wingResp = $this->getJson('/api/v1/admin/users?page=1&per_page=20')->assertOk();
        $wingEmails = collect($wingResp->json('data.users'))->pluck('email')->all();

        $this->assertNotContains('super.audit@pcp.local', $wingEmails);
        $this->assertNotContains('wingb.sched@pcp.local', $wingEmails);
        $this->assertContains('winga.mgr@pcp.local', $wingEmails);
        $this->assertContains('shared.sched@pcp.local', $wingEmails);
        $this->assertContains('global.head@pcp.local', $wingEmails);
        $this->assertContains('alpha.t@pcp.local', $wingEmails);
        $this->assertTrue((bool) $wingResp->json('data.meta.paginated'));

        // Search matches faculty_code via SQL relation filter and escapes literal %
        $searchResp = $this->getJson('/api/v1/admin/users?search=APHY')->assertOk();
        $this->assertSame(['alpha.t@pcp.local'], collect($searchResp->json('data.users'))->pluck('email')->all());

        $wildcardResp = $this->getJson('/api/v1/admin/users?search=%25')->assertOk();
        $this->assertSame([], $wildcardResp->json('data.users'));

        // Super admin status + role + pagination check
        Sanctum::actingAs($this->superAdmin);
        $inactiveResp = $this->getJson('/api/v1/admin/users?status=INACTIVE&role=SCHEDULER&page=1&per_page=1')->assertOk();
        $this->assertSame(1, $inactiveResp->json('data.meta.total'));
        $this->assertSame(['wingb.sched@pcp.local'], collect($inactiveResp->json('data.users'))->pluck('email')->all());
    }

    public function test_update_leave_status_records_actual_old_status_and_deduplicates_retries(): void
    {
        $teacherUser = new User([
            'name' => 'Leave Teacher',
            'email' => 'leave.t@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $this->campusA->id;
        $teacherUser->is_active = true;
        $teacherUser->save();

        $faculty = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'LVT1',
            'emp_code' => '9102',
            'name' => 'Leave Teacher',
            'subject' => 'Maths',
            'home_campus_id' => $this->campusA->id,
            'is_active' => true,
        ]);

        $leave = FacultyLeave::query()->create([
            'faculty_id' => $faculty->id,
            'user_id' => $teacherUser->id,
            'leave_date' => '2026-12-28',
            'leave_type' => 'CL',
            'scope_type' => 'FULL_DAY',
            'status' => 'PENDING',
            'requested_by_user_id' => $teacherUser->id,
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->putJson("/api/v1/governance/leaves/{$leave->id}/status", [
            'status' => 'APPROVED',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        // Idempotent retry must not emit a duplicate notification log
        $this->putJson("/api/v1/governance/leaves/{$leave->id}/status", [
            'status' => 'APPROVED',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $approvedLogs = NotificationLog::query()
            ->where('event_type', 'LEAVE_STATUS_UPDATED')
            ->get();
        $this->assertCount(1, $approvedLogs);

        // Transitioning APPROVED -> REJECTED must record old = APPROVED (not hardcoded PENDING)
        $this->putJson("/api/v1/governance/leaves/{$leave->id}/status", [
            'status' => 'REJECTED',
            'decision_note' => 'Revised decision',
        ])->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $latestLog = NotificationLog::query()
            ->where('event_type', 'LEAVE_STATUS_UPDATED')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($latestLog);
        $this->assertSame('APPROVED', $latestLog->payload['changes'][0]['old'] ?? null);
        $this->assertSame('REJECTED', $latestLog->payload['changes'][0]['new'] ?? null);
    }

    public function test_ocs_slot_update_across_dates_succeeds_under_sorted_locks(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 7, 0, 0, 'Asia/Kolkata'));
        try {
        $building = Building::query()->create([
            'campus_id' => $this->campusA->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'sort_order' => 1,
        ]);
        $room = Room::query()->create([
            'campus_id' => $this->campusA->id,
            'building_id' => $building->id,
            'room_no' => '101',
            'floor_number' => 1,
            'capacity' => 60,
        ]);
        $division = OcsDivision::query()->create([
            'campus_id' => $this->campusA->id,
            'code' => 'DIVA',
            'name' => 'Division A',
            'stream' => 'JEE',
            'sort_order' => 1,
        ]);
        $faculty = Faculty::query()->create([
            'faculty_code' => 'OCSF1',
            'emp_code' => '9103',
            'name' => 'OCS Faculty',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campusA->id,
            'is_active' => true,
        ]);

        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $division->id,
            'schedule_date' => '2026-12-29',
            'weekday' => 2,
            'campus_id' => $this->campusA->id,
            'building_id' => $building->id,
            'room_id' => $room->id,
            'batch_display' => 'J-1',
            'faculty_id' => $faculty->id,
            'subject' => 'Chemistry',
            'task_type' => 'CLASS',
            'execution_campus_id' => $this->campusA->id,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'day_rule' => 'DAILY',
            'status' => 'DRAFT',
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->putJson("/api/v1/ocs/slots/{$slot->id}", [
            'ocs_division_id' => $division->id,
            'schedule_date' => '2026-12-28',
            'campus_id' => $this->campusA->id,
            'building_id' => $building->id,
            'room_id' => $room->id,
            'batch_display' => 'J-1',
            'faculty_id' => $faculty->id,
            'subject' => 'Chemistry',
            'task_type' => 'CLASS',
            'start_time' => '10:00',
            'end_time' => '11:30',
        ])->assertOk();

        $this->assertSame(
            '2026-12-28',
            OcsSlot::query()->findOrFail($slot->id)->schedule_date->toDateString()
        );

        $this->assertTrue(
            AuditTrail::query()
                ->where('entity_type', 'OcsSlot')
                ->where('entity_id', $slot->id)
                ->where('action', 'UPDATE_SLOT')
                ->exists()
        );
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }
}
