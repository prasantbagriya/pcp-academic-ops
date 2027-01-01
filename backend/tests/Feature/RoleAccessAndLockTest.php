<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RoleAccessAndLockTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Faculty $facA;

    private Faculty $facB;

    private FacultyDprTask $parcTask;

    private FacultyDprTask $pircTask;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->setTime(19, 0, 0));
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        $uA = new User(['name' => 'Fac A', 'email' => 'faca@pcp.edu', 'password' => 'Pcp@2026']);
        $uA->role = UserRole::TEACHER;
        $uA->campus_id = $this->parc->id;
        $uA->save();

        $uB = new User(['name' => 'Fac B', 'email' => 'facb@pcp.edu', 'password' => 'Pcp@2026']);
        $uB->role = UserRole::TEACHER;
        $uB->campus_id = $this->pirc->id;
        $uB->save();

        $this->facA = Faculty::query()->create(['user_id' => $uA->id, 'emp_code' => '1001', 'faculty_code' => 'FA', 'name' => 'Fac A', 'home_campus_id' => $this->parc->id]);
        $this->facB = Faculty::query()->create(['user_id' => $uB->id, 'emp_code' => '1002', 'faculty_code' => 'FB', 'name' => 'Fac B', 'home_campus_id' => $this->pirc->id]);

        $today = now('Asia/Kolkata')->toDateString();

        $this->parcTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facA->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $this->pircTask = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
    }

    public function test_teacher_cannot_access_ocs_matrix_or_other_teacher_dpr(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $teacherUser = $this->facA->user()->firstOrFail();
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);

        $this->getJson('/api/v1/ocs/matrix')->assertStatus(403);
        $this->getJson("/api/v1/analytics/daily?date={$today}")->assertStatus(403);
        $this->getJson("/api/v1/faculty/{$this->facB->id}/dpr?date={$today}")->assertStatus(403);

        // Own DPR + EOD topic auto-accept succeed
        $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $this->postJson("/api/v1/teacher/dpr-tasks/{$this->parcTask->id}/eod", [
            'topic_name' => 'Biomolecules',
            'lecture_no' => 'Lecture 5',
        ])->assertOk()
            ->assertJsonPath('data.is_auto_accepted', true);
    }

    public function test_floor_incharge_is_campus_scoped_and_blocked_after_edit_lock(): void
    {
        $parcFloor = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        Sanctum::actingAs($parcFloor, [UserRole::FLOOR_INCHARGE->value]);

        // Cross-campus PIRC task is forbidden
        $this->postJson("/api/v1/floor/dpr-tasks/{$this->pircTask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
        ])->assertStatus(403);

        // Pre-assign substitute via Academic Head / Task setup (Floor Incharge records IN/OUT only).
        $this->parcTask->update(['substitute_faculty_id' => $this->facB->id]);

        // Entry logged within 30m window (at 08:10 for 08:00 start), then Exit logged within 30m after 09:20
        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->setTime(8, 10, 0));
        $this->postJson("/api/v1/floor/dpr-tasks/{$this->parcTask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facB->id,
            'actual_in_time' => '08:02',
        ])->assertOk();

        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->setTime(9, 21, 0));
        $this->postJson("/api/v1/floor/dpr-tasks/{$this->parcTask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::ARRANGEMENT->value,
            'substitute_faculty_id' => $this->facB->id,
            'actual_in_time' => '08:02',
            'actual_out_time' => '09:20',
        ])->assertOk()
            ->assertJsonPath('data.credit_faculty_id', $this->facB->id)
            ->assertJsonPath('data.credit_minutes', 78)
            ->assertJsonPath('data.is_locked', true);

        // Once completed, Floor Manager is IMMEDIATELY locked out of edits (423)
        $this->postJson("/api/v1/floor/dpr-tasks/{$this->parcTask->id}/log", [
            'status' => MonitoringStatus::NAHI_HUA->value,
            'hui_activity' => HuiActivity::SELF_STUDY->value,
        ])->assertStatus(423);

        // Admin / Academic Head override succeeds and logs AuditTrail
        $admin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        Sanctum::actingAs($admin, [UserRole::ADMIN_HEAD->value]);

        $this->postJson("/api/v1/floor/dpr-tasks/{$this->parcTask->id}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:00',
            'actual_out_time' => '09:20',
            'remark' => 'Verified on CCTV camera 4',
        ])->assertOk()
            ->assertJsonPath('data.credit_faculty_id', $this->facA->id)
            ->assertJsonPath('data.credit_minutes', 80);

        $this->assertDatabaseHas('audit_trails', [
            'entity_type' => 'MonitoringLog',
            'action' => 'ADMIN_OVERRIDE_MONITORING',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
