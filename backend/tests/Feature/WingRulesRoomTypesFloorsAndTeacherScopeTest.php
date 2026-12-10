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
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\LegacyDprExcelImporter;
use App\Services\PunctualityGovernanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WingRulesRoomTypesFloorsAndTeacherScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $parcWingAdmin;

    private User $pircWingAdmin;

    private Campus $parc;

    private Campus $pirc;

    private Campus $pb;

    private OcsDivision $parcDiv;

    private OcsDivision $pircDiv;

    private Building $parcBld;

    private Building $pircBld;

    private Room $parcRoom;

    private Room $pircRoom;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $this->pb = Campus::query()->where('code', 'PB')->firstOrFail();

        $this->parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircDiv = OcsDivision::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcBld = Building::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->pircBld = Building::query()->where('campus_id', $this->pirc->id)->firstOrFail();

        $this->parcRoom = Room::query()->firstOrCreate(
            ['building_id' => $this->parcBld->id, 'room_no' => 'PARC-101'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => '1st Floor', 'is_active' => true],
        );
        $this->pircRoom = Room::query()->firstOrCreate(
            ['building_id' => $this->pircBld->id, 'room_no' => 'PIRC-101'],
            ['campus_id' => $this->pirc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => '1st Floor', 'is_active' => true],
        );

        $this->parcWingAdmin = new User([
            'name' => 'PARC Wing Admin',
            'email' => 'wing.parc.test@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->parcWingAdmin->role = UserRole::SCHEDULER;
        $this->parcWingAdmin->campus_id = $this->parc->id;
        $this->parcWingAdmin->is_active = true;
        $this->parcWingAdmin->permissions = ['ocs_scheduler', 'faculty_dpr', 'profile_directory', 'reports_all_faculty'];
        $this->parcWingAdmin->save();

        $this->pircWingAdmin = new User([
            'name' => 'PIRC Wing Admin',
            'email' => 'wing.pirc.test@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->pircWingAdmin->role = UserRole::SCHEDULER;
        $this->pircWingAdmin->campus_id = $this->pirc->id;
        $this->pircWingAdmin->is_active = true;
        $this->pircWingAdmin->permissions = ['ocs_scheduler', 'faculty_dpr', 'profile_directory', 'reports_all_faculty'];
        $this->pircWingAdmin->save();
    }

    public function test_teacher_global_and_particular_wing_visibility_controls_bootstrap_ocs_and_dpr(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Create a WING_SCOPED teacher assigned initially only to PARC
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Scoped Physics Faculty',
            'email' => 'scoped.phy@pcp.edu',
            'password' => 'Teacher#123',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'create_faculty_code' => 'SCP',
            'faculty_subject' => 'Physics',
            'faculty_visibility_mode' => 'WING_SCOPED',
            'faculty_visible_campus_ids' => [$this->parc->id],
        ]);
        $createRes->assertStatus(201);
        $facultyId = (int) $createRes->json('data.user.faculty.id');
        $this->assertSame('WING_SCOPED', $createRes->json('data.user.faculty.visibility_mode'));
        $this->assertSame([$this->parc->id], $createRes->json('data.user.faculty.visible_campus_ids'));

        // Also create a Global teacher
        $globalRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Global Chemistry Faculty',
            'email' => 'global.chem@pcp.edu',
            'password' => 'Teacher#123',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'create_faculty_code' => 'GLB',
            'faculty_subject' => 'Chemistry',
            'faculty_visibility_mode' => 'GLOBAL',
        ]);
        $globalRes->assertStatus(201);
        $globalFacId = (int) $globalRes->json('data.user.faculty.id');

        // PARC Wing Admin sees both SCP and GLB
        Sanctum::actingAs($this->parcWingAdmin);
        $parcBoot = $this->getJson('/api/v1/meta/bootstrap')->assertStatus(200);
        $parcCodes = collect($parcBoot->json('data.faculty'))->pluck('faculty_code')->all();
        $this->assertContains('SCP', $parcCodes);
        $this->assertContains('GLB', $parcCodes);

        // PIRC Wing Admin sees GLB (Global), does NOT see SCP (PARC-only)
        Sanctum::actingAs($this->pircWingAdmin);
        $pircBoot = $this->getJson('/api/v1/meta/bootstrap')->assertStatus(200);
        $pircCodes = collect($pircBoot->json('data.faculty'))->pluck('faculty_code')->all();
        $this->assertNotContains('SCP', $pircCodes);
        $this->assertContains('GLB', $pircCodes);

        // PIRC Wing Admin cannot open SCP's DPR timeline (403)
        $this->getJson("/api/v1/faculty/{$facultyId}/dpr?date=2026-12-10")->assertStatus(403);

        // Super Admin cannot assign SCP to a PIRC OCS slot while PARC-only (422)
        Sanctum::actingAs($this->superAdmin);
        $blockedSlot = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'faculty_id' => $facultyId,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ]);
        $blockedSlot->assertStatus(422);

        // Global teacher CAN be scheduled in PIRC
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'faculty_id' => $globalFacId,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertStatus(201);

        // Multi-wing scoping: grant BOTH PARC and PIRC to SCP
        $visRes = $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id, $this->pirc->id],
        ]);
        $visRes->assertStatus(200);
        $this->assertEqualsCanonicalizing([$this->parc->id, $this->pirc->id], $visRes->json('data.visible_campus_ids'));

        // Now PIRC Wing Admin sees SCP and SCP can be scheduled in PIRC
        Sanctum::actingAs($this->pircWingAdmin);
        $pircBootAfter = $this->getJson('/api/v1/meta/bootstrap')->assertStatus(200);
        $this->assertContains('SCP', collect($pircBootAfter->json('data.faculty'))->pluck('faculty_code')->all());

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'faculty_id' => $facultyId,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertStatus(201);

        // Moving WING_SCOPED to [PIRC ONLY] removes PARC visibility even though initial campus was PARC
        $this->putJson("/api/v1/faculty/{$facultyId}/visibility", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->pirc->id],
        ])->assertStatus(200);

        Sanctum::actingAs($this->parcWingAdmin);
        $parcBootAfter = $this->getJson('/api/v1/meta/bootstrap')->assertStatus(200);
        $this->assertNotContains('SCP', collect($parcBootAfter->json('data.faculty'))->pluck('faculty_code')->all());
    }

    public function test_per_wing_lunch_window_and_break_rules_apply_per_campus(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Partial wing lunch times without end are rejected
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'wing_policies' => [
                [
                    'campus_id' => $this->parc->id,
                    'lunch_window_start' => '12:30',
                    'lunch_window_end' => null,
                ],
            ],
        ])->assertStatus(422);

        // Set PARC lunch 12:30-13:10 (alert >=4m, break <=30m) and PIRC lunch 14:00-14:40 (alert >=6m, break <=50m)
        $saveRes = $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'wing_policies' => [
                [
                    'campus_id' => $this->parc->id,
                    'lunch_window_start' => '12:30',
                    'lunch_window_end' => '13:10',
                    'mid_break_max_minutes' => 30,
                    'lunch_break_late_alert_minutes' => 4,
                ],
                [
                    'campus_id' => $this->pirc->id,
                    'lunch_window_start' => '14:00',
                    'lunch_window_end' => '14:40',
                    'mid_break_max_minutes' => 50,
                    'lunch_break_late_alert_minutes' => 6,
                ],
            ],
        ]);
        $saveRes->assertStatus(200);
        $wingPolicies = collect($saveRes->json('data.wing_policies'));
        $pircPolicy = $wingPolicies->firstWhere('campus_id', $this->pirc->id);
        $this->assertSame('14:00', $pircPolicy['effective_lunch_window_start']);
        $this->assertSame(50, $pircPolicy['effective_mid_break_max_minutes']);
        $this->assertTrue($pircPolicy['is_wing_override']);

        // Create faculty and PIRC schedule: morning 11:30-13:15, gap 13:15-13:55 (40m pre-14:00 PIRC lunch!), afternoon 13:55-14:40, 45m gap 14:40-15:25, lecture 15:25-17:00
        $fac = Faculty::query()->create([
            'faculty_code' => 'WNGL',
            'name' => 'Wing Lunch Faculty',
            'home_campus_id' => $this->pirc->id,
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);

        $t1 = FacultyDprTask::query()->create([
            'faculty_id' => $fac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '11:30:00',
            'end_time' => '13:15:00',
            'duration_minutes' => 105,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);
        $t2 = FacultyDprTask::query()->create([
            'faculty_id' => $fac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '13:55:00',
            'end_time' => '14:40:00',
            'duration_minutes' => 45,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);
        $t3 = FacultyDprTask::query()->create([
            'faculty_id' => $fac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '15:25:00',
            'end_time' => '17:00:00',
            'duration_minutes' => 95,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);

        $dayTasks = FacultyDprTask::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->whereIn('id', [$t1->id, $t2->id, $t3->id])
            ->get();

        $analysis = app(CrossWingBreakAnalysisService::class)->analyzeDayTasks($dayTasks, OperationalPolicy::current());
        $this->assertSame('14:00–14:40', $analysis['lunch_window']);
        // 13:15-13:55 is before PIRC's 14:00 lunch start -> 40m excluded!
        $this->assertSame(40, $analysis['excluded_pre_lunch_minutes']);
        // 14:40-15:25 (45m) is <= PIRC's 50m mid_break_max -> credited!
        $this->assertSame(45, $analysis['mid_break_working_minutes']);

        // PunctualityGovernanceService: PARC post-lunch slot at 13:10 with +5m late (>= PARC 4m alert) creates LUNCH_LATE
        $parcFac = Faculty::query()->create([
            'faculty_code' => 'PRCL',
            'name' => 'PARC Lunch Late Faculty',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
        FacultyDprTask::query()->create([
            'faculty_id' => $parcFac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '10:00:00',
            'end_time' => '12:30:00',
            'duration_minutes' => 150,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);
        $postLunchParcTask = FacultyDprTask::query()->create([
            'faculty_id' => $parcFac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '13:10:00',
            'end_time' => '14:30:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);
        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $postLunchParcTask->id,
            'logged_by_user_id' => $this->superAdmin->id,
            'status' => MonitoringStatus::HELD,
            'actual_in_time' => '13:15:00',
            'teacher_arrived_on_time' => false,
            'activity_status' => HuiActivity::AS_SCHEDULED,
        ]);

        app(PunctualityGovernanceService::class)->syncAndAlertForMonitoringLog($postLunchParcTask, $log, $this->superAdmin);
        $this->assertTrue(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $parcFac->id)
                ->where('flag_scope', 'LUNCH_LATE')
                ->exists()
        );

        // Whereas PIRC slot at 13:15 with +5m late is BEFORE PIRC's 14:00-14:40 lunch, and 5m < PIRC's 6m alert -> no LUNCH_LATE
        $pircTaskAt1315 = FacultyDprTask::query()->create([
            'faculty_id' => $fac->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->pircBld->id,
            'room_id' => $this->pircRoom->id,
            'task_type' => TaskType::OFFLINE_CLASS,
            'start_time' => '13:15:00',
            'end_time' => '13:55:00',
            'duration_minutes' => 40,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'TEST',
        ]);
        $pircLog = MonitoringLog::query()->create([
            'dpr_task_id' => $pircTaskAt1315->id,
            'logged_by_user_id' => $this->superAdmin->id,
            'status' => MonitoringStatus::HELD,
            'actual_in_time' => '13:20:00',
            'teacher_arrived_on_time' => false,
            'activity_status' => HuiActivity::AS_SCHEDULED,
        ]);
        app(PunctualityGovernanceService::class)->syncAndAlertForMonitoringLog($pircTaskAt1315, $pircLog, $this->superAdmin);
        $this->assertFalse(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $fac->id)
                ->where('flag_scope', 'LUNCH_LATE')
                ->exists()
        );
    }

    public function test_dynamic_room_types_including_smtp_ajc_tpf_and_building_cascading_floors(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Verify seeded Room Types include CLASSROOM (Class), STUDIO (Recording), SMTP, AJC, TPF
        $rtRes = $this->getJson('/api/v1/ocs/room-types')->assertStatus(200);
        $codes = collect($rtRes->json('data.room_types'))->pluck('code')->all();
        $this->assertContains('CLASSROOM', $codes);
        $this->assertContains('STUDIO', $codes);
        $this->assertContains('SMTP', $codes);
        $this->assertContains('AJC', $codes);
        $this->assertContains('TPF', $codes);
        $this->assertNotContains('SMDP', $codes);

        // Create a Building with 3 above-ground floors + Ground Floor + Basement
        $bldRes = $this->postJson('/api/v1/ocs/buildings', [
            'campus_id' => $this->parc->id,
            'code' => 'B12',
            'name' => 'Academic Block B12',
            'stream' => 'NEET',
            'total_floors' => 3,
            'include_ground' => true,
            'include_basement' => true,
        ]);
        $bldRes->assertStatus(201);
        $b12Id = (int) $bldRes->json('data.building.id');
        $this->assertSame(
            ['Basement', 'Ground Floor', '1st Floor', '2nd Floor', '3rd Floor'],
            $bldRes->json('data.building.floor_options'),
        );

        // Create rooms across different floors & room types (SMTP + custom exclusive LAB)
        $customRt = $this->postJson('/api/v1/ocs/room-types', [
            'code' => 'MOCK_LAB',
            'name' => 'Mock Exam Lab',
            'description' => 'Exclusive exam hall',
            'is_exclusive' => true,
        ]);
        $customRt->assertStatus(201);
        $customRtId = (int) $customRt->json('data.room_type.id');

        $smtpRoomRes = $this->postJson('/api/v1/ocs/rooms', [
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_no' => 'B12-SMTP-01',
            'room_type' => 'SMTP',
            'floor_label' => '2nd Floor',
        ])->assertStatus(201);
        $smtpRoomId = (int) $smtpRoomRes->json('data.room.id');

        $this->postJson('/api/v1/ocs/rooms', [
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_no' => 'B12-TPF-01',
            'room_type' => 'TPF',
            'floor_label' => '2nd Floor',
        ])->assertStatus(201);

        $labRoomRes = $this->postJson('/api/v1/ocs/rooms', [
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_no' => 'B12-LAB-01',
            'room_type' => 'MOCK_LAB',
            'floor_label' => 'Basement',
        ])->assertStatus(201);
        $labRoomId = (int) $labRoomRes->json('data.room.id');

        // Filter rooms strictly by building + floor -> returns only the 2 rooms on 2nd Floor
        $filteredRooms = $this->getJson("/api/v1/ocs/rooms?building_id={$b12Id}&floor_label=2nd%20Floor")->assertStatus(200);
        $filteredNos = collect($filteredRooms->json('data.rooms'))->pluck('room_no')->all();
        $this->assertEqualsCanonicalizing(['B12-SMTP-01', 'B12-TPF-01'], $filteredNos);
        $this->assertSame(
            ['Basement' => 1, '2nd Floor' => 2],
            $filteredRooms->json('data.floor_room_counts'),
        );

        // Two teachers can book the shared SMTP room at the same time (no room clash)
        $fac1 = Faculty::query()->create(['faculty_code' => 'SM1', 'name' => 'SMTP Teacher One', 'home_campus_id' => $this->parc->id]);
        $fac2 = Faculty::query()->create(['faculty_code' => 'SM2', 'name' => 'SMTP Teacher Two', 'home_campus_id' => $this->parc->id]);

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_id' => $smtpRoomId,
            'faculty_id' => $fac1->id,
            'task_type' => 'SMDP',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertStatus(201);

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_id' => $smtpRoomId,
            'faculty_id' => $fac2->id,
            'task_type' => 'SMDP',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertStatus(201);

        // Booking exclusive custom MOCK_LAB room for two slots at the same time triggers 409 clash
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_id' => $labRoomId,
            'faculty_id' => $fac1->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertStatus(201);

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $b12Id,
            'room_id' => $labRoomId,
            'faculty_id' => $fac2->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertStatus(409);

        // Deleting a room type linked to a room archives it rather than failing or deleting rooms
        $archRes = $this->deleteJson("/api/v1/ocs/room-types/{$customRtId}")->assertStatus(200);
        $this->assertTrue((bool) $archRes->json('archived'));
        $this->assertFalse((bool) RoomType::query()->findOrFail($customRtId)->is_active);
    }

    public function test_reset_keep_topology_import_brainy_command_preserves_topology_and_imports_wing_scoped_faculty(): void
    {
        $campusCountBefore = Campus::query()->count();
        $divCountBefore = OcsDivision::query()->count();
        $bldCountBefore = Building::query()->count();
        $roomCountBefore = Room::query()->count();

        // Seed a dummy old slot and dummy old faculty
        Sanctum::actingAs($this->superAdmin);
        $oldFac = Faculty::query()->create(['faculty_code' => 'OLDX', 'name' => 'Old Dummy Teacher', 'home_campus_id' => $this->parc->id]);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $oldFac->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertStatus(201);

        // Build a minimal valid .xlsx workbook mimicking FLR Brainy format
        $tmpXlsx = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test_brainy_'.uniqid('', true).'.xlsx';
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmpXlsx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $sheetXml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="3"><c r="B3" t="inlineStr"><is><t>Department of Physics</t></is></c></row>'
            .'<row r="6"><c r="B6"><v>1</v></c><c r="C6" t="inlineStr"><is><t>Mr. Brainy One</t></is></c><c r="D6" t="inlineStr"><is><t>BR1</t></is></c><c r="E6"><v>1001</v></c><c r="G6" t="inlineStr"><is><t>98765 43210</t></is></c><c r="K6" t="inlineStr"><is><t>PB</t></is></c></row>'
            .'<row r="7"><c r="B7"><v>2</v></c><c r="C7" t="inlineStr"><is><t>Mr. Brainy Floreto</t></is></c><c r="D7" t="inlineStr"><is><t>BR2</t></is></c><c r="E7"><v>1002</v></c><c r="G7" t="inlineStr"><is><t>9123456789</t></is></c><c r="K7" t="inlineStr"><is><t>PB +FL</t></is></c></row>'
            .'</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        try {
            $this->artisan('app:reset-keep-topology-import-brainy', [
                '--file' => $tmpXlsx,
                '--force' => true,
            ])->assertExitCode(0);
        } finally {
            @unlink($tmpXlsx);
        }

        // Topology preserved cleanly
        $this->assertSame($campusCountBefore, Campus::query()->count());
        $this->assertSame($divCountBefore, OcsDivision::query()->count());
        $this->assertSame($bldCountBefore, Building::query()->count());
        $this->assertSame($roomCountBefore, Room::query()->count());

        // Old slot & dummy teacher wiped cleanly
        $this->assertSame(0, OcsSlot::query()->count());
        $this->assertNull(Faculty::query()->where('faculty_code', 'OLDX')->first());

        // Brainy faculty imported & wing-scoped cleanly
        $this->assertSame(2, Faculty::query()->count());
        $br1 = Faculty::query()->where('faculty_code', 'BR1')->with('user')->firstOrFail();
        $br2 = Faculty::query()->where('faculty_code', 'BR2')->with('campusAssignments')->firstOrFail();
        $this->assertSame('WING_SCOPED', $br1->visibility_mode);
        $this->assertSame('9876543210', $br1->phone);
        $this->assertSame([$this->pb->id], $br1->visibleCampusIds());

        $other = Campus::query()->where('code', 'OTHER')->firstOrFail();
        $this->assertEqualsCanonicalizing([$this->pb->id, $other->id], $br2->visibleCampusIds());
        $this->assertNotNull(User::query()->where('email', 'pandey@pcp.edu')->first());
    }
}
