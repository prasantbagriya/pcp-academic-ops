<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\DspLecture;
use App\Models\DspLectureSession;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyEntry;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\PenaltyRule;
use App\Models\Room;
use App\Models\StaffCoverageOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FullStackAuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Campus $wingA;

    private Campus $wingB;

    private Building $b1;

    private Building $b2;

    private Building $b3;

    private Room $r1;

    private Room $r1b;

    private Room $r2;

    private Room $r3;

    private OcsDivision $divA;

    private OcsDivision $divB;

    private Batch $batchA;

    private User $ah;

    private User $schedulerA;

    private User $floorMulti;

    private User $teacherUserA;

    private User $teacherUserSub;

    private Faculty $facA;

    private Faculty $facSub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'PARC Wing', 'short_name' => 'PARC', 'sort_order' => 1]);
        $this->wingB = Campus::query()->create(['code' => 'PALC', 'name' => 'PALC Wing', 'short_name' => 'PALC', 'sort_order' => 2]);

        $this->b1 = Building::query()->create(['campus_id' => $this->wingA->id, 'code' => 'B1', 'name' => 'Block 1', 'stream' => 'ALL', 'sort_order' => 1]);
        $this->b2 = Building::query()->create(['campus_id' => $this->wingA->id, 'code' => 'B2', 'name' => 'Block 2', 'stream' => 'ALL', 'sort_order' => 2]);
        $this->b3 = Building::query()->create(['campus_id' => $this->wingA->id, 'code' => 'B3', 'name' => 'Block 3', 'stream' => 'ALL', 'sort_order' => 3]);

        $this->r1 = Room::query()->create(['campus_id' => $this->wingA->id, 'building_id' => $this->b1->id, 'room_no' => 'B1-101', 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => 'Floor 1']);
        $this->r1b = Room::query()->create(['campus_id' => $this->wingA->id, 'building_id' => $this->b1->id, 'room_no' => 'B1-102', 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => 'Floor 1']);
        $this->r2 = Room::query()->create(['campus_id' => $this->wingA->id, 'building_id' => $this->b2->id, 'room_no' => 'B2-101', 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => 'Floor 1']);
        $this->r3 = Room::query()->create(['campus_id' => $this->wingA->id, 'building_id' => $this->b3->id, 'room_no' => 'B3-101', 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => 'Floor 1']);

        $this->divA = OcsDivision::query()->create(['campus_id' => $this->wingA->id, 'code' => 'PARC_NEET', 'name' => 'PARC NEET', 'sort_order' => 1]);
        $this->divB = OcsDivision::query()->create(['campus_id' => $this->wingB->id, 'code' => 'PALC_NEET', 'name' => 'PALC NEET', 'sort_order' => 2]);

        $this->batchA = Batch::query()->create([
            'campus_id' => $this->wingA->id,
            'ocs_division_id' => $this->divA->id,
            'code' => 'NEET-ALPHA',
            'name' => 'NEET Alpha',
            'short_class_label' => '12th NEET',
            'is_active' => true,
        ]);

        $this->ah = User::query()->create(['name' => 'Academic Head', 'email' => 'ah@pcp.edu', 'password' => 'Pcp@2026']);
        $this->ah->role = UserRole::ADMIN_HEAD;
        $this->ah->is_super_admin = true;
        $this->ah->save();

        $this->schedulerA = User::query()->create(['name' => 'Scheduler A', 'email' => 'schedA@pcp.edu', 'password' => 'Pcp@2026']);
        $this->schedulerA->role = UserRole::SCHEDULER;
        $this->schedulerA->campus_id = $this->wingA->id;
        $this->schedulerA->save();

        $this->floorMulti = User::query()->create(['name' => 'Floor Multi', 'email' => 'flmulti@pcp.edu', 'password' => 'Pcp@2026']);
        $this->floorMulti->role = UserRole::FLOOR_INCHARGE;
        $this->floorMulti->campus_id = $this->wingA->id;
        $this->floorMulti->assigned_building_id = $this->b1->id;
        $this->floorMulti->assigned_floor = 'Floor 1';
        $this->floorMulti->save();
        $this->floorMulti->assignedBuildings()->sync([$this->b1->id, $this->b2->id]);

        $this->teacherUserA = User::query()->create(['name' => 'Teacher A', 'email' => 'ta@pcp.edu', 'password' => 'Pcp@2026']);
        $this->teacherUserA->role = UserRole::TEACHER;
        $this->teacherUserA->campus_id = $this->wingA->id;
        $this->teacherUserA->save();

        $this->teacherUserSub = User::query()->create(['name' => 'Teacher Sub', 'email' => 'tsub@pcp.edu', 'password' => 'Pcp@2026']);
        $this->teacherUserSub->role = UserRole::TEACHER;
        $this->teacherUserSub->campus_id = $this->wingA->id;
        $this->teacherUserSub->save();

        $this->facA = Faculty::query()->create([
            'user_id' => $this->teacherUserA->id,
            'faculty_code' => 'FA1',
            'name' => 'Faculty A',
            'subject' => 'Physics',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'GLOBAL',
            'monitoring_enabled' => true,
        ]);

        $this->facSub = Faculty::query()->create([
            'user_id' => $this->teacherUserSub->id,
            'faculty_code' => 'FS1',
            'name' => 'Faculty Sub',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'GLOBAL',
            'monitoring_enabled' => true,
        ]);
    }

    public function test_manual_dpr_store_enforces_holiday_substitute_leave_batch_clash_and_dsp_delete_guard(): void
    {
        $workDate = '2026-12-09';
        $holidayDate = '2026-12-10';

        AcademicCalendarDay::query()->create([
            'calendar_date' => $holidayDate,
            'campus_id' => $this->wingA->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Locked Holiday',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $this->ah->id,
        ]);

        FacultyLeave::query()->create([
            'user_id' => $this->teacherUserSub->id,
            'faculty_id' => $this->facSub->id,
            'leave_date' => $workDate,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'source' => 'MANUAL',
            'requested_by_user_id' => $this->ah->id,
            'approved_by_user_id' => $this->ah->id,
        ]);

        Sanctum::actingAs($this->ah);

        // 1. HOLIDAY_LOCKED on manual DPR creation
        $this->postJson("/api/v1/faculty/{$this->facA->id}/dpr-tasks", [
            'schedule_date' => $holidayDate,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        // 2. SUBSTITUTE_ON_LEAVE when substitute teacher has approved leave
        $this->postJson("/api/v1/faculty/{$this->facA->id}/dpr-tasks", [
            'schedule_date' => $workDate,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'substitute_faculty_id' => $this->facSub->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(422)->assertJsonPath('code', 'SUBSTITUTE_ON_LEAVE');

        // 3. Batch clash detection works when only batch_id is passed (no batch_display string)
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $workDate,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'faculty_id' => $this->facA->id,
            'batch_id' => $this->batchA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        $slotId = (int) $slotRes->json('data.slot.id');
        $dprTaskId = (int) $slotRes->json('data.dpr_task.id');

        $thirdUser = User::query()->create(['name' => 'Teacher 3', 'email' => 't3@pcp.edu', 'password' => 'Pcp@2026']);
        $thirdUser->role = UserRole::TEACHER;
        $thirdUser->campus_id = $this->wingA->id;
        $thirdUser->save();
        $fac3 = Faculty::query()->create(['user_id' => $thirdUser->id, 'faculty_code' => 'FA3', 'name' => 'Faculty 3', 'subject' => 'Biology', 'home_campus_id' => $this->wingA->id]);

        $this->postJson("/api/v1/faculty/{$fac3->id}/dpr-tasks", [
            'schedule_date' => $workDate,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1b->id,
            'batch_id' => $this->batchA->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(409);

        // 4. DspLectureSession linkage blocks DPR delete, OCS slot delete, OCS faculty reassignment, and Text-Set wipe
        $plan = DspPlan::query()->create([
            'campus_id' => $this->wingA->id,
            'batch_id' => $this->batchA->id,
            'batch_display' => $this->batchA->name,
            'subject' => 'Physics',
            'title' => 'DSP Plan',
            'start_date' => $workDate,
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'uploaded_by_user_id' => $this->ah->id,
        ]);
        $lec = DspLecture::query()->create([
            'dsp_plan_id' => $plan->id,
            'lecture_no' => 1,
            'topic_name' => 'Vectors',
            'topic_planned_days' => 1,
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'planned_day_index' => 1,
        ]);
        DspLectureSession::query()->create([
            'dsp_plan_id' => $plan->id,
            'dsp_lecture_id' => $lec->id,
            'dpr_task_id' => $dprTaskId,
            'schedule_date' => $workDate,
            'taught_by_faculty_id' => $this->facA->id,
            'planned_minutes' => 80,
            'actual_minutes' => 80,
            'session_outcome' => 'COMPLETED',
            'progress_pct_delta' => 100,
        ]);

        $this->deleteJson("/api/v1/dpr-tasks/{$dprTaskId}")->assertStatus(422);
        $this->deleteJson("/api/v1/ocs/slots/{$slotId}")->assertStatus(422);
        $this->putJson("/api/v1/ocs/slots/{$slotId}", [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $workDate,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'faculty_id' => $fac3->id,
            'batch_id' => $this->batchA->id,
            'subject' => 'Biology',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(422);

        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => $workDate,
            'ocs_division_id' => $this->divA->id,
            'mode' => 'REPLACE_SCOPE',
            'raw_text' => '10:00-11:20 | PARC_NEET | B1 | B1-102 | FA3 | OFFLINE_CLASS | NEET Alpha | 12th NEET | Biology | PARC',
        ])->assertStatus(422);
    }

    public function test_clone_and_apply_text_set_block_locked_holidays_and_support_covering_scheduler(): void
    {
        $this->travelTo(\Carbon\Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Kolkata'));
        $sourceDate = '2026-12-09';
        $lockedHoliday = '2026-12-11';
        $coverTarget = '2026-12-12';

        $bPalc = Building::query()->create(['campus_id' => $this->wingB->id, 'code' => 'P1', 'name' => 'PALC Block 1', 'stream' => 'ALL', 'sort_order' => 1]);
        $rPalc = Room::query()->create(['campus_id' => $this->wingB->id, 'building_id' => $bPalc->id, 'room_no' => 'P1-101', 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => 'Floor 1']);

        AcademicCalendarDay::query()->create([
            'calendar_date' => $lockedHoliday,
            'campus_id' => $this->wingB->id,
            'day_type' => 'HOLIDAY',
            'title' => 'PALC Wing Holiday',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $this->ah->id,
        ]);

        OcsSlot::query()->create([
            'ocs_division_id' => $this->divB->id,
            'schedule_date' => $sourceDate,
            'weekday' => 3,
            'campus_id' => $this->wingB->id,
            'building_id' => $bPalc->id,
            'room_id' => $rPalc->id,
            'faculty_id' => $this->facA->id,
            'batch_display' => 'PALC-Batch',
            'short_class_label' => '12th NEET',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $this->wingB->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'slot_order' => 1,
            'status' => ScheduleStatus::DRAFT->value,
        ]);

        $origSched = User::query()->create(['name' => 'Scheduler B Orig', 'email' => 'schedB@pcp.edu', 'password' => 'Pcp@2026']);
        $origSched->role = UserRole::SCHEDULER;
        $origSched->campus_id = $this->wingB->id;
        $origSched->save();

        StaffCoverageOverride::query()->create([
            'coverage_date' => $coverTarget,
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->wingB->id,
            'original_user_id' => $origSched->id,
            'replacement_user_id' => $this->schedulerA->id,
            'assigned_by_user_id' => $this->ah->id,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->ah);
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $sourceDate,
            'target_date' => $lockedHoliday,
            'ocs_division_id' => $this->divB->id,
            'campus_id' => $this->wingB->id,
        ])->assertStatus(422);

        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => $lockedHoliday,
            'ocs_division_id' => $this->divB->id,
            'campus_id' => $this->wingB->id,
            'raw_text' => '08:00-09:20 | PALC_NEET | P1 | P1-101 | FA1 | OFFLINE_CLASS | PALC-Batch | 12th NEET | Physics | PALC',
        ])->assertStatus(422);

        // Covering scheduler can clone AND apply-text-set into PALC without campusId overwriting to PARC
        Sanctum::actingAs($this->schedulerA);
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $sourceDate,
            'target_date' => $coverTarget,
            'ocs_division_id' => $this->divB->id,
            'campus_id' => $this->wingB->id,
        ])->assertOk()->assertJsonPath('data.created_count', 1);

        $this->assertDatabaseHas('ocs_slots', [
            'campus_id' => $this->wingB->id,
            'ocs_division_id' => $this->divB->id,
        ]);

        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => $coverTarget,
            'ocs_division_id' => $this->divB->id,
            'campus_id' => $this->wingB->id,
            'mode' => 'MERGE_LINES',
            'raw_text' => '10:00-11:20 | PALC_NEET | P1 | P1-101 | FA1 | OFFLINE_CLASS | PALC-Batch-2 | 12th NEET | Physics | PALC',
        ])->assertOk()->assertJsonPath('data.created_count', 1);
    }

    public function test_substitute_teacher_can_submit_whole_day_daily_eod_report(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        $task = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facA->id,
            'substitute_faculty_id' => $this->facSub->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'batch_display' => 'NEET Alpha',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->teacherUserSub);
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => $today,
            'overall_remarks' => 'Covered class smoothly',
            'entries' => [
                [
                    'dpr_task_id' => $task->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Covered Rotation Lecture',
                    'subtopic' => 'Torque basics',
                ],
            ],
        ])->assertOk()->assertJsonPath('success', true);
    }

    public function test_closed_ca_month_blocks_penalty_approve_reject_and_new_submission(): void
    {
        PenaltyRule::ensureDefaults();
        $rule = PenaltyRule::query()->where('is_active', true)->firstOrFail();

        FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $this->facA->id,
            'billing_month' => '2026-11',
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 0,
            'gross_points' => 0,
            'points_per_half_cl' => 5,
            'half_cl_units' => 0,
            'cl_deducted' => 0,
            'closing_carry_forward_points' => 0,
            'ca_status' => 'SENT_TO_CA',
            'generated_by_user_id' => $this->ah->id,
        ]);

        $pendingEntry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->wingA->id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => '2026-11-12',
            'billing_month' => '2026-11',
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => $rule->default_points,
            'quantity' => 1,
            'total_points' => $rule->default_points,
            'source' => 'MANUAL',
            'status' => 'PENDING_APPROVAL',
            'recorded_by_user_id' => $this->schedulerA->id,
        ]);

        Sanctum::actingAs($this->ah);
        $this->postJson("/api/v1/governance/penalties/{$pendingEntry->id}/approve")->assertStatus(422);
        $this->postJson("/api/v1/governance/penalties/{$pendingEntry->id}/reject", ['reason' => 'Testing lock'])->assertStatus(422);
        $this->postJson('/api/v1/governance/penalties', [
            'faculty_id' => $this->facA->id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => '2026-11-15',
            'reason' => 'Late entry attempt into closed CA month',
        ])->assertStatus(422);
    }

    public function test_multi_building_floor_incharge_queue_and_scope_allows_assigned_buildings_and_blocks_others(): void
    {
        $nowIst = now('Asia/Kolkata');
        $today = $nowIst->toDateString();
        $liveStart = $nowIst->copy()->addMinutes(2)->format('H:i:00');
        $liveEnd = $nowIst->copy()->addMinutes(50)->format('H:i:00');
        if ($nowIst->format('H:i') >= '23:00') {
            $liveStart = '22:00:00';
            $liveEnd = '23:00:00';
        }

        $t1 = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r1->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t2 = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->b2->id,
            'room_id' => $this->r2->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => $liveStart,
            'end_time' => $liveEnd,
            'duration_minutes' => 48,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t3 = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->b3->id,
            'room_id' => $this->r3->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->floorMulti);
        $qRes = $this->getJson("/api/v1/floor/queue?date={$today}&include_completed=1&time_window=ALL")
            ->assertOk();

        $taskIds = collect($qRes->json('data.tasks'))->pluck('id')->all();
        $this->assertContains($t1->id, $taskIds);
        $this->assertContains($t2->id, $taskIds);
        $this->assertNotContains($t3->id, $taskIds);

        // B2 is allowed even though primary assigned_building_id is B1; B3 returns 403
        $b2Res = $this->postJson("/api/v1/floor/dpr-tasks/{$t2->id}/mark-waiting", ['reason' => 'Assigned second building']);
        $this->assertNotSame(403, $b2Res->status());
        $this->postJson("/api/v1/floor/dpr-tasks/{$t3->id}/mark-waiting", ['reason' => 'Unassigned building'])
            ->assertStatus(403);
    }
}
