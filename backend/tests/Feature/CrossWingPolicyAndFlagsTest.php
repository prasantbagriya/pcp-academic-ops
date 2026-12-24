<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\NotificationLog;
use App\Models\Room;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CrossWingPolicyAndFlagsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $floorParc;

    private User $floorPirc;

    private User $teacherUser;

    private Faculty $rsz;

    private Campus $parc;

    private Campus $pirc;

    private Building $b4;

    private Building $bPirc;

    private Room $roomParc;

    private Room $roomPirc;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 18, 0, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->floorParc = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $this->floorPirc = User::query()->where('email', 'floor.pirc@pcp.edu')->firstOrFail();

        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->bPirc = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->roomParc = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-01',
            'room_type' => 'CLASSROOM',
        ]);
        $this->roomPirc = Room::query()->create([
            'campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_no' => 'PR-101',
            'room_type' => 'CLASSROOM',
        ]);

        $this->teacherUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'phone' => '9800009322',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'phone' => '9800009322',
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
    }

    public function test_super_admin_can_configure_policy_settings_and_non_admin_is_blocked(): void
    {
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/admin/settings')->assertStatus(403);
        $this->putJson('/api/v1/admin/settings', [])->assertStatus(403);

        Sanctum::actingAs($this->floorParc, [UserRole::FLOOR_INCHARGE->value]);
        $this->putJson('/api/v1/admin/settings', [])->assertStatus(403);

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonPath('data.mid_break_max_minutes', 40)
            ->assertJsonPath('data.single_class_late_flag_minutes', 5)
            ->assertJsonPath('data.weekly_late_days_threshold', 3)
            ->assertJsonPath('data.weekly_late_total_minutes_threshold', 8)
            ->assertJsonPath('data.lunch_break_late_alert_minutes', 5);

        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:45',
            'mid_break_max_minutes' => 45,
            'lunch_break_late_alert_minutes' => 6,
            'single_class_late_flag_minutes' => 4,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 10,
            'weekly_flag_require_both' => true,
        ])->assertOk()
            ->assertJsonPath('data.mid_break_max_minutes', 45)
            ->assertJsonPath('data.lunch_break_late_alert_minutes', 6)
            ->assertJsonPath('data.single_class_late_flag_minutes', 4)
            ->assertJsonPath('data.weekly_flag_require_both', true);
    }

    public function test_cross_wing_break_gives_zero_pre_lunch_credit_and_counts_mid_break_only_in_admin_report(): void
    {
        // Morning class 1 in Wing PaRC (10:00–11:30 = 90m)
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'PaRC Batch 1',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // Gap 11:30–12:10 (40m BEFORE 13:00 lunch) -> MUST give 0m working credit!
        // Morning class 2 in Wing PaRC (12:10–13:00 = 50m)
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'PaRC Batch 2',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '12:10:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 50,
            'status' => 'PUBLISHED',
        ]);

        // Gap 13:00–13:40 (40m mid-day break between PaRC & PiRC) -> MUST give +40m working credit in Admin Panel ONLY!
        // Afternoon class in Wing PiRC (13:40–15:10 = 90m)
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_id' => $this->roomPirc->id,
            'batch_display' => 'PiRC Batch 3',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '13:40:00',
            'end_time' => '15:10:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // 1. Admin Panel & Separate Wing & Break Analysis Report
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $rep = $this->getJson('/api/v1/reports/overview?scope=ALL&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.tables.wing_break_analysis.summary.multi_wing_faculty_count', 1)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_class_minutes', 230)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_pre_lunch_excluded_minutes', 40)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_mid_break_working_minutes', 40)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_admin_working_minutes', 270);

        $row = collect($rep->json('data.tables.wing_break_analysis.rows'))->firstWhere('faculty_id', $this->rsz->id);
        $this->assertTrue($row['is_multi_wing']);
        $this->assertSame(1, $row['cross_wing_hops']);
        $this->assertSame('PARC, PIRC', $row['wings_covered']);

        // Separate CSV report export works cleanly
        $this->get('/api/v1/reports/export-csv?report_type=wing_breaks&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk();

        // 2. Teacher Portal shows ONLY live class minutes (230m, 0 gap credit), and NEVER exposes wing_break_analysis rows
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/teacher/schedule?date=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.summary.effective_duty_minutes', 230)
            ->assertJsonPath('data.summary.gap_credit_minutes', 0);

        $teacherReport = $this->getJson('/api/v1/reports/overview?scope=INDIVIDUAL&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk();
        $this->assertEmpty($teacherReport->json('data.tables.wing_break_analysis.rows'));
        $this->assertNull($teacherReport->json('data.punctuality_governance'));
    }

    public function test_academic_head_late_flags_single_5m_weekly_3d_8m_and_lunch_break_late_notification(): void
    {
        // Day 1 (Mon Dec 7): +3m late (below 5m single threshold)
        $monTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-07',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'Mon Batch',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // Day 2 (Tue Dec 8): +2m late
        $tueTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'Tue Batch',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // Day 3 (Wed Dec 9): +3m late -> Now cumulative Mon+Tue+Wed = 3 days AND 8 total min -> triggers WEEKLY_LATE!
        $wedTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'Wed Batch',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // Also on Thu Dec 10: Morning task + Post-Lunch task starting 13:40 where teacher arrives 13:46 (+6m post-lunch late >= 5m)
        $thuMorning = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomParc->id,
            'batch_display' => 'Thu Morning',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:30:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        $thuPostLunch = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_id' => $this->roomPirc->id,
            'batch_display' => 'Thu Post Lunch',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '13:40:00',
            'end_time' => '15:10:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        Sanctum::actingAs($this->floorParc, [UserRole::FLOOR_INCHARGE->value]);
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 5, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$monTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:03',
        ])->assertOk();
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 30, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$monTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:03',
            'actual_out_time' => '10:30',
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 8, 9, 5, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$tueTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:02',
        ])->assertOk();
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 30, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$tueTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:02',
            'actual_out_time' => '10:30',
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 9, 9, 5, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$wedTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:03',
        ])->assertOk();
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 10, 30, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$wedTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:03',
            'actual_out_time' => '10:30',
        ])->assertOk();

        // Weekly cumulative flag (3 days, 8 min) must be created right on Dec 9!
        $this->assertTrue(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $this->rsz->id)
                ->where('flag_scope', 'WEEKLY_LATE')
                ->where('late_days_count', 3)
                ->where('late_minutes_total', 8)
                ->exists()
        );

        // Thu Morning finishes cleanly
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 11, 35, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$thuMorning->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '11:30',
        ])->assertOk();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 13, 0, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$thuMorning->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '11:30',
            'actual_out_time' => '13:00',
        ])->assertOk();

        // Thu Post-Lunch joins +6m late (13:46 vs 13:40) at PiRC -> triggers SINGLE_LATE + LUNCH_LATE + LUNCH_BREAK_LATE_ALERT notification!
        Sanctum::actingAs($this->floorPirc, [UserRole::FLOOR_INCHARGE->value]);
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 13, 48, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$thuPostLunch->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '13:46',
        ])->assertOk();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 15, 10, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$thuPostLunch->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '13:46',
            'actual_out_time' => '15:10',
        ])->assertOk();

        $this->assertTrue(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $this->rsz->id)
                ->where('flag_scope', 'SINGLE_LATE')
                ->exists()
        );
        $this->assertTrue(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $this->rsz->id)
                ->where('flag_scope', 'LUNCH_LATE')
                ->exists()
        );
        $this->assertTrue(
            NotificationLog::query()
                ->where('faculty_id', $this->rsz->id)
                ->where('event_type', 'LUNCH_BREAK_LATE_ALERT')
                ->exists()
        );

        // Academic Head inspects flags and acknowledges / raises manual flag cleanly
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $flagsRes = $this->getJson('/api/v1/admin/punctuality-flags?date_from=2026-12-07&date_to=2026-12-10')
            ->assertOk();
        $scopes = collect($flagsRes->json('data.persisted_flags'))->pluck('flag_scope')->all();
        $this->assertContains('WEEKLY_LATE', $scopes);
        $this->assertContains('SINGLE_LATE', $scopes);
        $this->assertContains('LUNCH_LATE', $scopes);

        $firstFlagId = $flagsRes->json('data.persisted_flags.0.id');
        $this->postJson("/api/v1/admin/punctuality-flags/{$firstFlagId}/resolve", [
            'status' => 'ACKNOWLEDGED',
            'resolution_note' => 'Discussed with faculty',
        ])->assertOk()->assertJsonPath('data.status', 'ACKNOWLEDGED');
    }
}
