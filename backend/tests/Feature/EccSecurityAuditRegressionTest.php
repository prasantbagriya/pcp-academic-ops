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
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\SupportDesk\Services\SupportDeskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class EccSecurityAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $wingAdminParc;

    private User $floorParc;

    private User $buildingIncharge;

    private User $teacherA;

    private Campus $parc;

    private Campus $pirc;

    private Building $b4;

    private Building $bPirc;

    private Room $roomB409;

    private Room $roomPirc1;

    private Faculty $facParc;

    private Faculty $facPirc;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->floorParc = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->bPirc = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->roomB409 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-09',
            'room_type' => 'CLASSROOM',
            'floor_number' => 0,
            'floor_label' => 'Ground Floor',
            'is_active' => true,
        ]);

        $this->roomPirc1 = Room::query()->create([
            'campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_no' => 'PB-101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->wingAdminParc = new User([
            'name' => 'PaRC Wing Scheduler',
            'email' => 'wing.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->wingAdminParc->role = UserRole::SCHEDULER;
        $this->wingAdminParc->campus_id = $this->parc->id;
        $this->wingAdminParc->permissions = [
            'ocs_scheduler',
            'faculty_dpr',
            'reports_all_faculty',
            'notices_dispatch',
            'resolutions_approval',
            'audit_alerts',
        ];
        $this->wingAdminParc->save();

        $this->buildingIncharge = new User([
            'name' => 'Devendra BI',
            'email' => 'bi.b4@pcp.edu',
            'password' => 'Pcp@2026',
            'department' => null,
        ]);
        $this->buildingIncharge->role = UserRole::BUILDING_INCHARGE;
        $this->buildingIncharge->campus_id = $this->parc->id;
        $this->buildingIncharge->assigned_building_id = $this->b4->id;
        $this->buildingIncharge->save();

        $this->teacherA = new User([
            'name' => 'Teacher One',
            'email' => 'teach.one@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherA->role = UserRole::TEACHER;
        $this->teacherA->campus_id = $this->parc->id;
        $this->teacherA->save();

        $this->facParc = Faculty::query()->create([
            'user_id' => $this->teacherA->id,
            'emp_code' => '7001',
            'faculty_code' => 'TP1',
            'name' => 'Teacher One',
            'home_campus_id' => $this->parc->id,
            'subject' => 'Physics',
        ]);

        $uPircTeacher = new User([
            'name' => 'Teacher Two PiRC',
            'email' => 'teach.pirc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $uPircTeacher->role = UserRole::TEACHER;
        $uPircTeacher->campus_id = $this->pirc->id;
        $uPircTeacher->save();

        $this->facPirc = Faculty::query()->create([
            'user_id' => $uPircTeacher->id,
            'emp_code' => '7002',
            'faculty_code' => 'TP2',
            'name' => 'Teacher Two PiRC',
            'home_campus_id' => $this->pirc->id,
            'subject' => 'Chemistry',
        ]);
    }

    public function test_building_incharge_and_platform_owner_profile_do_not_crash(): void
    {
        Sanctum::actingAs($this->buildingIncharge, [UserRole::BUILDING_INCHARGE->value]);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.department', 'Building & Campus Oversight');

        $owner = app(SupportDeskService::class)->ensureOwnerAccount();
        $owner->update(['department' => null]);

        Sanctum::actingAs($owner, [UserRole::PLATFORM_OWNER->value]);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.department', 'Technical Support Desk');
    }

    public function test_platform_owner_isolation_blocks_toggle_destroy_and_academic_feeds(): void
    {
        $owner = app(SupportDeskService::class)->ensureOwnerAccount();

        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson("/api/v1/admin/users/{$owner->id}/toggle-active", ['is_active' => false])->assertStatus(403);
        $this->deleteJson("/api/v1/admin/users/{$owner->id}")->assertStatus(403);
        $this->getJson("/api/v1/profiles/user/{$owner->id}")->assertStatus(403);
        $this->putJson("/api/v1/profiles/user/{$owner->id}", ['department' => 'Hack'])->assertStatus(403);

        Sanctum::actingAs($owner, [UserRole::PLATFORM_OWNER->value]);
        $this->getJson('/api/v1/notifications')->assertStatus(403);
        $this->getJson('/api/v1/meta/bootstrap')->assertStatus(403);
    }

    public function test_floor_monitoring_rules_block_premature_invalid_out_time_and_overlapping_room_entry(): void
    {
        $nowIst = Carbon::create(2026, 12, 9, 9, 35, 0, 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        $today = $nowIst->toDateString();

        $overlapPrior = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 120,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $overlappingNext = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPirc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30:00',
            'end_time' => '11:00:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $farLaterTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '15:00:00',
            'end_time' => '16:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // Pre-assign substitute via Academic Head / Task setup (Floor Incharge cannot freely assign substitutes).
        $overlapPrior->update(['substitute_faculty_id' => $this->facPirc->id]);

        Sanctum::actingAs($this->floorParc, [UserRole::FLOOR_INCHARGE->value]);

        // Prior task (08:00-10:00) Entry must be submitted within 30m window (e.g. 08:05)
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 8, 5, 0, 'Asia/Kolkata'));

        // Floor Incharge trying to assign a DIFFERENT substitute must be blocked (403)
        $this->postJson("/api/v1/floor/dpr-tasks/{$overlapPrior->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facParc->id,
            'actual_in_time' => '08:00',
        ])->assertStatus(403);

        $this->postJson("/api/v1/floor/dpr-tasks/{$overlapPrior->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facPirc->id,
            'actual_in_time' => '08:00',
        ])->assertOk();

        Carbon::setTestNow($nowIst);

        // >10m prestart blocked on both log & mark-waiting
        $this->postJson("/api/v1/floor/dpr-tasks/{$farLaterTask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
        ])->assertStatus(422);

        $this->postJson("/api/v1/floor/dpr-tasks/{$farLaterTask->id}/mark-waiting", [
            'reason' => 'Too early',
        ])->assertStatus(422);

        // Overlapping prior task in same room (08:00-10:00) without Exit blocks 09:30 task!
        $this->postJson("/api/v1/floor/dpr-tasks/{$overlappingNext->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '09:30',
        ])->assertStatus(422);

        // Close overlapping prior with out_time <= in_time must return 422 (no free full-duration credit)
        $this->postJson("/api/v1/floor/dpr-tasks/{$overlapPrior->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facPirc->id,
            'actual_in_time' => '08:00',
            'actual_out_time' => '07:55',
        ])->assertStatus(422);

        // Close overlapping prior properly with ARRANGEMENT substitute; verify queue exposes substitute_faculty_id
        $this->postJson("/api/v1/floor/dpr-tasks/{$overlapPrior->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facPirc->id,
            'actual_in_time' => '08:00',
            'actual_out_time' => '09:28',
        ])->assertOk();

        $queueRes = $this->getJson("/api/v1/floor/queue?date={$today}&include_completed=1")->assertOk();
        $loggedRow = collect($queueRes->json('data.tasks'))->firstWhere('id', $overlapPrior->id);
        $this->assertSame($this->facPirc->id, $loggedRow['monitoring_log']['substitute_faculty_id'] ?? null);

        // Non-floor role (Scheduler) cannot invoke mark-waiting even with floor_manager permission
        $this->wingAdminParc->permissions = array_merge($this->wingAdminParc->permissions ?? [], ['floor_manager']);
        $this->wingAdminParc->save();
        Sanctum::actingAs($this->wingAdminParc, [UserRole::SCHEDULER->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$overlappingNext->id}/mark-waiting", ['reason' => 'Test'])->assertStatus(403);
    }

    public function test_teacher_eod_idor_and_wing_admin_isolation_are_enforced(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 14, 0, 0, 'Asia/Kolkata'));
        $today = now('Asia/Kolkata')->toDateString();

        $parcTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OTHER_DUTY->value,
            'batch_display' => '=CMD("calc")',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $pircTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPirc->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_id' => $this->roomPirc1->id,
            'task_type' => TaskType::OTHER_DUTY->value,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // Floor Incharge given teacher_portal permission still cannot submit another teacher's EOD
        $this->floorParc->permissions = ['floor_manager', 'teacher_portal'];
        $this->floorParc->save();
        Sanctum::actingAs($this->floorParc, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$parcTask->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Unauthorized Overwrite',
            'lecture_no' => 'L1',
        ])->assertStatus(403);

        // Wing Admin cannot delete manual DPR task, dispatch notice, flag, export PDF, or force-replace logged slots cross-wing
        Sanctum::actingAs($this->wingAdminParc, [UserRole::SCHEDULER->value]);
        $this->deleteJson("/api/v1/dpr-tasks/{$pircTask->id}")->assertStatus(403);
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facPirc->id,
            'notice_date' => $today,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Cross wing test',
            'message' => 'Should be forbidden for wing admin.',
        ])->assertStatus(403);
        $this->postJson('/api/v1/admin/punctuality-flags', [
            'faculty_id' => $this->facPirc->id,
            'flag_scope' => 'MANUAL',
            'flag_date' => $today,
            'trigger_reason' => 'Cross wing forbidden test',
        ])->assertStatus(403);
        $this->get("/api/v1/faculty/{$this->facPirc->id}/report-pdf?date={$today}")->assertStatus(403);

        $parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $today,
            'target_date' => '2026-12-10',
            'ocs_division_id' => $parcDiv->id,
            'force_replace_logged' => true,
        ])->assertStatus(403);

        // Wing Admin Floor Accountability oversight excludes PiRC building completely
        $oversightRes = $this->getJson("/api/v1/reports/floor-building?date_from={$today}&date_to={$today}")->assertOk();
        $buildingCodes = collect($oversightRes->json('data.building_summary'))->pluck('building_code')->all();
        $this->assertNotContains($this->bPirc->code, $buildingCodes);

        // CSV Export sanitizes formula-injection values starting with "="
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $csvRes = $this->get("/api/v1/reports/export-csv?report_type=daily&date_from={$today}&date_to={$today}");
        $csvRes->assertOk();
        $content = $csvRes->streamedContent();
        $this->assertStringContainsString("'=CMD(", $content);
    }

    public function test_teacher_defaults_to_today_and_locks_future_dates_until_next_day(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 10, 0, 0, 'Asia/Kolkata'));

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'Yesterday Batch',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'Today Batch 9 Dec',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'Tomorrow Batch 10 Dec',
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'Tomorrow Draft Hidden',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-11',
            'faculty_id' => $this->facParc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => 'Locked Day After 11 Dec',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->teacherA, [UserRole::TEACHER->value]);

        // On Dec 9: default schedule shows Dec 9 (NOT Dec 8)
        $todayRes = $this->getJson('/api/v1/teacher/schedule')
            ->assertOk()
            ->assertJsonPath('data.schedule_date', '2026-12-09')
            ->assertJsonPath('data.future_locked', false);
        $this->assertSame('Today Batch 9 Dec', $todayRes->json('data.tasks.0.batch_display'));

        // Teacher CAN inspect past Dec 8 schedule
        $pastRes = $this->getJson('/api/v1/teacher/schedule?date=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.future_locked', false);
        $this->assertSame('Yesterday Batch', $pastRes->json('data.tasks.0.batch_display'));

        // Teacher CAN view tomorrow (Dec 10) PUBLISHED schedule & daily pattern read-only, while DRAFT tomorrow slots stay hidden
        $tomorrowRes = $this->getJson('/api/v1/teacher/schedule?date=2026-12-10')
            ->assertOk()
            ->assertJsonPath('data.future_locked', false)
            ->assertJsonPath('data.is_tomorrow_preview', true)
            ->assertJsonPath('data.eod_window.can_edit_eod', false)
            ->assertJsonCount(1, 'data.tasks');
        $this->assertSame('Tomorrow Batch 10 Dec', $tomorrowRes->json('data.tasks.0.batch_display'));
        $this->assertNotEmpty($tomorrowRes->json('data.daily_pattern.blocks'));

        // Day after tomorrow (Dec 11+) & its PDF remain strictly locked until 1 day prior
        $this->getJson('/api/v1/teacher/schedule?date=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.future_locked', true)
            ->assertJsonCount(0, 'data.tasks');

        $this->getJson('/api/v1/teacher/report-pdf?date=2026-12-11')->assertStatus(422);

        $histDates = collect($this->getJson('/api/v1/teacher/history')->assertOk()->json('data.daily_history'))
            ->pluck('date')
            ->all();
        $this->assertContains('2026-12-09', $histDates);
        $this->assertNotContains('2026-12-10', $histDates);

        $metaDates = $this->getJson('/api/v1/meta/bootstrap')->assertOk()->json('data.available_dates');
        $this->assertNotContains('2026-12-10', $metaDates);

        // Once clock reaches Dec 10: Dec 10 automatically becomes default & visible
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 8, 30, 0, 'Asia/Kolkata'));
        $nextDayRes = $this->getJson('/api/v1/teacher/schedule')
            ->assertOk()
            ->assertJsonPath('data.schedule_date', '2026-12-10')
            ->assertJsonPath('data.future_locked', false);
        $this->assertSame('Tomorrow Batch 10 Dec', $nextDayRes->json('data.tasks.0.batch_display'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
