<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\NotificationLog;
use App\Models\QuestionPaperTask;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class QuestionPaperTaskWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private User $ahParc;

    private User $qaParc;

    private User $teacherParcUser;

    private Faculty $facParc;

    private User $teacherPircUser;

    private Faculty $facPirc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $this->ahParc = User::query()->create([
            'name' => 'PARC Wing Head',
            'email' => 'ah_parc_qp@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->ahParc->role = UserRole::SCHEDULER;
        $this->ahParc->campus_id = $this->parc->id;
        $this->ahParc->visibility_mode = 'WING_SCOPED';
        $this->ahParc->is_super_admin = false;
        $this->ahParc->permissions = ['faculty_dpr', 'notices_dispatch', 'reports_all_faculty', 'ocs_scheduler'];
        $this->ahParc->is_active = true;
        $this->ahParc->save();

        $this->qaParc = User::query()->create([
            'name' => 'PARC Q & A Manager',
            'email' => 'qa_parc_qp@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->qaParc->role = UserRole::QA_MANAGER;
        $this->qaParc->campus_id = $this->parc->id;
        $this->qaParc->visibility_mode = 'WING_SCOPED';
        $this->qaParc->is_super_admin = false;
        $this->qaParc->is_active = true;
        $this->qaParc->save();

        $this->teacherParcUser = User::query()->create([
            'name' => 'Mr. Nirmal Doon',
            'email' => 'nkd_qp@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->teacherParcUser->role = UserRole::TEACHER;
        $this->teacherParcUser->campus_id = $this->parc->id;
        $this->teacherParcUser->visibility_mode = 'WING_SCOPED';
        $this->teacherParcUser->is_active = true;
        $this->teacherParcUser->save();

        $this->facParc = Faculty::query()->create([
            'user_id' => $this->teacherParcUser->id,
            'faculty_code' => 'NKD',
            'emp_code' => '2610',
            'name' => 'Mr. Nirmal Doon',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);

        $this->teacherPircUser = User::query()->create([
            'name' => 'PIRC Teacher',
            'email' => 'pirc_qp@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->teacherPircUser->role = UserRole::TEACHER;
        $this->teacherPircUser->campus_id = $this->pirc->id;
        $this->teacherPircUser->visibility_mode = 'WING_SCOPED';
        $this->teacherPircUser->is_active = true;
        $this->teacherPircUser->save();

        $this->facPirc = Faculty::query()->create([
            'user_id' => $this->teacherPircUser->id,
            'faculty_code' => 'PT1',
            'emp_code' => '9901',
            'name' => 'PIRC Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->pirc->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_standalone_question_paper_assign_submit_overdue_corrections_notice_and_reports(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 10, 0, 0, 'Asia/Kolkata'));

        // 1. RBAC & Wing scoping: Teacher cannot assign; PARC wing AH cannot assign to PIRC faculty
        Sanctum::actingAs($this->teacherParcUser);
        $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'Unauthorized',
            'due_at' => '2026-12-17T18:00',
        ])->assertForbidden();

        Sanctum::actingAs($this->ahParc);
        $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facPirc->id,
            'title' => 'Cross-wing Paper',
            'due_at' => '2026-12-17T18:00',
        ])->assertForbidden();

        // 2. Assign two standalone papers to NKD (zero timetable slots needed)
        $resOnTime = $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'NEET Minor Test-09 Chemistry Paper',
            'exam_type' => 'Minor Test',
            'batch_label' => 'ENTHUSE-A',
            'subject' => 'Chemistry',
            'question_count' => 45,
            'instructions' => 'NCERT Organic + Chemical Bonding',
            'due_at' => '2026-12-17T18:00',
        ])->assertCreated()
            ->assertJsonPath('data.effective_status', 'ASSIGNED');
        $paper1Id = (int) $resOnTime->json('data.id');

        $resLate = $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'Major Test-02 Full Syllabus Chemistry',
            'exam_type' => 'Major Test',
            'batch_label' => 'LEADER-B',
            'question_count' => 50,
            'due_at' => '2026-12-17T16:00',
        ])->assertCreated();
        $paper2Id = (int) $resLate->json('data.id');

        // Teacher notified & profile stats reflect pending papers
        $this->assertTrue(
            NotificationLog::query()
                ->where('event_type', 'QUESTION_PAPER_ASSIGNED')
                ->where('faculty_id', $this->facParc->id)
                ->exists()
        );

        Sanctum::actingAs($this->teacherParcUser);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.stats.question_papers_total', 2)
            ->assertJsonPath('data.profile.stats.question_papers_pending', 2);

        // Other wing teacher cannot submit NKD's paper
        Sanctum::actingAs($this->teacherPircUser);
        $this->postJson("/api/v1/question-papers/{$paper1Id}/submit", [
            'submission_note' => 'Tamper attempt',
        ])->assertForbidden();

        // 3. Teacher submits Paper 1 ON TIME at 14:00 IST
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 14, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->teacherParcUser);
        $this->postJson("/api/v1/question-papers/{$paper1Id}/submit", [
            'submission_note' => 'Submitted bilingual typed PDF + key to Test Cell',
            'submission_link' => 'https://drive.google.com/file/d/sample',
            'question_count' => 45,
        ])->assertOk()
            ->assertJsonPath('data.effective_status', 'SUBMITTED_ON_TIME')
            ->assertJsonPath('data.late_by_minutes', 0);

        // Plain scheduler without qa_paper_manager CANNOT finalize a submitted paper
        Sanctum::actingAs($this->ahParc);
        $this->postJson("/api/v1/question-papers/{$paper1Id}/verify")->assertForbidden();

        // Dedicated Q & A Manager approves & finalizes Paper 1
        Sanctum::actingAs($this->qaParc);
        $this->postJson("/api/v1/question-papers/{$paper1Id}/verify")
            ->assertOk()
            ->assertJsonPath('data.effective_status', 'VERIFIED')
            ->assertJsonPath('data.qa_review_status', 'APPROVED_FINAL')
            ->assertJsonPath('data.is_final', true);

        Sanctum::actingAs($this->ahParc);

        // 4. Advance clock past Paper 2 deadline -> overdue cron flags once & queues PAPER_DELAY
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 18, 30, 0, 'Asia/Kolkata'));
        $this->artisan('papers:flag-overdue')->assertExitCode(0);
        $this->artisan('papers:flag-overdue')->assertExitCode(0); // idempotent

        $paper2 = QuestionPaperTask::query()->findOrFail($paper2Id);
        $this->assertNotNull($paper2->overdue_flagged_at);
        $this->assertNotNull($paper2->delay_penalty_entry_id);
        $delayEntry = FacultyPenaltyEntry::query()->findOrFail($paper2->delay_penalty_entry_id);
        $this->assertSame('PAPER_DELAY', $delayEntry->rule_code);
        $this->assertSame('PENDING_APPROVAL', $delayEntry->status);

        // 4b. Day 2 (>24h overdue, still unsubmitted) upgrades penalty to PAPER_DELAY_OVER_1D & logs daily note once/day + DPR daily note
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 20, 0, 0, 'Asia/Kolkata'));
        $this->artisan('papers:flag-overdue')->assertExitCode(0);
        $this->artisan('papers:flag-overdue')->assertExitCode(0);
        $this->assertSame('PAPER_DELAY_OVER_1D', $delayEntry->fresh()->rule_code);
        $this->assertSame(
            1,
            NotificationLog::query()
                ->where('faculty_id', $this->facParc->id)
                ->where('event_type', 'QUESTION_PAPER_DAILY_OVERDUE')
                ->count()
        );
        Sanctum::actingAs($this->ahParc);
        $this->getJson("/api/v1/faculty/{$this->facParc->id}/dpr?date=2026-12-18")
            ->assertOk()
            ->assertJsonPath('data.faculty.home_campus_code', 'PARC')
            ->assertJsonPath('data.question_paper_daily_notes.0.id', $paper2Id)
            ->assertJsonPath('data.question_paper_daily_notes.0.effective_status', 'OVERDUE');

        // 5. Teacher submits Paper 2 more than 1 day late -> SUBMITTED_LATE & upgrades PENDING rule to PAPER_DELAY_OVER_1D
        Carbon::setTestNow(Carbon::create(2026, 12, 19, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->teacherParcUser);
        $subLateRes = $this->postJson("/api/v1/question-papers/{$paper2Id}/submit", [
            'submission_note' => 'Submitted late after finalizing diagrams',
        ])->assertOk()
            ->assertJsonPath('data.effective_status', 'SUBMITTED_LATE');
        $this->assertGreaterThan(1440, (int) $subLateRes->json('data.late_by_minutes'));
        $this->assertSame('PAPER_DELAY_OVER_1D', $delayEntry->fresh()->rule_code);

        // 6. AH logs 3 correction errors (PAPER_CORRECTION_3 -> 4 pts) & dispatches linked formal notice
        Sanctum::actingAs($this->ahParc);
        $corrRes = $this->postJson("/api/v1/question-papers/{$paper2Id}/corrections", [
            'correction_count' => 3,
            'correction_note' => 'Q.18, Q.32, Q.44 answer keys revised in Test Cell proof',
        ])->assertOk()
            ->assertJsonPath('data.correction_count', 3)
            ->assertJsonPath('data.correction_penalty.rule_code', 'PAPER_CORRECTION_3')
            ->assertJsonPath('data.correction_penalty.total_points', 4);
        $this->assertNotNull($corrRes->json('data.correction_penalty.id'));

        $noticeRes = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'question_paper_task_id' => $paper2Id,
            'notice_date' => '2026-12-19',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Question Paper Submission Delay & Correction Notice',
            'body_html' => '<p>Please adhere strictly to paper submission &amp; answer-key accuracy guidelines.</p>',
        ])->assertCreated();
        $noticeId = (int) $noticeRes->json('data.id');
        $this->assertSame($noticeId, $paper2->fresh()->linked_notice_id);

        // 7. Standalone Question Paper report, Reports Overview integration, & CSV export
        $this->getJson('/api/v1/question-papers/report?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.total_assigned', 2)
            ->assertJsonPath('data.summary.submitted_on_time', 1)
            ->assertJsonPath('data.summary.submitted_late', 1)
            ->assertJsonPath('data.summary.verified_count', 1)
            ->assertJsonPath('data.summary.total_corrections', 3);

        $this->getJson('/api/v1/reports/overview?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.tables.question_papers.summary.total_assigned', 2);

        $this->get('/api/v1/question-papers/export-csv?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
