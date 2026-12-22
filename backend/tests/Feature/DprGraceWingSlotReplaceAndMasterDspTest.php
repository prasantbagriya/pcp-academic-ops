<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use App\Models\WingTimeSlot;
use App\Models\WingTimeSlotReplacement;
use App\Services\DspTrackingEngineService;
use App\Services\ResolutionWindowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DprGraceWingSlotReplaceAndMasterDspTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private OcsDivision $parcDiv;

    private Building $parcBld;

    private Room $parcRoom;

    private User $superAdmin;

    private User $parcAcademicHead;

    private User $pircAcademicHead;

    private User $teacherOneUser;

    private User $teacherTwoUser;

    private Faculty $facOne;

    private Faculty $facTwo;

    private Batch $batchA1;

    private Batch $batchB1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 16, 45, 0, 'Asia/Kolkata'));

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road',
            'short_name' => 'PaRC',
            'sort_order' => 1,
        ]);
        $this->pirc = Campus::query()->create([
            'code' => 'PIRC',
            'name' => 'Piprali Road',
            'short_name' => 'PiRC',
            'sort_order' => 2,
        ]);

        $this->parcDiv = OcsDivision::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PARC_NEET',
            'name' => 'PARC NEET',
            'stream' => 'NEET',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $this->parcBld = Building::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'B1',
            'name' => 'Main Block',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $this->parcRoom = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_no' => '101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super.four@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->save();

        $this->parcAcademicHead = User::query()->create([
            'name' => 'PARC Academic Head',
            'email' => 'ah.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->parcAcademicHead->role = UserRole::ACADEMIC_HEAD;
        $this->parcAcademicHead->campus_id = $this->parc->id;
        $this->parcAcademicHead->visibility_mode = 'WING_SCOPED';
        $this->parcAcademicHead->visible_campus_ids = [$this->parc->id];
        $this->parcAcademicHead->permissions = ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'user_access_management'];
        $this->parcAcademicHead->save();

        $this->pircAcademicHead = User::query()->create([
            'name' => 'PIRC Academic Head',
            'email' => 'ah.pirc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->pircAcademicHead->role = UserRole::ACADEMIC_HEAD;
        $this->pircAcademicHead->campus_id = $this->pirc->id;
        $this->pircAcademicHead->visibility_mode = 'WING_SCOPED';
        $this->pircAcademicHead->visible_campus_ids = [$this->pirc->id];
        $this->pircAcademicHead->permissions = ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'user_access_management'];
        $this->pircAcademicHead->save();

        $this->teacherOneUser = User::query()->create([
            'name' => 'Physics One',
            'email' => 'phy1@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherOneUser->role = UserRole::TEACHER;
        $this->teacherOneUser->campus_id = $this->parc->id;
        $this->teacherOneUser->save();

        $this->teacherTwoUser = User::query()->create([
            'name' => 'Physics Two',
            'email' => 'phy2@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherTwoUser->role = UserRole::TEACHER;
        $this->teacherTwoUser->campus_id = $this->parc->id;
        $this->teacherTwoUser->save();

        $this->facOne = Faculty::query()->create([
            'user_id' => $this->teacherOneUser->id,
            'faculty_code' => 'FP1',
            'name' => 'Physics One',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'is_active' => true,
        ]);
        $this->facTwo = Faculty::query()->create([
            'user_id' => $this->teacherTwoUser->id,
            'faculty_code' => 'FP2',
            'name' => 'Physics Two',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'is_active' => true,
        ]);

        $this->batchA1 = Batch::query()->create([
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->parcDiv->id,
            'code' => 'NEET-A1',
            'name' => 'NEET-A1',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);
        $this->batchB1 = Batch::query()->create([
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->parcDiv->id,
            'code' => 'NEET-B1',
            'name' => 'NEET-B1',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);
    }

    public function test_dpr_after_last_class_grace_mode_marks_on_time_late_and_falls_back_when_no_classes(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 30,
            'eod_on_time_cutoff' => '21:00',
            'eod_deadline_mode' => 'AFTER_LAST_CLASS',
            'eod_after_last_class_minutes' => 60,
        ])->assertOk()
            ->assertJsonPath('data.eod_deadline_mode', 'AFTER_LAST_CLASS')
            ->assertJsonPath('data.eod_after_last_class_minutes', 60);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-22',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->facOne->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '14:40:00',
            'end_time' => '16:00:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        // Later lunch break slot must NOT extend the teacher's last class time.
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-22',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'faculty_id' => $this->facOne->id,
            'batch_display' => 'LUNCH BREAK',
            'task_type' => 'LUNCH_BREAK',
            'start_time' => '18:00:00',
            'end_time' => '18:40:00',
            'duration_minutes' => 40,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $svc = app(ResolutionWindowService::class);
        $onTime = $svc->eodWindowForDate('2026-12-22', Carbon::create(2026, 12, 22, 16, 45, 0, 'Asia/Kolkata'), $this->facOne->id);
        $this->assertFalse($onTime['is_late_window']);
        $this->assertSame('AFTER_LAST_CLASS', $onTime['deadline_mode']);
        $this->assertSame('16:00', $onTime['last_class_end_time']);
        $this->assertSame('17:00', $onTime['cutoff_time']);

        $late = $svc->eodWindowForDate('2026-12-22', Carbon::create(2026, 12, 22, 17, 25, 0, 'Asia/Kolkata'), $this->facOne->id);
        $this->assertTrue($late['is_late_window']);
        $this->assertSame(25, $late['late_by_minutes']);

        // Teacher with zero classes falls back to eod_on_time_cutoff (21:00).
        $fallback = $svc->eodWindowForDate('2026-12-22', Carbon::create(2026, 12, 22, 18, 0, 0, 'Asia/Kolkata'), $this->facTwo->id);
        $this->assertFalse($fallback['is_late_window']);
        $this->assertSame('21:00', $fallback['cutoff_time']);
        $this->assertNull($fallback['last_class_end_time']);
    }

    public function test_wing_slot_replace_updates_future_schedules_preserves_history_and_enforces_wing_scope(): void
    {
        Sanctum::actingAs($this->parcAcademicHead);

        $createRes = $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $this->parc->id,
            'label' => 'Slot 1',
            'start_time' => '08:00',
            'end_time' => '09:20',
            'sort_order' => 1,
        ])->assertCreated();
        $slotId = (int) $createRes->json('data.id');

        foreach (['2026-12-21', '2026-12-23', '2026-12-24'] as $d) {
            $ocs = OcsSlot::query()->create([
                'ocs_division_id' => $this->parcDiv->id,
                'schedule_date' => $d,
                'weekday' => strtoupper(Carbon::parse($d, 'Asia/Kolkata')->format('D')),
                'campus_id' => $this->parc->id,
                'execution_campus_id' => $this->parc->id,
                'building_id' => $this->parcBld->id,
                'room_id' => $this->parcRoom->id,
                'faculty_id' => $this->facOne->id,
                'batch_id' => $this->batchA1->id,
                'batch_display' => 'NEET-A1',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '08:00:00',
                'end_time' => '09:20:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
                'is_published' => true,
            ]);
            FacultyDprTask::query()->create([
                'ocs_slot_id' => $ocs->id,
                'schedule_date' => $d,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->parcBld->id,
                'room_id' => $this->parcRoom->id,
                'faculty_id' => $this->facOne->id,
                'batch_id' => $this->batchA1->id,
                'batch_display' => 'NEET-A1',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '08:00:00',
                'end_time' => '09:20:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
        }

        // Cross-wing Academic Head cannot replace PARC slot.
        Sanctum::actingAs($this->pircAcademicHead);
        $this->postJson("/api/v1/ocs/wing-time-slots/{$slotId}/replace", [
            'new_start_time' => '08:15',
            'new_end_time' => '09:35',
            'effective_from' => '2026-12-23',
        ])->assertStatus(403);

        // PARC Academic Head replaces Slot 1 effective 2026-12-23.
        Sanctum::actingAs($this->parcAcademicHead);
        $this->postJson("/api/v1/ocs/wing-time-slots/{$slotId}/replace", [
            'new_start_time' => '08:15',
            'new_end_time' => '09:35',
            'new_label' => 'Slot 1 (Winter)',
            'effective_from' => '2026-12-23',
            'reason' => 'Winter shift',
            'apply_to_existing_schedules' => true,
        ])->assertOk()
            ->assertJsonPath('data.replacement.affected_ocs_slots_count', 2)
            ->assertJsonPath('data.replacement.affected_dpr_tasks_count', 2);

        $oldSlot = WingTimeSlot::query()->findOrFail($slotId);
        $this->assertSame('2026-12-22', $oldSlot->effective_to?->toDateString());
        $this->assertNotNull($oldSlot->replaced_by_id);

        // Historical date untouched.
        $this->assertSame('08:00', substr((string) OcsSlot::query()->whereDate('schedule_date', '2026-12-21')->value('start_time'), 0, 5));
        $this->assertSame('08:00', substr((string) FacultyDprTask::query()->whereDate('schedule_date', '2026-12-21')->value('start_time'), 0, 5));

        // Future dates updated.
        $this->assertSame('08:15', substr((string) OcsSlot::query()->whereDate('schedule_date', '2026-12-23')->value('start_time'), 0, 5));
        $this->assertSame('09:35', substr((string) OcsSlot::query()->whereDate('schedule_date', '2026-12-24')->value('end_time'), 0, 5));
        $this->assertSame('08:15', substr((string) FacultyDprTask::query()->whereDate('schedule_date', '2026-12-23')->value('start_time'), 0, 5));
        $this->assertSame(1, WingTimeSlotReplacement::query()->where('campus_id', $this->parc->id)->count());

        // Date-scoped matrix shows old slot before effective_from and new slot on/after effective_from.
        $oldMatrixSlots = $this->getJson("/api/v1/ocs/matrix?division_id={$this->parcDiv->id}&date=2026-12-21")
            ->assertOk()
            ->json('data.wing_time_slots');
        $this->assertSame('08:00-09:20', $oldMatrixSlots[0]['time_key']);

        $newMatrixSlots = $this->getJson("/api/v1/ocs/matrix?division_id={$this->parcDiv->id}&date=2026-12-23")
            ->assertOk()
            ->json('data.wing_time_slots');
        $this->assertSame('08:15-09:35', $newMatrixSlots[0]['time_key']);
    }

    public function test_subject_class_master_plan_assigns_multiple_batches_tracks_separately_and_compares(): void
    {
        Sanctum::actingAs($this->parcAcademicHead);

        // 1) Create canonical Subject + Class Master Plan.
        $masterRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'is_master_plan' => true,
            'class_label' => '11th NEET',
            'subject' => 'Physics',
            'title' => '11th NEET Physics Canonical Plan',
            'start_date' => '2026-12-22',
            'default_minutes_per_lecture' => 80,
            'lectures' => [
                ['lecture_no' => 1, 'week_no' => 1, 'topic_name' => 'Kinematics', 'planned_sessions' => 1, 'topic_planned_days' => 1],
                ['lecture_no' => 2, 'week_no' => 1, 'topic_name' => 'Laws of Motion', 'planned_sessions' => 1, 'topic_planned_days' => 1],
            ],
        ])->assertCreated();
        $masterId = (int) $masterRes->json('data.id');
        $this->assertTrue((bool) $masterRes->json('data.is_master_plan'));

        // 2) Duplicate active master for same Subject + Class is blocked (422).
        $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'is_master_plan' => true,
            'class_label' => '11th NEET',
            'subject' => 'Physics',
            'title' => 'Duplicate Master',
            'start_date' => '2026-12-22',
            'raw_text' => '1 | Vectors | Basics | 1',
        ])->assertStatus(422);

        // 3) Bulk-assign master plan to 2 batches with different teachers.
        $this->postJson("/api/v1/governance/dsp/{$masterId}/assign-batch", [
            'assignments' => [
                [
                    'batch_id' => $this->batchA1->id,
                    'batch_display' => 'NEET-A1',
                    'owner_faculty_id' => $this->facOne->id,
                    'start_date' => '2026-12-22',
                ],
                [
                    'batch_id' => $this->batchB1->id,
                    'batch_display' => 'NEET-B1',
                    'owner_faculty_id' => $this->facTwo->id,
                    'start_date' => '2026-12-22',
                ],
            ],
        ])->assertCreated();

        // Duplicate batch link returns 422.
        $this->postJson("/api/v1/governance/dsp/{$masterId}/assign-batch", [
            'batch_id' => $this->batchA1->id,
            'batch_display' => 'NEET-A1',
            'owner_faculty_id' => $this->facOne->id,
            'start_date' => '2026-12-22',
        ])->assertStatus(422);

        // Master template is never matched by classroom DPR lookup.
        $taskA1 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-22',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->facOne->id,
            'batch_id' => $this->batchA1->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $matchedForA1 = app(DspTrackingEngineService::class)->findActivePlanForTask($taskA1);
        $this->assertNotNull($matchedForA1);
        $this->assertFalse((bool) $matchedForA1->is_master_plan);
        $this->assertSame($masterId, (int) $matchedForA1->master_plan_id);
        $this->assertSame('NEET-A1', $matchedForA1->batch_display);

        // Unassigned batch task does NOT match the master template.
        $taskUnassigned = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-22',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->facOne->id,
            'batch_display' => '11th NEET · Physics (Master)',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $this->assertNull(app(DspTrackingEngineService::class)->findActivePlanForTask($taskUnassigned));

        // 4) Teacher 1 completes Lecture 1 in NEET-A1 via EOD.
        $lec1A1 = $matchedForA1->lectures()->where('lecture_no', 1)->firstOrFail();
        Sanctum::actingAs($this->teacherOneUser);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$taskA1->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Kinematics',
            'dsp_lecture_ids' => [$lec1A1->id],
            'session_outcome' => 'COMPLETED',
            'completion_pct' => 100,
        ])->assertOk();

        // 5) Append Lecture 3 to Master Plan with auto_sync_linked=true (existing progress untouched!).
        Sanctum::actingAs($this->parcAcademicHead);
        $this->postJson("/api/v1/governance/dsp/{$masterId}/lectures", [
            'week_no' => 2,
            'topic_name' => 'Work Energy Power',
            'subtopic' => 'Work-Energy Theorem',
            'planned_sessions' => 1,
            'auto_sync_linked' => true,
        ])->assertCreated();

        $planA1Fresh = DspPlan::query()->where('master_plan_id', $masterId)->where('batch_display', 'NEET-A1')->with('lectures')->firstOrFail();
        $planB1Fresh = DspPlan::query()->where('master_plan_id', $masterId)->where('batch_display', 'NEET-B1')->with('lectures')->firstOrFail();
        $this->assertSame(3, $planA1Fresh->lectures->count());
        $this->assertSame(3, $planB1Fresh->lectures->count());
        $this->assertSame('COMPLETED', $planA1Fresh->lectures->firstWhere('lecture_no', 1)->status);
        $this->assertSame('PENDING', $planB1Fresh->lectures->firstWhere('lecture_no', 1)->status);

        // 6) Verify GET /governance/dsp (including owner_faculty_id filter) works cleanly & returns master_plans, plans, comparison, and options.
        $this->getJson("/api/v1/governance/dsp?owner_faculty_id={$this->facOne->id}")
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => [
                    'master_plans',
                    'plans',
                    'adherence',
                    'subject_comparison',
                    'subject_options',
                    'class_label_options',
                ],
            ]);

        // 7) Verify Subject Comparison Report tracks NEET-A1 (33%) vs NEET-B1 (0%) separately!
        $compRes = $this->getJson('/api/v1/governance/dsp/subject-comparison?subject=Physics&class_label='.urlencode('11th NEET'))
            ->assertOk();
        $groups = $compRes->json('data.groups');
        $this->assertCount(1, $groups);
        $this->assertSame(2, $groups[0]['assigned_batches_count']);
        $this->assertSame(2, $groups[0]['distinct_teachers_count']);
        $this->assertSame(33, $groups[0]['best_completion_pct']);
        $this->assertSame(0, $groups[0]['lowest_completion_pct']);
        $this->assertSame(33, $groups[0]['spread_pct']);
    }
}
