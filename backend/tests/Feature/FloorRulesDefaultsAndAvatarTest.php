<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FloorRulesDefaultsAndAvatarTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $buildingUser;

    private User $floorUser;

    private User $teacherUser;

    private Faculty $faculty;

    private Campus $parc;

    private Building $b4;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-01',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => 'Ground Floor',
        ]);

        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->floorUser = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $this->floorUser->assigned_building_id = $this->b4->id;
        $this->floorUser->save();

        $this->buildingUser = new User([
            'name' => 'B4 Building Incharge',
            'email' => 'bi.b4@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->buildingUser->role = UserRole::BUILDING_INCHARGE;
        $this->buildingUser->campus_id = $this->parc->id;
        $this->buildingUser->assigned_building_id = $this->b4->id;
        $this->buildingUser->save();
        $this->buildingUser->assignedBuildings()->sync([$this->b4->id]);

        $this->teacherUser = new User([
            'name' => 'Teacher Bio',
            'email' => 'teacher.bio@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '7001',
            'faculty_code' => 'TBIO',
            'name' => 'Teacher Bio',
            'subject' => 'Biology',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_floor_cannot_edit_completed_slot_and_30m_entry_exit_deadline_is_configurable_by_super_admin(): void
    {
        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Target',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // 1. Entry at 08:35 fails under default 30m window (08:30 cutoff)
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 8, 35, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:02',
        ])->assertStatus(423)
            ->assertJsonPath('miss_type', 'MISSED_ENTRY')
            ->assertJsonPath('can_escalate', true);

        // 2. Super Admin increases floor submission window to 45 minutes in settings -> Entry at 08:35 succeeds
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 1441,
        ])->assertStatus(422);

        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 1440,
        ])->assertOk()->assertJsonPath('data.floor_submission_window_minutes', 1440);

        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 45,
        ])->assertOk()->assertJsonPath('data.floor_submission_window_minutes', 45);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:02',
        ])->assertOk();

        // 3. Complete Exit at 09:25 (inside 45m exit window) -> Immediately Locked for Floor Manager!
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 9, 25, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:02',
            'actual_out_time' => '09:20',
        ])->assertOk()->assertJsonPath('data.is_locked', true);

        // Any edit attempt immediately after completion MUST return 423 even inside exit window
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => MonitoringStatus::NAHI_HUA->value,
            'hui_activity' => HuiActivity::SELF_STUDY->value,
        ])->assertStatus(423);
    }

    public function test_missed_window_escalates_to_building_incharge_records_permanent_floor_default_protects_teacher_and_issues_warning(): void
    {
        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Morning',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // Clock is 10:15 (missed 08:30 entry deadline!)
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 10, 15, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);

        // Submitting WITHOUT floor_miss_reason after 30m deadline is rejected (423)
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:00',
            'actual_out_time' => '09:20',
        ])->assertStatus(423)
            ->assertJsonPath('miss_type', 'MISSED_ENTRY');

        // Floor Manager submits WITH mandatory miss reason -> Teacher attendance AUTO-APPLIES immediately (NO BI approval needed!),
        // slot is immediately locked for Floor Manager, AND permanent Floor Default is recorded!
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:00',
            'actual_out_time' => '09:20',
            'floor_miss_reason' => 'Handled emergency classroom projector issue on 2nd floor',
        ])->assertOk()
            ->assertJsonPath('approval_mode', 'AUTO_APPLIED_WITH_DEFAULT')
            ->assertJsonPath('requires_building_approval', false)
            ->assertJsonPath('floor_defaulted', true)
            ->assertJsonPath('data.floor_defaulted', true)
            ->assertJsonPath('data.credit_minutes', 80)
            ->assertJsonPath('data.credit_faculty_id', $this->faculty->id)
            ->assertJsonPath('data.is_locked', true);

        // Floor Manager cannot edit completed late submission
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'NAHI_HUA',
            'hui_activity' => 'SELF_STUDY',
            'floor_miss_reason' => 'Trying to edit later',
        ])->assertStatus(423);

        // BEFORE any Building Incharge action, Teacher ALREADY sees clean 80m attendance and can raise Resolution!
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/reports/overview?scope=INDIVIDUAL&date_from=2026-12-09&date_to=2026-12-09')
            ->assertOk()
            ->assertJsonPath('data.headline_kpis.held_tasks', 1)
            ->assertJsonPath('data.headline_kpis.late_arrivals_count', 0);

        // Building Incharge immediately sees permanent Floor Default in Oversight Report (without having to approve!)
        Sanctum::actingAs($this->buildingUser, [UserRole::BUILDING_INCHARGE->value]);
        $oversight = $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-09&date_to=2026-12-09')
            ->assertOk()
            ->assertJsonPath('data.kpis.floor_defaults_count', 1)
            ->assertJsonPath('data.floor_default_events.0.floor_default_type', 'MISSED_ENTRY');

        $this->assertLessThan(100.0, (float) $oversight->json('data.kpis.compliance_rate_pct'));

        // Building Incharge issues warning to Floor Manager based on their report default
        $warnRes = $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $this->floorUser->id,
            'dpr_task_id' => $task->id,
            'building_id' => $this->b4->id,
            'category' => 'MISSED_ENTRY',
            'reason' => 'Missed 30-min entry deadline on B4-01 Morning NEET batch',
        ])->assertCreated();
        $warningId = (int) $warnRes->json('data.id');

        // Floor Manager sees own default in their Floor Report + active Warning and acknowledges it
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-09&date_to=2026-12-09')
            ->assertOk()
            ->assertJsonPath('data.kpis.floor_defaults_count', 1)
            ->assertJsonPath('data.kpis.warnings_issued_count', 1);

        $this->getJson('/api/v1/floor/warnings')
            ->assertOk()
            ->assertJsonPath('data.open_count', 1);

        $this->postJson("/api/v1/floor/warnings/{$warningId}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.status', 'ACKNOWLEDGED');

        // Teacher still raises Resolution normally
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $task->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Class ended at 09:22 instead of 09:20',
            'requested_out_time' => '09:22',
        ])->assertCreated();
    }

    public function test_compressed_profile_photo_under_20kb_accepted_and_over_20kb_rejected(): void
    {
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        // Valid 1x1 PNG (~67 bytes, well under 20 KB)
        $validPng1x1 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $this->postJson('/api/v1/profile/avatar', [
            'avatar_data' => $validPng1x1,
        ])->assertOk()
            ->assertJsonPath('data.avatar_url', $validPng1x1);

        // /auth/me & /profile expose avatar_url cleanly
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.avatar_url', $validPng1x1);

        // Reject payload strictly exceeding 20 KB (20,480 raw bytes)
        $oversizeBinary = str_repeat('A', 21000);
        $oversizeDataUrl = 'data:image/jpeg;base64,'.base64_encode($oversizeBinary);
        $this->postJson('/api/v1/profile/avatar', [
            'avatar_data' => $oversizeDataUrl,
        ])->assertStatus(422);

        // Delete avatar clears it cleanly
        $this->deleteJson('/api/v1/profile/avatar')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);
    }

    public function test_not_held_requires_no_times_clears_sent_times_and_renders_not_attended_in_teacher_report(): void
    {
        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Morning',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 9, 8, 10, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);

        // Even if times or arrival flags are sent, NAHI_HUA forces them null/false & 0 credit
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'NAHI_HUA',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:05',
            'actual_out_time' => '09:20',
            'teacher_arrived_on_time' => true,
            'remark' => 'Teacher did not conduct class',
        ])->assertOk()
            ->assertJsonPath('data.status', 'NAHI_HUA')
            ->assertJsonPath('data.actual_in_time', null)
            ->assertJsonPath('data.actual_out_time', null)
            ->assertJsonPath('data.teacher_arrived_on_time', false)
            ->assertJsonPath('data.late_room_join_minutes', 0)
            ->assertJsonPath('data.credit_minutes', 0)
            ->assertJsonPath('data.is_locked', true);

        // Verify real TeacherReportPdfService + Blade render shows NOT ATTENDED (badge-warn, NO In/Out line, NOT raw NAHI_HUA)
        $reportData = app(\App\Services\TeacherReportPdfService::class)->buildReportData(
            $this->faculty->fresh(),
            '2026-12-09',
            '2026-12-09',
            '2026-12-09',
            true
        );
        $html = view('pdf.teacher_report', $reportData)->render();

        $this->assertStringContainsString('NOT ATTENDED', $html);
        $this->assertStringContainsString('badge-warn', $html);
        $this->assertStringNotContainsString('badge-ok">NAHI_HUA', $html);
        $this->assertStringNotContainsString('In: — /', $html);
    }
}
