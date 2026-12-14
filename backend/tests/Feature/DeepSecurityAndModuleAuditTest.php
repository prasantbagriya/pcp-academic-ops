<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\PunctualityObjection;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DeepSecurityAndModuleAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
    }

    public function test_building_creation_and_update_with_custom_floor_labels_works_without_500(): void
    {
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();

        $createRes = $this->postJson('/api/v1/ocs/buildings', [
            'campus_id' => $parc->id,
            'code' => 'B_CUSTOM',
            'name' => 'Custom Block',
            'stream' => 'JEE',
            'floor_labels' => ['ground', '1', 'Studio Wing'],
        ])->assertCreated();

        $bldId = (int) $createRes->json('data.building.id');
        $this->assertSame(['Ground Floor', '1st Floor', 'Studio Wing'], $createRes->json('data.building.floor_labels'));

        $this->putJson("/api/v1/ocs/buildings/{$bldId}", [
            'campus_id' => $parc->id,
            'code' => 'B_CUSTOM',
            'name' => 'Custom Block Updated',
            'stream' => 'JEE',
            'floor_labels' => ['basement', '2nd floor'],
        ])->assertOk()
            ->assertJsonPath('data.building.floor_labels', ['Basement', '2nd Floor']);
    }

    public function test_wing_admin_cannot_update_own_campus_or_assign_foreign_buildings_or_edit_global_faculty_profile(): void
    {
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $pircBld = Building::query()->where('campus_id', $pirc->id)->firstOrFail();

        $wingAdmin = new User([
            'name' => 'PARC Wing Admin',
            'email' => 'wing.admin.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $wingAdmin->role = UserRole::SCHEDULER;
        $wingAdmin->campus_id = $parc->id;
        $wingAdmin->visibility_mode = 'WING_SCOPED';
        $wingAdmin->permissions = ['user_access_management', 'profile_directory', 'ocs_scheduler'];
        $wingAdmin->save();

        // Even a non-Super-Admin with visibility_mode = GLOBAL and user_access_management stays wing-restricted
        $globalNonSuper = new User([
            'name' => 'Global Non-Super',
            'email' => 'global.nonsuper@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $globalNonSuper->role = UserRole::BUILDING_INCHARGE;
        $globalNonSuper->campus_id = $parc->id;
        $globalNonSuper->visibility_mode = 'GLOBAL';
        $globalNonSuper->permissions = ['user_access_management', 'profile_directory'];
        $globalNonSuper->save();

        $this->assertSame($parc->id, $globalNonSuper->wingRestrictedCampusId());

        Sanctum::actingAs($wingAdmin, [UserRole::SCHEDULER->value]);

        // 1. Wing Admin cannot deactivate/update their own Campus
        $this->putJson("/api/v1/ocs/campuses/{$parc->id}", [
            'is_active' => false,
        ])->assertStatus(403);

        // 2. Wing Admin cannot assign a foreign wing's building to a user in their wing
        $parcTarget = new User([
            'name' => 'PARC Building Incharge',
            'email' => 'bi.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $parcTarget->role = UserRole::BUILDING_INCHARGE;
        $parcTarget->campus_id = $parc->id;
        $parcTarget->save();

        $this->putJson("/api/v1/admin/users/{$parcTarget->id}", [
            'role' => UserRole::BUILDING_INCHARGE->value,
            'campus_id' => $parc->id,
            'assigned_building_ids' => [$pircBld->id],
        ])->assertStatus(403);

        // 3. Wing Admin cannot edit a GLOBAL faculty profile via /profiles/faculty/{id}
        $globalTeacher = new User([
            'name' => 'Global Teacher',
            'email' => 'global.teacher@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $globalTeacher->role = UserRole::TEACHER;
        $globalTeacher->campus_id = $parc->id;
        $globalTeacher->visibility_mode = 'GLOBAL';
        $globalTeacher->save();

        $globalFac = Faculty::query()->create([
            'user_id' => $globalTeacher->id,
            'faculty_code' => 'GLB_T1',
            'name' => 'Global Teacher',
            'home_campus_id' => $parc->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        $this->putJson("/api/v1/profiles/faculty/{$globalFac->id}", [
            'name' => 'Tampered Name',
        ])->assertStatus(403);
    }

    public function test_unassigned_building_incharge_cannot_issue_warnings_and_floor_incharge_cannot_see_campus_notifications(): void
    {
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $parcBld = Building::query()->where('campus_id', $parc->id)->firstOrFail();

        $unassignedBi = new User([
            'name' => 'Unassigned BI',
            'email' => 'unassigned.bi@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $unassignedBi->role = UserRole::BUILDING_INCHARGE;
        $unassignedBi->campus_id = $parc->id;
        $unassignedBi->visibility_mode = 'GLOBAL';
        $unassignedBi->permissions = ['building_incharge', 'floor_manager'];
        $unassignedBi->save();

        $floorUser = new User([
            'name' => 'Floor Incharge PARC',
            'email' => 'fi.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $floorUser->role = UserRole::FLOOR_INCHARGE;
        $floorUser->campus_id = $parc->id;
        $floorUser->assigned_building_id = $parcBld->id;
        $floorUser->save();

        Sanctum::actingAs($unassignedBi, [UserRole::BUILDING_INCHARGE->value]);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $floorUser->id,
            'building_id' => $parcBld->id,
            'category' => 'MISSED_ENTRY',
            'reason' => 'Should be blocked when BI has no assigned buildings',
        ])->assertStatus(403);

        // Create a teacher notification in PARC; Floor Incharge must NOT see it in /notifications
        $teacherUser = new User([
            'name' => 'Teacher PARC',
            'email' => 't.parc.notif@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $parc->id;
        $teacherUser->save();

        $fac = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'TPN1',
            'name' => 'Teacher PARC',
            'home_campus_id' => $parc->id,
        ]);

        NotificationLog::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_id' => $fac->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => 'SCHEDULE_UPDATED',
            'schedule_date' => now('Asia/Kolkata')->addDays(5)->toDateString(),
            'recipient' => '9876543210',
            'title' => 'Private Teacher Alert',
            'body' => 'Should stay private',
            'status' => 'SENT',
            'sent_at' => now(),
        ]);

        Sanctum::actingAs($floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $fiNotifs = $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertCount(0, $fiNotifs->json('data.notification_logs'));

        // Teacher must NOT see > tomorrowIst future schedule notifications
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);
        $tNotifs = $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertCount(0, $tNotifs->json('data.notification_logs'));
    }

    public function test_ocs_update_blocks_reassignment_when_monitoring_exists_and_resolution_rejects_inverted_times(): void
    {
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $parcDiv = OcsDivision::query()->where('campus_id', $parc->id)->firstOrFail();
        $parcBld = Building::query()->where('campus_id', $parc->id)->firstOrFail();
        $room = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $parcBld->id, 'room_no' => 'B4-99', 'room_type' => 'CLASSROOM']);

        $tUser = new User(['name' => 'Teacher Guard', 'email' => 't.guard@pcp.edu', 'password' => 'Pcp@2026']);
        $tUser->role = UserRole::TEACHER;
        $tUser->campus_id = $parc->id;
        $tUser->save();
        $fac = Faculty::query()->create(['user_id' => $tUser->id, 'faculty_code' => 'TGRD', 'name' => 'Teacher Guard', 'home_campus_id' => $parc->id]);

        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-10',
            'weekday' => 4,
            'campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $room->id,
            'faculty_id' => $fac->id,
            'batch_display' => 'Guard Batch',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $parc->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED,
        ]);

        $task = FacultyDprTask::query()->create([
            'ocs_slot_id' => $slot->id,
            'faculty_id' => $fac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $parc->id,
            'credit_campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $room->id,
            'batch_display' => 'Guard Batch',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED,
        ]);

        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $task->id,
            'faculty_id' => $fac->id,
            'credit_faculty_id' => $fac->id,
            'logged_by_user_id' => $this->superAdmin->id,
            'status' => 'HELD',
            'actual_in_time' => '08:05:00',
            'actual_out_time' => '09:20:00',
            'credit_minutes' => 75,
        ]);

        // Clearing faculty_id on a slot with MonitoringLog must be rejected (422) instead of cascade-deleting
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson("/api/v1/ocs/slots/{$slot->id}", [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $room->id,
            'faculty_id' => null,
            'batch_display' => 'Guard Batch',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(422);

        $this->assertDatabaseHas('monitoring_logs', ['id' => $log->id]);

        // Approving a resolution with adjusted_in_time > existing actual_out_time must fail (422)
        $obj = PunctualityObjection::query()->create([
            'monitoring_log_id' => $log->id,
            'dpr_task_id' => $task->id,
            'faculty_id' => $fac->id,
            'week_start_date' => '2026-12-07',
            'auto_accept_deadline' => now()->addDays(2),
            'requested_in_time' => '09:30:00',
            'reason_text' => 'Testing inverted time validation',
        ]);

        $this->postJson("/api/v1/admin/resolutions/{$obj->id}/resolve", [
            'decision' => 'APPROVE',
            'adjusted_in_time' => '09:30',
        ])->assertStatus(422);
    }

    public function test_deactivated_teacher_is_excluded_from_profile_directory(): void
    {
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();

        $tUser = new User([
            'name' => 'Inactive Teacher',
            'email' => 'inactive.t@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $tUser->role = UserRole::TEACHER;
        $tUser->campus_id = $parc->id;
        $tUser->is_active = false;
        $tUser->save();

        Faculty::query()->create([
            'user_id' => $tUser->id,
            'faculty_code' => 'INACT1',
            'name' => 'Inactive Teacher',
            'home_campus_id' => $parc->id,
        ]);

        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $dir = $this->getJson('/api/v1/profiles')->assertOk();
        $codes = collect($dir->json('data.profiles'))->pluck('faculty_code')->all();
        $this->assertNotContains('INACT1', $codes);
    }
}
