<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ConflictSlotAdjustEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_slot_and_task_endpoints_and_wing_redaction_of_conflict_ids(): void
    {
        $campusA = Campus::query()->create(['code' => 'CWA', 'name' => 'Wing A', 'short_name' => 'CWA', 'is_active' => true, 'sort_order' => 1]);
        $campusB = Campus::query()->create(['code' => 'CWB', 'name' => 'Wing B', 'short_name' => 'CWB', 'is_active' => true, 'sort_order' => 2]);

        $bldA = Building::query()->create(['campus_id' => $campusA->id, 'code' => 'BA', 'name' => 'Bld A', 'is_active' => true]);
        $bldB = Building::query()->create(['campus_id' => $campusB->id, 'code' => 'BB', 'name' => 'Bld B', 'is_active' => true]);

        $roomA = Room::query()->create(['campus_id' => $campusA->id, 'building_id' => $bldA->id, 'room_no' => '101', 'room_type' => 'CLASSROOM', 'floor_label' => '1st Floor', 'floor_number' => 1, 'is_active' => true]);
        $roomB = Room::query()->create(['campus_id' => $campusB->id, 'building_id' => $bldB->id, 'room_no' => '201', 'room_type' => 'CLASSROOM', 'floor_label' => '2nd Floor', 'floor_number' => 2, 'is_active' => true]);

        $divA = OcsDivision::query()->create(['campus_id' => $campusA->id, 'code' => 'DA', 'name' => 'Div A', 'stream' => 'NEET', 'is_active' => true]);
        $divB = OcsDivision::query()->create(['campus_id' => $campusB->id, 'code' => 'DB', 'name' => 'Div B', 'stream' => 'JEE', 'is_active' => true]);

        $fac = Faculty::query()->create([
            'emp_code' => 'E100',
            'faculty_code' => 'F100',
            'name' => 'Shared Teacher',
            'home_campus_id' => $campusA->id,
            'subject' => 'Physics',
            'visibility_mode' => 'GLOBAL',
        ]);
        FacultyCampusAssignment::query()->create(['faculty_id' => $fac->id, 'campus_id' => $campusA->id, 'is_primary' => true]);
        FacultyCampusAssignment::query()->create(['faculty_id' => $fac->id, 'campus_id' => $campusB->id, 'is_primary' => false]);

        $date = '2027-01-05';
        $slotA = OcsSlot::query()->create([
            'ocs_division_id' => $divA->id,
            'schedule_date' => $date,
            'weekday' => 2,
            'campus_id' => $campusA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'faculty_id' => $fac->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $campusA->id,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT,
        ]);
        $taskA = FacultyDprTask::query()->create([
            'ocs_slot_id' => $slotA->id,
            'schedule_date' => $date,
            'faculty_id' => $fac->id,
            'campus_id' => $campusA->id,
            'credit_campus_id' => $campusA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'OCS',
        ]);

        $slotB = OcsSlot::query()->create([
            'ocs_division_id' => $divB->id,
            'schedule_date' => $date,
            'weekday' => 2,
            'campus_id' => $campusB->id,
            'building_id' => $bldB->id,
            'room_id' => $roomB->id,
            'batch_display' => 'JEE-B1',
            'faculty_id' => $fac->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $campusB->id,
            'start_time' => '09:30:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT,
        ]);
        $taskB = FacultyDprTask::query()->create([
            'ocs_slot_id' => $slotB->id,
            'schedule_date' => $date,
            'faculty_id' => $fac->id,
            'campus_id' => $campusB->id,
            'credit_campus_id' => $campusB->id,
            'building_id' => $bldB->id,
            'room_id' => $roomB->id,
            'batch_display' => 'JEE-B1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:30:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'OCS',
        ]);

        $superAdmin = new User([
            'name' => 'Super',
            'email' => 'super.clash@pcp.edu',
            'password' => 'StrongPass#2027',
        ]);
        $superAdmin->role = UserRole::ADMIN_HEAD;
        $superAdmin->is_super_admin = true;
        $superAdmin->visibility_mode = 'GLOBAL';
        $superAdmin->is_active = true;
        $superAdmin->save();

        Sanctum::actingAs($superAdmin);

        $this->getJson("/api/v1/ocs/slots/{$slotB->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $slotB->id)
            ->assertJsonPath('data.batch_display', 'JEE-B1')
            ->assertJsonPath('data.faculty_code', 'F100');

        $this->getJson("/api/v1/dpr-tasks/{$taskB->id}")
            ->assertOk()
            ->assertJsonPath('data.kind', 'ocs')
            ->assertJsonPath('data.ocs_slot.id', $slotB->id)
            ->assertJsonPath('data.task.id', $taskB->id);

        $checkAdmin = $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => $date,
            'faculty_id' => $fac->id,
            'campus_id' => $campusA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'task_type' => 'OFFLINE_CLASS',
            'ignore_ocs_slot_id' => $slotA->id,
            'ignore_dpr_task_id' => $taskA->id,
        ])->assertOk();

        $this->assertSame($slotB->id, $checkAdmin->json('data.faculty_clashes.0.ocs_slot_id'));
        $this->assertSame($taskB->id, $checkAdmin->json('data.faculty_clashes.0.conflicting_task_id'));
        $this->assertSame('F100', $checkAdmin->json('data.faculty_clashes.0.faculty_code'));

        // Wing-scoped user in Wing A must NOT see Wing B's slot/task IDs or fetch Wing B records
        $wingAdminA = new User([
            'name' => 'WingA',
            'email' => 'winga.clash@pcp.edu',
            'password' => 'StrongPass#2027',
        ]);
        $wingAdminA->role = UserRole::ACADEMIC_HEAD;
        $wingAdminA->campus_id = $campusA->id;
        $wingAdminA->visibility_mode = 'WING_SCOPED';
        $wingAdminA->visible_campus_ids = [$campusA->id];
        $wingAdminA->is_active = true;
        $wingAdminA->save();

        Sanctum::actingAs($wingAdminA);

        $this->getJson("/api/v1/ocs/slots/{$slotB->id}")->assertForbidden();
        $this->getJson("/api/v1/dpr-tasks/{$taskB->id}")->assertForbidden();

        $checkWing = $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => $date,
            'faculty_id' => $fac->id,
            'campus_id' => $campusA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'task_type' => 'OFFLINE_CLASS',
            'ignore_ocs_slot_id' => $slotA->id,
            'ignore_dpr_task_id' => $taskA->id,
        ])->assertOk();

        $this->assertSame('OTHER_WING', $checkWing->json('data.faculty_clashes.0.campus_code'));
        $this->assertNull($checkWing->json('data.faculty_clashes.0.ocs_slot_id'));
        $this->assertNull($checkWing->json('data.faculty_clashes.0.conflicting_task_id'));
    }
}
