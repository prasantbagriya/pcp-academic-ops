<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\NoticeTemplate;
use App\Models\NotificationLog;
use App\Models\QuestionPaperTask;
use App\Models\StaffNotice;
use App\Models\User;
use App\Services\NoticeTemplateService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class QaManagerWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private User $superAdmin;

    private User $ahParc;

    private User $qaParc;

    private User $qaPirc;

    private User $qaGlobal;

    private User $schedulerParc;

    private User $teacherParcUser;

    private Faculty $facParc;

    private User $teacherPircUser;

    private Faculty $facPirc;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $this->superAdmin = User::query()->create([
            'name' => 'Super Admin QA',
            'email' => 'sa.qa@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->superAdmin->forceFill([
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ])->save();

        $this->ahParc = $this->makeUser('PARC Academic Head', 'ah.parc.qa@pcp.local', UserRole::ACADEMIC_HEAD, $this->parc->id, 'WING_SCOPED');
        $this->qaParc = $this->makeUser('PARC QA Manager', 'qa.parc@pcp.local', UserRole::QA_MANAGER, $this->parc->id, 'WING_SCOPED');
        $this->qaPirc = $this->makeUser('PIRC QA Manager', 'qa.pirc@pcp.local', UserRole::QA_MANAGER, $this->pirc->id, 'WING_SCOPED');
        $this->qaGlobal = $this->makeUser('Global QA Manager', 'qa.global@pcp.local', UserRole::QA_MANAGER, null, 'GLOBAL');
        $this->schedulerParc = $this->makeUser('PARC Scheduler', 'sched.qa@pcp.local', UserRole::SCHEDULER, $this->parc->id, 'WING_SCOPED', ['ocs_scheduler', 'faculty_dpr']);

        $this->teacherParcUser = $this->makeUser('Teacher PARC', 't.parc.qa@pcp.local', UserRole::TEACHER, $this->parc->id, 'WING_SCOPED');
        $this->facParc = Faculty::query()->create([
            'user_id' => $this->teacherParcUser->id,
            'faculty_code' => 'QAT1',
            'name' => 'Teacher PARC',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        $this->teacherPircUser = $this->makeUser('Teacher PIRC', 't.pirc.qa@pcp.local', UserRole::TEACHER, $this->pirc->id, 'WING_SCOPED');
        $this->facPirc = Faculty::query()->create([
            'user_id' => $this->teacherPircUser->id,
            'faculty_code' => 'QAT2',
            'name' => 'Teacher PIRC',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->pirc->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<string>|null  $perms
     */
    private function makeUser(string $name, string $email, UserRole $role, ?int $campusId, string $visibility, ?array $perms = null): User
    {
        $u = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => 'Secret@123',
        ]);
        $u->forceFill([
            'role' => $role,
            'campus_id' => $campusId,
            'visibility_mode' => $visibility,
            'is_active' => true,
            'permissions' => $perms,
        ])->save();

        return $u;
    }

    public function test_qa_manager_full_lifecycle_approval_gate_revision_loop_and_wing_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 10, 0, 0, 'Asia/Kolkata'));

        // 1. Bootstrap & Profile stats load cleanly for QA_MANAGER
        Sanctum::actingAs($this->qaParc);
        $this->getJson('/api/v1/meta/bootstrap')
            ->assertOk()
            ->assertJsonFragment(['faculty_code' => 'QAT1']);

        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.role', 'QA_MANAGER')
            ->assertJsonPath('data.profile.department', 'Question Paper & Q & A')
            ->assertJsonPath('data.profile.stats.qa_total_managed', 0);

        // 2. QA Manager is strictly read/review/approve/error-flag only: CANNOT assign papers or access/send notices
        $this->assertNotContains('notices_dispatch', $this->qaParc->resolvedPermissions());
        $this->assertNotContains('notices_self', $this->qaParc->resolvedPermissions());

        $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'Forbidden QA Assign',
            'due_at' => '2027-01-03T18:00',
        ])->assertForbidden();

        $this->getJson('/api/v1/admin/notices')->assertForbidden();
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'notice_date' => '2027-01-02',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Forbidden QA Notice',
            'body_html' => '<p>Blocked.</p>',
        ])->assertForbidden();
        $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->qaPirc->id,
            'title' => 'Forbidden QA Staff Notice',
            'body_html' => '<p>Blocked.</p>',
        ])->assertForbidden();

        // Even if stale DB permissions include notices_dispatch/notices_self, QA_MANAGER role strips them automatically.
        $this->qaParc->forceFill([
            'permissions' => ['qa_paper_manager', 'notices_dispatch', 'notices_self', 'reports_all_faculty'],
        ])->save();
        $this->assertNotContains('notices_dispatch', $this->qaParc->fresh()->resolvedPermissions());
        $this->assertNotContains('notices_self', $this->qaParc->fresh()->resolvedPermissions());
        Sanctum::actingAs($this->qaParc->fresh());
        $this->getJson('/api/v1/admin/notices')->assertForbidden();
        $this->qaParc->forceFill(['permissions' => null])->save();

        // 3. Academic Head assigns paper to PARC teacher (and wing-scoped AH cannot assign across wings)
        Sanctum::actingAs($this->ahParc);
        $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facPirc->id,
            'title' => 'Forbidden PIRC Paper',
            'due_at' => '2027-01-03T18:00',
        ])->assertForbidden();

        $createRes = $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'NEET Minor Test-12 Physics',
            'exam_type' => 'Minor Test',
            'batch_label' => 'ENTHUSE-1',
            'question_count' => 45,
            'due_at' => '2027-01-02T18:00',
        ])->assertCreated()
            ->assertJsonPath('data.qa_review_status', 'PENDING_SUBMISSION')
            ->assertJsonPath('data.is_final', false);
        $taskId = (int) $createRes->json('data.id');

        // QA Manager also CANNOT edit deadline, cancel/archive, or submit on teacher's behalf
        Sanctum::actingAs($this->qaParc);
        $this->putJson("/api/v1/question-papers/{$taskId}", [
            'title' => 'Blocked Edit',
        ])->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$taskId}/cancel")->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$taskId}/submit", [
            'submission_note' => 'Blocked Submit',
        ])->assertForbidden();

        // Index exposes exact capability flags for the UI
        $this->getJson('/api/v1/question-papers')
            ->assertOk()
            ->assertJsonPath('data.can_approve_qa', true)
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonPath('data.can_log_corrections', true);

        // 4. Cannot approve before teacher submits
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")
            ->assertStatus(422);

        // 5. Teacher submits on time -> PENDING_QA_REVIEW (NOT FINAL YET!) & notifies QA Manager
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 14, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->teacherParcUser);
        $this->postJson("/api/v1/question-papers/{$taskId}/submit", [
            'submission_note' => 'Uploaded draft v1 PDF + answer key',
            'submission_link' => 'https://drive.google.com/file/d/v1',
        ])->assertOk()
            ->assertJsonPath('data.qa_review_status', 'PENDING_QA_REVIEW')
            ->assertJsonPath('data.is_final', false);

        $this->assertTrue(
            NotificationLog::query()
                ->where('user_id', $this->qaParc->id)
                ->where('event_type', 'QUESTION_PAPER_SUBMITTED')
                ->exists()
        );
        $this->assertTrue(
            NotificationLog::query()
                ->where('user_id', $this->qaGlobal->id)
                ->where('event_type', 'QUESTION_PAPER_SUBMITTED')
                ->exists()
        );
        $this->assertFalse(
            NotificationLog::query()
                ->where('user_id', $this->qaPirc->id)
                ->where('event_type', 'QUESTION_PAPER_SUBMITTED')
                ->exists()
        );

        // 6. Unauthorized actors (Teacher, other-wing QA, plain Scheduler) CANNOT approve/finalize or return
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")->assertForbidden();

        Sanctum::actingAs($this->schedulerParc);
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$taskId}/request-changes", [
            'qa_review_note' => 'Unauthorized return attempt',
        ])->assertForbidden();

        Sanctum::actingAs($this->qaPirc);
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")->assertForbidden();

        // 7. PARC QA Manager returns paper for revision with 2 errors -> CHANGES_REQUESTED + PAPER_CORRECTION_2 (3 pts)
        Sanctum::actingAs($this->qaParc);
        $retRes = $this->postJson("/api/v1/question-papers/{$taskId}/request-changes", [
            'qa_review_note' => 'Fix Q.12 unit mismatch and Q.34 answer key option',
            'correction_count' => 2,
        ])->assertOk()
            ->assertJsonPath('data.status', 'CHANGES_REQUESTED')
            ->assertJsonPath('data.qa_review_status', 'CHANGES_REQUESTED')
            ->assertJsonPath('data.is_final', false)
            ->assertJsonPath('data.revision_count', 1)
            ->assertJsonPath('data.correction_penalty.rule_code', 'PAPER_CORRECTION_2')
            ->assertJsonPath('data.correction_penalty.total_points', 3);
        $this->assertNotNull($retRes->json('data.correction_penalty.id'));
        $this->assertTrue(
            NotificationLog::query()
                ->where('faculty_id', $this->facParc->id)
                ->where('event_type', 'QUESTION_PAPER_CHANGES_REQUESTED')
                ->exists()
        );

        // Cannot approve while waiting for teacher resubmission
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")->assertStatus(422);

        // 8. Teacher resubmits revised v2 (even slightly later on same evening — original on-time submission preserved)
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 19, 30, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->teacherParcUser);
        $this->postJson("/api/v1/question-papers/{$taskId}/submit", [
            'submission_note' => 'Fixed Q.12 and Q.34 in v2 PDF',
            'submission_link' => 'https://drive.google.com/file/d/v2',
        ])->assertOk()
            ->assertJsonPath('data.qa_review_status', 'PENDING_QA_REVIEW')
            ->assertJsonPath('data.status', 'SUBMITTED_ON_TIME')
            ->assertJsonPath('data.is_final', false)
            ->assertJsonPath('data.revision_count', 1);

        // Profile reflects awaiting QA stat for both Teacher and QA Manager
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.stats.question_papers_awaiting_qa', 1)
            ->assertJsonPath('data.profile.stats.question_papers_finalized', 0);

        Sanctum::actingAs($this->qaParc);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.stats.qa_pending_review_count', 1)
            ->assertJsonPath('data.profile.stats.qa_approved_final_count', 0);

        // 9. QA Manager approves & finalizes v2 -> APPROVED_FINAL (locked!)
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 20, 0, 0, 'Asia/Kolkata'));
        $approveRes = $this->postJson("/api/v1/question-papers/{$taskId}/approve", [
            'qa_review_note' => 'Verified v2 PDF and keys. Approved for print.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'VERIFIED')
            ->assertJsonPath('data.qa_review_status', 'APPROVED_FINAL')
            ->assertJsonPath('data.is_final', true)
            ->assertJsonPath('data.qa_reviewed_by_name', 'PARC QA Manager');
        $this->assertNotEmpty($approveRes->json('data.finalized_at_label'));
        $this->assertGreaterThanOrEqual(5, count($approveRes->json('data.qa_review_history') ?? []));

        // Idempotent second approve creates no duplicate audit entries
        $this->postJson("/api/v1/question-papers/{$taskId}/approve")->assertOk();
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_trails')
            ->where('entity_type', 'QuestionPaperTask')
            ->where('entity_id', $taskId)
            ->where('action', 'QUESTION_PAPER_VERIFIED')
            ->count());

        // Teacher cannot resubmit or QA return once finalized
        Sanctum::actingAs($this->teacherParcUser);
        $this->postJson("/api/v1/question-papers/{$taskId}/submit", [
            'submission_note' => 'Sneaky v3 overwrite',
        ])->assertStatus(422);

        Sanctum::actingAs($this->qaParc);
        $this->postJson("/api/v1/question-papers/{$taskId}/request-changes", [
            'qa_review_note' => 'Re-open attempt',
        ])->assertStatus(422);

        // 10. QA Manager can log post-approval corrections, which alerts Academic Head (NOT QA Manager) to issue the formal notice
        $this->postJson("/api/v1/question-papers/{$taskId}/corrections", [
            'correction_count' => 2,
            'correction_note' => 'Post-approval typo noticed in Q.12 & Q.34 during print proof.',
        ])->assertOk()
            ->assertJsonPath('data.correction_count', 2);

        $this->assertTrue(
            NotificationLog::query()
                ->where('user_id', $this->ahParc->id)
                ->where('event_type', 'PAPER_CORRECTION_NOTICE_NEEDED')
                ->exists()
        );
        $this->assertFalse(
            NotificationLog::query()
                ->where('user_id', $this->qaParc->id)
                ->where('event_type', 'PAPER_CORRECTION_NOTICE_NEEDED')
                ->exists()
        );

        // QA Manager CANNOT issue the notice directly
        app(NoticeTemplateService::class)->ensureSystemTemplates();
        $corrTpl = NoticeTemplate::query()->where('slug', 'pcp-question-paper-correction')->firstOrFail();
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'question_paper_task_id' => $taskId,
            'template_id' => $corrTpl->id,
            'notice_date' => '2027-01-02',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Correction in question paper',
            'body_html' => '<p>2 corrections found during Q &amp; A review.</p>',
            'apply_fault_points' => false,
        ])->assertForbidden();

        // Academic Head issues the linked Correction Notice to the teacher
        Sanctum::actingAs($this->ahParc);
        $noticeRes = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'question_paper_task_id' => $taskId,
            'template_id' => $corrTpl->id,
            'notice_date' => '2027-01-02',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Correction in question paper',
            'body_html' => '<p>2 corrections found during Q &amp; A review.</p>',
            'apply_fault_points' => false,
        ])->assertCreated();
        $this->assertSame((int) $noticeRes->json('data.id'), QuestionPaperTask::query()->findOrFail($taskId)->linked_notice_id);

        // QA Manager can still view summary report & export CSV
        Sanctum::actingAs($this->qaParc);
        $this->getJson('/api/v1/question-papers/report?date_from=2027-01-01&date_to=2027-01-31')
            ->assertOk()
            ->assertJsonPath('data.summary.approved_final', 1);
        $this->get('/api/v1/question-papers/export-csv?date_from=2027-01-01&date_to=2027-01-31')
            ->assertOk();

        // 11. Super Admin can create & send official Staff Notice to QA_MANAGER (No./AHO-QA/)
        Sanctum::actingAs($this->superAdmin);
        $qaTemplates = $this->getJson('/api/v1/admin/notice-templates?target_role=QA_MANAGER')
            ->assertOk()
            ->json('data');
        $this->assertCount(3, $qaTemplates);

        $staffNoticeRes = $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->qaParc->id,
            'campus_id' => $this->parc->id,
            'template_id' => $qaTemplates[0]['id'],
            'notice_date' => '2027-01-02',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Reminder: Timely Q & A review',
            'body_html' => '<p>Please review submitted papers promptly.</p>',
        ])->assertCreated();
        $this->assertStringStartsWith('No./AHO-QA-PARC/', (string) $staffNoticeRes->json('data.reference_no'));

        // QA Manager sees own StaffNotice in /staff/notices and profile stats
        Sanctum::actingAs($this->qaParc);
        $this->getJson('/api/v1/staff/notices')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.stats.notices_count', 1)
            ->assertJsonPath('data.profile.stats.qa_approved_final_count', 1);

        // Super Admin user creation API accepts QA_MANAGER cleanly
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/admin/users', [
            'name' => 'New Wing QA',
            'email' => 'new.qa@pcp.local',
            'password' => 'StrongPass@123',
            'role' => 'QA_MANAGER',
            'campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id],
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'QA_MANAGER')
            ->assertJsonPath('data.user.role_label', 'Q & A Manager (Question Papers)');
    }

    public function test_deep_audit_qa_notice_scope_active_tier_lock_and_staff_ledger_guards(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 10, 0, 0, 'Asia/Kolkata'));

        // 1. Academic Head in PARC creates a task for PARC teacher
        Sanctum::actingAs($this->ahParc);
        $taskRes = $this->postJson('/api/v1/question-papers', [
            'faculty_id' => $this->facParc->id,
            'title' => 'Audit Guard Paper',
            'due_at' => '2027-01-02T09:00',
        ])->assertCreated();
        $taskId = (int) $taskRes->json('data.id');

        // Overdue delay penalty queued (PAPER_DELAY)
        $this->artisan('papers:flag-overdue')->assertExitCode(0);
        $task = QuestionPaperTask::query()->findOrFail($taskId);
        $this->assertNotNull($task->delay_penalty_entry_id);

        // 2. Cross-wing Academic Head (PIRC) CANNOT link or bypass lock via PARC's question_paper_task_id
        $ahPirc = $this->makeUser('PIRC AH', 'ah.pirc.qa@pcp.local', UserRole::ACADEMIC_HEAD, $this->pirc->id, 'WING_SCOPED');
        Sanctum::actingAs($ahPirc);
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'question_paper_task_id' => $taskId,
            'notice_date' => '2027-01-02',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Cross-wing attempt',
            'body_html' => '<p>Should fail.</p>',
            'apply_fault_points' => false,
        ])->assertForbidden();

        // 3. AH logs 1 correction (PENDING_APPROVAL PAPER_CORRECTION) -> upgrading pending tier works cleanly
        Sanctum::actingAs($this->ahParc);
        $this->postJson("/api/v1/question-papers/{$taskId}/corrections", [
            'correction_count' => 1,
            'correction_note' => 'Single typo',
        ])->assertOk();
        $this->postJson("/api/v1/question-papers/{$taskId}/corrections", [
            'correction_count' => 2,
            'correction_note' => 'Two typos (pending upgrade)',
        ])->assertOk()
            ->assertJsonPath('data.correction_penalty.rule_code', 'PAPER_CORRECTION_2');

        // Once approved (ACTIVE by Super Admin), silently changing error tier to 5+ returns 409 Conflict
        $task->refresh();
        FacultyPenaltyEntry::query()->whereKey($task->correction_penalty_entry_id)->update(['status' => 'ACTIVE']);
        $this->postJson("/api/v1/question-papers/{$taskId}/corrections", [
            'correction_count' => 5,
            'correction_note' => 'Trying to silently overwrite active tier',
        ])->assertStatus(409);

        // 4. Issuing an untyped CORRECTION notice links ONLY correction_penalty_entry_id, NOT delay_penalty_entry_id
        $task->refresh();
        $noticeRes = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc->id,
            'question_paper_task_id' => $taskId,
            'question_paper_notice_type' => 'CORRECTION',
            'notice_date' => '2027-01-02',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Correction Notice Scoped',
            'body_html' => '<p>Correction only.</p>',
            'apply_fault_points' => false,
        ])->assertCreated();
        $noticeId = (int) $noticeRes->json('data.id');
        $this->assertSame($noticeId, FacultyPenaltyEntry::query()->findOrFail($task->correction_penalty_entry_id)->teacher_notice_id);
        $this->assertNull(FacultyPenaltyEntry::query()->findOrFail($task->delay_penalty_entry_id)->teacher_notice_id);

        // 5. Verified/cancelled task cannot be edited via PUT
        $task->update(['status' => 'VERIFIED']);
        $this->putJson("/api/v1/question-papers/{$taskId}", [
            'title' => 'Mutate finalized',
        ])->assertStatus(422);

        // 6. StaffPenaltyLedgerService::generateMonthlyLedgers includes QA_MANAGER
        \App\Models\StaffPenaltyEntry::query()->create([
            'recipient_user_id' => $this->qaParc->id,
            'recipient_role' => UserRole::QA_MANAGER->value,
            'campus_id' => $this->parc->id,
            'entry_date' => '2027-01-02',
            'billing_month' => '2027-01',
            'rule_code' => 'QA_DELAYED_REVIEW',
            'rule_name' => 'Delayed Q & A Review',
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'MANUAL',
            'status' => 'ACTIVE',
            'reason' => 'Regression check for QA_MANAGER monthly ledger inclusion.',
            'recorded_by_user_id' => $this->superAdmin->id,
        ]);
        $ledgers = app(\App\Services\StaffPenaltyLedgerService::class)->generateMonthlyLedgers('2027-01', $this->superAdmin, $this->parc->id);
        $ledgerUserIds = array_map(static fn (array $l): int => (int) ($l['recipient_user_id'] ?? 0), $ledgers);
        $this->assertContains($this->qaParc->id, $ledgerUserIds);
    }
}
