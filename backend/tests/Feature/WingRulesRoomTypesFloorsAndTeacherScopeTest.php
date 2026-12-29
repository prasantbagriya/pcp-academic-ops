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
use App\Models\FacultyCampusAssignment;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\LegacyDprExcelImporter;
use App\Services\PunctualityGovernanceService;
use App\Services\WingRosterExcelImportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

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

    /**
     * @return array{otp_challenge_id: string, action_otp: string}
     */
    private function issueActionOtp(string $actionType, string $entityType, int $entityId, ?User $actor = null): array
    {
        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        if ($actor && strlen(preg_replace('/\D+/', '', (string) $actor->phone)) < 10) {
            $actor->phone = '9829011223';
            $actor->save();
        }

        $res = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ])->assertOk();

        return [
            'otp_challenge_id' => (string) $res->json('data.challenge_id'),
            'action_otp' => (string) $res->json('data.debug_otp'),
        ];
    }

    public function test_teacher_global_and_particular_wing_visibility_controls_bootstrap_ocs_and_dpr(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Create a WING_SCOPED teacher assigned initially only to PARC
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Scoped Physics Faculty',
            'email' => 'scoped.phy@pcp.edu',
            'password' => 'TeacherPass@123',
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
            'password' => 'TeacherPass@123',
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
        // Same-wing transitions (13:15-13:55 and 14:40-15:25): uniform 10m room break each (20m total), remaining 65m free gap; mid_break_working = 0.
        $this->assertSame(20, $analysis['room_break_minutes']);
        $this->assertSame(65, $analysis['free_gap_minutes']);
        $this->assertSame(0, $analysis['cross_wing_transit_minutes']);
        $this->assertSame(0, $analysis['mid_break_working_minutes']);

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
        $archRes = $this->deleteJson(
            "/api/v1/ocs/room-types/{$customRtId}",
            $this->issueActionOtp('DELETE', 'ROOM_TYPE', $customRtId, $this->superAdmin),
        )->assertStatus(200);
        $this->assertTrue((bool) $archRes->json('archived'));
        $this->assertFalse((bool) RoomType::query()->findOrFail($customRtId)->is_active);
    }

    public function test_destructive_database_commands_and_truncation_apis_are_prohibited(): void
    {
        $this->assertFileDoesNotExist(app_path('Console/Commands/FreshStartResetCommand.php'));
        $this->assertFileDoesNotExist(app_path('Console/Commands/ResetKeepTopologyImportBrainyCommand.php'));

        $forbiddenPatterns = [
            '->truncate(',
            'disableForeignKeyConstraints(',
            'FOREIGN_KEY_CHECKS',
            'db:wipe',
            'migrate:fresh',
            'migrate:refresh',
            'migrate:reset',
            'TRUNCATE TABLE',
        ];

        foreach ([app_path(), database_path()] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                foreach ($forbiddenPatterns as $pattern) {
                    $this->assertStringNotContainsString(
                        $pattern,
                        $contents,
                        "Forbidden destructive DB pattern '{$pattern}' found in {$file->getPathname()}",
                    );
                }
            }
        }

        $providerContents = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));
        $this->assertStringContainsString(
            "DB::prohibitDestructiveCommands(! \$this->app->environment('testing'));",
            $providerContents,
        );

        DB::prohibitDestructiveCommands(true);
        try {
            $this->artisan('db:wipe')
                ->expectsOutputToContain('This command is prohibited from running in this environment.')
                ->assertExitCode(1);
        } finally {
            DB::prohibitDestructiveCommands(false);
        }
    }

    public function test_additive_wing_floor_incharge_workbook_import_preserves_existing_records_and_expands_floors(): void
    {
        $pbMain = Building::query()->updateOrCreate(
            [
                'campus_id' => $this->pb->id,
                'code' => 'PB_MAIN',
            ],
            [
                'name' => 'PCP Brainy Main Block',
                'stream' => 'ALL',
                'total_floors' => 2,
                'is_active' => true,
            ],
        );

        $path = $this->createSyntheticXlsx([
            [
                'name' => 'Sheet1',
                'state' => 'visible',
                'rows' => [
                    1 => ['A' => 'NAME', 'B' => 'Floor & Duty', 'C' => 'DESIGNATION', 'D' => 'MOB. NO.', 'E' => 'EMP.Code'],
                    2 => ['A' => 'Ashok Kumar', 'B' => 'CCTV ROOM', 'C' => 'Building Incharge', 'D' => '92516 34051', 'E' => '3512'],
                    3 => ['A' => 'RANVEER SINGH', 'B' => '4', 'C' => 'P.T.I.', 'D' => '7627090952', 'E' => '7916'],
                    4 => ['A' => 'MAHESH KUMAR', 'B' => '1, CCTV Room', 'C' => 'P.T.I.', 'D' => '7976494607', 'E' => '8441'],
                    5 => ['A' => 'Anil Sain', 'B' => '5', 'C' => 'P.T.I.', 'D' => '9660225119', 'E' => '7582'],
                ],
            ],
        ]);

        try {
            $this->artisan('pcp:import-wing-rosters', [
                '--incharge' => $path,
                '--campus' => 'PB',
                '--building' => 'PB_MAIN',
            ])->assertExitCode(0);

            $pbMain->refresh();
            $this->assertSame(5, $pbMain->total_floors);
            $this->assertContains('5th Floor', $pbMain->resolvedFloorOptions());

            $ashok = User::query()->where('employee_code', '3512')->first();
            $this->assertNotNull($ashok);
            $this->assertSame(UserRole::BUILDING_INCHARGE, $ashok->role);
            $this->assertSame('9251634051', $ashok->phone);
            $this->assertNull($ashok->assigned_floor);
            $this->assertSame([$pbMain->id], $ashok->assignedBuildingIds());

            $ranveer = User::query()->where('employee_code', '7916')->first();
            $this->assertNotNull($ranveer);
            $this->assertSame('Ranveer Singh', $ranveer->name);
            $this->assertSame(UserRole::FLOOR_INCHARGE, $ranveer->role);
            $this->assertSame('4th Floor', $ranveer->assigned_floor);
            $this->assertSame([$pbMain->id], $ranveer->assignedBuildingIds());

            $mahesh = User::query()->where('employee_code', '8441')->first();
            $this->assertNotNull($mahesh);
            $this->assertSame('1st Floor', $mahesh->assigned_floor);
            $this->assertStringContainsString('CCTV Room', (string) $mahesh->designation);

            // Re-running import must be idempotent without creating duplicate rows or dropping existing admins
            $res2 = app(WingRosterExcelImportService::class)->importFloorAndBuildingIncharges($path, 'PB', 'PB_MAIN');
            $this->assertSame(0, $res2['users_created']);
            $this->assertSame(4, $res2['users_updated']);
            $this->assertNotNull(User::query()->find($this->superAdmin->id));
        } finally {
            @unlink($path);
        }
    }

    public function test_additive_flr_all_campus_workbook_import_assigns_wings_subjects_and_preserves_admins(): void
    {
        $rkrAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $rkrAdmin->is_super_admin = true;
        $rkrAdmin->save();
        $originalPasswordHash = $rkrAdmin->password;

        // Pre-seed stale extra campus assignment on MM (e.g. from older workbook) to ensure FLR ALL CAMPUS aligns wings cleanly
        $otherCampus = Campus::query()->firstOrCreate(['code' => 'OTHER'], ['name' => 'Other Programs', 'sort_order' => 5]);
        $preExistingMm = Faculty::query()->create([
            'faculty_code' => 'MM',
            'emp_code' => '2679',
            'name' => 'Mr. Mukesh Meel',
            'home_campus_id' => $this->pb->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        FacultyCampusAssignment::query()->create([
            'faculty_id' => $preExistingMm->id,
            'campus_id' => $otherCampus->id,
            'division' => 'ALL',
            'is_primary' => false,
        ]);

        $path = $this->createSyntheticXlsx([
            [
                'name' => 'OLD_HIDDEN',
                'state' => 'hidden',
                'rows' => [
                    3 => ['B' => 'Department of Chemistry'],
                    4 => ['B' => 'S.N.', 'C' => 'Faculty Name', 'D' => 'Faculty Code', 'E' => 'Employee Code', 'F' => 'Mobile No.'],
                    5 => ['B' => 'Palwas Road Campus (PaRC)'],
                    6 => ['B' => '1', 'C' => 'Mr. Archived Teacher', 'D' => 'ARCH', 'E' => '99999', 'F' => '9999999999'],
                ],
            ],
            [
                'name' => 'CHEMISTRY-NEET',
                'state' => 'visible',
                'rows' => [
                    2 => ['D' => 'Faculty Load Report (FLR)'],
                    3 => ['B' => 'Department of Chemistry (NEET Division)'],
                    4 => ['B' => 'S.N.', 'C' => 'Faculty Name', 'D' => 'Faculty Code', 'E' => 'Employee Code', 'F' => 'Division', 'G' => 'Subject Part', 'H' => 'Mobile No.'],
                    5 => ['B' => 'Piprali Road Campus (PiRC)'],
                    6 => ['B' => '1', 'C' => 'Mr. Chena Ram Choudhary', 'D' => 'CRC', 'E' => '4235', 'F' => 'NEET', 'G' => 'Organic', 'H' => '9039745853'],
                    7 => ['B' => 'Total Classes'],
                    8 => ['B' => 'Brainy Campus (PB)'],
                    9 => ['B' => '2', 'C' => 'Mr. Mukesh Meel', 'D' => 'MM', 'E' => '2679', 'F' => 'NEET', 'G' => 'Oraganic', 'H' => '8003666180'],
                    10 => ['B' => 'Jaipur Campus (JPR)'],
                    11 => ['B' => '3', 'C' => 'Mr. Maliram Gurjar', 'D' => 'MGC', 'E' => '7723', 'F' => 'JEE', 'G' => 'Physical', 'H' => '85020 09460'],
                ],
            ],
            [
                'name' => 'ZOOLOGY',
                'state' => 'visible',
                'rows' => [
                    3 => ['B' => 'Department of Biology (Zoology)'],
                    4 => ['B' => 'S.N.', 'C' => 'Faculty Name', 'D' => 'Faculty Code', 'E' => 'Employee Code', 'F' => 'Mobile No.'],
                    5 => ['B' => 'Palwas Road Campus (PaRC)'],
                    6 => ['B' => '1', 'C' => 'Dr. Rakesh Kumar Ruhela', 'D' => 'RKR', 'E' => 'EC-0571-DC-PIA', 'F' => '9024463535'],
                ],
            ],
            [
                'name' => 'BOTANY',
                'state' => 'visible',
                'rows' => [
                    3 => ['B' => 'Department of Biology (Botany)'],
                    4 => ['B' => 'S.N.', 'C' => 'Faculty Name', 'D' => 'Faculty Code', 'E' => 'Employee Code', 'F' => 'Mobile No.'],
                    5 => ['B' => 'Palwas Road Campus (PaRC)'],
                    6 => ['B' => '1', 'C' => "Mr. \u{200E}Abhishek Sharma", 'D' => 'ABB', 'E' => '6884', 'F' => '95296 65595'],
                ],
            ],
        ]);

        try {
            $summary = app(WingRosterExcelImportService::class)->importAllCampusFlrWorkbook($path);

            $this->assertSame(['CHEMISTRY-NEET', 'ZOOLOGY', 'BOTANY'], $summary['sheets_parsed']);
            $this->assertSame(5, $summary['unique_teachers']);
            $this->assertNull(Faculty::query()->where('faculty_code', 'ARCH')->first());

            $crc = Faculty::query()->where('faculty_code', 'CRC')->first();
            $this->assertNotNull($crc);
            $this->assertSame('WING_SCOPED', $crc->visibility_mode);
            $this->assertSame($this->pirc->id, $crc->home_campus_id);
            $this->assertSame('Chemistry (Organic)', $crc->subject);
            $this->assertTrue($crc->isVisibleInCampus($this->pirc->id));
            $this->assertFalse($crc->isVisibleInCampus($this->parc->id));

            $mm = Faculty::query()->where('faculty_code', 'MM')->first();
            $this->assertNotNull($mm);
            $this->assertSame('Chemistry (Organic)', $mm->subject);
            $this->assertSame($this->pb->id, $mm->home_campus_id);
            $this->assertSame([$this->pb->id], $mm->visibleCampusIds());

            $mgc = Faculty::query()->where('faculty_code', 'MGC')->first();
            $this->assertNotNull($mgc);
            $this->assertSame('Chemistry (Physical)', $mgc->subject);
            $this->assertSame('8502009460', $mgc->phone);
            $this->assertSame('JEE', $mgc->campusAssignments()->first()?->division);

            $abb = Faculty::query()->where('faculty_code', 'ABB')->first();
            $this->assertNotNull($abb);
            $this->assertSame('Mr. Abhishek Sharma', $abb->name);
            $this->assertSame('Botany', $abb->subject);
            $this->assertSame('Biology', $abb->department);

            // RKR keeps ADMIN_HEAD + is_super_admin + password while linked to RKR Faculty profile
            $rkrAdmin->refresh();
            $this->assertSame(UserRole::ADMIN_HEAD, $rkrAdmin->role);
            $this->assertTrue($rkrAdmin->isSuperAdmin());
            $this->assertSame($originalPasswordHash, $rkrAdmin->password);
            $rkrFac = Faculty::query()->where('faculty_code', 'RKR')->first();
            $this->assertNotNull($rkrFac);
            $this->assertSame($rkrAdmin->id, $rkrFac->user_id);
            $this->assertSame('EC-0571-DC-PIA', $rkrFac->emp_code);
            $this->assertSame('Zoology', $rkrFac->subject);
        } finally {
            @unlink($path);
        }
    }

    public function test_floor_and_building_incharges_follow_wing_scoped_visibility_by_default_and_can_be_shared_across_wings(): void
    {
        $pbMain = Building::query()->updateOrCreate(
            ['campus_id' => $this->pb->id, 'code' => 'PB_MAIN'],
            ['name' => 'PCP Brainy Main Block', 'stream' => 'ALL', 'total_floors' => 5, 'is_active' => true],
        );

        $path = $this->createSyntheticXlsx([
            [
                'name' => 'Sheet1',
                'state' => 'visible',
                'rows' => [
                    1 => ['A' => 'NAME', 'B' => 'Floor & Duty', 'C' => 'DESIGNATION', 'D' => 'MOB. NO.', 'E' => 'EMP.Code'],
                    2 => ['A' => 'Ashok Kumar', 'B' => 'CCTV ROOM', 'C' => 'Building Incharge', 'D' => '92516 34051', 'E' => '3512'],
                    3 => ['A' => 'RANVEER SINGH', 'B' => '4', 'C' => 'P.T.I.', 'D' => '7627090952', 'E' => '7916'],
                ],
            ],
        ]);

        try {
            app(WingRosterExcelImportService::class)->importFloorAndBuildingIncharges($path, 'PB', 'PB_MAIN');

            $ashok = User::query()->where('employee_code', '3512')->firstOrFail();
            $ranveer = User::query()->where('employee_code', '7916')->firstOrFail();

            $this->assertFalse($ashok->isGlobalVisibility());
            $this->assertSame([$this->pb->id], $ashok->visibleCampusIds());
            $this->assertTrue($ashok->isVisibleInCampus($this->pb->id));
            $this->assertFalse($ashok->isVisibleInCampus($this->parc->id));

            $this->assertFalse($ranveer->isGlobalVisibility());
            $this->assertSame([$this->pb->id], $ranveer->visibleCampusIds());
            $this->assertTrue($ranveer->isVisibleInCampus($this->pb->id));
            $this->assertFalse($ranveer->isVisibleInCampus($this->parc->id));

            // Give PaRC Wing Admin profile_directory + user_access_management permissions
            $this->parcWingAdmin->permissions = ['ocs_scheduler', 'reports_all_faculty', 'profile_directory', 'user_access_management'];
            $this->parcWingAdmin->save();

            Sanctum::actingAs($this->parcWingAdmin);

            // Brainy Incharges must NOT leak into PaRC's directory, direct profile view, user management, or floor oversight reports
            $dirIds = collect($this->getJson('/api/v1/profiles')->assertStatus(200)->json('data.profiles'))
                ->pluck('user_id')
                ->filter()
                ->all();
            $this->assertNotContains($ashok->id, $dirIds);
            $this->assertNotContains($ranveer->id, $dirIds);

            $this->getJson("/api/v1/profiles/user/{$ashok->id}")->assertStatus(403);
            $this->getJson("/api/v1/profiles/user/{$ranveer->id}")->assertStatus(403);

            $userIdsForParcAdmin = collect($this->getJson('/api/v1/admin/users?per_page=100')->assertStatus(200)->json('data.users'))
                ->pluck('id')
                ->all();
            $this->assertNotContains($ashok->id, $userIdsForParcAdmin);
            $this->assertNotContains($ranveer->id, $userIdsForParcAdmin);

            $parcReportFiIds = collect($this->getJson('/api/v1/reports/floor-building?date=2026-12-10')->assertStatus(200)->json('data.floor_incharges_comparison'))
                ->pluck('incharge.id')
                ->all();
            $this->assertNotContains($ranveer->id, $parcReportFiIds);

            // Super Admin filtering by PaRC does not see PB-scoped incharges; filtering by PB does
            Sanctum::actingAs($this->superAdmin);
            $parcSuperProfiles = collect($this->getJson("/api/v1/profiles?role_group=FLOOR_INCHARGE&campus_id={$this->parc->id}")->assertStatus(200)->json('data.profiles'))
                ->pluck('user_id')
                ->all();
            $this->assertNotContains($ranveer->id, $parcSuperProfiles);

            $pbSuperProfiles = collect($this->getJson("/api/v1/profiles?role_group=FLOOR_INCHARGE&campus_id={$this->pb->id}")->assertStatus(200)->json('data.profiles'))
                ->pluck('user_id')
                ->all();
            $this->assertContains($ranveer->id, $pbSuperProfiles);

            // Same concept as Teachers: when Super Admin grants Ranveer multi-wing visibility [PB, PaRC], he appears in PaRC too
            $this->putJson("/api/v1/admin/users/{$ranveer->id}", [
                'visibility_mode' => 'WING_SCOPED',
                'visible_campus_ids' => [$this->pb->id, $this->parc->id],
            ])->assertStatus(200);

            Sanctum::actingAs($this->parcWingAdmin);
            $dirIdsAfter = collect($this->getJson('/api/v1/profiles')->assertStatus(200)->json('data.profiles'))
                ->pluck('user_id')
                ->filter()
                ->all();
            $this->assertContains($ranveer->id, $dirIdsAfter);
            $this->getJson("/api/v1/profiles/user/{$ranveer->id}")->assertStatus(200);

            $parcReportFiIdsAfter = collect($this->getJson('/api/v1/reports/floor-building?date=2026-12-10')->assertStatus(200)->json('data.floor_incharges_comparison'))
                ->pluck('incharge.id')
                ->all();
            $this->assertContains($ranveer->id, $parcReportFiIdsAfter);
        } finally {
            @unlink($path);
        }
    }

    public function test_jpr_csv_incharge_import_routes_supervisors_to_buildings_and_floor_incharges_to_jpr_wing(): void
    {
        $jpr = Campus::query()->firstOrCreate(
            ['code' => 'JPR'],
            ['name' => 'Jaipur Gopalpura Bypass', 'short_name' => 'JPR', 'sort_order' => 4, 'is_active' => true],
        );
        $c1 = Building::query()->firstOrCreate(
            ['campus_id' => $jpr->id, 'code' => 'C1'],
            ['name' => 'Jaipur Campus-1 (JEE / Shared)', 'stream' => 'ALL', 'sort_order' => 1, 'is_active' => true],
        );
        $c2 = Building::query()->firstOrCreate(
            ['campus_id' => $jpr->id, 'code' => 'C2'],
            ['name' => 'Jaipur Campus-2 (NEET)', 'stream' => 'ALL', 'sort_order' => 2, 'is_active' => true],
        );
        Room::query()->firstOrCreate(
            ['building_id' => $c1->id, 'room_no' => '401'],
            ['campus_id' => $jpr->id, 'room_type' => 'CLASSROOM', 'floor_number' => 4, 'floor_label' => '4th Floor', 'capacity' => 120, 'is_active' => true],
        );
        Room::query()->firstOrCreate(
            ['building_id' => $c2->id, 'room_no' => '301'],
            ['campus_id' => $jpr->id, 'room_type' => 'CLASSROOM', 'floor_number' => 3, 'floor_label' => '3rd Floor', 'capacity' => 120, 'is_active' => true],
        );

        $csvPath = tempnam(sys_get_temp_dir(), 'jpr_inc_').'.csv';
        file_put_contents($csvPath, implode("\n", [
            'PCP-PRINCE JAIPUR,,,,,,,,,,,,,,',
            'S. NO.,E Code,Name,Designation,Mobile No. 1, Mobile No. 2,,,,,,,,,',
            '1,6681,Mr. Shakti Singh Shekhawat,Supervisor (Campus-1),7742181470,,,,,,,,,,',
            '2,6680,Mr. Lokendra Singh,Supervisor (Campus-2),6378106812,,,,,,,,,,',
            '3,4979,Mr. Deepak Budania,Floor Incharge,9636762991,,,,,,,,,,',
            '4,7632,Mr. Pawan Purohit,Floor Incharge,9460021459,,,,,,,,,,',
            '5,7862,Mr. Sandeep Bugalia,Floor Incharge,9783044777,,,,,,,,,,',
            '6,9763,Mr. Ramkesh Gurjar,Floor Incharge,8279202948,,,,,,,,,,',
            '"Gopalpura Bypass Rd, Near Riddhi-Siddhi Circle, Jaipur (Raj.) 302018               9610-81-3222",,,,,,,,,,,,,,',
        ]));

        try {
            $this->artisan('pcp:import-wing-rosters', [
                '--jpr-incharge' => $csvPath,
            ])->assertExitCode(0);

            $c1->refresh();
            $c2->refresh();
            $this->assertSame(4, $c1->total_floors);
            $this->assertSame(3, $c2->total_floors);

            $shakti = User::query()->where('employee_code', '6681')->firstOrFail();
            $lokendra = User::query()->where('employee_code', '6680')->firstOrFail();
            $deepak = User::query()->where('employee_code', '4979')->firstOrFail();

            $this->assertSame(UserRole::BUILDING_INCHARGE, $shakti->role);
            $this->assertSame($jpr->id, $shakti->campus_id);
            $this->assertSame($c1->id, $shakti->assigned_building_id);
            $this->assertSame([$c1->id], $shakti->assignedBuildingIds());
            $this->assertSame('WING_SCOPED', $shakti->visibility_mode);
            $this->assertSame([$jpr->id], $shakti->visibleCampusIds());

            $this->assertSame(UserRole::BUILDING_INCHARGE, $lokendra->role);
            $this->assertSame([$c2->id], $lokendra->assignedBuildingIds());
            $this->assertSame('WING_SCOPED', $lokendra->visibility_mode);
            $this->assertSame([$jpr->id], $lokendra->visibleCampusIds());

            $this->assertSame(UserRole::FLOOR_INCHARGE, $deepak->role);
            $this->assertSame($jpr->id, $deepak->campus_id);
            $this->assertNull($deepak->assigned_building_id);
            $this->assertNull($deepak->assigned_floor);
            $this->assertSame('WING_SCOPED', $deepak->visibility_mode);
            $this->assertSame([$jpr->id], $deepak->visibleCampusIds());
            $this->assertTrue($deepak->isVisibleInCampus($jpr->id));
            $this->assertFalse($deepak->isVisibleInCampus($this->parc->id));

            // Idempotent re-run must not create duplicates
            $res2 = app(WingRosterExcelImportService::class)->importFloorAndBuildingIncharges($csvPath, 'JPR', null);
            $this->assertSame(6, $res2['rows_processed']);
            $this->assertSame(0, $res2['users_created']);
            $this->assertSame(6, $res2['users_updated']);
            $this->assertSame(2, $res2['building_incharges']);
            $this->assertSame(4, $res2['floor_incharges']);
        } finally {
            @unlink($csvPath);
        }
    }

    /**
     * @param  list<array{name: string, state: string, rows: array<int, array<string, string>>}>  $sheets
     */
    private function createSyntheticXlsx(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pcp_xlsx_').'.xlsx';
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->assertTrue($opened === true);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        $sheetNodes = '';
        $relNodes = '';
        foreach ($sheets as $idx => $sheet) {
            $num = $idx + 1;
            $rId = 'rId'.$num;
            $stateAttr = $sheet['state'] !== 'visible' ? ' state="'.htmlspecialchars($sheet['state'], ENT_XML1).'"' : '';
            $sheetNodes .= '<sheet name="'.htmlspecialchars($sheet['name'], ENT_XML1).'" sheetId="'.$num.'"'.$stateAttr.' r:id="'.$rId.'"/>';
            $relNodes .= '<Relationship Id="'.$rId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$num.'.xml"/>';

            $rowsXml = '';
            foreach ($sheet['rows'] as $rNum => $cells) {
                $cellsXml = '';
                foreach ($cells as $col => $val) {
                    $cellsXml .= '<c r="'.$col.$rNum.'" t="inlineStr"><is><t>'.htmlspecialchars($val, ENT_XML1).'</t></is></c>';
                }
                $rowsXml .= '<row r="'.$rNum.'">'.$cellsXml.'</row>';
            }

            $zip->addFromString("xl/worksheets/sheet{$num}.xml", '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rowsXml.'</sheetData></worksheet>');
        }

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheetNodes.'</sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relNodes.'</Relationships>');

        $zip->close();

        return $path;
    }
}
