<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WingLunchCrossWingTransitAndExportsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $parcWingCoordinator;

    private User $parcScheduler;

    private User $teacherUser;

    private Campus $parc;

    private Campus $pirc;

    private OcsDivision $parcDiv;

    private OcsDivision $pircDiv;

    private Building $parcBld;

    private Building $pircBld;

    private Room $parcRoom;

    private Room $pircRoom;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 11, 0, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        $this->parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircDiv = OcsDivision::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcBld = Building::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircBld = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcRoom = Room::query()->firstOrCreate(
            ['building_id' => $this->parcBld->id, 'room_no' => 'PARC-201'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'is_active' => true],
        );
        $this->pircRoom = Room::query()->firstOrCreate(
            ['building_id' => $this->pircBld->id, 'room_no' => 'PIRC-201'],
            ['campus_id' => $this->pirc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'is_active' => true],
        );

        // Wing Coordinator with ONLY approval/dispatch/floor perms (no ocs_scheduler)
        $this->parcWingCoordinator = new User([
            'name' => 'PaRC Wing Coordinator',
            'email' => 'coord.parc@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->parcWingCoordinator->role = UserRole::FLOOR_INCHARGE;
        $this->parcWingCoordinator->campus_id = $this->parc->id;
        $this->parcWingCoordinator->visibility_mode = 'WING_SCOPED';
        $this->parcWingCoordinator->visible_campus_ids = [$this->parc->id];
        $this->parcWingCoordinator->permissions = ['floor_manager', 'resolutions_approval', 'notices_dispatch', 'profile_directory', 'user_access_management'];
        $this->parcWingCoordinator->is_active = true;
        $this->parcWingCoordinator->save();

        // Scheduler scoped to PaRC
        $this->parcScheduler = new User([
            'name' => 'PaRC Scheduler',
            'email' => 'sched.parc@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->parcScheduler->role = UserRole::SCHEDULER;
        $this->parcScheduler->campus_id = $this->parc->id;
        $this->parcScheduler->visibility_mode = 'WING_SCOPED';
        $this->parcScheduler->visible_campus_ids = [$this->parc->id];
        $this->parcScheduler->permissions = ['ocs_scheduler', 'faculty_dpr'];
        $this->parcScheduler->is_active = true;
        $this->parcScheduler->save();

        $this->teacherUser = new User([
            'name' => 'Cross Wing Teacher',
            'email' => 'cw.teacher@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->visibility_mode = 'GLOBAL';
        $this->teacherUser->is_active = true;
        $this->teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'faculty_code' => 'CWT',
            'name' => 'Dr. Cross Wing Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'GLOBAL',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
    }

    public function test_wing_lunch_breaks_in_ocs_matrix_master_pdf_excel_and_room_merging(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Configure per-wing lunch windows + 25m cross-wing transition time
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'cross_wing_transit_max_minutes' => 25,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'wing_policies' => [
                [
                    'campus_id' => $this->parc->id,
                    'lunch_window_start' => '13:10',
                    'lunch_window_end' => '13:50',
                    'mid_break_max_minutes' => 40,
                    'cross_wing_transit_max_minutes' => 25,
                    'lunch_break_late_alert_minutes' => 5,
                ],
                [
                    'campus_id' => $this->pirc->id,
                    'lunch_window_start' => '14:00',
                    'lunch_window_end' => '14:40',
                    'mid_break_max_minutes' => 45,
                    'cross_wing_transit_max_minutes' => 30,
                    'lunch_break_late_alert_minutes' => 5,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.cross_wing_transit_max_minutes', 25);

        // Create TWO different batches inside the SAME PARC room (one at 12:40 — before 13:10 PARC lunch!) + an SMTP slot in OCS
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->faculty->id,
            'batch_display' => 'PARC Alpha Morning',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:30',
            'end_time' => '12:30',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->faculty->id,
            'batch_display' => 'PARC Beta Pre-Lunch',
            'task_type' => 'SMTP',
            'start_time' => '12:40',
            'end_time' => '13:10',
        ])->assertCreated();

        // Create PIRC slot at 13:35 (before 14:00 PIRC lunch — must belong to PIRC morning shift!) and 15:00 post-lunch!
        $fac2 = Faculty::query()->create([
            'faculty_code' => 'PRC2',
            'name' => 'PiRC Faculty',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->pirc->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'faculty_id' => $fac2->id,
            'batch_display' => 'PiRC JEE Morning',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '13:35',
            'end_time' => '14:00',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'faculty_id' => $fac2->id,
            'batch_display' => 'PiRC JEE PostLunch',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '15:00',
            'end_time' => '16:20',
        ])->assertCreated();

        // Query ALL divisions matrix: verify both wings' lunch windows appear, batches merge inside one room column, and SMTP in OCS is NOT duplicated inside auxiliary_and_ssm_duties
        $matrix = $this->getJson('/api/v1/ocs/matrix?division_id=ALL&all=1&date=2026-12-10')->assertOk();
        $lunchWindows = collect($matrix->json('data.lunch_breaks'))->pluck('window')->all();
        $this->assertContains('13:10-13:50', $lunchWindows);
        $this->assertContains('14:00-14:40', $lunchWindows);

        $pdfDivs = collect($matrix->json('data.pdf_divisions'));
        $parcBlock = $pdfDivs->firstWhere('division_id', $this->parcDiv->id);
        $pircBlock = $pdfDivs->firstWhere('division_id', $this->pircDiv->id);
        $this->assertSame('13:10', $parcBlock['lunch_window_start']);
        $this->assertSame('14:00', $pircBlock['lunch_window_start']);

        // PARC 12:40 slot stayed in Morning shift (<13:10), and same-room PARC Alpha + PARC Beta merged into ONE column!
        $this->assertSame(['11:30-12:30', '12:40-13:10'], $parcBlock['morning']['time_rows']);
        $this->assertCount(1, $parcBlock['morning']['columns']);
        $this->assertStringContainsString('PARC Alpha Morning', $parcBlock['morning']['columns'][0]['batch_display']);
        $this->assertStringContainsString('PARC Beta Pre-Lunch', $parcBlock['morning']['columns'][0]['batch_display']);

        // PIRC 13:35 slot stayed in PIRC Morning shift (<14:00)!
        $this->assertSame(['13:35-14:00'], $pircBlock['morning']['time_rows']);
        $this->assertSame(['15:00-16:20'], $pircBlock['evening']['time_rows']);

        // SMTP slot scheduled inside OCS must NOT appear duplicated in auxiliary_and_ssm_duties
        $auxTypes = collect($matrix->json('data.auxiliary_and_ssm_duties'))->pluck('task_type')->all();
        $this->assertNotContains('SMTP', $auxTypes);

        // OCS Master PDF & Master Excel stream valid binaries cleanly
        $masterPdf = $this->get('/api/v1/ocs/master-pdf?division_id=ALL&all=1&date=2026-12-10')->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $masterPdf->getContent());

        $masterExcel = $this->get('/api/v1/ocs/export-excel?division_id=ALL&all=1&date=2026-12-10')->assertOk();
        $this->assertStringStartsWith('PK', (string) $masterExcel->streamedContent());
    }

    public function test_cross_wing_pre_lunch_transit_credits_decided_time_while_same_wing_pre_lunch_remains_zero(): void
    {
        $policy = OperationalPolicy::current();
        $policy->forceFill([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'cross_wing_transit_max_minutes' => 25,
        ])->save();

        // 09:00-10:00 PARC | 10:00-10:30 SAME-WING pre-lunch gap (30m -> MUST stay 0m credit!) |
        // 10:30-12:00 PARC | 12:00-12:25 CROSS-WING transit gap PARC -> PIRC pre-lunch (25m -> credits 25m!) |
        // 12:25-14:00 PIRC
        $t1 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-11',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t2 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-11',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:30:00',
            'end_time' => '12:00:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t3 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-11',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '12:25:00',
            'end_time' => '14:00:00',
            'duration_minutes' => 95,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $dayTasks = FacultyDprTask::query()->with(['campus', 'faculty.homeCampus'])->whereIn('id', [$t1->id, $t2->id, $t3->id])->get();
        $analysis = app(CrossWingBreakAnalysisService::class)->analyzeDayTasks($dayTasks, $policy);

        $this->assertSame(245, $analysis['active_unique_minutes']);
        $this->assertSame(0, $analysis['lunch_travel_minutes']);
        $this->assertSame(25, $analysis['direct_travel_minutes']);
        $this->assertSame(25, $analysis['cross_wing_transit_minutes']);
        $this->assertSame(0, $analysis['room_break_minutes']);
        $this->assertSame(30, $analysis['free_gap_minutes']);
        $this->assertSame(0, $analysis['mid_break_working_minutes']);
        $this->assertSame(270, $analysis['admin_effective_working_minutes']);

        // Teacher Portal reflects Live Class (245m) + tagged Wing Transfer (25m) = Total Duty (270m)
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/teacher/schedule?date=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.summary.pure_class_minutes', 245)
            ->assertJsonPath('data.summary.cross_wing_transit_minutes', 25)
            ->assertJsonPath('data.summary.effective_duty_minutes', 270)
            ->assertJsonPath('data.summary.gap_credit_minutes', 0);
    }

    public function test_teacher_rectangular_daily_weekly_timetable_pdfs_and_scheduler_export(): void
    {
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'batch_display' => 'Rect Batch 1',
            'short_class_label' => '11th NEET',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'task_type' => 'LUNCH_BREAK',
            'batch_display' => 'Wing Lunch Break',
            'start_time' => '13:00:00',
            'end_time' => '13:40:00',
            'duration_minutes' => 40,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $grid = $this->getJson('/api/v1/teacher/weekly-grid?date=2026-12-10')->assertOk();
        $rowTypes = collect($grid->json('data.weekly_rect_grid.rows'))->pluck('row_type')->all();
        $this->assertContains('SLOT', $rowTypes);
        $this->assertContains('LUNCH_BREAK', $rowTypes);

        foreach (['timetable_daily', 'timetable_weekly', 'full'] as $layout) {
            $pdf = $this->get("/api/v1/teacher/report-pdf?date=2026-12-10&layout={$layout}")->assertOk();
            $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
        }

        // Scheduler in same wing can export rectangular timetable PDF via /faculty/{id}/report-pdf
        Sanctum::actingAs($this->parcScheduler, [UserRole::SCHEDULER->value]);
        $schedPdf = $this->get("/api/v1/faculty/{$this->faculty->id}/report-pdf?date=2026-12-10&layout=timetable_daily")->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $schedPdf->getContent());
    }

    public function test_wing_coordinator_rbac_isolation_across_settings_users_infra_batches_and_profiles(): void
    {
        $pircFac = Faculty::query()->create([
            'faculty_code' => 'PIRC_ONLY',
            'name' => 'PiRC Only Teacher',
            'subject' => 'Maths',
            'home_campus_id' => $this->pirc->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        Sanctum::actingAs($this->parcWingCoordinator);

        // Wing Coordinator without ocs_scheduler still has wingRestrictedCampusId() === PARC!
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.wing_restricted_campus_id', $this->parc->id);

        // Cannot access cross-wing faculty profile view or edit cross-wing faculty visibility or settings
        $this->getJson("/api/v1/profiles/faculty/{$pircFac->id}")->assertStatus(403);
        $this->putJson("/api/v1/profiles/faculty/{$pircFac->id}", ['phone' => '9999988888'])->assertStatus(403);
        $this->putJson("/api/v1/faculty/{$this->faculty->id}/visibility", [
            'visibility_mode' => 'GLOBAL',
        ])->assertStatus(403);

        // Non-super-admin cannot alter global Operational Settings or create global Campuses/RoomTypes
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '12:00',
            'lunch_window_end' => '12:40',
            'mid_break_max_minutes' => 10,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
        ])->assertStatus(403);

        $this->postJson('/api/v1/ocs/campuses', [
            'code' => 'HACK',
            'name' => 'Unauthorized Wing',
        ])->assertStatus(403);

        // Cannot create division or batch inside PIRC (403)
        $this->postJson('/api/v1/ocs/divisions', [
            'campus_id' => $this->pirc->id,
            'code' => 'HACK_DIV',
            'name' => 'Unauthorized PIRC Div',
            'stream' => 'JEE',
        ])->assertStatus(403);

        $this->postJson('/api/v1/ocs/batches', [
            'campus_id' => $this->pirc->id,
            'ocs_division_id' => $this->pircDiv->id,
            'name' => 'Unauthorized PIRC Batch',
            'short_class_label' => '11th JEE',
        ])->assertStatus(403);

        // Infrastructure lookup returns strictly PARC campus only!
        $lookups = $this->getJson('/api/v1/ocs/setup-lookups')->assertOk();
        $this->assertSame([$this->parc->id], collect($lookups->json('data.campuses'))->pluck('id')->all());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
