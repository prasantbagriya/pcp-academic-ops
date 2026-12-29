<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\MonitoringLog;
use App\Models\OperationalPolicy;
use App\Models\TeacherDailyEodReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PlannedLecturesAndDprComplianceReportTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private User $superAdmin;

    private User $floorUser;

    private User $teacherOneUser;

    private Faculty $facOnTime;

    private Faculty $facLate;

    private Faculty $facPartial;

    private Faculty $facNotFilled;

    private Faculty $facOnLeave;

    private Faculty $facSub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road',
            'short_name' => 'PaRC',
            'sort_order' => 1,
        ]);

        $this->superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->save();

        $this->floorUser = User::query()->create([
            'name' => 'Floor PARC',
            'email' => 'floor@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->campus_id = $this->parc->id;
        $this->floorUser->save();

        $this->teacherOneUser = User::query()->create([
            'name' => 'Teacher One',
            'email' => 't1@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherOneUser->role = UserRole::TEACHER;
        $this->teacherOneUser->campus_id = $this->parc->id;
        $this->teacherOneUser->save();

        $this->facOnTime = Faculty::query()->create([
            'user_id' => $this->teacherOneUser->id,
            'faculty_code' => 'FT1',
            'name' => 'Faculty OnTime',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facLate = Faculty::query()->create([
            'faculty_code' => 'FT2',
            'name' => 'Faculty Late',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facPartial = Faculty::query()->create([
            'faculty_code' => 'FT3',
            'name' => 'Faculty Partial',
            'subject' => 'Biology',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facNotFilled = Faculty::query()->create([
            'faculty_code' => 'FT4',
            'name' => 'Faculty NotFilled',
            'subject' => 'Maths',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facOnLeave = Faculty::query()->create([
            'faculty_code' => 'FT5',
            'name' => 'Faculty OnLeave',
            'subject' => 'Botany',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facSub = Faculty::query()->create([
            'faculty_code' => 'FSUB',
            'name' => 'Faculty Substitute',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);

        OperationalPolicy::current()->update([
            'eod_on_time_cutoff' => '21:00',
        ]);
    }

    public function test_batch_planned_vs_taken_reconciles_against_dpr_and_detects_mismatches(): void
    {
        $date = '2026-12-15';

        $plan = DspPlan::query()->create([
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'title' => 'Mechanics DSP',
            'start_date' => $date,
            'total_lectures' => 5,
            'total_planned_days' => 5,
            'status' => 'ACTIVE',
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        for ($i = 1; $i <= 5; $i++) {
            DspLecture::query()->create([
                'dsp_plan_id' => $plan->id,
                'lecture_no' => $i,
                'topic_name' => "Topic {$i}",
                'topic_planned_days' => 1,
                'planned_day_index' => $i,
                'planned_date' => Carbon::parse($date, 'Asia/Kolkata')->addDays($i - 1)->toDateString(),
            ]);
        }

        // 1. HELD regular + EOD COMPLETED (exact match)
        $t1 = FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->floorUser->id,
            'credit_faculty_id' => $this->facOnTime->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
            'credit_minutes' => 80,
            'teacher_arrived_on_time' => true,
        ]);
        EodTeachingLog::query()->create([
            'dpr_task_id' => $t1->id,
            'faculty_id' => $this->facOnTime->id,
            'dsp_plan_id' => $plan->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Kinematics',
            'lecture_no' => 'L1',
            'dsp_completed_lecture_no' => 1,
            'submitted_at' => Carbon::parse("{$date} 19:00:00", 'Asia/Kolkata'),
        ]);

        // 2. HELD substitute, NO EOD (mismatch: HELD_NO_EOD)
        $t2 = FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t2->id,
            'logged_by_user_id' => $this->floorUser->id,
            'credit_faculty_id' => $this->facSub->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
            'credit_minutes' => 80,
            'substitute_faculty_id' => $this->facSub->id,
            'teacher_arrived_on_time' => true,
        ]);

        // 3. NAHI_HUA, yet EOD COMPLETED (mismatch: EOD_NOT_HELD)
        $t3 = FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '11:00:00',
            'end_time' => '12:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t3->id,
            'logged_by_user_id' => $this->floorUser->id,
            'credit_faculty_id' => $this->facOnTime->id,
            'status' => MonitoringStatus::NAHI_HUA->value,
            'hui_activity' => 'AS_SCHEDULED',
            'credit_minutes' => 0,
            'teacher_arrived_on_time' => false,
        ]);
        EodTeachingLog::query()->create([
            'dpr_task_id' => $t3->id,
            'faculty_id' => $this->facOnTime->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Error Entry',
            'submitted_at' => Carbon::parse("{$date} 19:15:00", 'Asia/Kolkata'),
        ]);

        // 4. CHHUTTI (no EOD)
        $t4 = FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '13:40:00',
            'end_time' => '15:00:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t4->id,
            'logged_by_user_id' => $this->floorUser->id,
            'credit_faculty_id' => $this->facOnTime->id,
            'status' => MonitoringStatus::CHHUTTI->value,
            'hui_activity' => 'AS_SCHEDULED',
            'credit_minutes' => 0,
            'teacher_arrived_on_time' => false,
        ]);

        // 5. PENDING (no monitoring log)
        FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '15:10:00',
            'end_time' => '16:30:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        Sanctum::actingAs($this->superAdmin);
        $res = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk()
            ->json('data.tables.batch_planned_vs_taken');

        $this->assertTrue($res['summary']['all_reconciled']);
        $row = collect($res['rows'])->firstWhere('batch_display', 'NEET-A1');
        $this->assertNotNull($row);
        $this->assertSame('DSP', $row['planned_source']);
        $this->assertSame(1, $row['dsp_planned_in_range']);
        $this->assertSame(5, $row['ocs_scheduled_lectures']);
        $this->assertSame(2, $row['dpr_held_count']);
        $this->assertSame(1, $row['held_regular_count']);
        $this->assertSame(1, $row['held_substitute_count']);
        $this->assertSame(1, $row['dpr_not_held_count']);
        $this->assertSame(1, $row['dpr_leave_count']);
        $this->assertSame(1, $row['dpr_pending_count']);
        $this->assertSame(5, $row['dpr_status_sum']);
        $this->assertTrue($row['dpr_reconciled']);
        $this->assertSame(2, $row['eod_completed_count']);
        $this->assertSame(1, $row['held_without_eod_count']);
        $this->assertSame(1, $row['eod_without_held_count']);
        $this->assertSame(2, $row['status_mismatch_count']);
        $this->assertSame(1, $row['dsp_completed_lecture_no']);

        $csvRes = $this->get("/api/v1/reports/export-csv?report_type=batch_planned_vs_taken&batch_display=NEET-A1&date_from={$date}&date_to={$date}")
            ->assertOk();
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('NEET-A1', $csvContent);
        $this->assertStringContainsString('dpr_held_count', $csvContent);
    }

    public function test_daily_dpr_compliance_classifies_all_five_buckets_and_respects_configurable_cutoff(): void
    {
        $date = '2026-12-15';
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 22, 15, 0, 'Asia/Kolkata'));
        try {

        // Faculty 1: 1/1 filled at 20:30 IST (before 21:00 cutoff -> ON_TIME_FILLED)
        $tOnTime = FacultyDprTask::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'B1',
            'subject' => 'Physics',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        EodTeachingLog::query()->create([
            'dpr_task_id' => $tOnTime->id,
            'faculty_id' => $this->facOnTime->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Done early',
            'submitted_at' => Carbon::parse("{$date} 20:30:00", 'Asia/Kolkata'),
        ]);
        TeacherDailyEodReport::query()->create([
            'faculty_id' => $this->facOnTime->id,
            'schedule_date' => $date,
            'faculty_signature' => 'FT1',
            'submitted_by_user_id' => $this->teacherOneUser->id,
            'submitted_at' => Carbon::parse("{$date} 20:30:00", 'Asia/Kolkata'),
        ]);

        // Faculty 2: 1/1 filled at 21:45 IST (after 21:00 cutoff -> LATE_FILLED)
        $tLate = FacultyDprTask::query()->create([
            'faculty_id' => $this->facLate->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'B2',
            'subject' => 'Chemistry',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        EodTeachingLog::query()->create([
            'dpr_task_id' => $tLate->id,
            'faculty_id' => $this->facLate->id,
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Done late',
            'submitted_at' => Carbon::parse("{$date} 21:45:00", 'Asia/Kolkata'),
        ]);

        // Faculty 3: 1/2 filled (PARTIAL)
        $tP1 = FacultyDprTask::query()->create([
            'faculty_id' => $this->facPartial->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'B3',
            'subject' => 'Biology',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        FacultyDprTask::query()->create([
            'faculty_id' => $this->facPartial->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'B3',
            'subject' => 'Biology',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        EodTeachingLog::query()->create([
            'dpr_task_id' => $tP1->id,
            'faculty_id' => $this->facPartial->id,
            'eod_status' => 'IN_PROCESS',
            'topic_name' => 'Cell',
            'submitted_at' => Carbon::parse("{$date} 18:00:00", 'Asia/Kolkata'),
        ]);

        // Faculty 4: 0/1 filled (NOT_FILLED)
        FacultyDprTask::query()->create([
            'faculty_id' => $this->facNotFilled->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'schedule_date' => $date,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'B4',
            'subject' => 'Maths',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Faculty 5: approved full-day leave (ON_LEAVE)
        FacultyLeave::query()->create([
            'faculty_id' => $this->facOnLeave->id,
            'leave_date' => $date,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'reason' => 'Personal leave',
            'approved_by_user_id' => $this->superAdmin->id,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $report = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk()
            ->json('data.tables.daily_dpr_compliance');

        $this->assertSame('21:00', $report['summary']['cutoff_time']);
        $this->assertSame(1, $report['summary']['on_time_filled_count']);
        $this->assertSame(1, $report['summary']['late_filled_count']);
        $this->assertSame(1, $report['summary']['partial_count']);
        $this->assertSame(1, $report['summary']['not_filled_count']);
        $this->assertSame(1, $report['summary']['on_leave_count']);

        $byCode = collect($report['rows'])->keyBy('faculty_code');
        $this->assertSame('ON_TIME_FILLED', $byCode['FT1']['compliance_bucket']);
        $this->assertTrue($byCode['FT1']['daily_signoff_submitted']);
        $this->assertSame('LATE_FILLED', $byCode['FT2']['compliance_bucket']);
        $this->assertGreaterThan(0, $byCode['FT2']['late_by_minutes']);
        $this->assertSame('PARTIAL', $byCode['FT3']['compliance_bucket']);
        $this->assertSame(1, $byCode['FT3']['filled_count']);
        $this->assertSame(2, $byCode['FT3']['expected_count']);
        $this->assertSame('NOT_FILLED', $byCode['FT4']['compliance_bucket']);
        $this->assertSame('ON_LEAVE', $byCode['FT5']['compliance_bucket']);

        // Update EOD cutoff to 22:00 via Super Admin settings -> FT2 becomes ON_TIME_FILLED!
        $policy = OperationalPolicy::current();
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => $policy->lunch_window_start,
            'lunch_window_end' => $policy->lunch_window_end,
            'mid_break_max_minutes' => $policy->mid_break_max_minutes,
            'lunch_break_late_alert_minutes' => $policy->lunch_break_late_alert_minutes,
            'single_class_late_flag_minutes' => $policy->single_class_late_flag_minutes,
            'weekly_late_days_threshold' => $policy->weekly_late_days_threshold,
            'weekly_late_total_minutes_threshold' => $policy->weekly_late_total_minutes_threshold,
            'eod_on_time_cutoff' => '22:00',
        ])->assertOk()->assertJsonPath('data.eod_on_time_cutoff', '22:00');

        $recheck = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk()
            ->json('data.tables.daily_dpr_compliance');
        $this->assertSame(2, $recheck['summary']['on_time_filled_count']);
        $this->assertSame(0, $recheck['summary']['late_filled_count']);

        // Filtered CSV download
        $csv = $this->get("/api/v1/reports/export-csv?report_type=daily_dpr_compliance&compliance_date={$date}&bucket=NOT_FILLED&date_from={$date}&date_to={$date}")
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('FT4', $csv);
        $this->assertStringNotContainsString('FT1', $csv);

        // Master PDF renders Sections 9 & 10 cleanly
        $this->get("/api/v1/reports/master-pdf?scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Teacher self-isolation: sees only FT1 row
        Sanctum::actingAs($this->teacherOneUser);
            $selfReport = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$date}&date_to={$date}")
                ->assertOk()
                ->json('data.tables.daily_dpr_compliance');
            $this->assertCount(1, $selfReport['rows']);
            $this->assertSame('FT1', $selfReport['rows'][0]['faculty_code']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
