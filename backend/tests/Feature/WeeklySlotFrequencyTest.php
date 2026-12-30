<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\User;
use App\Services\TeacherReportPdfService;
use App\Services\WeeklySlotFrequencyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WeeklySlotFrequencyTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private Building $building;

    private Room $room;

    private Faculty $faculty;

    private User $admin;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2027, 1, 4, 9, 0, 0, 'Asia/Kolkata')); // Monday

        $this->campus = Campus::query()->create([
            'code' => 'PB',
            'name' => 'PB Wing',
            'short_name' => 'PB',
            'is_active' => true,
        ]);
        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PB_MAIN',
            'name' => 'PB Main',
            'is_active' => true,
        ]);
        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => 'PB-01',
            'room_type' => 'CLASSROOM',
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->teacher = User::query()->forceCreate([
            'name' => 'Rahul Sharma',
            'email' => 'rahul@pcp.edu',
            'phone' => '9876543210',
            'password' => Hash::make('Password#12345'),
            'role' => UserRole::TEACHER,
            'campus_id' => $this->campus->id,
            'is_active' => true,
        ]);

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacher->id,
            'faculty_code' => 'RSH',
            'name' => 'Rahul Sharma',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        $this->admin = User::query()->forceCreate([
            'name' => 'Super Admin',
            'email' => 'super@pcp.edu',
            'phone' => '9876543211',
            'password' => Hash::make('Password#12345'),
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ]);
    }

    public function test_formats_iso_days_and_day_rules_cleanly(): void
    {
        $this->assertSame('Mon–Sat', WeeklySlotFrequencyService::formatIsoDaysCompact([1, 2, 3, 4, 5, 6]));
        $this->assertSame('Mon–Fri', WeeklySlotFrequencyService::formatIsoDaysCompact([1, 2, 3, 4, 5]));
        $this->assertSame('Mon, Wed, Fri', WeeklySlotFrequencyService::formatIsoDaysCompact([5, 1, 3]));
        $this->assertSame('Mon–Thu', WeeklySlotFrequencyService::formatIsoDaysCompact([1, 2, 3, 4]));
        $this->assertSame('Tue, Thu', WeeklySlotFrequencyService::formatIsoDaysCompact([2, 4]));
        $this->assertSame('Wed', WeeklySlotFrequencyService::formatIsoDaysCompact([3]));

        $this->assertSame('MON,WED,FRI', WeeklySlotFrequencyService::dayRuleFromDates(['2027-01-04', '2027-01-06', '2027-01-08']));
        $this->assertSame('DAILY', WeeklySlotFrequencyService::dayRuleFromDates(['2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08', '2027-01-09']));
        $this->assertSame('WED', WeeklySlotFrequencyService::dayRuleFromDates(['2027-01-06']));
    }

    public function test_bulk_multi_day_plan_persists_day_rule_and_returns_weekly_frequency_in_dpr_and_upcoming(): void
    {
        Sanctum::actingAs($this->admin);

        // Plan Mon, Wed, Fri in the same week (2027-01-04 Mon, 2027-01-06 Wed, 2027-01-08 Fri)
        $res = $this->postJson("/api/v1/faculty/{$this->faculty->id}/dpr-tasks/bulk-dates", [
            'dates' => ['2027-01-04', '2027-01-06', '2027-01-08'],
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET-A',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:20',
        ]);
        $res->assertCreated()->assertJsonPath('data.created_count', 3);

        $this->assertDatabaseHas('faculty_dpr_tasks', [
            'faculty_id' => $this->faculty->id,
            'schedule_date' => '2027-01-04 00:00:00',
            'day_rule' => 'MON,WED,FRI',
        ]);

        // Add a LUNCH_BREAK on Monday (should have weekly_frequency = null)
        FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-04',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'task_type' => 'LUNCH_BREAK',
            'start_time' => '13:00:00',
            'end_time' => '13:40:00',
            'duration_minutes' => 40,
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'MANUAL_DPR',
        ]);

        // Admin DPR view shows full 3d/wk · Mon, Wed, Fri (including DRAFT planned days)
        $dprRes = $this->getJson("/api/v1/faculty/{$this->faculty->id}/dpr?date=2027-01-04");
        $dprRes->assertOk();
        $tasks = collect($dprRes->json('data.tasks'));
        $classTask = $tasks->firstWhere('task_type', 'OFFLINE_CLASS');
        $lunchTask = $tasks->firstWhere('task_type', 'LUNCH_BREAK');

        $this->assertSame(3, $classTask['weekly_frequency']['days_count']);
        $this->assertSame('3d/wk · Mon, Wed, Fri', $classTask['weekly_frequency']['badge_label']);
        $this->assertSame(['2027-01-04', '2027-01-06', '2027-01-08'], $classTask['weekly_frequency']['dates']);
        $this->assertNull($lunchTask['weekly_frequency']);

        // Upcoming planned endpoint returns the exact same weekly frequency
        $upRes = $this->getJson("/api/v1/faculty/{$this->faculty->id}/upcoming-schedule?date_from=2027-01-04&date_to=2027-01-10");
        $upRes->assertOk();
        $firstUp = $upRes->json('data.days.0.tasks.0');
        $this->assertSame('3d/wk · Mon, Wed, Fri', $firstUp['weekly_frequency']['badge_label']);

        // PDF report data exposes weekly frequency map for the daily DPR table
        $pdfData = app(TeacherReportPdfService::class)->buildReportData($this->faculty, '2027-01-04');
        $this->assertArrayHasKey((int) $classTask['id'], $pdfData['daily_weekly_frequency']);
        $this->assertSame('3d/wk · Mon, Wed, Fri', $pdfData['daily_weekly_frequency'][(int) $classTask['id']]['badge_label']);
    }

    public function test_teacher_self_view_does_not_leak_draft_or_far_future_days_in_weekly_frequency(): void
    {
        // Monday PUBLISHED, Tuesday DRAFT, Friday PUBLISHED
        FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-04',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET-A',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-05',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET-A',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'MANUAL_DPR',
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-08',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET-A',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'MANUAL_DPR',
        ]);

        Sanctum::actingAs($this->teacher);
        $teacherRes = $this->getJson('/api/v1/teacher/schedule?date=2027-01-04');
        $teacherRes->assertOk();
        $tTask = $teacherRes->json('data.tasks.0');

        // Because today is Mon 2027-01-04 and teacher self view caps at tomorrow (Tue 2027-01-05) and PUBLISHED only:
        $this->assertSame(1, $tTask['weekly_frequency']['days_count']);
        $this->assertSame('1d/wk · Mon', $tTask['weekly_frequency']['badge_label']);
        $this->assertSame(['2027-01-04'], $tTask['weekly_frequency']['dates']);
    }
}
