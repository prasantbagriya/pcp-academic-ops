<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FloorInchargeWarning;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\PunctualityObjection;
use App\Models\Room;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\LegacyDprExcelImporter;
use App\Services\PunctualityGovernanceService;
use App\Services\ReportBuilderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class ComprehensiveOpsAuditAndExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private Campus $pirc;

    private Building $b4;

    private Building $b5;

    private Building $p1;

    private Room $roomB401;

    private Room $roomB402;

    private Room $roomB501;

    private Room $roomP101;

    private Faculty $facA;

    private Faculty $facB;

    private OcsDivision $divParc;

    private User $floorUser;

    private User $buildingIncharge;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('role', UserRole::ADMIN_HEAD->value)->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $this->p1 = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->roomB401 = Room::query()->firstOrCreate(
            ['building_id' => $this->b4->id, 'room_no' => 'B4-01'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_label' => 'GROUND FLOOR']
        );
        $this->roomB402 = Room::query()->firstOrCreate(
            ['building_id' => $this->b4->id, 'room_no' => 'B4-02'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_label' => '1ST FLOOR']
        );
        $this->roomB501 = Room::query()->firstOrCreate(
            ['building_id' => $this->b5->id, 'room_no' => 'B5-101'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_label' => '1ST FLOOR']
        );
        $this->roomP101 = Room::query()->firstOrCreate(
            ['building_id' => $this->p1->id, 'room_no' => 'P1-101'],
            ['campus_id' => $this->pirc->id, 'room_type' => 'CLASSROOM', 'floor_label' => '1ST FLOOR']
        );

        $this->divParc = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();

        $uA = new User([
            'name' => 'Alpha Teacher',
            'email' => 'alpha.t@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $uA->role = UserRole::TEACHER;
        $uA->campus_id = $this->parc->id;
        $uA->is_active = true;
        $uA->save();

        $this->facA = Faculty::query()->create([
            'user_id' => $uA->id,
            'emp_code' => '9101',
            'faculty_code' => 'ALPH',
            'name' => 'Alpha Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
        ]);

        $uB = new User([
            'name' => 'Beta Teacher',
            'email' => 'beta.t@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $uB->role = UserRole::TEACHER;
        $uB->campus_id = $this->parc->id;
        $uB->is_active = true;
        $uB->save();

        $this->facB = Faculty::query()->create([
            'user_id' => $uB->id,
            'emp_code' => '9102',
            'faculty_code' => 'BETA',
            'name' => 'Beta Teacher',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->parc->id,
        ]);

        $this->floorUser = new User([
            'name' => 'Floor Ops B4/B5',
            'email' => 'floor.b4b5@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->campus_id = $this->parc->id;
        $this->floorUser->assigned_building_id = $this->b4->id;
        $this->floorUser->is_active = true;
        $this->floorUser->save();
        $this->floorUser->assignedBuildings()->sync([$this->b4->id, $this->b5->id]);

        $this->buildingIncharge = new User([
            'name' => 'BI PaRC Head',
            'email' => 'bi.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->buildingIncharge->role = UserRole::BUILDING_INCHARGE;
        $this->buildingIncharge->campus_id = $this->parc->id;
        $this->buildingIncharge->assigned_building_id = $this->b4->id;
        $this->buildingIncharge->is_active = true;
        $this->buildingIncharge->save();
        $this->buildingIncharge->assignedBuildings()->sync([$this->b4->id, $this->b5->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_comprehensive_time_overlap_blocks_batch_unassigned_non_ocs_and_flags_substitutes(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $date = '2026-12-10';

        $batch = Batch::query()->create([
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->divParc->id,
            'code' => 'NEET_ALPHA_1',
            'name' => 'NEET Alpha 1',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);

        // 1. Create unassigned OCS slot in Room B4-01 at 08:00-09:20
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'batch_id' => $batch->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        // Attempting to book Room B4-01 at 08:30-09:30 with a different teacher/batch fails with 409 due to unassigned slot!
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'faculty_id' => $this->facB->id,
            'batch_display' => 'Other Batch',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:30',
            'end_time' => '09:30',
        ])->assertStatus(409)
            ->assertJsonPath('data.room_clashes.0.faculty_code', 'UNASSIGNED');

        // 2. Same Batch in Room B4-02 at 08:30-09:30 (with facB) fails 409 for Batch Clash, and check-clash detects it too
        $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => $date,
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB402->id,
            'batch_id' => $batch->id,
            'start_time' => '08:30',
            'end_time' => '09:30',
            'task_type' => TaskType::OFFLINE_CLASS->value,
        ])->assertOk()
            ->assertJsonPath('data.has_clash', true)
            ->assertJsonCount(1, 'data.batch_clashes');

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB402->id,
            'faculty_id' => $this->facB->id,
            'batch_id' => $batch->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:30',
            'end_time' => '09:30',
        ])->assertStatus(409);

        // Overriding sets has_batch_clash on synced DPR task
        $overrideRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB402->id,
            'faculty_id' => $this->facB->id,
            'batch_id' => $batch->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:30',
            'end_time' => '09:30',
            'allow_clash' => true,
        ])->assertCreated();
        $this->assertTrue((bool) $overrideRes->json('data.dpr_task.has_batch_clash'));

        // 3. Non-OCS Doubt Clearing room occupancy blocks OCS slot in Room B5-101
        FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->roomB501->id,
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->roomB501->id,
            'faculty_id' => $this->facB->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:15',
            'end_time' => '12:15',
        ])->assertStatus(409);

        // 4. Dry-run Text Set predicts conflicts BEFORE writing
        $dryText = "11:30-12:30 | {$this->divParc->code} | B5 | B5-101 | BETA | OFFLINE_CLASS | Test Batch | 11th | Physics | PARC | #NEW";
        $dryRes = $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => $date,
            'raw_text' => $dryText,
            'ocs_division_id' => $this->divParc->id,
            'campus_id' => $this->parc->id,
            'building_code' => 'B5',
            'mode' => 'MERGE_LINES',
            'dry_run' => true,
        ])->assertOk();
        $this->assertTrue((bool) $dryRes->json('data.clash_summary.has_clash'));
        $this->assertNotEmpty($dryRes->json('data.clash_summary.conflicts_preview'));

        // 5. Substitute floor monitoring warning + recompute + AuditTrail
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 15, 5, 0, 'Asia/Kolkata'));
        $facATask = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $facBOwnTask = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB402->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$facATask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facB->id,
            'actual_in_time' => '15:00',
        ])->assertStatus(403)->assertJsonPath('code', 'SHIFT_ACADEMIC_HEAD_ONLY');

        // Academic Head / Admin Head override still flags overlap if assigned
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $floorLogRes = $this->postJson("/api/v1/floor/dpr-tasks/{$facATask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facB->id,
            'actual_in_time' => '15:00',
        ])->assertOk();
        $this->assertTrue((bool) $floorLogRes->json('clash_warning.has_clash'));
        $this->assertTrue((bool) $facATask->fresh()->has_fac_clash);
        $this->assertTrue((bool) $facBOwnTask->fresh()->has_fac_clash);
        $this->assertTrue(AuditTrail::query()->where('action', 'FLOOR_SUBSTITUTE_CLASH_FLAGGED')->exists());

        // 6. Resolution invalid time order rejected with 422
        $obj = PunctualityObjection::query()->create([
            'monitoring_log_id' => $facATask->fresh()->monitoringLog?->id,
            'faculty_id' => $this->facA->id,
            'dpr_task_id' => $facATask->id,
            'task_date' => $date,
            'week_start_date' => '2026-12-07',
            'auto_accept_deadline' => '2026-12-14 23:59:59',
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Check exact exit timing',
            'status' => 'PENDING_AH',
        ]);

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson("/api/v1/admin/resolutions/{$obj->id}/resolve", [
            'decision' => 'APPROVE',
            'adjusted_status' => MonitoringStatus::HELD->value,
            'adjusted_in_time' => '16:10',
            'adjusted_out_time' => '15:40',
            'ah_resolution_note' => 'Invalid interval test',
        ])->assertStatus(422);
    }

    public function test_morning_break_does_not_hijack_lunch_window_and_excludes_break_from_held_denominator(): void
    {
        $date = '2026-12-10';
        $policy = OperationalPolicy::current();

        // Morning short BREAK (10:45-11:00) + class 11:00-12:00 + afternoon class 14:00-15:00
        $morningBreak = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'task_type' => TaskType::LUNCH_BREAK->value,
            'batch_display' => 'Morning Tea Break',
            'start_time' => '10:45:00',
            'end_time' => '11:00:00',
            'duration_minutes' => 15,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $morningClass = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:00:00',
            'end_time' => '12:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $afternoonClass = FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '14:00:00',
            'end_time' => '15:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $breakAnalysis = app(CrossWingBreakAnalysisService::class)
            ->analyzeDayTasks(collect([$morningBreak, $morningClass, $afternoonClass]), $policy);

        // Policy lunch window (13:00-13:40) preserved — NOT hijacked by 10:45-11:00 tea break!
        $this->assertSame('13:00–13:40', $breakAnalysis['lunch_window']);
        $this->assertCount(1, $breakAnalysis['morning_breaks']);
        $this->assertSame(0, $breakAnalysis['room_break_minutes']);
        $this->assertGreaterThan(0, $breakAnalysis['free_gap_minutes']);

        $governance = app(PunctualityGovernanceService::class);
        $this->assertFalse($governance->isPostLunchTask($morningClass, $policy));
        $this->assertTrue($governance->isPostLunchTask($afternoonClass, $policy));

        // Held classes = 2 / 2 reportable tasks (100% held rate, not diluted to 66.7% by LUNCH_BREAK row)
        MonitoringLog::query()->create([
            'dpr_task_id' => $morningClass->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '11:00:00',
            'actual_out_time' => '12:30:00',
            'credit_faculty_id' => $this->facA->id,
            'credit_minutes' => 90,
            'lock_at' => now(),
            'is_locked' => true,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $afternoonClass->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '14:00:00',
            'actual_out_time' => '15:30:00',
            'credit_faculty_id' => $this->facA->id,
            'credit_minutes' => 90,
            'lock_at' => now(),
            'is_locked' => true,
        ]);

        $overview = app(ReportBuilderService::class)->buildOverview($this->admin, [
            'scope' => 'INDIVIDUAL',
            'faculty_id' => $this->facA->id,
            'date_from' => $date,
            'date_to' => $date,
        ]);
        $this->assertSame(2, $overview['headline_kpis']['total_tasks']);
        $this->assertSame(100.0, $overview['headline_kpis']['held_rate_pct']);
        $this->assertSame(180, $overview['headline_kpis']['scheduled_minutes']);
    }

    public function test_floor_and_building_manager_reports_visuals_pdf_csv_and_multiday_excel(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 18, 0, 0, 'Asia/Kolkata'));

        $t1 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-09',
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->roomB501->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '09:00:00',
            'actual_out_time' => '10:30:00',
            'credit_faculty_id' => $this->facA->id,
            'credit_minutes' => 90,
            'lock_at' => now(),
            'is_locked' => true,
        ]);

        $t2 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB401->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $t2->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '10:00:00',
            'actual_out_time' => '11:30:00',
            'credit_faculty_id' => $this->facA->id,
            'credit_minutes' => 90,
            'lock_at' => now(),
            'is_locked' => true,
        ]);

        FloorInchargeWarning::query()->create([
            'floor_user_id' => $this->floorUser->id,
            'issued_by_user_id' => $this->buildingIncharge->id,
            'building_id' => $this->b5->id,
            'dpr_task_id' => $t1->id,
            'warning_date' => '2026-12-09',
            'week_start_date' => '2026-12-07',
            'category' => 'MANUAL',
            'reason' => 'Audit check warning on B5 monitoring',
            'status' => 'OPEN',
        ]);

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        // JSON with visual_series, multi-building count & BI drilldown
        $jsonRes = $this->getJson("/api/v1/reports/floor-building?date_from=2026-12-09&date_to=2026-12-10&campus_id={$this->parc->id}&building_incharge_user_id={$this->buildingIncharge->id}")
            ->assertOk()
            ->assertJsonPath('data.selected_building_incharge.id', $this->buildingIncharge->id)
            ->assertJsonPath('data.kpis.warnings_issued_count', 1);

        $this->assertNotEmpty($jsonRes->json('data.visual_series.daily_trend'));
        $this->assertNotEmpty($jsonRes->json('data.visual_series.building_manager_bars'));
        $biRow = collect($jsonRes->json('data.building_incharges_comparison'))->firstWhere('incharge.id', $this->buildingIncharge->id);
        $this->assertSame(1, $biRow['kpis']['warnings_issued_count']);

        // PDF & CSV Oversight downloads succeed for Admin Head
        $pdfRes = $this->get('/api/v1/reports/floor-building-pdf?date_from=2026-12-09&date_to=2026-12-10');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfRes->getContent());

        $csvRes = $this->get('/api/v1/reports/floor-building-csv?sub_type=building_incharges&date_from=2026-12-09&date_to=2026-12-10');
        $csvRes->assertOk();
        $this->assertStringContainsString('building_manager', $csvRes->streamedContent());
        $this->assertStringContainsString('BI PaRC Head', $csvRes->streamedContent());

        // Late Flags CSV export works cleanly
        $flagsCsv = $this->get('/api/v1/reports/export-csv?report_type=late_flags&date_from=2026-12-09&date_to=2026-12-10');
        $flagsCsv->assertOk();

        // Multi-day Excel contains FACULTY_AUDIT (aggregated 2 days = 3h), ALL_TASKS, FLOOR_MANAGERS, BUILDING_MANAGERS, BUILDING_SUMMARY
        $xlsxRes = $this->get('/api/v1/exports/daily-excel?date_from=2026-12-09&date_to=2026-12-10');
        $xlsxRes->assertOk();
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'pcp_test_xlsx_').'.xlsx';
        file_put_contents($tmpXlsx, $xlsxRes->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpXlsx) === true);
        $workbookXml = $zip->getFromName('xl/workbook.xml') ?: '';
        $zip->close();
        @unlink($tmpXlsx);
        $this->assertStringContainsString('FACULTY_AUDIT', $workbookXml);
        $this->assertStringContainsString('FLOOR_MANAGERS', $workbookXml);
        $this->assertStringContainsString('BUILDING_MANAGERS', $workbookXml);
        $this->assertStringContainsString('BUILDING_SUMMARY', $workbookXml);

        // Strict Floor Manager redaction check on Oversight PDF/CSV
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $fiCsv = $this->get('/api/v1/reports/floor-building-csv?sub_type=building_incharges&date_from=2026-12-09&date_to=2026-12-10');
        $fiCsv->assertOk();
        $this->assertStringNotContainsString('BI PaRC Head', $fiCsv->streamedContent());

        // Strict Building Incharge non-assigned building check returns 403
        Sanctum::actingAs($this->buildingIncharge, [UserRole::BUILDING_INCHARGE->value]);
        $this->getJson("/api/v1/reports/floor-building-pdf?building_id={$this->p1->id}&date_from=2026-12-09&date_to=2026-12-10")
            ->assertStatus(403);
    }
}
