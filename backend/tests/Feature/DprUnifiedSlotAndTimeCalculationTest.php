<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\DutyHoursCalculatorService;
use App\Services\ReportBuilderService;
use App\Services\TeacherReportPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DprUnifiedSlotAndTimeCalculationTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private Building $building;

    private Room $room;

    private OcsDivision $division;

    private Batch $batch;

    private User $admin;

    private User $floorUser;

    private User $teacherUser;

    private Faculty $facA;

    private Faculty $facB;

    protected function setUp(): void
    {
        parent::setUp();

        TaskTypeOption::ensureDefaults();

        $policy = OperationalPolicy::current();
        $policy->update([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:45',
            'mid_break_max_minutes' => 20,
        ]);

        $this->campus = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PaRC Wing',
            'short_name' => 'PaRC',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => '101',
            'room_type' => 'CLASSROOM',
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->division = OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PARC-NEET',
            'name' => 'PaRC NEET',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->batch = Batch::query()->create([
            'campus_id' => $this->campus->id,
            'ocs_division_id' => $this->division->id,
            'code' => 'NEET-ALPHA',
            'name' => 'NEET Alpha',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);

        $this->admin = new User([
            'name' => 'Academic Head',
            'email' => 'ah-time@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->is_active = true;
        $this->admin->save();

        $this->floorUser = new User([
            'name' => 'Floor Mgr',
            'email' => 'floor-time@test.local',
            'password' => Hash::make('secret123'),
            'campus_id' => $this->campus->id,
            'assigned_building_id' => $this->building->id,
            'assigned_floor' => '1st Floor',
        ]);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->is_active = true;
        $this->floorUser->save();

        $this->teacherUser = new User([
            'name' => 'Prof Alpha',
            'email' => 'facA@test.local',
            'password' => Hash::make('secret123'),
            'campus_id' => $this->campus->id,
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->is_active = true;
        $this->teacherUser->save();

        $this->facA = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '1001',
            'faculty_code' => 'FACA',
            'name' => 'Prof Alpha',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
            'include_in_low_duty_audit' => true,
            'is_hod_excluded' => false,
            'visibility_mode' => 'GLOBAL',
        ]);

        $this->facB = Faculty::query()->create([
            'emp_code' => '1002',
            'faculty_code' => 'FACB',
            'name' => 'Prof Beta',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campus->id,
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
            'include_in_low_duty_audit' => true,
            'is_hod_excluded' => false,
            'visibility_mode' => 'GLOBAL',
        ]);
    }

    public function test_overlapping_tasks_stale_duration_and_room_break_are_calculated_accurately(): void
    {
        $date = now('Asia/Kolkata')->toDateString();

        // Task 1: 09:00-10:30 (real 90m, intentionally stale duration_minutes=120)
        $t1 = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Alpha',
            'short_class_label' => '11th NEET',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 120,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        // Task 2 overlaps Task 1: 10:00-11:30 (real 90m, merged union with Task 1 is 150m = 2.5h, NOT 180m or 210m!)
        FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'DC Slot',
            'subject' => 'Physics',
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        // Post-lunch Task 3 (14:00-14:30 = 30m) + 15m mid-break gap (14:30-14:45) + Task 4 (14:45-15:15 = 30m)
        // Pure unique duty = 150 + 30 + 30 = 210m (3.5h); Admin break-adjusted = 225m (3.75h)
        FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'SMDP Slot 1',
            'subject' => 'Physics',
            'task_type' => 'SMDP',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
            'duration_minutes' => 30,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'SMDP Slot 2',
            'subject' => 'Physics',
            'task_type' => 'SMDP',
            'start_time' => '14:45:00',
            'end_time' => '15:15:00',
            'duration_minutes' => 30,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        // ROOM_BREAK must NOT count toward duty hours, task counts, teacher history, or floor queue
        $roomBreak = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'ROOM BREAK',
            'task_type' => 'ROOM_BREAK',
            'start_time' => '13:00:00',
            'end_time' => '13:45:00',
            'duration_minutes' => 45,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        // Substitute took Task 1 -> credit belongs to facB, NOT facA
        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '09:00:00',
            'actual_out_time' => '10:30:00',
            'substitute_faculty_id' => $this->facB->id,
            'credit_faculty_id' => $this->facB->id,
            'credit_minutes' => 90,
            'teacher_arrived_on_time' => true,
            'logged_by_user_id' => $this->floorUser->id,
        ]);

        // Canonical helper checks
        $this->assertSame(90, CrossWingBreakAnalysisService::taskDurationMinutes($t1));
        $this->assertSame(210, CrossWingBreakAnalysisService::uniqueDutyMinutesForTasks(FacultyDprTask::query()->get()));
        $this->assertSame(0, CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t1->load('monitoringLog'), $this->facA->id));
        $this->assertSame(90, CrossWingBreakAnalysisService::creditMinutesForFacultyTask($t1->load('monitoringLog'), $this->facB->id));

        // DutyHoursCalculatorService campus credit_hours uses deduplicated minutes (3.5h, NOT 4.75h)
        $analytics = app(DutyHoursCalculatorService::class)->buildDailyAnalytics($date, $this->campus->id);
        $this->assertSame(3.5, (float) $analytics['campus_summary'][0]['credit_hours']);

        // Admin DPR endpoint keeps live class minutes (210m = 3.5h); same-wing gaps are free time (10m room break is system/room-level only).
        Sanctum::actingAs($this->admin);
        $dprResp = $this->getJson("/api/v1/faculty/{$this->facA->id}/dpr?date={$date}")
            ->assertOk()
            ->assertJsonPath('data.summary.effective_duty_minutes', 210)
            ->assertJsonPath('data.summary.effective_duty_hours', 3.5)
            ->assertJsonPath('data.summary.admin_effective_working_minutes', 210)
            ->assertJsonPath('data.summary.gap_credit_minutes', 0)
            ->assertJsonPath('data.summary.room_break_minutes', 0)
            ->assertJsonPath('data.summary.free_gap_minutes', 120);
        $dprT1 = collect($dprResp->json('data.tasks'))->firstWhere('id', $t1->id);
        $this->assertSame(90, $dprT1['duration_minutes']);

        // TeacherReportPdfService matches 3.5h everywhere & zeros out substitute credit for facA
        $pdfData = app(TeacherReportPdfService::class)->buildReportData($this->facA, $date, $date, $date, false, 'full');
        $this->assertSame(4, $pdfData['period_summary']['tasks_count']);
        $this->assertSame(3.5, (float) $pdfData['period_summary']['scheduled_hours']);
        $this->assertSame(0.0, (float) $pdfData['period_summary']['credited_hours']);
        $this->assertSame(210, $pdfData['daily_pattern']['pure_class_minutes']);
        $this->assertSame(3.5, (float) $pdfData['weekly_rect_grid']['total_scheduled_hours']);
        $dayEntry = collect($pdfData['weekly_days'])->firstWhere('date', $date);
        $this->assertSame(3.5, (float) $dayEntry['scheduled_hours']);
        $this->assertSame(0.0, (float) $dayEntry['credited_hours']);

        // ReportBuilderService overview deduplicates scheduled_minutes & excludes substitute credit from facA row
        $overview = app(ReportBuilderService::class)->buildOverview($this->admin, [
            'scope' => 'ALL',
            'date_from' => $date,
            'date_to' => $date,
        ]);
        $this->assertSame(210, $overview['headline_kpis']['scheduled_minutes']);
        $this->assertSame(90, $overview['headline_kpis']['credited_minutes']);
        $facARow = collect($overview['tables']['all_faculty_summary'])->firstWhere('faculty_id', $this->facA->id);
        $this->assertSame(4, $facARow['tasks_count']);
        $this->assertSame(3.5, (float) $facARow['scheduled_hours']);
        $this->assertSame(0.0, (float) $facARow['credited_hours']);

        // Single-faculty filter in ReportBuilderService zeros out substitute credit for absent facA
        $facOverview = app(ReportBuilderService::class)->buildOverview($this->admin, [
            'scope' => 'INDIVIDUAL',
            'faculty_id' => $this->facA->id,
            'date_from' => $date,
            'date_to' => $date,
        ]);
        $this->assertSame(210, $facOverview['headline_kpis']['scheduled_minutes']);
        $this->assertSame(0, $facOverview['headline_kpis']['credited_minutes']);

        // Teacher Portal schedule & history exclude ROOM_BREAK and deduplicate overlapping durations
        Sanctum::actingAs($this->teacherUser);
        $this->getJson("/api/v1/teacher/schedule?date={$date}")
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.class_slots_count', 4)
            ->assertJsonPath('data.summary.effective_duty_minutes', 210);

        $histResp = $this->getJson('/api/v1/teacher/history')->assertOk();
        $histDay = collect($histResp->json('data.daily_history'))->firstWhere('date', $date);
        $this->assertSame(4, $histDay['tasks_count']);
        $this->assertSame(3.5, (float) $histDay['scheduled_hours']);
        $this->assertSame(0.0, (float) $histDay['credited_hours']);

        // Floor queue excludes ROOM_BREAK
        Sanctum::actingAs($this->floorUser);
        $floorResp = $this->getJson("/api/v1/floor/queue?date={$date}")->assertOk();
        $floorIds = collect($floorResp->json('data.tasks'))->pluck('id')->all();
        $this->assertNotContains($roomBreak->id, $floorIds);
    }

    public function test_manual_dpr_task_endpoint_persists_unified_slot_fields(): void
    {
        $date = now('Asia/Kolkata')->toDateString();

        Sanctum::actingAs($this->admin);
        $resp = $this->postJson("/api/v1/faculty/{$this->facA->id}/dpr-tasks", [
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_id' => $this->batch->id,
            'short_class_label' => '11th NEET',
            'subject' => 'Physics',
            'topic_name' => 'Rotational Motion L-4',
            'substitute_faculty_id' => $this->facB->id,
            'is_self_study' => true,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '15:00',
            'end_time' => '16:15',
        ])->assertCreated();

        $taskId = (int) $resp->json('data.id');
        $task = FacultyDprTask::query()->findOrFail($taskId);

        $this->assertSame($this->batch->id, $task->batch_id);
        $this->assertSame('NEET Alpha', $task->batch_display);
        $this->assertSame('Rotational Motion L-4', $task->topic_name);
        $this->assertSame($this->facB->id, $task->substitute_faculty_id);
        $this->assertTrue($task->is_self_study);
        $this->assertSame(75, $task->duration_minutes);

        // Verify GET /dpr exposes those unified fields
        $dprResp = $this->getJson("/api/v1/faculty/{$this->facA->id}/dpr?date={$date}")->assertOk();
        $serialized = collect($dprResp->json('data.tasks'))->firstWhere('id', $taskId);
        $this->assertSame($this->batch->id, $serialized['batch_id']);
        $this->assertSame('Rotational Motion L-4', $serialized['topic_name']);
        $this->assertSame($this->facB->id, $serialized['substitute_faculty_id']);
        $this->assertSame('FACB', $serialized['substitute_faculty_code']);
        $this->assertTrue($serialized['is_self_study']);
    }
}
