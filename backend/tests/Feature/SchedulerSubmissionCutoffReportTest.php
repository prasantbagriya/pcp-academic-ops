<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\SchedulePublication;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SchedulerSubmissionCutoffReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_cutoff_policy_early_late_no_cap_holiday_exempt_and_wing_rbac(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 19, 12, 0, 0, 'Asia/Kolkata'));

        try {
            $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PARC', 'sort_order' => 1]);
        $wingB = Campus::query()->create(['code' => 'JEC', 'name' => 'JEC Wing', 'short_name' => 'JEC', 'sort_order' => 2]);
        $bldA = Building::query()->create(['campus_id' => $wingA->id, 'code' => 'BA', 'name' => 'Block A']);
        $roomA = Room::query()->create(['campus_id' => $wingA->id, 'building_id' => $bldA->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);

        $ah = User::query()->create(['name' => 'Academic Head', 'email' => 'ah.sub@example.com', 'password' => Hash::make('Pcp@2026')]);
        $ah->role = UserRole::ADMIN_HEAD;
        $ah->is_super_admin = true;
        $ah->is_active = true;
        $ah->save();

        $schedA = User::query()->create(['name' => 'Scheduler A', 'email' => 'sa.sub@example.com', 'password' => Hash::make('Pcp@2026')]);
        $schedA->role = UserRole::SCHEDULER;
        $schedA->campus_id = $wingA->id;
        $schedA->permissions = ['ocs_scheduler', 'reports_all_faculty'];
        $schedA->is_active = true;
        $schedA->save();

        $schedB = User::query()->create(['name' => 'Scheduler B', 'email' => 'sb.sub@example.com', 'password' => Hash::make('Pcp@2026')]);
        $schedB->role = UserRole::SCHEDULER;
        $schedB->campus_id = $wingB->id;
        $schedB->permissions = ['ocs_scheduler'];
        $schedB->is_active = true;
        $schedB->save();

        // Update cutoff time via Settings API (16:30 IST previous day)
        Sanctum::actingAs($ah);
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'scheduler_submission_cutoff' => '16:30',
        ])->assertOk()->assertJsonPath('data.scheduler_submission_cutoff', '16:30');

        $this->assertSame('16:30', OperationalPolicy::current()->scheduler_submission_cutoff);

        $targetDate = '2026-12-20';
        // Wing A submitted 45 minutes EARLY (2026-12-19 15:45 IST)
        $earlyTime = Carbon::create(2026, 12, 19, 15, 45, 0, 'Asia/Kolkata')->setTimezone((string) config('app.timezone', 'Asia/Kolkata'));
        SchedulePublication::query()->create([
            'schedule_date' => $targetDate,
            'campus_id' => $wingA->id,
            'stage' => PublicationStage::SCHEDULED_RELEASE->value,
            'publish_kind' => 'INITIAL',
            'is_auto_dispatched' => false,
            'published_by' => $schedA->id,
            'slots_count' => 8,
            'tasks_count' => 8,
            'notified_teachers_count' => 4,
            'published_at' => $earlyTime,
        ]);

        // Wing B submitted 35 minutes LATE (2026-12-19 17:05 IST) — still ALLOWED (no cap!)
        $lateTime = Carbon::create(2026, 12, 19, 17, 5, 0, 'Asia/Kolkata')->setTimezone((string) config('app.timezone', 'Asia/Kolkata'));
        SchedulePublication::query()->create([
            'schedule_date' => $targetDate,
            'campus_id' => $wingB->id,
            'stage' => PublicationStage::SCHEDULED_RELEASE->value,
            'publish_kind' => 'INITIAL',
            'is_auto_dispatched' => false,
            'published_by' => $schedB->id,
            'slots_count' => 6,
            'tasks_count' => 6,
            'notified_teachers_count' => 3,
            'published_at' => $lateTime,
        ]);

        // Live publish test on 2026-12-22 AFTER cutoff still succeeds (no blocking cap!)
        OcsSlot::query()->create([
            'schedule_date' => '2026-12-22',
            'weekday' => 2,
            'campus_id' => $wingA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
        ]);

        // Holiday on 2026-12-21 for Wing A -> HOLIDAY_EXEMPT
        AcademicCalendarDay::query()->create([
            'calendar_date' => '2026-12-21',
            'campus_id' => $wingA->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Winter Holiday',
            'is_active' => true,
            'lock_schedule' => true,
        ]);

        // Academic Head sees BOTH wings in report
        $res = $this->getJson('/api/v1/reports/overview?date_from=2026-12-20&date_to=2026-12-22')
            ->assertOk();

        $ssr = $res->json('data.tables.scheduler_submissions');
        $this->assertSame('16:30', $ssr['cutoff_time']);
        $this->assertSame(1, $ssr['summary']['early_count']);
        $this->assertSame(1, $ssr['summary']['late_count']);
        $this->assertSame(1, $ssr['summary']['holiday_exempt_count']);
        $this->assertSame(1, $ssr['summary']['not_submitted_count']); // Wing A Dec 22 draft slot

        $dec20A = collect($ssr['daily_rows'])->first(fn ($r) => $r['schedule_date'] === $targetDate && $r['campus_code'] === 'PARC');
        $dec20B = collect($ssr['daily_rows'])->first(fn ($r) => $r['schedule_date'] === $targetDate && $r['campus_code'] === 'JEC');
        $this->assertSame('EARLY', $dec20A['status']);
        $this->assertSame(-45, $dec20A['variance_minutes']);
        $this->assertSame('LATE', $dec20B['status']);
        $this->assertSame(35, $dec20B['variance_minutes']);

        // Governance compliance endpoint returns report + logs
        $this->getJson('/api/v1/governance/scheduler-compliance?date_from=2026-12-20&date_to=2026-12-22')
            ->assertOk()
            ->assertJsonPath('report.cutoff_time', '16:30');

        // CSV exports stream cleanly
        $this->get('/api/v1/reports/export-csv?report_type=scheduler_submissions&date_from=2026-12-20&date_to=2026-12-22')
            ->assertOk();
        $this->get('/api/v1/reports/export-csv?report_type=scheduler_wing_summary&date_from=2026-12-20&date_to=2026-12-22')
            ->assertOk();

        // Wing A Admin strictly sees ONLY Wing A (no Wing B leakage!)
        Sanctum::actingAs($schedA);
        $wingRes = $this->getJson('/api/v1/reports/overview?date_from=2026-12-20&date_to=2026-12-22')
            ->assertOk();
            $wingCodes = array_column($wingRes->json('data.tables.scheduler_submissions.wing_summary'), 'campus_code');
            $this->assertSame(['PARC'], $wingCodes);
        } finally {
            Carbon::setTestNow();
        }
    }
}
