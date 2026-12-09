<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WingIsolationAndProfileScopeTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $parcB4;

    private Building $parcB5;

    private Building $pircB1;

    private Room $parcB4Room;

    private Room $pircB1Room;

    private OcsDivision $parcDiv;

    private OcsDivision $pircDiv;

    private Batch $centralBatch;

    private User $superAdmin;

    private User $parcWingAdmin;

    private User $biUser;

    private User $fiB4User;

    private User $fiB5User;

    private User $teacherUser;

    private Faculty $centralTeacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $this->parcB4 = Building::query()->create(['campus_id' => $this->parc->id, 'code' => 'B4', 'name' => 'PaRC Block 4', 'stream' => 'NEET', 'sort_order' => 1]);
        $this->parcB5 = Building::query()->create(['campus_id' => $this->parc->id, 'code' => 'B5', 'name' => 'PaRC Block 5', 'stream' => 'NEET', 'sort_order' => 2]);
        $this->pircB1 = Building::query()->create(['campus_id' => $this->pirc->id, 'code' => 'PR1', 'name' => 'PiRC Block 1', 'stream' => 'JEE', 'sort_order' => 1]);

        $this->parcB4Room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcB4->id,
            'room_no' => 'B4-09',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1ST FLOOR',
        ]);
        Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcB5->id,
            'room_no' => 'B5-102',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1ST FLOOR',
        ]);
        $this->pircB1Room = Room::query()->create([
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircB1->id,
            'room_no' => 'PR-101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1ST FLOOR',
        ]);

        $this->parcDiv = OcsDivision::query()->create(['campus_id' => $this->parc->id, 'code' => 'PARC_NEET', 'name' => 'PaRC NEET', 'stream' => 'NEET', 'sort_order' => 1]);
        $this->pircDiv = OcsDivision::query()->create(['campus_id' => $this->pirc->id, 'code' => 'PIRC_JEE', 'name' => 'PiRC JEE', 'stream' => 'JEE', 'sort_order' => 2]);

        $this->centralBatch = Batch::query()->create([
            'campus_id' => $this->pirc->id,
            'ocs_division_id' => $this->pircDiv->id,
            'code' => 'CEN-B1',
            'name' => 'Centralized Target Batch',
            'short_class_label' => 'Target Batch',
            'is_active' => true,
        ]);

        $this->superAdmin = User::query()->create(['name' => 'Super Admin', 'email' => 'super@pcp.edu', 'password' => 'Pcp@2026']);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->campus_id = $this->parc->id;
        $this->superAdmin->save();

        $this->parcWingAdmin = User::query()->create([
            'name' => 'PaRC Wing Admin',
            'email' => 'wing.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->parcWingAdmin->role = UserRole::SCHEDULER;
        $this->parcWingAdmin->campus_id = $this->parc->id;
        $this->parcWingAdmin->permissions = ['ocs_scheduler', 'reports_all_faculty', 'audit_alerts'];
        $this->parcWingAdmin->save();

        $this->biUser = User::query()->create(['name' => 'B4 Building Head', 'email' => 'bi.b4@pcp.edu', 'password' => 'Pcp@2026']);
        $this->biUser->role = UserRole::BUILDING_INCHARGE;
        $this->biUser->campus_id = $this->parc->id;
        $this->biUser->assigned_building_id = $this->parcB4->id;
        $this->biUser->save();
        $this->biUser->assignedBuildings()->sync([$this->parcB4->id]);

        $this->fiB4User = User::query()->create(['name' => 'B4 Floor Lead', 'email' => 'fi.b4@pcp.edu', 'phone' => '9829011122', 'password' => 'Pcp@2026']);
        $this->fiB4User->role = UserRole::FLOOR_INCHARGE;
        $this->fiB4User->campus_id = $this->parc->id;
        $this->fiB4User->assigned_building_id = $this->parcB4->id;
        $this->fiB4User->assigned_floor = '1ST FLOOR';
        $this->fiB4User->save();

        $this->fiB5User = User::query()->create(['name' => 'B5 Floor Lead', 'email' => 'fi.b5@pcp.edu', 'phone' => '9829033344', 'password' => 'Pcp@2026']);
        $this->fiB5User->role = UserRole::FLOOR_INCHARGE;
        $this->fiB5User->campus_id = $this->parc->id;
        $this->fiB5User->assigned_building_id = $this->parcB5->id;
        $this->fiB5User->assigned_floor = '1ST FLOOR';
        $this->fiB5User->save();

        $this->teacherUser = User::query()->create(['name' => 'Central Faculty', 'email' => 'teacher.cen@pcp.edu', 'password' => 'Pcp@2026']);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->pirc->id;
        $this->teacherUser->save();

        $this->centralTeacher = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '7001',
            'faculty_code' => 'CENF',
            'name' => 'Mr. Central Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->pirc->id,
            'min_daily_duty_minutes' => 480,
        ]);

        // Pre-seed one published PiRC slot for the centralized teacher at 08:00-09:20
        $pircSlot = OcsSlot::query()->create([
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-08',
            'weekday' => 2,
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircB1->id,
            'room_id' => $this->pircB1Room->id,
            'batch_id' => $this->centralBatch->id,
            'batch_display' => $this->centralBatch->name,
            'short_class_label' => 'Target Batch',
            'faculty_id' => $this->centralTeacher->id,
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $this->pirc->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $pircTask = FacultyDprTask::query()->create([
            'ocs_slot_id' => $pircSlot->id,
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->centralTeacher->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'building_id' => $this->pircB1->id,
            'room_id' => $this->pircB1Room->id,
            'batch_display' => $this->centralBatch->name,
            'short_class_label' => 'Target Batch',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $pircTask->id,
            'logged_by_user_id' => $this->superAdmin->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:00:00',
            'actual_out_time' => '09:20:00',
            'credit_faculty_id' => $this->centralTeacher->id,
            'credit_minutes' => 80,
            'lock_at' => now()->addHour(),
        ]);

        // Also seed a PaRC afternoon slot for centralized teacher so both wings have data
        $parcTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->centralTeacher->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->parcB4->id,
            'room_id' => $this->parcB4Room->id,
            'batch_display' => 'PaRC Batch A',
            'short_class_label' => 'Target',
            'subject' => 'Physics',
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $parcTask->id,
            'logged_by_user_id' => $this->fiB4User->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '14:00:00',
            'actual_out_time' => '15:00:00',
            'credit_faculty_id' => $this->centralTeacher->id,
            'credit_minutes' => 60,
            'lock_at' => now()->addHour(),
        ]);
    }

    public function test_building_incharge_views_only_assigned_floor_incharge_profiles_while_floor_incharge_views_only_self(): void
    {
        Sanctum::actingAs($this->biUser, [UserRole::BUILDING_INCHARGE->value]);

        // Building Incharge gets ONLY Floor Incharge(s) assigned to their building (B4), never B5 or Teachers or Admins
        $dir = $this->getJson('/api/v1/profiles')->assertOk();
        $dir->assertJsonPath('data.directory_mode', 'BUILDING_FLOOR_TEAM');
        $profileIds = collect($dir->json('data.profiles'))->pluck('user_id')->all();
        $this->assertSame([$this->fiB4User->id], $profileIds);

        // Building Incharge inspects assigned B4 Floor Incharge profile cleanly (read-only)
        $this->getJson("/api/v1/profiles/user/{$this->fiB4User->id}")
            ->assertOk()
            ->assertJsonPath('data.profile.assigned_building.code', 'B4')
            ->assertJsonPath('data.profile.assigned_floor', '1ST FLOOR')
            ->assertJsonPath('data.profile.can_edit', false)
            ->assertJsonPath('data.profile.phone', '9829011122');

        // Strictly blocked from unassigned building B5 Floor Incharge, Teachers, and editing
        $this->getJson("/api/v1/profiles/user/{$this->fiB5User->id}")->assertStatus(403);
        $this->getJson("/api/v1/profiles/user/{$this->teacherUser->id}")->assertStatus(403);
        $this->getJson("/api/v1/profiles/faculty/{$this->centralTeacher->id}")->assertStatus(403);
        $this->putJson("/api/v1/profiles/user/{$this->fiB4User->id}", ['name' => 'Hack'])->assertStatus(403);

        // Building & Floor Oversight users are strictly blocked from Teacher /reports/overview & CSV
        $this->getJson('/api/v1/reports/overview?scope=ALL')->assertStatus(403);
        $this->get('/api/v1/reports/export-csv')->assertStatus(403);
        $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.viewer_mode', 'BUILDING_INCHARGE_OVERSIGHT');

        // Floor Incharge strictly sees ONLY own profile and own anonymous report
        Sanctum::actingAs($this->fiB4User, [UserRole::FLOOR_INCHARGE->value]);
        $this->getJson('/api/v1/profile')->assertOk()->assertJsonPath('data.profile.user_id', $this->fiB4User->id);
        $this->getJson('/api/v1/profiles')->assertStatus(403);
        $this->getJson("/api/v1/profiles/user/{$this->biUser->id}")->assertStatus(403);
        $this->getJson("/api/v1/profiles/user/{$this->fiB5User->id}")->assertStatus(403);
        $this->getJson('/api/v1/reports/overview?scope=ALL')->assertStatus(403);
        $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.viewer_mode', 'FLOOR_INCHARGE_ANONYMOUS');
    }

    public function test_wing_admin_sees_only_assigned_wing_schedules_and_reports_with_centralized_faculty_and_batches(): void
    {
        Sanctum::actingAs($this->parcWingAdmin, [UserRole::SCHEDULER->value]);

        // Auth me reports explicit wing restriction
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.wing_restricted_campus_id', $this->parc->id);

        // Bootstrap filters campuses/divisions/buildings/rooms to PARC while keeping faculty & batches centralized
        $boot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $campusCodes = collect($boot->json('data.campuses'))->pluck('code')->all();
        $divCodes = collect($boot->json('data.ocs_divisions'))->pluck('code')->all();
        $batchCodes = collect($boot->json('data.batches'))->pluck('code')->all();
        $facCodes = collect($boot->json('data.faculty'))->pluck('faculty_code')->all();

        $this->assertSame(['PARC'], $campusCodes);
        $this->assertSame(['PARC_NEET'], $divCodes);
        $this->assertContains('CEN-B1', $batchCodes);
        $this->assertContains('CENF', $facCodes);

        // Allowed to load own wing OCS matrix; blocked (403) from other wing's campus/division
        $this->getJson("/api/v1/ocs/matrix?division_id={$this->parcDiv->id}&date=2026-12-08")->assertOk();
        $this->getJson("/api/v1/ocs/matrix?division_id={$this->pircDiv->id}&date=2026-12-08")->assertStatus(403);
        $this->getJson("/api/v1/ocs/matrix?division_id=ALL&all=1&campus_id={$this->pirc->id}&date=2026-12-08")->assertStatus(403);

        // Cannot create slot in PIRC (403)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->pircDiv->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->pirc->id,
            'building_id' => $this->pircB1->id,
            'room_id' => $this->pircB1Room->id,
            'batch_id' => $this->centralBatch->id,
            'faculty_id' => $this->centralTeacher->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:20',
        ])->assertStatus(403);

        // Assigning centralized faculty at 08:00-09:20 in PARC still flags cross-wing teacher clash (409)!
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcB4->id,
            'room_id' => $this->parcB4Room->id,
            'batch_id' => $this->centralBatch->id,
            'faculty_id' => $this->centralTeacher->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(409);

        // Clean non-overlapping slot in PARC using centralized batch & faculty succeeds!
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcB4->id,
            'room_id' => $this->parcB4Room->id,
            'batch_id' => $this->centralBatch->id,
            'faculty_id' => $this->centralTeacher->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:20',
        ])->assertCreated();

        // Reports & Analytics strictly show ONLY PARC tasks, excluding PIRC tasks; explicit ?campus_id=PIRC returns 403
        $rep = $this->getJson('/api/v1/reports/overview?scope=ALL&date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk();
        $repCampuses = collect($rep->json('data.tables.daily_attendance'))->pluck('campus_code')->unique()->values()->all();
        $this->assertSame(['PARC'], $repCampuses);
        $this->getJson("/api/v1/reports/overview?scope=ALL&campus_id={$this->pirc->id}")->assertStatus(403);

        $ana = $this->getJson('/api/v1/analytics/daily?date=2026-12-08')->assertOk();
        $this->assertSame(['PARC'], collect($ana->json('data.campus_summary'))->pluck('campus_code')->all());
        $this->getJson("/api/v1/analytics/daily?date=2026-12-08&campus_id={$this->pirc->id}")->assertStatus(403);

        // Super Admin still views all campuses & divisions cleanly
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $superBoot = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertEqualsCanonicalizing(['PARC', 'PIRC'], collect($superBoot->json('data.campuses'))->pluck('code')->all());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_reports_and_pdf_handle_bad_dates_and_mixed_task_types_without_errors(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 19, 30, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        // Submit EOD on a Doubt Clearing task even when there is only 1 offline class
        $dcTask = FacultyDprTask::query()
            ->where('faculty_id', $this->centralTeacher->id)
            ->where('task_type', TaskType::DOUBT_CLEARING->value)
            ->firstOrFail();

        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'remarks_by_faculty' => 'Doubt clearing session covered cleanly.',
            'entries' => [
                [
                    'dpr_task_id' => $dcTask->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Rotational Dynamics Doubts',
                    'lecture_no' => 'DC-02',
                    'students_count' => 18,
                ],
            ],
        ])->assertOk();

        // Teacher report must not exceed 100% EOD coverage or error on malformed dates
        $res = $this->getJson('/api/v1/reports/overview?scope=INDIVIDUAL&date_from=not-a-date&date_to=2026-12-08')
            ->assertOk();
        $this->assertLessThanOrEqual(100.0, (float) $res->json('data.headline_kpis.eod_coverage_pct'));

        // Teacher PDF downloads cleanly without throwing errors
        $pdf = $this->get('/api/v1/teacher/report-pdf?date_from=2026-12-01&date_to=2026-12-08')
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
    }
}
