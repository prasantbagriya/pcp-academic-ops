<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\HuiActivity;
use App\Enums\MonitoringStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\EodTeachingLog;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private User $adminUser;

    private User $floorUser;

    private User $teacherUser;

    private Faculty $rsz;

    private Faculty $mkpc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $this->adminUser = User::query()->create(['name' => 'RKR Admin', 'email' => 'rkr@pcp.edu', 'password' => 'Pcp@2026']);
        $this->adminUser->role = UserRole::ADMIN_HEAD;
        $this->adminUser->campus_id = $this->parc->id;
        $this->adminUser->save();

        $this->floorUser = User::query()->create(['name' => 'PaRC Floor', 'email' => 'floor.parc@pcp.edu', 'password' => 'Pcp@2026']);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->campus_id = $this->parc->id;
        $this->floorUser->save();

        $this->teacherUser = User::query()->create(['name' => 'Rajendra Sewada', 'email' => 'rsz@pcp.edu', 'password' => 'Pcp@2026']);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Mr. Rajendra Sewada',
            'subject' => 'Biology',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $this->mkpc = Faculty::query()->create([
            'emp_code' => '9410',
            'faculty_code' => 'MKPC',
            'name' => 'Mr. Manoj Kumar',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->pirc->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $t1 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => '12th NEET',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->floorUser->id,
            'credit_faculty_id' => $this->rsz->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => HuiActivity::AS_SCHEDULED->value,
            'actual_in_time' => '08:00:00',
            'actual_out_time' => '09:20:00',
            'credit_minutes' => 80,
        ]);

        EodTeachingLog::query()->create([
            'dpr_task_id' => $t1->id,
            'faculty_id' => $this->rsz->id,
            'topic_name' => 'Molecular Basis of Inheritance',
            'lecture_no' => 'Lecture 4',
            'submitted_at' => now(),
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->mkpc->id,
            'campus_id' => $this->pirc->id,
            'credit_campus_id' => $this->pirc->id,
            'batch_display' => '11th JEE',
            'short_class_label' => '11th JEE',
            'subject' => 'Chemistry',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        TeacherNotice::query()->create([
            'faculty_id' => $this->rsz->id,
            'issued_by_user_id' => $this->adminUser->id,
            'notice_date' => '2026-12-08',
            'week_start_date' => '2026-12-07',
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Class Feedback Appreciate',
            'message' => 'Excellent syllabus pacing.',
            'email_status' => 'SENT',
            'push_status' => 'LOGGED',
        ]);
    }

    public function test_teacher_receives_strictly_own_visual_and_tabular_reports_only(): void
    {
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        // Even if teacher tries scope=ALL&faculty_id=$mkpc->id, backend strictly enforces own scope
        $res = $this->getJson("/api/v1/reports/overview?scope=ALL&faculty_id={$this->mkpc->id}");
        $res->assertOk()
            ->assertJsonPath('data.scope', 'INDIVIDUAL')
            ->assertJsonPath('data.selected_faculty.faculty_code', 'RSZ')
            ->assertJsonPath('data.headline_kpis.total_tasks', 1)
            ->assertJsonPath('data.headline_kpis.held_tasks', 1)
            ->assertJsonPath('data.headline_kpis.eod_submitted_count', 1)
            ->assertJsonCount(1, 'data.tables.all_faculty_summary')
            ->assertJsonCount(1, 'data.tables.daily_attendance')
            ->assertJsonCount(1, 'data.tables.eod_coverage');

        $csvRes = $this->get('/api/v1/reports/export-csv?report_type=eod');
        $csvRes->assertOk();
        $this->assertStringContainsString('Molecular Basis of Inheritance', $csvRes->streamedContent());

        // Teacher cannot access consolidated master PDF
        $this->get('/api/v1/reports/master-pdf')->assertStatus(403);

        // Teacher can download date-range Individual PDF for any selected dates (even range spanning empty days)
        $rangePdf = $this->get('/api/v1/teacher/report-pdf?date_from=2026-12-01&date_to=2026-12-08');
        $rangePdf->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $rangePdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $rangePdf->getContent());
    }

    public function test_admin_can_build_all_faculty_and_individual_teacher_reports_plus_master_pdf(): void
    {
        Sanctum::actingAs($this->adminUser, [UserRole::ADMIN_HEAD->value]);

        $allRes = $this->getJson('/api/v1/reports/overview?scope=ALL');
        $allRes->assertOk()
            ->assertJsonPath('data.scope', 'ALL')
            ->assertJsonPath('data.headline_kpis.faculty_count', 2)
            ->assertJsonPath('data.headline_kpis.total_tasks', 2)
            ->assertJsonCount(2, 'data.tables.all_faculty_summary')
            ->assertJsonCount(1, 'data.tables.monthly_summary')
            ->assertJsonCount(1, 'data.tables.yearly_summary')
            ->assertJsonCount(2, 'data.tables.subject_summary')
            ->assertJsonCount(2, 'data.tables.batch_summary')
            ->assertJsonCount(2, 'data.tables.room_utilization')
            ->assertJsonCount(2, 'data.tables.punctuality_proxy')
            ->assertJsonCount(2, 'data.visual_series.subject_breakdown')
            ->assertJsonCount(2, 'data.visual_series.campus_comparison');

        $subCsv = $this->get('/api/v1/reports/export-csv?report_type=subject_summary');
        $subCsv->assertOk();
        $this->assertStringContainsString('Biology', $subCsv->streamedContent());
        $this->assertStringContainsString('Chemistry', $subCsv->streamedContent());

        $puncCsv = $this->get('/api/v1/reports/export-csv?report_type=punctuality_proxy');
        $puncCsv->assertOk();
        $this->assertStringContainsString('RSZ', $puncCsv->streamedContent());

        $indRes = $this->getJson("/api/v1/reports/overview?scope=INDIVIDUAL&faculty_id={$this->mkpc->id}");
        $indRes->assertOk()
            ->assertJsonPath('data.scope', 'INDIVIDUAL')
            ->assertJsonPath('data.selected_faculty.faculty_code', 'MKPC')
            ->assertJsonPath('data.headline_kpis.total_tasks', 1)
            ->assertJsonCount(1, 'data.tables.daily_attendance');

        $pdfRes = $this->get('/api/v1/reports/master-pdf?scope=ALL');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());
    }
}
