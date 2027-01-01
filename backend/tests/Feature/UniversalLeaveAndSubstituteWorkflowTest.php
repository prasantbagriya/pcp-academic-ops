<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\StaffCoverageOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class UniversalLeaveAndSubstituteWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Campus $wingA;

    private Campus $wingB;

    private Building $bldA;

    private Building $bldB;

    private Room $roomA;

    private Room $roomA2;

    private Room $roomB;

    private OcsDivision $divA;

    private User $superAdmin;

    private User $schedulerA;

    private User $schedulerB;

    private User $biUser;

    private User $fiUserA;

    private User $fiUserB;

    private User $teacherUserA;

    private User $teacherUserSub;

    private Faculty $facultyA;

    private Faculty $facultySub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wingA = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PARC Wing',
            'short_name' => 'PARC',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->wingB = Campus::query()->create([
            'code' => 'PALC',
            'name' => 'PALC Wing',
            'short_name' => 'PALC',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->bldA = Building::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'stream' => 'ALL',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->bldB = Building::query()->create([
            'campus_id' => $this->wingB->id,
            'code' => 'B2',
            'name' => 'Block 2',
            'stream' => 'ALL',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->roomA = Room::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_no' => '101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->roomA2 = Room::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_no' => '102',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->roomB = Room::query()->create([
            'campus_id' => $this->wingB->id,
            'building_id' => $this->bldB->id,
            'room_no' => '201',
            'room_type' => 'CLASSROOM',
            'floor_number' => 2,
            'floor_label' => '2nd Floor',
            'is_active' => true,
        ]);

        $this->divA = OcsDivision::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'PARC_NEET',
            'name' => 'PARC NEET',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super_leave@test.local',
            'password' => 'secret123',
        ]);
        $this->superAdmin->forceFill([
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ])->save();

        $this->schedulerA = User::query()->create([
            'name' => 'Scheduler A',
            'email' => 'sched_a@test.local',
            'password' => 'secret123',
        ]);
        $this->schedulerA->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->wingA->id,
            'is_active' => true,
            'permissions' => ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty'],
        ])->save();

        $this->schedulerB = User::query()->create([
            'name' => 'Scheduler B',
            'email' => 'sched_b@test.local',
            'password' => 'secret123',
        ]);
        $this->schedulerB->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->wingB->id,
            'is_active' => true,
            'permissions' => ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty'],
        ])->save();

        $this->biUser = User::query()->create([
            'name' => 'Building Incharge A',
            'email' => 'bi_a@test.local',
            'password' => 'secret123',
        ]);
        $this->biUser->forceFill([
            'role' => UserRole::BUILDING_INCHARGE,
            'campus_id' => $this->wingA->id,
            'assigned_building_id' => $this->bldA->id,
            'is_active' => true,
            'permissions' => ['building_incharge', 'floor_manager'],
        ])->save();
        $this->biUser->assignedBuildings()->sync([$this->bldA->id]);

        $this->fiUserA = User::query()->create([
            'name' => 'Floor Incharge A',
            'email' => 'fi_a@test.local',
            'password' => 'secret123',
        ]);
        $this->fiUserA->forceFill([
            'role' => UserRole::FLOOR_INCHARGE,
            'campus_id' => $this->wingA->id,
            'assigned_building_id' => $this->bldA->id,
            'assigned_floor' => '1st Floor',
            'is_active' => true,
            'permissions' => ['floor_manager'],
        ])->save();

        $this->fiUserB = User::query()->create([
            'name' => 'Floor Incharge B',
            'email' => 'fi_b@test.local',
            'password' => 'secret123',
        ]);
        $this->fiUserB->forceFill([
            'role' => UserRole::FLOOR_INCHARGE,
            'campus_id' => $this->wingA->id,
            'assigned_building_id' => $this->bldA->id,
            'assigned_floor' => '2nd Floor',
            'is_active' => true,
            'permissions' => ['floor_manager'],
        ])->save();

        $this->teacherUserA = User::query()->create([
            'name' => 'Teacher Absent',
            'email' => 'teacher_a@test.local',
            'password' => 'secret123',
        ]);
        $this->teacherUserA->forceFill([
            'role' => UserRole::TEACHER,
            'campus_id' => $this->wingA->id,
            'is_active' => true,
            'permissions' => ['teacher_portal', 'reports_self'],
        ])->save();

        $this->teacherUserSub = User::query()->create([
            'name' => 'Teacher Substitute',
            'email' => 'teacher_sub@test.local',
            'password' => 'secret123',
        ]);
        $this->teacherUserSub->forceFill([
            'role' => UserRole::TEACHER,
            'campus_id' => $this->wingA->id,
            'is_active' => true,
            'permissions' => ['teacher_portal', 'reports_self'],
        ])->save();

        $this->facultyA = Faculty::query()->create([
            'user_id' => $this->teacherUserA->id,
            'faculty_code' => 'T01',
            'name' => 'Teacher Absent',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
            'subject' => 'Physics',
            'monitoring_enabled' => true,
        ]);

        $this->facultySub = Faculty::query()->create([
            'user_id' => $this->teacherUserSub->id,
            'faculty_code' => 'T02',
            'name' => 'Teacher Substitute',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
            'subject' => 'Physics',
            'monitoring_enabled' => true,
        ]);

        OperationalPolicy::current()->update([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => true,
        ]);
    }

    public function test_teacher_partial_leave_date_range_ocs_sub_clash_teacher_portal_eod_and_reports(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Kolkata'));
        try {
        $today = now('Asia/Kolkata')->toDateString();
        $tomorrow = now('Asia/Kolkata')->addDay()->toDateString();

        Sanctum::actingAs($this->superAdmin);

        // 1. Schedule morning (09:00-10:30) and afternoon (14:00-15:30) slots for T01 today,
        // plus an existing slot (09:30-10:00) for T02 in Room 102 to test substitute clash detection.
        $morningSlot = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertCreated();
        $morningSlotId = (int) $morningSlot->json('data.slot.id');

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A2',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '14:00',
            'end_time' => '15:30',
        ])->assertCreated();

        $subConflictSlot = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'faculty_id' => $this->facultySub->id,
            'batch_display' => 'NEET-B1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:30',
            'end_time' => '10:00',
        ])->assertCreated();
        $subConflictSlotId = (int) $subConflictSlot->json('data.slot.id');

        // 2. Mark T01 on 1st-half leave across today -> tomorrow
        $lvRes = $this->postJson('/api/v1/governance/leaves', [
            'faculty_id' => $this->facultyA->id,
            'from_date' => $today,
            'to_date' => $tomorrow,
            'leave_type' => 'HALF_CL',
            'leave_scope' => 'HALF_FIRST',
            'reason' => 'Morning doctor visit',
        ])->assertCreated();

        $this->assertCount(2, $lvRes->json('data.leaves'));
        // Only the morning 09:00-10:30 slot overlaps 1st Half (till 13:00); afternoon 14:00-15:30 stays on schedule.
        $this->assertCount(1, $lvRes->json('data.affected_slots'));
        $this->assertSame($morningSlotId, $lvRes->json('data.affected_slots.0.id'));

        // 3. OCS matrix shows uncovered_teacher_slots in leave_alerts and flags ONLY the morning slot
        $matrix = $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")->assertOk();
        $this->assertSame(1, count($matrix->json('data.leave_alerts.uncovered_teacher_slots')));
        $slotRows = collect($matrix->json('data.slots'));
        $this->assertSame('NEEDS_SUBSTITUTE', $slotRows->firstWhere('id', $morningSlotId)['coverage_status']);
        $this->assertSame('ON_SCHEDULE', $slotRows->firstWhere('batch_display', 'NEET-A2')['coverage_status']);

        // 4. Attempting to assign a NEW morning class (10:30-12:00) to absent T01 is blocked with FACULTY_ON_LEAVE
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A3',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:30',
            'end_time' => '12:00',
        ])->assertStatus(422)->assertJsonPath('code', 'FACULTY_ON_LEAVE');

        // 5. Assigning T02 as substitute while T02 has overlapping 09:30-10:00 class triggers 409 SUBSTITUTE_CLASH
        $this->postJson("/api/v1/ocs/slots/{$morningSlotId}/assign-substitute", [
            'substitute_faculty_id' => $this->facultySub->id,
            'allow_clash' => false,
        ])->assertStatus(409)->assertJsonPath('code', 'SUBSTITUTE_CLASH');

        // Clear T02's conflicting slot and assign T02 cleanly as substitute
        $this->deleteJson("/api/v1/ocs/slots/{$subConflictSlotId}")->assertOk();
        $this->postJson("/api/v1/ocs/slots/{$morningSlotId}/assign-substitute", [
            'substitute_faculty_id' => $this->facultySub->id,
            'allow_clash' => false,
        ])->assertOk()->assertJsonPath('data.slot.substitute_faculty_id', $this->facultySub->id);

        // Double-booking substitute T02 into another overlapping 09:30-10:00 slot in Room 102 is blocked as clash!
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'faculty_id' => $this->facultySub->id,
            'batch_display' => 'NEET-B2',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:30',
            'end_time' => '10:00',
            'allow_clash' => false,
        ])->assertStatus(409);

        // Publish schedule so substitute teacher sees covered duty on /teacher/schedule
        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
        ])->assertOk();

        // 6. Substitute Teacher T02 sees covered duty on /teacher/schedule and can submit EOD
        Sanctum::actingAs($this->teacherUserSub);
        $subSched = $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $coveredTask = collect($subSched->json('data.tasks'))->firstWhere('ocs_slot_id', $morningSlotId);
        $this->assertNotNull($coveredTask);
        $this->assertTrue((bool) $coveredTask['is_substitute_duty']);
        $this->assertSame('T01', $coveredTask['covering_for_code']);

        $this->postJson("/api/v1/teacher/dpr-tasks/{$coveredTask['id']}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Laws of Motion (Covered)',
            'lecture_no' => '3',
        ])->assertOk()->assertJsonPath('success', true);

        // 7. Mark T01 full-day leave tomorrow with zero tasks -> Report marks ON_LEAVE (not LOW_DUTY),
        // staff_leave_ledger lists T01 as COVERED today, and Teacher Daily/Weekly PDF generates cleanly.
        Sanctum::actingAs($this->superAdmin);
        FacultyLeave::query()
            ->where('faculty_id', $this->facultyA->id)
            ->whereDate('leave_date', $tomorrow)
            ->update(['leave_scope' => 'FULL_DAY']);

        $reportTomorrow = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$tomorrow}&date_to={$tomorrow}")->assertOk();
        $rowTomorrow = collect($reportTomorrow->json('data.tables.all_faculty_summary'))->firstWhere('faculty_id', $this->facultyA->id);
        $this->assertNotNull($rowTomorrow);
        $this->assertSame('ON_LEAVE', $rowTomorrow['compliance_status']);
        $this->assertSame(0.0, (float) $rowTomorrow['norm_hours']);

        $reportToday = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$today}&date_to={$today}")->assertOk();
        $ledgerToday = collect($reportToday->json('data.tables.staff_leave_ledger'))->firstWhere('person_code', 'T01');
        $this->assertNotNull($ledgerToday);
        $this->assertSame('COVERED', $ledgerToday['coverage_status']);
        $this->assertStringContainsString('T02', (string) $ledgerToday['replacement_summary']);

        $this->get("/api/v1/faculty/{$this->facultyA->id}/report-pdf?date={$today}&layout=timetable_daily")->assertOk();
        $this->get("/api/v1/faculty/{$this->facultyA->id}/report-pdf?date={$today}&layout=timetable_weekly")->assertOk();
        $this->get("/api/v1/reports/export-csv?report_type=staff_leaves&scope=ALL&date_from={$today}&date_to={$tomorrow}")->assertOk();
        $this->get("/api/v1/reports/master-pdf?scope=ALL&date_from={$today}&date_to={$today}")->assertOk();
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_self_leave_approval_scheduler_wing_delegation_and_floor_accountability(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        // 1. Scheduler A submits self-leave request (PENDING)
        Sanctum::actingAs($this->schedulerA);
        $myRes = $this->postJson('/api/v1/my-leaves', [
            'from_date' => $today,
            'to_date' => $today,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'reason' => 'Family function',
        ])->assertCreated();
        $schedLeaveId = (int) $myRes->json('data.leaves.0.id');
        $this->assertSame('PENDING', $myRes->json('data.leaves.0.status'));

        // Scheduler B (normally Wing B) gets 403 before delegation
        Sanctum::actingAs($this->schedulerB);
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")->assertForbidden();

        // 2. Super Admin approves Scheduler A's leave and delegates Wing A to Scheduler B
        Sanctum::actingAs($this->superAdmin);
        $this->putJson("/api/v1/governance/leaves/{$schedLeaveId}/status", [
            'status' => 'APPROVED',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $leavesOverview = $this->getJson("/api/v1/governance/leaves?date={$today}")->assertOk();
        $this->assertCount(1, $leavesOverview->json('data.uncovered_staff_leaves'));

        $covRes = $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => $today,
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->wingA->id,
            'original_user_id' => $this->schedulerA->id,
            'replacement_user_id' => $this->schedulerB->id,
            'reason' => 'Covering PARC while Scheduler A is on CL',
        ])->assertCreated();
        $overrideId = (int) $covRes->json('data.id');

        // 3. Scheduler B now sees Wing A in bootstrap and can open Wing A's OCS matrix cleanly
        Sanctum::actingAs($this->schedulerB);
        $bootB = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $campusCodes = collect($bootB->json('data.campuses'))->pluck('code')->all();
        $this->assertContains('PARC', $campusCodes);

        $matrixDelegated = $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")->assertOk();
        $this->assertContains($this->wingA->id, $matrixDelegated->json('data.leave_alerts.covering_campus_ids'));

        // Deactivating delegation revokes Wing A access again
        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/governance/staff-coverage/{$overrideId}/deactivate")->assertOk();
        $this->assertFalse((bool) StaffCoverageOverride::query()->findOrFail($overrideId)->is_active);

        Sanctum::actingAs($this->schedulerB);
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")->assertForbidden();

        // 4. Floor Incharge leave + elapsed slot should NOT create a false floor default, and BI assigns Floor B
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-FL',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '07:00:00',
            'end_time' => '08:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/governance/leaves', [
            'user_id' => $this->fiUserA->id,
            'leave_date' => $today,
            'leave_type' => 'SL',
            'reason' => 'Sick leave',
        ])->assertCreated()->assertJsonPath('data.requires_floor_replacement', true);

        Sanctum::actingAs($this->biUser);
        $this->postJson('/api/v1/governance/floor-coverage', [
            'coverage_date' => $today,
            'building_id' => $this->bldA->id,
            'floor_label' => '1st Floor',
            'original_floor_user_id' => $this->fiUserA->id,
            'replacement_floor_user_id' => $this->fiUserB->id,
        ])->assertCreated();

        $floorRpt = $this->getJson("/api/v1/floor/weekly-report?date={$today}&floor_user_id={$this->fiUserA->id}")->assertOk();
        $this->assertSame(1, $floorRpt->json('data.kpis.approved_leave_days'));
        $this->assertSame(0, $floorRpt->json('data.kpis.not_submitted_count'));
        $dayRow = collect($floorRpt->json('data.daily_rows'))->firstWhere('date', $today);
        $this->assertNotNull($dayRow);
        $this->assertTrue((bool) $dayRow['on_leave']);
        $this->assertSame('Floor Incharge B', $dayRow['covered_by_name']);
    }

    public function test_floor_leave_auto_flags_bi_and_bi_handles_coverage_from_floor_desk(): void
    {
        $targetDate = '2026-12-16';

        // 1. Floor Incharge submits custom-window leave request via /my-leaves
        Sanctum::actingAs($this->fiUserA);
        $leaveId = (int) $this->postJson('/api/v1/my-leaves', [
            'from_date' => $targetDate,
            'to_date' => $targetDate,
            'leave_type' => 'CL',
            'leave_scope' => 'CUSTOM_WINDOW',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'reason' => 'Personal emergency on 1st Floor',
        ])->assertCreated()
            ->assertJsonPath('data.leaves.0.status', 'PENDING')
            ->json('data.leaves.0.id');

        // 2. Building Incharge sees pending Floor Incharge leave directly in /governance/floor-coverage
        Sanctum::actingAs($this->biUser);
        $this->getJson("/api/v1/governance/floor-coverage?date={$targetDate}")
            ->assertOk()
            ->assertJsonCount(1, 'data.pending_floor_leaves')
            ->assertJsonPath('data.pending_floor_leaves.0.id', $leaveId);

        // 3. Building Incharge approves leave -> now shows up as uncovered requiring replacement
        $this->putJson("/api/v1/governance/leaves/{$leaveId}/status", [
            'status' => 'APPROVED',
        ])->assertOk();

        $this->getJson("/api/v1/governance/floor-coverage?date={$targetDate}")
            ->assertOk()
            ->assertJsonCount(0, 'data.pending_floor_leaves')
            ->assertJsonCount(1, 'data.uncovered_floor_leaves')
            ->assertJsonPath('data.uncovered_floor_leaves.0.floor_user_id', $this->fiUserA->id);

        // 4. Automatic scheduled command flags BI with UNCOVERED_FLOOR fault (idempotent: no duplicates!)
        $this->artisan('floor:flag-uncovered-leaves', ['--date' => $targetDate])->assertExitCode(0);
        $this->artisan('floor:flag-uncovered-leaves', ['--date' => $targetDate])->assertExitCode(0);

        $this->assertSame(
            1,
            \App\Models\FloorInchargeWarning::query()
                ->where('floor_user_id', $this->biUser->id)
                ->where('category', 'UNCOVERED_FLOOR')
                ->count(),
        );

        // 5. Building Incharge Accountability Report surfaces uncovered_floor_faults_count = 1
        Sanctum::actingAs($this->superAdmin);
        $rpt = $this->getJson("/api/v1/floor/weekly-report?date={$targetDate}")->assertOk();
        $biRow = collect($rpt->json('data.building_incharges_comparison'))
            ->firstWhere('incharge.id', $this->biUser->id);
        $this->assertNotNull($biRow);
        $this->assertSame(1, $biRow['uncovered_floor_faults_count']);

        // 6. Building Incharge assigns Floor B replacement -> uncovered_floor_leaves becomes empty
        Sanctum::actingAs($this->biUser);
        $this->postJson('/api/v1/governance/floor-coverage', [
            'coverage_date' => $targetDate,
            'building_id' => $this->bldA->id,
            'floor_label' => '1st Floor',
            'original_floor_user_id' => $this->fiUserA->id,
            'replacement_floor_user_id' => $this->fiUserB->id,
        ])->assertCreated();

        $this->getJson("/api/v1/governance/floor-coverage?date={$targetDate}")
            ->assertOk()
            ->assertJsonCount(0, 'data.uncovered_floor_leaves')
            ->assertJsonCount(1, 'data.overrides');
    }

    public function test_floor_coverage_and_manual_flag_enforce_wing_and_building_isolation(): void
    {
        $targetDate = '2026-12-23';

        // Floor Incharge assigned to Wing B building with null user.campus_id (tests null-campus fallback)
        $fiWingBNullCampus = User::query()->create([
            'name' => 'Floor Incharge Wing B NullCampus',
            'email' => 'fi_b_null@test.local',
            'password' => 'secret123',
        ]);
        $fiWingBNullCampus->forceFill([
            'role' => UserRole::FLOOR_INCHARGE,
            'campus_id' => null,
            'assigned_building_id' => $this->bldB->id,
            'assigned_floor' => '2nd Floor',
            'is_active' => true,
            'permissions' => ['floor_manager'],
        ])->save();

        // Building Incharge B in Wing B (Block 2)
        $biUserB = User::query()->create([
            'name' => 'Building Incharge B',
            'email' => 'bi_b@test.local',
            'password' => 'secret123',
        ]);
        $biUserB->forceFill([
            'role' => UserRole::BUILDING_INCHARGE,
            'campus_id' => $this->wingB->id,
            'assigned_building_id' => $this->bldB->id,
            'is_active' => true,
            'permissions' => ['building_incharge', 'floor_manager'],
        ])->save();
        $biUserB->assignedBuildings()->sync([$this->bldB->id]);

        // Approved leaves for FI A (Block 1 / Wing A) and FI B-Null (Block 2 / Wing B)
        FacultyLeave::query()->create([
            'user_id' => $this->fiUserA->id,
            'leave_date' => $targetDate,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'role_snapshot' => UserRole::FLOOR_INCHARGE->value,
            'status' => 'APPROVED',
            'reason' => 'Block 1 leave',
            'requested_by_user_id' => $this->fiUserA->id,
            'approved_by_user_id' => $this->superAdmin->id,
        ]);
        FacultyLeave::query()->create([
            'user_id' => $fiWingBNullCampus->id,
            'leave_date' => $targetDate,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'role_snapshot' => UserRole::FLOOR_INCHARGE->value,
            'status' => 'APPROVED',
            'reason' => 'Block 2 leave',
            'requested_by_user_id' => $fiWingBNullCampus->id,
            'approved_by_user_id' => $this->superAdmin->id,
        ]);

        // BI A cannot assign cross-wing replacement even when user.campus_id is null
        Sanctum::actingAs($this->biUser);
        $this->postJson('/api/v1/governance/floor-coverage', [
            'coverage_date' => $targetDate,
            'building_id' => $this->bldA->id,
            'floor_label' => '1st Floor',
            'original_floor_user_id' => $this->fiUserA->id,
            'replacement_floor_user_id' => $fiWingBNullCampus->id,
        ])->assertForbidden();

        // BI A manually triggering uncovered-floor flagging must ONLY flag Block 1 (not BI B in Wing B)
        $this->postJson('/api/v1/governance/floor-coverage/flag-uncovered', [
            'date' => $targetDate,
        ])->assertOk();

        $this->assertSame(
            1,
            \App\Models\FloorInchargeWarning::query()
                ->where('floor_user_id', $this->biUser->id)
                ->where('category', 'UNCOVERED_FLOOR')
                ->count(),
        );
        $this->assertSame(
            0,
            \App\Models\FloorInchargeWarning::query()
                ->where('floor_user_id', $biUserB->id)
                ->where('category', 'UNCOVERED_FLOOR')
                ->count(),
        );
    }
}
