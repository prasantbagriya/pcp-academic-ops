<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\PenaltyRule;
use App\Models\Room;
use App\Models\TeacherNotice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class LunchBreakDspPenaltyAndLeaveTest extends TestCase
{
    use RefreshDatabase;

    private Campus $wingA;

    private Campus $wingB;

    private Building $bldA;

    private Building $bldB;

    private Room $roomA;

    private Room $roomB;

    private OcsDivision $divA;

    private User $superAdmin;

    private User $wingAdminA;

    private User $biUser;

    private User $fiUserA;

    private User $fiUserB;

    private User $teacherUser;

    private Faculty $facultyA;

    private Faculty $facultyB;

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
            'email' => 'super@test.local',
            'password' => 'secret123',
        ]);
        $this->superAdmin->forceFill([
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ])->save();

        $this->wingAdminA = User::query()->create([
            'name' => 'Wing Admin A',
            'email' => 'winga@test.local',
            'password' => 'secret123',
        ]);
        $this->wingAdminA->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->wingA->id,
            'is_super_admin' => false,
            'is_active' => true,
            'permissions' => ['ocs_scheduler', 'reports_all_faculty'],
        ])->save();

        $this->biUser = User::query()->create([
            'name' => 'Building Incharge',
            'email' => 'bi@test.local',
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
            'email' => 'fia@test.local',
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
            'email' => 'fib@test.local',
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

        $this->teacherUser = User::query()->create([
            'name' => 'Teacher One',
            'email' => 't1@test.local',
            'password' => 'secret123',
            'date_of_birth' => now('Asia/Kolkata')->toDateString(),
        ]);
        $this->teacherUser->forceFill([
            'role' => UserRole::TEACHER,
            'campus_id' => $this->wingA->id,
            'is_active' => true,
            'permissions' => ['teacher_portal', 'reports_self'],
        ])->save();

        $this->facultyA = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'faculty_code' => 'T01',
            'name' => 'Teacher One',
            'home_campus_id' => $this->wingA->id,
            'subject' => 'Physics',
            'monitoring_enabled' => true,
            'date_of_birth' => now('Asia/Kolkata')->toDateString(),
        ]);

        $this->facultyB = Faculty::query()->create([
            'faculty_code' => 'T02',
            'name' => 'Teacher Two',
            'home_campus_id' => $this->wingB->id,
            'subject' => 'Chemistry',
            'monitoring_enabled' => true,
            'date_of_birth' => now('Asia/Kolkata')->toDateString(),
        ]);

        OperationalPolicy::current()->update([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => true,
            'penalty_points_per_half_cl' => 9,
            'penalty_cycle_day' => 10,
            'daily_publish_time' => '18:00',
        ]);
    }

    public function test_lunch_toggle_explicit_slot_and_actual_received_minutes(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        // Turn OFF automatic lunch banner for PARC wing
        Sanctum::actingAs($this->superAdmin);
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->wingA->id,
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => false,
        ])->assertOk()->assertJsonPath('data.effective_lunch_break_enabled', false);

        // OCS matrix omits disabled wing banner from lunch_breaks
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")
            ->assertOk()
            ->assertJsonPath('data.wing_lunch_policies.0.lunch_break_enabled', false)
            ->assertJsonCount(0, 'data.lunch_breaks');

        // Create pre-lunch and post-lunch tasks with actual floor monitoring logs
        $preTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:30:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $preTask->id,
            'logged_by_user_id' => $this->fiUserA->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '11:30:00',
            'actual_out_time' => '13:05:00',
            'credit_faculty_id' => $this->facultyA->id,
            'credit_minutes' => 95,
        ]);

        $postTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '13:40:00',
            'end_time' => '15:00:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $postTask->id,
            'logged_by_user_id' => $this->fiUserA->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '13:30:00',
            'actual_out_time' => '15:00:00',
            'credit_faculty_id' => $this->facultyA->id,
            'credit_minutes' => 90,
        ]);

        // Without explicit LUNCH_BREAK slot, wing banner OFF disables tracking
        Sanctum::actingAs($this->teacherUser);
        $this->getJson("/api/v1/teacher/schedule?date={$today}")
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.mode', 'DISABLED');

        // Assign an explicit LUNCH_BREAK slot: ALWAYS active even when wing banner is OFF
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'LUNCH BREAK',
            'task_type' => 'LUNCH_BREAK',
            'start_time' => '13:00:00',
            'end_time' => '13:40:00',
            'duration_minutes' => 40,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $this->getJson("/api/v1/teacher/schedule?date={$today}")
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.mode', 'SLOT')
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.scheduled_minutes', 40)
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.actual_received_minutes', 25)
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.shortfall_minutes', 15)
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.is_estimated', false)
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.status', 'SHORT_LUNCH');
    }

    public function test_faculty_leave_hard_blocks_ocs_assignment(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/v1/governance/leaves', [
            'faculty_id' => $this->facultyA->id,
            'leave_date' => $today,
            'leave_type' => 'CL',
            'reason' => 'Medical leave',
        ])->assertCreated();

        // Clash check flags on_leave
        $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => $today,
            'faculty_id' => $this->facultyA->id,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'start_time' => '09:00',
            'end_time' => '10:30',
            'task_type' => 'OFFLINE_CLASS',
        ])->assertOk()->assertJsonPath('data.on_leave', true);

        // Creating class slot hard-blocks with 422
        $this->postJson('/api/v1/ocs/slots', [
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
        ])->assertStatus(422)->assertJsonPath('code', 'FACULTY_ON_LEAVE');
    }

    public function test_dsp_target_auto_shifts_on_leave_and_saves_eod_progress(): void
    {
        $monday = now('Asia/Kolkata')->startOfWeek(Carbon::MONDAY);
        $tuesday = $monday->copy()->addDay();
        $today = $tuesday->toDateString();
        Carbon::setTestNow($tuesday->copy()->setTime(15, 0));

        try {
            Sanctum::actingAs($this->superAdmin);
            $this->postJson('/api/v1/governance/dsp', [
                'campus_id' => $this->wingA->id,
                'batch_display' => 'NEET-A1',
                'subject' => 'Physics',
                'title' => 'Mechanics DSP',
                'start_date' => $monday->toDateString(),
                'raw_text' => "1 | Kinematics | 1D Motion | 1\n2 | Projectile | 2D Motion | 1\n3 | Newton Laws | FBD | 1",
            ])->assertCreated();

            $task = FacultyDprTask::query()->create([
                'schedule_date' => $today,
                'campus_id' => $this->wingA->id,
                'credit_campus_id' => $this->wingA->id,
                'building_id' => $this->bldA->id,
                'room_id' => $this->roomA->id,
                'faculty_id' => $this->facultyA->id,
                'batch_display' => 'NEET-A1',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '09:00:00',
                'end_time' => '10:30:00',
                'duration_minutes' => 90,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);

            // Tuesday without leave -> targets Lecture 2
            Sanctum::actingAs($this->teacherUser);
            $this->getJson("/api/v1/teacher/schedule?date={$today}")
                ->assertOk()
                ->assertJsonPath('data.tasks.0.dsp_progress.target_lecture_no', 2);

            // Add 1 approved leave day on Monday -> Tuesday auto-shifts back to Lecture 1!
            FacultyLeave::query()->create([
                'faculty_id' => $this->facultyA->id,
                'user_id' => $this->teacherUser->id,
                'leave_date' => $monday->toDateString(),
                'leave_type' => 'CL',
                'status' => 'APPROVED',
                'source' => 'MANUAL',
            ]);

            $this->getJson("/api/v1/teacher/schedule?date={$today}")
                ->assertOk()
                ->assertJsonPath('data.tasks.0.dsp_progress.target_lecture_no', 1)
                ->assertJsonPath('data.tasks.0.dsp_progress.leaves_shifted_days', 1);

            // Teacher submits EOD with lecture_no = L1 -> saves DSP columns cleanly
            $this->postJson("/api/v1/teacher/dpr-tasks/{$task->id}/eod", [
                'eod_status' => 'COMPLETED',
                'topic_name' => 'Kinematics 1D',
                'lecture_no' => 'L1',
            ])->assertOk()
                ->assertJsonPath('data.dsp_target_lecture_no', 1)
                ->assertJsonPath('data.dsp_completed_lecture_no', 1)
                ->assertJsonPath('data.dsp_progress_status', 'ON_TRACK');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_penalty_ledger_rbac_carry_forward_and_auto_late_reversal(): void
    {
        PenaltyRule::ensureDefaults();
        $month = now('Asia/Kolkata')->format('Y-m');
        $nextMonth = now('Asia/Kolkata')->copy()->addMonth()->format('Y-m');
        $entryDate = "{$month}-05";

        // Wing Admin cannot manage penalties
        Sanctum::actingAs($this->wingAdminA);
        $this->getJson("/api/v1/governance/penalties?billing_month={$month}")->assertForbidden();

        // Super Admin records 17 pts -> 0.5 CL deducted + 8 pts carry-forward + CC: Accounts notice
        Sanctum::actingAs($this->superAdmin);
        $ruleLate20 = PenaltyRule::query()->where('code', 'LATE_20M')->firstOrFail(); // 5 pts
        $ruleUniform = PenaltyRule::query()->where('code', 'UNIFORM_MISSING')->firstOrFail(); // 1 pt (PDF policy)

        $this->postJson('/api/v1/governance/penalties', [
            'faculty_id' => $this->facultyA->id,
            'penalty_rule_id' => $ruleLate20->id,
            'quantity' => 3, // 15 pts
            'entry_date' => $entryDate,
            'reason' => 'Repeated late arrivals',
        ])->assertCreated();

        $this->postJson('/api/v1/governance/penalties', [
            'faculty_id' => $this->facultyA->id,
            'penalty_rule_id' => $ruleUniform->id,
            'quantity' => 2, // +2 pts (2 × 1 pt) = 17 pts total
            'entry_date' => $entryDate,
            'reason' => 'Missing uniform',
        ])->assertCreated();

        $this->postJson('/api/v1/governance/penalties/monthly-generate', [
            'billing_month' => $month,
            'dispatch_notices' => true,
        ])->assertOk()
            ->assertJsonPath('data.0.gross_points', 17)
            ->assertJsonPath('data.0.half_cl_units', 1)
            ->assertJsonPath('data.0.cl_deducted', 0.5)
            ->assertJsonPath('data.0.closing_carry_forward_points', 8);

        $notice = TeacherNotice::query()
            ->where('faculty_id', $this->facultyA->id)
            ->where('category', 'CL_DEDUCTION_NOTICE')
            ->first();
        $this->assertNotNull($notice);
        $this->assertStringContainsString('CC: Accounts', $notice->message);

        // Next month carries forward 8 pts automatically
        Sanctum::actingAs($this->teacherUser);
        $this->getJson("/api/v1/teacher/penalties?billing_month={$nextMonth}")
            ->assertOk()
            ->assertJsonPath('data.opening_carry_forward_points', 8)
            ->assertJsonPath('data.gross_points', 8);
    }

    public function test_floor_incharge_leave_replacement_override_and_wing_isolation(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        Carbon::setTestNow(Carbon::parse($today, 'Asia/Kolkata')->setTime(10, 0));

        try {
            // Task on 1st Floor (FI A's floor)
            $task1st = FacultyDprTask::query()->create([
                'schedule_date' => $today,
                'campus_id' => $this->wingA->id,
                'credit_campus_id' => $this->wingA->id,
                'building_id' => $this->bldA->id,
                'room_id' => $this->roomA->id,
                'faculty_id' => $this->facultyA->id,
                'batch_display' => 'NEET-A1',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '09:55:00',
                'end_time' => '11:00:00',
                'duration_minutes' => 65,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);

            // Mark FI A on leave
            Sanctum::actingAs($this->biUser);
            $this->postJson('/api/v1/governance/leaves', [
                'user_id' => $this->fiUserA->id,
                'leave_date' => $today,
                'leave_type' => 'CL',
            ])->assertCreated()->assertJsonPath('data.requires_floor_replacement', true);

            // Uncovered floor leave triggers BI warning
            $this->getJson("/api/v1/governance/floor-coverage?date={$today}")
                ->assertOk()
                ->assertJsonCount(1, 'data.uncovered_floor_leaves');

            $this->postJson('/api/v1/governance/floor-coverage/flag-uncovered', [
                'date' => $today,
            ])->assertOk()->assertJsonPath('data.flagged_count', 1);

            // Before override, FI B cannot see 1st Floor task
            Sanctum::actingAs($this->fiUserB);
            $this->getJson("/api/v1/floor/queue?date={$today}")
                ->assertOk()
                ->assertJsonCount(0, 'data.tasks');

            // BI assigns FI B to cover 1st Floor for FI A
            Sanctum::actingAs($this->biUser);
            $this->postJson('/api/v1/governance/floor-coverage', [
                'coverage_date' => $today,
                'building_id' => $this->bldA->id,
                'floor_label' => '1st Floor',
                'original_floor_user_id' => $this->fiUserA->id,
                'replacement_floor_user_id' => $this->fiUserB->id,
            ])->assertCreated();

            // After override, FI B sees & covers 1st Floor task!
            Sanctum::actingAs($this->fiUserB);
            $this->getJson("/api/v1/floor/queue?date={$today}")
                ->assertOk()
                ->assertJsonPath('data.tasks.0.id', $task1st->id)
                ->assertJsonPath('data.stationed_scope.covered_scopes.0.floor_label', '1st Floor');

            // Wing A birthday endpoint MUST hide Wing B's facultyB
            Sanctum::actingAs($this->wingAdminA);
            $bdayRes = $this->getJson('/api/v1/governance/birthdays')->assertOk();
            $codes = collect($bdayRes->json('data.items'))->pluck('code')->all();
            $this->assertContains('T01', $codes);
            $this->assertNotContains('T02', $codes);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_custom_teacher_lunch_slot_from_ocs_replaces_global_lunch_for_that_teacher_only(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        Sanctum::actingAs($this->superAdmin);

        // LUNCH_BREAK must have scope=ALL so it appears in the OCS slot dropdown
        $boot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $lunchType = collect($boot->json('data.task_types'))->firstWhere('code', 'LUNCH_BREAK');
        $this->assertNotNull($lunchType);
        $this->assertSame('ALL', $lunchType['scope']);

        // Assign an off-window custom LUNCH_BREAK slot via OCS API (11:00-11:40, no room, empty label)
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => null,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => '',
            'subject' => '',
            'task_type' => 'LUNCH_BREAK',
            'start_time' => '11:00',
            'end_time' => '11:40',
        ])->assertCreated();

        $this->assertSame('LUNCH BREAK', $slotRes->json('data.slot.batch_display'));
        $this->assertNull($slotRes->json('data.slot.subject'));

        // Add a normal class for the teacher so timeline & tracking populate
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'faculty_id' => $this->facultyA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // OCS matrix lists this teacher under custom_lunch_overrides on the global lunch row
        $matrix = $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id={$this->divA->id}")->assertOk();
        $this->assertSame('T01', $matrix->json('data.lunch_breaks.0.custom_lunch_overrides.0.faculty_code'));
        $this->assertSame('11:00–11:40', $matrix->json('data.lunch_breaks.0.custom_lunch_overrides.0.window'));

        // Publish the custom LUNCH_BREAK slot so teachers see it on /teacher/schedule
        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
        ])->assertOk();

        // Teacher Portal uses ONLY 11:00–11:40 as lunch window (global 13:00–13:40 does NOT apply)
        Sanctum::actingAs($this->teacherUser);
        $sched = $this->getJson("/api/v1/teacher/schedule?date={$today}")
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.lunch_window', '11:00–11:40')
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.mode', 'SLOT')
            ->assertJsonPath('data.daily_pattern.lunch_break_tracking.scheduled_window', '11:00–11:40');

        $lunchBlocks = collect($sched->json('data.daily_pattern.blocks'))->where('kind', 'LUNCH_WINDOW')->values();
        $this->assertCount(1, $lunchBlocks);
        $this->assertSame('11:00', $lunchBlocks[0]['start']);
        $this->assertSame('11:40', $lunchBlocks[0]['end']);
    }
}
