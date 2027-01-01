<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\DspLecture;
use App\Models\DspLectureSession;
use App\Models\DspPlan;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyEntry;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\PenaltyRule;
use App\Models\PunctualityObjection;
use App\Models\Room;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DspTrackingEngineService;
use App\Services\EffectiveSegmentResolver;
use App\Services\PenaltyLedgerService;
use App\Services\PunctualityGovernanceService;
use App\Services\ReportBuilderService;
use App\Services\SchedulePublicationService;
use App\Services\TeacherReportPdfService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ScheduleLifecycleAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $b1;

    private Building $b2;

    private Room $r101;

    private Room $r102;

    private Room $r201;

    private OcsDivision $divParc;

    private User $admin;

    private User $academicHead;

    private User $floorUser;

    private Faculty $facA;

    private Faculty $facB;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 40, 0, 'Asia/Kolkata'));

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas', 'short_name' => 'PARC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali', 'short_name' => 'PIRC', 'sort_order' => 2]);
        $this->b1 = Building::query()->create(['campus_id' => $this->parc->id, 'code' => 'B1', 'name' => 'Block 1', 'sort_order' => 1]);
        $this->b2 = Building::query()->create(['campus_id' => $this->pirc->id, 'code' => 'B2', 'name' => 'Block 2', 'sort_order' => 1]);
        $this->r101 = Room::query()->create(['campus_id' => $this->parc->id, 'building_id' => $this->b1->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);
        $this->r102 = Room::query()->create(['campus_id' => $this->parc->id, 'building_id' => $this->b1->id, 'room_no' => '102', 'room_type' => 'CLASSROOM']);
        $this->r201 = Room::query()->create(['campus_id' => $this->pirc->id, 'building_id' => $this->b2->id, 'room_no' => '201', 'room_type' => 'CLASSROOM']);
        $this->divParc = OcsDivision::query()->create(['code' => 'PARC_NEET', 'name' => 'PARC NEET', 'campus_id' => $this->parc->id, 'sort_order' => 1]);

        $this->admin = User::query()->create(['name' => 'Super Admin', 'email' => 'sa.auditfix@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->is_active = true;
        $this->admin->save();

        $this->academicHead = User::query()->create(['name' => 'PARC Academic Head', 'email' => 'ah.auditfix@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->academicHead->role = UserRole::ACADEMIC_HEAD;
        $this->academicHead->campus_id = $this->parc->id;
        $this->academicHead->permissions = ['ocs_scheduler', 'faculty_dpr', 'floor_manager', 'building_incharge', 'reports_all_faculty'];
        $this->academicHead->is_active = true;
        $this->academicHead->save();

        $this->floorUser = User::query()->create(['name' => 'Floor User', 'email' => 'fl.auditfix@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->campus_id = $this->parc->id;
        $this->floorUser->assigned_building_id = $this->b1->id;
        $this->floorUser->permissions = ['floor_manager'];
        $this->floorUser->is_active = true;
        $this->floorUser->save();

        $this->userA = User::query()->create(['name' => 'Teacher A', 'email' => 'ta.auditfix@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->userA->role = UserRole::TEACHER;
        $this->userA->campus_id = $this->parc->id;
        $this->userA->permissions = ['teacher_portal', 'reports_self'];
        $this->userA->is_active = true;
        $this->userA->save();

        $this->userB = User::query()->create(['name' => 'Teacher B', 'email' => 'tb.auditfix@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->userB->role = UserRole::TEACHER;
        $this->userB->campus_id = $this->parc->id;
        $this->userB->permissions = ['teacher_portal', 'reports_self'];
        $this->userB->is_active = true;
        $this->userB->save();

        $this->facA = Faculty::query()->create(['faculty_code' => 'FA', 'name' => 'Teacher A', 'subject' => 'Physics', 'home_campus_id' => $this->parc->id, 'user_id' => $this->userA->id, 'visibility_mode' => 'GLOBAL', 'min_daily_duty_minutes' => 480]);
        $this->facB = Faculty::query()->create(['faculty_code' => 'FB', 'name' => 'Teacher B', 'subject' => 'Physics', 'home_campus_id' => $this->parc->id, 'user_id' => $this->userB->id, 'visibility_mode' => 'GLOBAL', 'min_daily_duty_minutes' => 480]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeTask(
        Faculty $fac,
        Campus $campus,
        Building $bld,
        Room $room,
        string $start,
        string $end,
        string $batch,
        string $subject = 'Physics',
        string $date = '2027-01-01',
        string $status = 'PUBLISHED',
    ): FacultyDprTask {
        $sMin = EffectiveSegmentResolver::toMinutes($start);
        $eMin = EffectiveSegmentResolver::toMinutes($end);

        return FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $fac->id,
            'campus_id' => $campus->id,
            'credit_campus_id' => $campus->id,
            'building_id' => $bld->id,
            'room_id' => $room->id,
            'batch_display' => $batch,
            'subject' => $subject,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => $start.':00',
            'end_time' => $end.':00',
            'duration_minutes' => $eMin - $sMin,
            'status' => $status,
        ]);
    }

    public function test_clash_detection_uses_active_segments_and_cancelled_remainder_frees_space(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
        ])->assertCreated();

        $clashSvc = app(ClashDetectionService::class);
        // Released outgoing teacher A is FREE during 09:40-10:20
        $resA = $clashSvc->detectForCandidate(
            scheduleDate: '2027-01-01',
            facultyId: $this->facA->id,
            campusId: $this->parc->id,
            buildingId: $this->b1->id,
            roomId: $this->r102->id,
            startTime: '09:40',
            endTime: '10:20',
            taskType: 'OFFLINE_CLASS',
            batchDisplay: 'NEET-A2',
        );
        $this->assertEmpty($resA['faculty_clashes']);

        // Shifted-in teacher B IS busy during 09:40-10:20
        $resB = $clashSvc->detectForCandidate(
            scheduleDate: '2027-01-01',
            facultyId: $this->facB->id,
            campusId: $this->parc->id,
            buildingId: $this->b1->id,
            roomId: $this->r102->id,
            startTime: '09:40',
            endTime: '10:20',
            taskType: 'OFFLINE_CLASS',
            batchDisplay: 'NEET-A2',
        );
        $this->assertNotEmpty($resB['faculty_clashes']);

        // Dry-run overlap prediction catches B and clears A
        $dryRunB = $clashSvc->predictDryRunOverlaps('2027-01-01', [[
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r102->id,
            'batch_display' => 'NEET-A2',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:40',
            'end_time' => '10:20',
        ]]);
        $this->assertGreaterThan(0, (int) $dryRunB['fac_clash_tasks']);
        $dryRunA = $clashSvc->predictDryRunOverlaps('2027-01-01', [[
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r102->id,
            'batch_display' => 'NEET-A2',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:40',
            'end_time' => '10:20',
        ]]);
        $this->assertSame(0, (int) $dryRunA['fac_clash_tasks']);

        // CANCELLED_REMAINDER frees room and batch for another slot
        $t2 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r102, '10:30', '11:50', 'JEE-Z1');
        $t3 = $this->makeTask($this->facB, $this->pirc, $this->b2, $this->r201, '10:30', '11:50', 'JEE-Z2');
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 10, 40, 0, 'Asia/Kolkata'));
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t2->id,
            'effective_time' => '11:00',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $t3->id,
                    'handoff_mode' => 'FULL_REMAINDER',
                    'resolution' => 'CANCEL_REMAINDER',
                    'note' => 'Merged with morning review',
                ],
            ],
        ])->assertCreated();

        $resRoom = $clashSvc->detectForCandidate(
            scheduleDate: '2027-01-01',
            facultyId: $this->facA->id,
            campusId: $this->pirc->id,
            buildingId: $this->b2->id,
            roomId: $this->r201->id,
            startTime: '11:05',
            endTime: '11:45',
            taskType: 'OFFLINE_CLASS',
            batchDisplay: 'JEE-Z2',
        );
        $this->assertEmpty($resRoom['room_clashes']);
        $this->assertEmpty($resRoom['batch_clashes']);
    }

    public function test_adjust_forward_blocks_room_clash_and_displaced_leave(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 13, 35, 0, 'Asia/Kolkata'));
        $tPrimary = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '13:30', '15:00', 'NEET-P1');
        $tDcB = $this->makeTask($this->facB, $this->parc, $this->b1, $this->r102, '14:40', '16:40', 'NEET-B1');
        // Occupy room 102 during extension window 16:40-17:00
        $this->makeTask($this->facA, $this->parc, $this->b1, $this->r102, '16:40', '17:00', 'NEET-R1');

        Sanctum::actingAs($this->admin);
        $previewRoomClash = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $tDcB->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ADJUST_FORWARD',
                ],
            ],
        ])->assertOk();
        $this->assertFalse($previewRoomClash->json('data.ready_to_execute'));
        $this->assertNotEmpty($previewRoomClash->json('data.blocking_errors'));

        // Also block when displaced teacher B has approved leave during 16:40-17:00
        FacultyLeave::query()->create([
            'faculty_id' => $this->facB->id,
            'leave_date' => '2027-01-01',
            'leave_type' => 'HALF_DAY',
            'leave_scope' => 'HOURS',
            'start_time' => '16:30:00',
            'end_time' => '17:30:00',
            'status' => 'APPROVED',
            'reason' => 'Doctor visit',
        ]);
        $previewLeave = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $tDcB->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ADJUST_FORWARD',
                ],
            ],
        ])->assertOk();
        $this->assertFalse($previewLeave->json('data.ready_to_execute'));
        $this->assertStringContainsString('leave', strtolower(implode(' ', $previewLeave->json('data.blocking_errors'))));
    }

    public function test_academic_head_floor_log_and_future_in_time_guard(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');

        // Floor user cannot log future arrival (> +5m ahead of 09:40 IST)
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$t1->id}/log", [
            'status' => 'HELD',
            'actual_in_time' => '09:55',
        ])->assertStatus(422);

        // Academic Head with floor_manager permission passes StoreFloorLogRequest
        Sanctum::actingAs($this->academicHead, [UserRole::ACADEMIC_HEAD->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$t1->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:00',
            'actual_out_time' => '10:20',
            'teacher_arrived_on_time' => true,
            'floor_miss_reason' => 'Logged late after inspection',
        ])->assertOk()
            ->assertJsonPath('data.status', 'HELD');
    }

    public function test_pre_shift_late_preserved_and_reverse_blocked_when_extension_has_eod(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 13, 35, 0, 'Asia/Kolkata'));
        $tPrimary = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '13:30', '15:00', 'NEET-P1');
        $tDcB = $this->makeTask($this->facB, $this->parc, $this->b1, $this->r102, '14:40', '16:40', 'NEET-B1');

        Sanctum::actingAs($this->admin);
        $exec = $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $tDcB->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ADJUST_FORWARD',
                ],
            ],
        ])->assertCreated();

        $eventId = (int) $exec->json('data.event.id');
        // Shifted task whose first active segment starts at 15:00: arriving at 15:12 IS 12m late!
        $lateLog = MonitoringLog::query()->create([
            'dpr_task_id' => $tDcB->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '15:12:00',
            'actual_out_time' => '16:40:00',
            'credit_minutes' => 88,
        ]);
        $govSvc = app(PunctualityGovernanceService::class);
        $this->assertSame(12, $govSvc->computeGenuineLateMinutes($tDcB->fresh(), $lateLog));

        // Adding submitted EOD on extension task blocks shift reversal (422)
        $extTask = FacultyDprTask::query()->where('source', 'SHIFT_EXTENSION')->firstOrFail();
        EodTeachingLog::query()->create([
            'dpr_task_id' => $extTask->id,
            'faculty_id' => $this->facB->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Make-up topic',
            'submitted_at' => now(),
        ]);

        $this->postJson("/api/v1/shifts/{$eventId}/reverse", ['reason' => 'Undo'])
            ->assertStatus(422);
    }

    public function test_segment_eod_audit_trail_and_legacy_status_normalization(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
        ])->assertCreated();

        Sanctum::actingAs($this->userB);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$t1->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Part 2',
            'remarks' => 'Co-taught',
        ])->assertOk();

        $this->assertDatabaseHas('audit_trails', [
            'entity_type' => 'SegmentEodSubmission',
            'action' => 'SEGMENT_EOD_SUBMITTED',
        ]);

        // Legacy PARTIAL normalizes to IN_PROCESS via segment-eod endpoint
        $segBId = \App\Models\FacultyDprTaskSegment::query()
            ->where('dpr_task_id', $t1->id)
            ->where('assigned_faculty_id', $this->facB->id)
            ->where('is_active', true)
            ->value('id');
        $this->postJson("/api/v1/shifts/tasks/{$t1->id}/segment-eod", [
            'segment_id' => $segBId,
            'eod_status' => 'PARTIAL',
            'topic_taught' => 'Part 2 updated',
        ])->assertOk()
            ->assertJsonPath('data.eod_status', 'IN_PROCESS');
    }

    public function test_text_set_refuses_removing_shifted_task_even_with_force(): void
    {
        $slot = OcsSlot::query()->create([
            'schedule_date' => '2027-01-01',
            'weekday' => 'FRI',
            'ocs_division_id' => $this->divParc->id,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r101->id,
            'faculty_id' => $this->facA->id,
            'batch_display' => 'NEET-S1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-S1');
        $t1->update(['ocs_slot_id' => $slot->id]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2027-01-01',
            'raw_text' => "11:00-12:20 | PARC_NEET | B1 | 102 | FB | OFFLINE_CLASS | NEET-S2 | 12th NEET | Physics | PARC",
            'ocs_division_id' => $this->divParc->id,
            'mode' => 'REPLACE_SCOPE',
            'force_replace_logged' => true,
        ])->assertStatus(422);
    }

    public function test_resolution_clears_dsp_mismatch_and_substitute_late_penalty_blames_sub(): void
    {
        $plan = DspPlan::query()->create([
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-D1',
            'subject' => 'Physics',
            'title' => 'Phy Plan',
            'start_date' => '2027-01-01',
            'total_lectures' => 1,
            'status' => 'ACTIVE',
            'default_minutes_per_lecture' => 80,
        ]);
        $lec = DspLecture::query()->create([
            'dsp_plan_id' => $plan->id,
            'lecture_no' => 1,
            'planned_day_index' => 1,
            'topic_name' => 'Kinematics',
            'planned_date' => '2027-01-01',
            'planned_end_date' => '2027-01-01',
            'planned_minutes' => 80,
            'status' => 'PENDING',
        ]);
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-D1');
        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => MonitoringStatus::NAHI_HUA->value,
            'substitute_faculty_id' => $this->facB->id,
            'credit_minutes' => 0,
        ]);
        $eod = EodTeachingLog::query()->create([
            'dpr_task_id' => $t1->id,
            'faculty_id' => $this->facB->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Kinematics',
            'submitted_at' => now(),
        ]);
        app(DspTrackingEngineService::class)->syncSessionsFromEod($t1, $eod, ['dsp_lecture_ids' => [$lec->id]], $this->userB);
        $this->assertDatabaseHas('dsp_lecture_sessions', ['dpr_task_id' => $t1->id, 'mismatch_flag' => true, 'timeline_match_status' => 'DPR_MISMATCH']);

        $obj = PunctualityObjection::query()->create([
            'faculty_id' => $this->facB->id,
            'dpr_task_id' => $t1->id,
            'monitoring_log_id' => $log->id,
            'resolution_type' => 'CLASS_HELD_CLAIM',
            'reason_text' => 'Class was conducted by substitute',
            'task_date' => '2027-01-01',
            'week_start_date' => '2026-12-28',
            'auto_accept_deadline' => now()->addDays(2),
            'status' => 'PENDING_AH',
        ]);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/admin/resolutions/{$obj->id}/resolve", [
            'decision' => 'APPROVE',
            'adjusted_status' => 'HELD',
            'adjusted_in_time' => '09:10',
            'adjusted_out_time' => '10:20',
            'ah_resolution_note' => 'Verified via CCTV',
        ])->assertOk();

        // DSP mismatch cleared after resolution approval!
        $this->assertDatabaseHas('dsp_lecture_sessions', ['dpr_task_id' => $t1->id, 'mismatch_flag' => false, 'timeline_match_status' => 'MATCHED']);
        // Late flag & AUTO_LATE penalty assigned to SUBSTITUTE facB, NOT absent owner facA!
        $this->assertTrue(TeacherPunctualityFlag::query()->where('faculty_id', $this->facB->id)->where('flag_scope', 'SINGLE_LATE')->exists());
        $this->assertFalse(TeacherPunctualityFlag::query()->where('faculty_id', $this->facA->id)->where('flag_scope', 'SINGLE_LATE')->exists());
        $this->assertDatabaseHas('faculty_penalty_entries', ['dpr_task_id' => $t1->id, 'faculty_id' => $this->facB->id, 'source' => 'AUTO_LATE']);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->academicHead->id, 'event_type' => 'PENALTY_PENDING_APPROVAL']);
    }

    public function test_dynamic_eod_cutoff_wording_and_edit_delta_notifies_sub_and_manual_dpr(): void
    {
        OperationalPolicy::current()->update([
            'eod_deadline_mode' => 'FIXED_CUTOFF',
            'eod_on_time_cutoff' => '22:00',
            'require_room_to_publish' => false,
        ]);
        PenaltyRule::ensureDefaults();
        $entry = app(PenaltyLedgerService::class)->queueLateDprPendingEntry($this->facA, '2027-01-01', 30, $this->userA);
        $this->assertNotNull($entry);
        $this->assertStringContainsString('10:00 PM IST', (string) $entry->reason);
        $this->assertStringNotContainsString('11:59 PM IST', (string) $entry->reason);

        // Initial publish on 2027-01-01
        $slot = OcsSlot::query()->create([
            'schedule_date' => '2027-01-01',
            'weekday' => 'FRI',
            'ocs_division_id' => $this->divParc->id,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r101->id,
            'faculty_id' => $this->facA->id,
            'batch_display' => 'NEET-PUB',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT->value,
        ]);
        $tSlot = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '11:00', '12:00', 'NEET-PUB', 'Physics', '2027-01-01', 'DRAFT');
        $tSlot->update(['ocs_slot_id' => $slot->id]);

        $pubSvc = app(SchedulePublicationService::class);
        $pubSvc->publishForDate('2027-01-01', PublicationStage::MANUAL_UPDATE, $this->admin->id, $this->parc->id, 'Initial', 'IMMEDIATE');

        // Post-publish delta: assign substitute B on slot AND add MANUAL_DPR draft task for B
        $slot->update(['substitute_faculty_id' => $this->facB->id, 'has_unpublished_changes' => true, 'last_change_note' => 'Substitute assigned']);
        $tSlot->update(['substitute_faculty_id' => $this->facB->id]);
        $manual = $this->makeTask($this->facB, $this->parc, $this->b1, $this->r102, '14:00', '15:00', 'NEET-MAN', 'Physics', '2027-01-01', 'DRAFT');
        $manual->update(['ocs_slot_id' => null]);

        $deltaPub = $pubSvc->publishForDate('2027-01-01', PublicationStage::MANUAL_UPDATE, $this->admin->id, $this->parc->id, 'Delta', 'IMMEDIATE');
        $this->assertSame(2, (int) $deltaPub->notified_teachers_count);
    }

    public function test_reports_cross_wing_pdf_and_wing_holiday_compliance(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-R1');
        // Shifted 09:35 -> A=35m, B=45m
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
        ])->assertCreated();

        $allTasks = FacultyDprTask::query()->with(['faculty.homeCampus', 'campus', 'room'])->get();
        $breakRep = app(CrossWingBreakAnalysisService::class)->buildPeriodReport($allTasks, null, '2027-01-01');
        $byFac = collect($breakRep['rows'])->keyBy('faculty_id');
        $this->assertSame(35, $byFac->get($this->facA->id)['pure_class_minutes']);
        $this->assertSame(45, $byFac->get($this->facB->id)['pure_class_minutes']);

        $pdfB = app(TeacherReportPdfService::class)->buildReportData($this->facB, '2027-01-01', '2027-01-01', '2027-01-01', false, 'full');
        $this->assertSame(round(45 / 60, 2), (float) $pdfB['weekly_rect_grid']['total_scheduled_hours']);

        // Wing-specific holiday at PARC skips PARC tasks in global (campus_id=null) daily DPR compliance
        AcademicCalendarDay::query()->create([
            'calendar_date' => '2027-01-02',
            'campus_id' => $this->parc->id,
            'day_type' => 'HOLIDAY',
            'title' => 'PARC Wing Holiday',
            'is_active' => true,
        ]);
        $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-H1', 'Physics', '2027-01-02');
        $overview = app(ReportBuilderService::class)->buildOverview($this->admin, [
            'date_from' => '2027-01-02',
            'date_to' => '2027-01-02',
        ]);
        $this->assertSame(0, (int) ($overview['tables']['daily_dpr_compliance']['summary']['not_filled_count'] ?? -1));
    }
}
