<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ObjectionStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\OcsDivision;
use App\Models\PunctualityObjection;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WingSlotsLunchAndPrimarySharingTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $parcWingAdmin;

    private User $pircWingAdmin;

    private Campus $parc;

    private Campus $pirc;

    private OcsDivision $parcDiv;

    private OcsDivision $pircDiv;

    private Building $parcBld;

    private Building $pircBld;

    private Room $parcRoom1;

    private Room $parcRoom2;

    private Room $pircRoom1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 10, 0, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        $this->parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircDiv = OcsDivision::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcBld = Building::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircBld = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcRoom1 = Room::query()->firstOrCreate(
            ['building_id' => $this->parcBld->id, 'room_no' => 'PARC-201'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'is_active' => true],
        );
        $this->parcRoom2 = Room::query()->firstOrCreate(
            ['building_id' => $this->parcBld->id, 'room_no' => 'PARC-202'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'is_active' => true],
        );
        $this->pircRoom1 = Room::query()->firstOrCreate(
            ['building_id' => $this->pircBld->id, 'room_no' => 'PIRC-201'],
            ['campus_id' => $this->pirc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'is_active' => true],
        );

        $this->parcWingAdmin = new User([
            'name' => 'PARC Wing Coordinator',
            'email' => 'wing.parc.slots@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->parcWingAdmin->role = UserRole::SCHEDULER;
        $this->parcWingAdmin->campus_id = $this->parc->id;
        $this->parcWingAdmin->visibility_mode = 'WING_SCOPED';
        $this->parcWingAdmin->visible_campus_ids = [$this->parc->id];
        $this->parcWingAdmin->is_active = true;
        $this->parcWingAdmin->permissions = ['ocs_scheduler', 'faculty_dpr', 'profile_directory', 'reports_all_faculty'];
        $this->parcWingAdmin->save();

        $this->pircWingAdmin = new User([
            'name' => 'PIRC Wing Coordinator',
            'email' => 'wing.pirc.slots@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->pircWingAdmin->role = UserRole::SCHEDULER;
        $this->pircWingAdmin->campus_id = $this->pirc->id;
        $this->pircWingAdmin->visibility_mode = 'WING_SCOPED';
        $this->pircWingAdmin->visible_campus_ids = [$this->pirc->id];
        $this->pircWingAdmin->is_active = true;
        $this->pircWingAdmin->permissions = ['ocs_scheduler', 'faculty_dpr', 'profile_directory', 'reports_all_faculty'];
        $this->pircWingAdmin->save();
    }

    public function test_wing_time_slots_and_lunch_are_strictly_per_wing_and_removable(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 12, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->parcWingAdmin);

        $parcSlotRes = $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $this->parc->id,
            'start_time' => '07:30',
            'end_time' => '08:45',
            'label' => 'PARC Early',
        ]);
        $parcSlotRes->assertCreated();
        $parcTimeSlotId = (int) $parcSlotRes->json('data.id');

        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->parc->id,
            'lunch_window_start' => '12:45',
            'lunch_window_end' => '13:30',
        ])->assertOk();

        // Cross-wing write MUST be blocked
        $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $this->pirc->id,
            'start_time' => '09:15',
            'end_time' => '10:30',
        ])->assertStatus(403);

        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->pirc->id,
            'lunch_window_start' => '13:45',
            'lunch_window_end' => '14:30',
        ])->assertStatus(403);

        Sanctum::actingAs($this->pircWingAdmin);

        $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $this->pirc->id,
            'start_time' => '09:15',
            'end_time' => '10:30',
            'label' => 'PIRC Morning',
        ])->assertCreated();

        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->pirc->id,
            'lunch_window_start' => '13:45',
            'lunch_window_end' => '14:30',
        ])->assertOk();

        $pircMatrix = $this->getJson('/api/v1/ocs/matrix?date=2026-12-12&division_id='.$this->pircDiv->id);
        $pircMatrix->assertOk();
        $this->assertContains('09:15-10:30', $pircMatrix->json('data.time_rows'));
        $this->assertNotContains('07:30-08:45', $pircMatrix->json('data.time_rows'));
        $this->assertCount(1, $pircMatrix->json('data.wing_lunch_policies'));
        $this->assertSame('PIRC', $pircMatrix->json('data.wing_lunch_policies.0.campus_code'));
        $this->assertSame('13:45', $pircMatrix->json('data.wing_lunch_policies.0.lunch_window_start'));

        $pircBoot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $bootKeysPirc = array_column($pircBoot->json('data.wing_time_slots'), 'time_key');
        $this->assertContains('09:15-10:30', $bootKeysPirc);
        $this->assertNotContains('07:30-08:45', $bootKeysPirc);

        // PIRC cannot delete PARC's time slot
        $this->deleteJson('/api/v1/ocs/wing-time-slots/'.$parcTimeSlotId)->assertStatus(403);

        // PARC sees only PARC slots & lunch, and can remove its own wing time slot & scheduled OCS slot
        Sanctum::actingAs($this->parcWingAdmin);
        $parcMatrix = $this->getJson('/api/v1/ocs/matrix?date=2026-12-12&division_id='.$this->parcDiv->id);
        $parcMatrix->assertOk();
        $this->assertContains('07:30-08:45', $parcMatrix->json('data.time_rows'));
        $this->assertNotContains('09:15-10:30', $parcMatrix->json('data.time_rows'));
        $this->assertCount(1, $parcMatrix->json('data.wing_lunch_policies'));
        $this->assertSame('PARC', $parcMatrix->json('data.wing_lunch_policies.0.campus_code'));
        $this->assertSame('12:45', $parcMatrix->json('data.wing_lunch_policies.0.lunch_window_start'));

        $this->deleteJson('/api/v1/ocs/wing-time-slots/'.$parcTimeSlotId)->assertOk();
        $this->assertDatabaseMissing('wing_time_slots', ['id' => $parcTimeSlotId]);

        $createdOcs = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom1->id,
            'batch_display' => 'PARC-BATCH-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $ocsSlotId = (int) $createdOcs->json('data.slot.id');

        $this->deleteJson('/api/v1/ocs/slots/'.$ocsSlotId)->assertOk();
        $this->assertDatabaseMissing('ocs_slots', ['id' => $ocsSlotId]);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_newly_created_teacher_starts_wing_scoped_and_only_primary_branch_or_super_admin_can_share(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Omit faculty_visibility_mode: teacher with a home campus must default to WING_SCOPED
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Primary Branch Physics Sir',
            'email' => 'primary.phy@pcp.edu',
            'password' => 'TeacherPass@123',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'create_faculty_code' => 'PBP',
            'faculty_subject' => 'Physics',
        ]);
        $createRes->assertCreated();
        $facultyId = (int) $createRes->json('data.user.faculty.id');

        $fac = Faculty::query()->findOrFail($facultyId);
        $this->assertSame('WING_SCOPED', $fac->visibility_mode);
        $this->assertSame([$this->parc->id], $fac->visibleCampusIds());

        // PIRC cannot see or schedule this unshared teacher in bootstrap, OCS, or DPR
        Sanctum::actingAs($this->pircWingAdmin);
        $pircBoot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $pircFacultyIds = array_column($pircBoot->json('data.faculty'), 'id');
        $this->assertNotContains($facultyId, $pircFacultyIds);
        $this->assertContains($this->pirc->id, array_column($pircBoot->json('data.shareable_campuses'), 'id'));
        $this->assertContains($this->parc->id, array_column($pircBoot->json('data.shareable_campuses'), 'id'));

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom1->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PIRC-NEET-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:20',
        ])->assertStatus(422);

        $this->postJson("/api/v1/faculty/{$facultyId}/dpr-tasks", [
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->pirc->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '11:30',
            'end_time' => '12:15',
            'batch_display' => 'PIRC DC',
        ])->assertStatus(422);

        // Secondary wing cannot assign/share this teacher
        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id, $this->pirc->id],
        ])->assertStatus(403);

        // Primary branch CANNOT escalate to GLOBAL, only share selectively to other branches
        Sanctum::actingAs($this->parcWingAdmin);
        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'GLOBAL',
            'visible_campus_ids' => [],
        ])->assertStatus(403);

        // Even if primary omits itself in payload, backend keeps Primary Branch intact
        $shareRes = $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->pirc->id],
        ]);
        $shareRes->assertOk();
        $visibleIds = $shareRes->json('data.visible_campus_ids');
        $this->assertContains($this->parc->id, $visibleIds);
        $this->assertContains($this->pirc->id, $visibleIds);

        // Now PIRC can see & schedule in a non-overlapping window, still cannot edit teacher's visibility
        Sanctum::actingAs($this->pircWingAdmin);
        $pircBootAfter = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertContains($facultyId, array_column($pircBootAfter->json('data.faculty'), 'id'));

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom1->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PIRC-NEET-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:20',
        ])->assertCreated();

        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->pirc->id],
        ])->assertStatus(403);

        // Super Admin has full access across all wings & can promote to GLOBAL
        Sanctum::actingAs($this->superAdmin);
        $superBoot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertGreaterThanOrEqual(2, count($superBoot->json('data.campuses')));
        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'GLOBAL',
            'visible_campus_ids' => [],
        ])->assertOk()->assertJsonPath('data.visibility_mode', 'GLOBAL');
    }

    public function test_teacher_overlap_and_double_assignment_strictly_blocked_across_ocs_dpr_and_text_set(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'No Overlap Chemistry Sir',
            'email' => 'nooverlap.chem@pcp.edu',
            'password' => 'TeacherPass@123',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'create_faculty_code' => 'NOC',
            'faculty_subject' => 'Chemistry',
        ])->assertCreated();
        $facultyId = (int) $createRes->json('data.user.faculty.id');

        // Primary branch shares with PIRC
        Sanctum::actingAs($this->parcWingAdmin);
        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id, $this->pirc->id],
        ])->assertOk();

        // Schedule NOC at PARC 08:00-09:20
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom1->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PARC-CONF-BATCH',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        // Same-wing double assignment with allow_clash=true MUST be rejected (409)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom2->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PARC-BATCH-2',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:30',
            'end_time' => '09:50',
            'allow_clash' => true,
        ])->assertStatus(409);

        // Text Set apply overlapping NOC MUST fail validation (422)
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-12',
            'ocs_division_id' => $this->parcDiv->id,
            'campus_id' => $this->parc->id,
            'mode' => 'APPEND_OR_UPDATE',
            'dry_run' => false,
            'raw_text' => "08:45-09:45 | {$this->parcDiv->code} | {$this->parcBld->code} | {$this->parcRoom2->room_no} | NOC | OFFLINE_CLASS | PARC-BATCH-3 | 11th | Chemistry | PARC",
        ])->assertStatus(422);

        // Cross-wing double assignment by PIRC with allow_clash=true MUST return 409 AND redact PARC details!
        Sanctum::actingAs($this->pircWingAdmin);
        $crossClashRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom1->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PIRC-BATCH-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:45',
            'end_time' => '10:00',
            'allow_clash' => true,
        ]);
        $crossClashRes->assertStatus(409)
            ->assertJsonPath('data.faculty_clashes.0.cross_campus', true)
            ->assertJsonPath('data.faculty_clashes.0.campus_code', 'OTHER_WING')
            ->assertJsonPath('data.faculty_clashes.0.room_no', null)
            ->assertJsonPath('data.faculty_clashes.0.batch_display', 'Busy in another wing');

        // Direct DPR task creation overlapping with allow_clash=true MUST also be blocked (409)
        $dprRes = $this->postJson("/api/v1/faculty/{$facultyId}/dpr-tasks", [
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->pirc->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '08:30',
            'end_time' => '09:30',
            'batch_display' => 'PIRC DC',
            'allow_clash' => true,
        ]);
        $dprRes->assertStatus(409)
            ->assertJsonPath('data.faculty_clashes.0.campus_code', 'OTHER_WING');

        // Super Admin checking check-clash sees real PARC details unredacted
        Sanctum::actingAs($this->superAdmin);
        $superCheck = $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => '2026-12-12',
            'faculty_id' => $facultyId,
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom1->id,
            'start_time' => '08:45',
            'end_time' => '10:00',
            'task_type' => 'OFFLINE_CLASS',
        ]);
        $superCheck->assertOk()
            ->assertJsonPath('data.faculty_clashes.0.campus_code', 'PARC');
    }

    public function test_deleting_added_ocs_slot_and_manual_dpr_task_with_teacher_or_objection_works_without_server_error(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 12, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->superAdmin);

        $createFac = $this->postJson('/api/v1/admin/users', [
            'name' => 'Deletable Slot Teacher',
            'email' => 'deletable.teacher@pcp.edu',
            'password' => 'TeacherPass@123',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'create_faculty_code' => 'DST',
            'faculty_subject' => 'Biology',
        ])->assertCreated();
        $facultyId = (int) $createFac->json('data.user.faculty.id');

        Sanctum::actingAs($this->parcWingAdmin);

        // 1. Add a faculty-assigned OCS slot, then delete it (was throwing 500 via $linkedTask->objection())
        $ocs1 = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom1->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PARC-DEL-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $slot1Id = (int) $ocs1->json('data.slot.id');

        $this->deleteJson("/api/v1/ocs/slots/{$slot1Id}")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('ocs_slots', ['id' => $slot1Id]);

        // 2. Add a manual DPR task for that teacher, then delete it (was throwing 500 via $task->objection())
        $dprRes = $this->postJson("/api/v1/faculty/{$facultyId}/dpr-tasks", [
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'batch_display' => 'PARC DC',
        ])->assertCreated();
        $dprTaskId = (int) $dprRes->json('data.id');

        $this->deleteJson("/api/v1/dpr-tasks/{$dprTaskId}")
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('faculty_dpr_tasks', ['id' => $dprTaskId]);

        // 3. When a PunctualityObjection IS linked to an OCS slot's DPR task, deletion must return clean 422 (never 500)
        $ocs2 = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom2->id,
            'faculty_id' => $facultyId,
            'batch_display' => 'PARC-OBJ-1',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:30',
            'end_time' => '12:45',
        ])->assertCreated();
        $slot2Id = (int) $ocs2->json('data.slot.id');
        $linkedDprId = (int) $ocs2->json('data.dpr_task.id');

        $obj = PunctualityObjection::query()->create([
            'dpr_task_id' => $linkedDprId,
            'faculty_id' => $facultyId,
            'task_date' => '2026-12-12',
            'week_start_date' => '2026-12-07',
            'resolution_type' => 'SCHEDULE_ERROR',
            'reason_text' => 'Verify delete protection with objection.',
            'status' => ObjectionStatus::PENDING_AH,
            'auto_accept_deadline' => now('Asia/Kolkata')->addDays(2),
        ]);

        $this->deleteJson("/api/v1/ocs/slots/{$slot2Id}")->assertStatus(422);
        $this->assertDatabaseHas('ocs_slots', ['id' => $slot2Id]);

        $dprWithObj = $this->postJson("/api/v1/faculty/{$facultyId}/dpr-tasks", [
            'schedule_date' => '2026-12-12',
            'campus_id' => $this->parc->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '14:30',
            'end_time' => '15:15',
            'batch_display' => 'PARC OBJ DC',
        ])->assertCreated();
        $dprWithObjId = (int) $dprWithObj->json('data.id');
        PunctualityObjection::query()->create([
            'dpr_task_id' => $dprWithObjId,
            'faculty_id' => $facultyId,
            'task_date' => '2026-12-12',
            'week_start_date' => '2026-12-07',
            'resolution_type' => 'SCHEDULE_ERROR',
            'reason_text' => 'Verify manual DPR delete protection with objection.',
            'status' => ObjectionStatus::PENDING_AH,
            'auto_accept_deadline' => now('Asia/Kolkata')->addDays(2),
        ]);
        $this->deleteJson("/api/v1/dpr-tasks/{$dprWithObjId}")->assertStatus(422);
        unset($obj);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }
}
