<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\SupportDesk\Models\UserLoginEvent;
use App\SupportDesk\Services\SupportAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class DeepSystemAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private Campus $campusC;

    private Building $buildingA;

    private Building $buildingB;

    private Building $buildingC;

    private Room $roomA;

    private Room $roomB;

    private Room $roomC;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campusA = Campus::query()->create(['code' => 'WGA', 'name' => 'Wing A', 'short_name' => 'WGA', 'is_active' => true, 'sort_order' => 1]);
        $this->campusB = Campus::query()->create(['code' => 'WGB', 'name' => 'Wing B', 'short_name' => 'WGB', 'is_active' => true, 'sort_order' => 2]);
        $this->campusC = Campus::query()->create(['code' => 'WGC', 'name' => 'Wing C', 'short_name' => 'WGC', 'is_active' => true, 'sort_order' => 3]);

        $this->buildingA = Building::query()->create(['campus_id' => $this->campusA->id, 'code' => 'BA1', 'name' => 'Bld A', 'is_active' => true]);
        $this->buildingB = Building::query()->create(['campus_id' => $this->campusB->id, 'code' => 'BB1', 'name' => 'Bld B', 'is_active' => true]);
        $this->buildingC = Building::query()->create(['campus_id' => $this->campusC->id, 'code' => 'BC1', 'name' => 'Bld C', 'is_active' => true]);

        $this->roomA = Room::query()->create(['campus_id' => $this->campusA->id, 'building_id' => $this->buildingA->id, 'room_no' => '101', 'room_type' => 'CLASSROOM', 'floor_label' => '1st Floor', 'floor_number' => 1, 'is_active' => true]);
        $this->roomB = Room::query()->create(['campus_id' => $this->campusB->id, 'building_id' => $this->buildingB->id, 'room_no' => '201', 'room_type' => 'CLASSROOM', 'floor_label' => '2nd Floor', 'floor_number' => 2, 'is_active' => true]);
        $this->roomC = Room::query()->create(['campus_id' => $this->campusC->id, 'building_id' => $this->buildingC->id, 'room_no' => '301', 'room_type' => 'CLASSROOM', 'floor_label' => '3rd Floor', 'floor_number' => 3, 'is_active' => true]);
    }

    private function createUser(UserRole $role, string $email, ?int $campusId = null, array $visibleCampusIds = [], bool $superAdmin = false): User
    {
        $user = new User([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'StrongPass#2027',
        ]);
        $user->role = $role;
        $user->campus_id = $campusId;
        $user->is_super_admin = $superAdmin;
        $user->visibility_mode = $superAdmin ? 'GLOBAL' : 'WING_SCOPED';
        if ($visibleCampusIds !== []) {
            $user->visible_campus_ids = $visibleCampusIds;
        }
        $user->is_active = true;
        $user->save();

        return $user;
    }

    public function test_divisions_index_handles_multi_wing_and_admin_without_undefined_variable_crash(): void
    {
        OcsDivision::query()->create(['campus_id' => $this->campusA->id, 'code' => 'DA', 'name' => 'Div A', 'stream' => 'NEET', 'is_active' => true]);
        OcsDivision::query()->create(['campus_id' => $this->campusB->id, 'code' => 'DB', 'name' => 'Div B', 'stream' => 'JEE', 'is_active' => true]);
        OcsDivision::query()->create(['campus_id' => $this->campusC->id, 'code' => 'DC', 'name' => 'Div C', 'stream' => 'NEET', 'is_active' => true]);

        $multiWing = $this->createUser(
            UserRole::ACADEMIC_HEAD,
            'multi.div@pcp.edu',
            $this->campusA->id,
            [$this->campusA->id, $this->campusB->id],
        );
        Sanctum::actingAs($multiWing);

        $res = $this->getJson('/api/v1/ocs/divisions')->assertOk();
        $codes = collect($res->json('data.divisions'))->pluck('code')->sort()->values()->all();
        $this->assertSame(['DA', 'DB'], $codes);

        $this->getJson('/api/v1/ocs/divisions?campus_id='.$this->campusC->id)->assertForbidden();
    }

    public function test_daily_excel_export_blocks_multi_wing_cross_campus_data_leak(): void
    {
        $date = '2027-01-02';
        $facA = Faculty::query()->create(['emp_code' => 'EA1', 'faculty_code' => 'FA1', 'name' => 'Teacher A', 'home_campus_id' => $this->campusA->id, 'subject' => 'Physics']);
        $facB = Faculty::query()->create(['emp_code' => 'EB1', 'faculty_code' => 'FB1', 'name' => 'Teacher B', 'home_campus_id' => $this->campusB->id, 'subject' => 'Chemistry']);
        $facC = Faculty::query()->create(['emp_code' => 'EC1', 'faculty_code' => 'FC1', 'name' => 'Teacher C Secret', 'home_campus_id' => $this->campusC->id, 'subject' => 'Maths']);

        FacultyDprTask::query()->create([
            'schedule_date' => $date, 'faculty_id' => $facA->id, 'campus_id' => $this->campusA->id, 'credit_campus_id' => $this->campusA->id,
            'building_id' => $this->buildingA->id, 'room_id' => $this->roomA->id, 'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value, 'source' => 'OCS', 'batch_display' => 'BATCH-A',
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => $date, 'faculty_id' => $facB->id, 'campus_id' => $this->campusB->id, 'credit_campus_id' => $this->campusB->id,
            'building_id' => $this->buildingB->id, 'room_id' => $this->roomB->id, 'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value, 'source' => 'OCS', 'batch_display' => 'BATCH-B',
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => $date, 'faculty_id' => $facC->id, 'campus_id' => $this->campusC->id, 'credit_campus_id' => $this->campusC->id,
            'building_id' => $this->buildingC->id, 'room_id' => $this->roomC->id, 'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value, 'source' => 'OCS', 'batch_display' => 'SECRET-BATCH-C',
        ]);

        $multiWing = $this->createUser(
            UserRole::ACADEMIC_HEAD,
            'multi.export@pcp.edu',
            $this->campusA->id,
            [$this->campusA->id, $this->campusB->id],
        );
        Sanctum::actingAs($multiWing);

        $response = $this->get("/api/v1/exports/daily-excel?date={$date}&date_from={$date}&date_to={$date}");
        $response->assertOk();

        $tmp = tempnam(sys_get_temp_dir(), 'pcp_xlsx_');
        file_put_contents($tmp, $response->streamedContent());
        try {
            $spreadsheet = IOFactory::load($tmp);
            $tasksSheet = $spreadsheet->getSheetByName('ALL_TASKS');
            $this->assertNotNull($tasksSheet);
            $rows = $tasksSheet->toArray();
            $campusCodes = collect(array_slice($rows, 1))->pluck(2)->filter()->unique()->sort()->values()->all();
            $this->assertSame(['WGA', 'WGB'], $campusCodes);
            $this->assertStringNotContainsString('SECRET-BATCH-C', json_encode($rows));
        } finally {
            @unlink($tmp);
        }
    }

    public function test_floor_warning_normalizes_warning_date_before_holiday_check(): void
    {
        $admin = $this->createUser(UserRole::ADMIN_HEAD, 'admin.warn@pcp.edu', null, [], true);
        $floorUser = $this->createUser(UserRole::FLOOR_INCHARGE, 'fi.warn@pcp.edu', $this->campusA->id, [$this->campusA->id]);
        $floorUser->assigned_building_id = $this->buildingA->id;
        $floorUser->save();

        AcademicCalendarDay::query()->create([
            'calendar_date' => '2027-01-05',
            'campus_id' => $this->campusA->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Test Holiday',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $admin->id,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $floorUser->id,
            'building_id' => $this->buildingA->id,
            'warning_date' => '2027/01/05',
            'category' => 'MANUAL',
            'reason' => 'Missed entry check test',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'HOLIDAY_LOCKED');
    }

    public function test_notifications_exclude_dismissed_via_not_exists_subquery(): void
    {
        $user = $this->createUser(UserRole::TEACHER, 'notif.teacher@pcp.edu', $this->campusA->id, [$this->campusA->id]);

        $n1 = NotificationLog::query()->create([
            'user_id' => $user->id, 'channel' => 'WEB_PUSH', 'event_type' => 'SCHEDULE_UPDATE',
            'recipient' => $user->email, 'title' => 'Keep Alert', 'body' => 'Body 1', 'status' => 'SENT',
            'schedule_date' => '2027-01-02', 'sent_at' => now(),
        ]);
        $n2 = NotificationLog::query()->create([
            'user_id' => $user->id, 'channel' => 'WEB_PUSH', 'event_type' => 'SCHEDULE_UPDATE',
            'recipient' => $user->email, 'title' => 'Dismissed Alert', 'body' => 'Body 2', 'status' => 'SENT',
            'schedule_date' => '2027-01-02', 'sent_at' => now(),
        ]);

        DB::table('notification_dismissals')->insert([
            'user_id' => $user->id,
            'notification_log_id' => $n2->id,
            'created_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $res = $this->getJson('/api/v1/notifications?exclude_dismissed=1')->assertOk();
        $ids = collect($res->json('data.notification_logs'))->pluck('id')->all();

        $this->assertSame([$n1->id], $ids);
        $this->assertSame(1, $res->json('data.unread_count'));
    }

    public function test_support_analytics_sql_aggregates_login_events_and_streams_notifications(): void
    {
        $owner = $this->createUser(UserRole::PLATFORM_OWNER, 'owner.audit@pcp.edu', null, [], false);
        $teacher = $this->createUser(UserRole::TEACHER, 't.analytics@pcp.edu', $this->campusA->id, [$this->campusA->id]);

        UserLoginEvent::query()->create([
            'user_id' => $teacher->id,
            'campus_id' => $this->campusA->id,
            'user_role' => UserRole::TEACHER->value,
            'auth_mode' => 'cookie',
            'device_type' => 'DESKTOP_WEB',
            'device_label' => 'Windows · Chrome',
            'login_date_ist' => '2027-01-01',
            'logged_in_at' => now()->subDay(),
        ]);
        UserLoginEvent::query()->create([
            'user_id' => $teacher->id,
            'campus_id' => $this->campusA->id,
            'user_role' => UserRole::TEACHER->value,
            'auth_mode' => 'bearer',
            'device_type' => 'ANDROID_APP',
            'device_label' => 'Android App',
            'login_date_ist' => '2027-01-02',
            'logged_in_at' => now(),
        ]);

        NotificationLog::query()->create([
            'user_id' => $teacher->id, 'channel' => 'WEB_PUSH', 'event_type' => 'PUSH_TEST',
            'recipient' => $teacher->email, 'title' => 'T1', 'body' => 'B1', 'status' => 'SENT',
            'sent_at' => now(),
        ]);

        $service = app(SupportAnalyticsService::class);
        $usersResp = $service->listUsers(['date_from' => '2027-01-01', 'date_to' => '2027-01-02']);
        $row = collect($usersResp['users'])->firstWhere('id', $teacher->id);

        $this->assertNotNull($row);
        $this->assertSame(2, $row['logins_in_range']);
        $this->assertSame(2, $row['login_days_in_range']);
        $this->assertTrue($row['app_installed']);
        $this->assertSame('ANDROID_APP', $row['primary_device_type']);
        $this->assertSame(1, $row['notifications_received_count']);
        $this->assertSame(1, $usersResp['kpis']['notifications_delivered']);
        $this->assertNotSame($owner->id, $row['id']);
    }

    public function test_scheduler_compliance_clamps_excessive_date_span(): void
    {
        $admin = $this->createUser(UserRole::ADMIN_HEAD, 'admin.sched@pcp.edu', null, [], true);
        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/v1/governance/scheduler-compliance?date_from=2020-01-01&date_to=2027-01-02')
            ->assertOk();

        $this->assertSame('2026-10-02', $res->json('report.date_from'));
        $this->assertSame('2027-01-02', $res->json('report.date_to'));
    }

    public function test_ocs_store_blocks_cross_wing_execution_campus_for_wing_scoped_scheduler(): void
    {
        $divA = OcsDivision::query()->create(['campus_id' => $this->campusA->id, 'code' => 'DA1', 'name' => 'Div A1', 'stream' => 'NEET', 'is_active' => true]);
        $schedA = $this->createUser(UserRole::SCHEDULER, 'sched.exec@pcp.edu', $this->campusA->id, [$this->campusA->id]);
        Sanctum::actingAs($schedA);

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $divA->id,
            'campus_id' => $this->campusA->id,
            'execution_campus_id' => $this->campusC->id,
            'building_id' => $this->buildingA->id,
            'room_id' => $this->roomA->id,
            'schedule_date' => '2027-01-04',
            'task_type' => 'VIDEO_RECORDING',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertForbidden();
    }

    public function test_birthdays_filters_month_days_in_sql(): void
    {
        $today = now('Asia/Kolkata');
        $inThreeDays = $today->copy()->addDays(3);
        $farDate = $today->copy()->addMonths(4);

        $facHit = Faculty::query()->create([
            'emp_code' => 'BD1', 'faculty_code' => 'FBD1', 'name' => 'Birthday Hit',
            'home_campus_id' => $this->campusA->id, 'subject' => 'Physics',
            'date_of_birth' => '1990-'.$inThreeDays->format('m-d'),
        ]);
        Faculty::query()->create([
            'emp_code' => 'BD2', 'faculty_code' => 'FBD2', 'name' => 'Birthday Miss',
            'home_campus_id' => $this->campusA->id, 'subject' => 'Maths',
            'date_of_birth' => '1990-'.$farDate->format('m-d'),
        ]);

        $admin = $this->createUser(UserRole::ADMIN_HEAD, 'admin.bday@pcp.edu', null, [], true);
        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/v1/governance/birthdays')->assertOk();
        $codes = collect($res->json('data.items'))->pluck('code')->all();
        $this->assertContains($facHit->faculty_code, $codes);
        $this->assertNotContains('FBD2', $codes);
    }

    public function test_dsp_active_lecture_map_only_eager_loads_matching_batch_plans(): void
    {
        $facA = Faculty::query()->create(['emp_code' => 'DM1', 'faculty_code' => 'FDM1', 'name' => 'DSP Fac', 'home_campus_id' => $this->campusA->id, 'subject' => 'Physics']);
        $admin = $this->createUser(UserRole::ADMIN_HEAD, 'admin.dspmap@pcp.edu', null, [], true);

        $matchPlan = \App\Models\DspPlan::query()->create([
            'campus_id' => $this->campusA->id, 'batch_display' => 'NEET-ALPHA', 'subject' => 'Physics',
            'title' => 'Alpha Physics', 'start_date' => '2027-01-01', 'total_lectures' => 1, 'total_planned_days' => 1,
            'status' => 'ACTIVE', 'is_master_plan' => false, 'uploaded_by_user_id' => $admin->id,
        ]);
        \App\Models\DspLecture::query()->create([
            'dsp_plan_id' => $matchPlan->id, 'lecture_no' => 1, 'topic_name' => 'Kinematics',
            'topic_planned_days' => 1, 'planned_day_index' => 1, 'planned_date' => '2027-01-01',
        ]);

        $otherPlan = \App\Models\DspPlan::query()->create([
            'campus_id' => $this->campusA->id, 'batch_display' => 'JEE-OMEGA', 'subject' => 'Maths',
            'title' => 'Omega Maths', 'start_date' => '2027-01-01', 'total_lectures' => 1, 'total_planned_days' => 1,
            'status' => 'ACTIVE', 'is_master_plan' => false, 'uploaded_by_user_id' => $admin->id,
        ]);
        \App\Models\DspLecture::query()->create([
            'dsp_plan_id' => $otherPlan->id, 'lecture_no' => 1, 'topic_name' => 'Calculus',
            'topic_planned_days' => 1, 'planned_day_index' => 1, 'planned_date' => '2027-01-01',
        ]);

        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-02', 'faculty_id' => $facA->id, 'campus_id' => $this->campusA->id, 'credit_campus_id' => $this->campusA->id,
            'building_id' => $this->buildingA->id, 'room_id' => $this->roomA->id, 'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED->value, 'source' => 'OCS', 'batch_display' => 'NEET ALPHA', 'subject' => 'Physics',
        ]);

        DB::enableQueryLog();
        $map = \App\Services\DspTrackingEngineService::resolveActiveLectureMapForTasks(collect([$task]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertArrayHasKey($task->id, $map);
        $this->assertSame($matchPlan->id, $map[$task->id]['plan_id']);
        $this->assertSame('Kinematics', $map[$task->id]['lecture_name']);
        $lecQuery = collect($queries)->first(static fn (array $q): bool => str_contains((string) $q['query'], 'from "dsp_lectures"'));
        $this->assertNotNull($lecQuery);
        $sql = (string) $lecQuery['query'];
        $bindings = $lecQuery['bindings'];
        $this->assertTrue(
            $bindings === [$matchPlan->id] || ($bindings === [] && preg_match('/\bin\s*\(\s*'.$matchPlan->id.'\s*\)/i', $sql) === 1),
            "Unexpected dsp_lectures query: {$sql} with bindings ".json_encode($bindings),
        );
    }
}
