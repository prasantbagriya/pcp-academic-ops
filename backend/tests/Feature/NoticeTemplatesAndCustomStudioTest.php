<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\NoticeTemplate;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class NoticeTemplatesAndCustomStudioTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private User $superAdmin;

    private User $wingAdminParc;

    private User $wingAdminPirc;

    private Faculty $facParc1;

    private Faculty $facParc2;

    private Faculty $facPirc;

    private User $teacherUser1;

    private User $teacherUser2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road Campus', 'short_name' => 'PARC']);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road Campus', 'short_name' => 'PIRC']);

        $this->superAdmin = User::query()->create([
            'name' => 'Mr. Puneet Sharma',
            'email' => 'ah@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->superAdmin->forceFill([
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ])->save();

        $this->wingAdminParc = User::query()->create([
            'name' => 'PARC Coordinator',
            'email' => 'parc.admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->wingAdminParc->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->parc->id,
            'permissions' => ['notices_dispatch', 'faculty_dpr'],
            'is_active' => true,
        ])->save();

        $this->wingAdminPirc = User::query()->create([
            'name' => 'PIRC Coordinator',
            'email' => 'pirc.admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->wingAdminPirc->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->pirc->id,
            'permissions' => ['notices_dispatch', 'faculty_dpr'],
            'is_active' => true,
        ])->save();

        $this->teacherUser1 = User::query()->create([
            'name' => 'Mr. Sachin Saharan',
            'email' => 'scb@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->teacherUser1->forceFill([
            'role' => UserRole::TEACHER,
            'campus_id' => $this->parc->id,
            'permissions' => ['notices_self', 'teacher_portal'],
            'is_active' => true,
        ])->save();

        $this->teacherUser2 = User::query()->create([
            'name' => 'Mr. Mohit Sharma',
            'email' => 'msz@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $this->teacherUser2->forceFill([
            'role' => UserRole::TEACHER,
            'campus_id' => $this->parc->id,
            'permissions' => ['notices_self', 'teacher_portal'],
            'is_active' => true,
        ])->save();

        $this->facParc1 = Faculty::query()->create([
            'user_id' => $this->teacherUser1->id,
            'faculty_code' => 'SCB',
            'name' => 'Mr. Sachin Saharan',
            'department' => 'Biology',
            'subject' => 'Botany',
            'home_campus_id' => $this->parc->id,
            'is_active' => true,
        ]);

        $this->facParc2 = Faculty::query()->create([
            'user_id' => $this->teacherUser2->id,
            'faculty_code' => 'MSZ',
            'name' => 'Mr. Mohit Sharma',
            'department' => 'Biology',
            'subject' => 'Zoology',
            'home_campus_id' => $this->parc->id,
            'is_active' => true,
        ]);

        $this->facPirc = Faculty::query()->create([
            'faculty_code' => 'RKD',
            'name' => 'Mr. Rajesh Dhaka',
            'department' => 'Physics',
            'subject' => 'Physics',
            'home_campus_id' => $this->pirc->id,
            'is_active' => true,
        ]);
    }

    public function test_9_official_pcp_templates_load_and_custom_templates_support_edit_xss_sanitization_and_wing_isolation(): void
    {
        Sanctum::actingAs($this->wingAdminParc);

        $listRes = $this->getJson('/api/v1/admin/notice-templates')
            ->assertOk()
            ->assertJsonCount(9, 'data');

        $slugs = collect($listRes->json('data'))->pluck('slug')->all();
        $this->assertContains('pcp-uniform-reminder', $slugs);
        $this->assertContains('pcp-id-card-reminder', $slugs);
        $this->assertContains('pcp-question-paper-correction', $slugs);
        $this->assertContains('pcp-late-allotted-dc', $slugs);
        $this->assertContains('pcp-pending-dpr', $slugs);
        $this->assertContains('pcp-missed-morning-class', $slugs);
        $this->assertContains('pcp-missed-allotted-dc', $slugs);
        $this->assertContains('pcp-late-entry-class', $slugs);
        $this->assertContains('pcp-mobile-phone-dc', $slugs);

        // Save custom template with unsafe script tag -> sanitized and auto-scoped to PARC
        $createRes = $this->postJson('/api/v1/admin/notice-templates', [
            'name' => 'Appreciation Letter',
            'category' => 'CUSTOM',
            'custom_type_label' => 'Appreciation',
            'severity' => 'INFO',
            'default_subject' => 'Appreciation for {{batch_name}} Excellence',
            'default_salutation' => 'Dear {{faculty_name}},',
            'body_html' => '<p onclick="evil()">We appreciate your <strong>outstanding</strong> work in {{subject}}.</p><script>alert(1)</script>',
            'default_action_note' => 'Keep up the good performance.',
        ])->assertCreated();

        $tplId = (int) $createRes->json('data.id');
        $tpl = NoticeTemplate::query()->findOrFail($tplId);
        $this->assertSame($this->parc->id, $tpl->campus_id);
        $this->assertStringNotContainsString('<script>', $tpl->body_html);
        $this->assertStringNotContainsString('onclick', $tpl->body_html);
        $this->assertStringContainsString('<strong>outstanding</strong>', $tpl->body_html);

        // Wing Admin PARC editing a system template clones a wing-scoped custom copy
        $uniformTpl = NoticeTemplate::query()->where('slug', 'pcp-uniform-reminder')->firstOrFail();
        $cloneRes = $this->putJson("/api/v1/admin/notice-templates/{$uniformTpl->id}", [
            'name' => 'Uniform Reminder (PARC Customized)',
            'category' => 'COMPLIANCE_WARNING',
            'custom_type_label' => 'PARC Uniform',
            'severity' => 'WARNING',
            'default_subject' => 'Reminder: Not wearing designated uniform',
            'body_html' => '<p>Updated PARC specific uniform circular for {{faculty_name}}.</p>',
        ])->assertOk();
        $this->assertNotSame($uniformTpl->id, (int) $cloneRes->json('data.id'));
        $this->assertSame($this->parc->id, (int) $cloneRes->json('data.campus_id'));
        $this->assertStringContainsString('Institution standards', $uniformTpl->fresh()->body_html);

        // PIRC admin cannot see, edit, or archive PARC custom template
        Sanctum::actingAs($this->wingAdminPirc);
        $pircIds = collect($this->getJson('/api/v1/admin/notice-templates')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($tplId, $pircIds);

        $this->putJson("/api/v1/admin/notice-templates/{$tplId}", [
            'name' => 'Hack',
            'category' => 'CUSTOM',
            'severity' => 'INFO',
            'default_subject' => 'Test',
            'body_html' => '<p>Test</p>',
        ])->assertForbidden();
        $this->postJson("/api/v1/admin/notice-templates/{$tplId}/archive")->assertForbidden();

        // PARC admin soft-archives custom template (never deleted)
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson("/api/v1/admin/notice-templates/{$tplId}/archive")->assertOk();
        $this->assertFalse((bool) NoticeTemplate::query()->findOrFail($tplId)->is_active);
    }

    public function test_custom_formatted_batch_notice_with_question_table_and_formal_pdf_generation(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        // Cross-wing batch dispatch must fail cleanly
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson('/api/v1/admin/notices', [
            'faculty_ids' => [$this->facParc1->id, $this->facPirc->id],
            'notice_date' => $today,
            'category' => 'CUSTOM',
            'severity' => 'INFO',
            'title' => 'Blocked Batch',
            'body_html' => '<p>Test</p>',
        ])->assertForbidden();

        // Multi-teacher dispatch with structured Question Paper table + tokens + channels
        $res = $this->postJson('/api/v1/admin/notices', [
            'faculty_ids' => [$this->facParc1->id, $this->facParc2->id],
            'notice_date' => $today,
            'reference_no' => 'No./AHO/108/2026-27',
            'category' => 'CUSTOM',
            'custom_type_label' => 'Paper Correction',
            'severity' => 'WARNING',
            'title' => 'Correction in question paper ({{subject}})',
            'salutation' => 'Dear {{faculty_name}},',
            'body_html' => '<p>Please review the <strong>correction</strong> below.</p><script>bad()</script>',
            'structured_table_json' => [
                'columns' => ['S.No.', 'Subject', 'Class', 'Exam Date', 'Q.Number', 'In Answer key', 'Final Decision'],
                'rows' => [
                    ['1.', '{{subject}}', '{{batch_name}}', '22/06/2025', '120', '1', '2'],
                ],
            ],
            'action_required' => 'Verify answer keys with HOD before submission.',
            'cc_line' => 'HOD · Academic Head',
            'signatory_line' => 'Mr. Puneet Sharma',
            'signatory_designation' => 'Academic Head ({{campus_code}}) Campus',
            'send_email' => true,
            'send_push' => true,
            'context' => [
                'batch_name' => 'XII NEET N-VENTURES',
            ],
        ])->assertCreated()
            ->assertJsonPath('dispatched_count', 2);

        $n1Id = (int) $res->json('notices.0.id');
        $n2Id = (int) $res->json('notices.1.id');

        $n1 = TeacherNotice::query()->findOrFail($n1Id);
        $n2 = TeacherNotice::query()->findOrFail($n2Id);

        $this->assertSame('Dear Mr. Sachin Saharan,', $n1->salutation);
        $this->assertSame('Dear Mr. Mohit Sharma,', $n2->salutation);
        $this->assertSame('Botany', $n1->structured_table_json['rows'][0][1] ?? null);
        $this->assertSame('Zoology', $n2->structured_table_json['rows'][0][1] ?? null);
        $this->assertStringNotContainsString('<script>', (string) $n1->body_html);
        $this->assertSame('Please review the correction below.', $n1->message);

        // Live PDF Preview endpoint returns PDF binary
        $prevRes = $this->post('/api/v1/admin/notices/preview-pdf', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $today,
            'category' => 'CUSTOM',
            'severity' => 'INFO',
            'title' => 'Preview Circular for {{faculty_name}}',
            'body_html' => '<p>Preview body</p>',
        ])->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $prevRes->headers->get('Content-Type'));

        // Target teacher 1 downloads own Formal Notice PDF; blocked from Teacher 2's notice
        Sanctum::actingAs($this->teacherUser1);
        $dlRes = $this->get("/api/v1/notices/{$n1->id}/pdf")->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $dlRes->headers->get('Content-Type'));
        $this->get("/api/v1/notices/{$n2->id}/pdf")->assertForbidden();

        // Cross-wing admin PIRC blocked from PARC formal notice PDF
        Sanctum::actingAs($this->wingAdminPirc);
        $this->get("/api/v1/notices/{$n1->id}/pdf")->assertForbidden();
    }

    public function test_importing_docx_notice_extracts_subject_body_and_table_and_saves_template(): void
    {
        $tmpDocx = tempnam(sys_get_temp_dir(), 'pcp_notice_').'.docx';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmpDocx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>To,</w:t></w:r></w:p>
    <w:p><w:r><w:t>Mr. Sachin Saharan</w:t></w:r></w:p>
    <w:p><w:r><w:t>Subject: Reminder: Special Circular Test Docx</w:t></w:r></w:p>
    <w:p><w:r><w:t>Dear Mr. Sachin Saharan,</w:t></w:r></w:p>
    <w:p><w:r><w:t>Please verify your uploaded test sheet corrections below.</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>S.No.</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Subject</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Q.No</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>1.</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Botany</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>145</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:r><w:t>No./CORR./115/2025-26</w:t></w:r></w:p>
  </w:body>
</w:document>');
        $zip->close();

        try {
            Sanctum::actingAs($this->wingAdminParc);
            $uploaded = new \Illuminate\Http\UploadedFile(
                $tmpDocx,
                'special_circular.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true,
            );

            $res = $this->post('/api/v1/admin/notice-templates/import-docx', [
                'file' => $uploaded,
                'save_as_template' => '1',
            ])->assertCreated();

            $res->assertJsonPath('data.template.campus_id', $this->parc->id)
                ->assertJsonPath('data.template.default_subject', 'Reminder: Special Circular Test Docx')
                ->assertJsonPath('data.template.reference_prefix', 'No./CORR./')
                ->assertJsonPath('data.template.structured_table_json.rows.0.2', '145');

            $this->assertStringContainsString(
                'Please verify your uploaded test sheet corrections below.',
                (string) $res->json('data.template.body_html'),
            );
        } finally {
            @unlink($tmpDocx);
        }
    }

    public function test_wing_header_ah_contact_footer_teacher_reply_objection_and_ah_review_timeline(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $futureDue = now('Asia/Kolkata')->addDays(2)->toDateString();
        $pastNoticeDate = now('Asia/Kolkata')->subDays(5)->toDateString();
        $pastDueDate = now('Asia/Kolkata')->subDays(2)->toDateString();

        // Configure Wing Academic Head contact details on PARC and PIRC
        $this->parc->update([
            'academic_head_name' => 'Mr. Neeraj Agrawal',
            'academic_head_phone' => '9900523367',
            'wing_address' => 'Palwas Road, Sikar (Raj.)',
        ]);
        $this->pirc->update([
            'academic_head_name' => 'Mr. Archit Jakhar',
            'academic_head_phone' => '9900911294',
            'wing_address' => 'Piprali Road, Sikar (Raj.)',
        ]);

        // Add resolutions_approval permission on PARC/PIRC wing heads for AH objection review tests
        $this->wingAdminParc->forceFill(['permissions' => ['notices_dispatch', 'resolutions_approval', 'faculty_dpr']])->save();
        $this->wingAdminPirc->forceFill(['permissions' => ['notices_dispatch', 'resolutions_approval', 'faculty_dpr']])->save();

        // 1. PARC Wing Admin queries next Ref No (0 active for facParc1 -> No./AHO-PARC/1/) and issues Notice 1
        Sanctum::actingAs($this->wingAdminParc);
        $preRef1 = $this->getJson("/api/v1/admin/notices/next-reference?faculty_id={$this->facParc1->id}")->assertOk();
        $this->assertSame('No./AHO-PARC/1/', $preRef1->json('data.reference_no'));
        $this->assertSame(0, (int) $preRef1->json('data.existing_active_count'));
        $this->assertSame(1, (int) $preRef1->json('data.next_sequence'));

        $issue1 = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $today,
            'reply_due_date' => $futureDue,
            'category' => 'NOTICE',
            'severity' => 'WARNING',
            'title' => 'Dress Code Verification Notice',
            'body_html' => '<p>Notice issued for {{campus_name}}.</p>',
        ])->assertCreated();

        $notice1Id = (int) $issue1->json('data.id');
        $this->assertSame($this->parc->id, (int) $issue1->json('data.campus_id'));
        $this->assertSame('Mr. Neeraj Agrawal', $issue1->json('data.ah_contact_name'));
        $this->assertSame('9900523367', $issue1->json('data.ah_contact_phone'));
        $this->assertTrue((bool) $issue1->json('data.is_reply_window_open'));
        $this->assertSame('No./AHO-PARC/1/', $issue1->json('data.reference_no'));

        $midRef1 = $this->getJson("/api/v1/admin/notices/next-reference?faculty_id={$this->facParc1->id}")->assertOk();
        $this->assertSame('No./AHO-PARC/2/', $midRef1->json('data.reference_no'));
        $this->assertSame(1, (int) $midRef1->json('data.existing_active_count'));

        // Verify formal notice Blade includes wing header, address & AH contact phone in footer
        $n1Model = TeacherNotice::query()->with(['campus', 'faculty.homeCampus', 'issuer'])->findOrFail($notice1Id);
        $renderedHtml = view('pdf.formal_notice', [
            'notice' => $n1Model,
            'faculty' => $n1Model->faculty,
            'campus' => $n1Model->effectiveCampus(),
            'wingProfile' => $n1Model->effectiveCampus()?->effectiveNoticeProfile(),
            'timeline' => $n1Model->timelineSummary($today),
            'showEmp' => false,
            'logoDataUri' => null,
            'bodyHtml' => $n1Model->effectiveBodyHtml(),
            'structuredTable' => null,
            'noticeDateFormatted' => now('Asia/Kolkata')->format('d/m/Y'),
            'generatedAtIst' => '17 Dec 2026 IST',
        ])->render();
        $this->assertStringContainsString('PRINCE CAREER PIONEER (PCP)', $renderedHtml);
        $this->assertStringContainsString('Palwas Road, Sikar (Raj.)', $renderedHtml);
        $this->assertStringContainsString('9900523367', $renderedHtml);

        // PIRC admin cannot list, inspect next-reference, or review PARC wing's notice
        Sanctum::actingAs($this->wingAdminPirc);
        $this->getJson("/api/v1/admin/notices/next-reference?faculty_id={$this->facParc1->id}")->assertForbidden();
        $pircNoticeIds = collect($this->getJson('/api/v1/admin/notices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($notice1Id, $pircNoticeIds);

        // 2. PARC Teacher 1 sees notice in /teacher/notices & raises an Objection within reply timeline
        Sanctum::actingAs($this->teacherUser1);
        $teacherNotices = $this->getJson('/api/v1/teacher/notices')->assertOk()->json('data');
        $this->assertCount(1, $teacherNotices);
        $this->assertSame('OPEN_FOR_REPLY', $teacherNotices[0]['final_validity_status']);

        $replyRes = $this->postJson("/api/v1/teacher/notices/{$notice1Id}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'I wore the official PCP uniform; gate camera log confirms at 07:55 AM.',
        ])->assertOk();
        $this->assertSame('OBJECTION_PENDING', $replyRes->json('data.reply_status'));
        $this->assertSame('OBJECTION_PENDING', $replyRes->json('data.final_validity_status'));

        // Cross-wing admin PIRC blocked from reviewing PARC notice objection
        Sanctum::actingAs($this->wingAdminPirc);
        $this->postJson("/api/v1/admin/notices/{$notice1Id}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Cross wing attempt',
        ])->assertForbidden();

        // PARC AH REJECTS/REMOVES Notice 1 after valid objection -> excluded from teacher's profile & reports!
        Sanctum::actingAs($this->wingAdminParc);
        $rejectNoticeRes = $this->postJson("/api/v1/admin/notices/{$notice1Id}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Verified gate CCTV entry; notice rejected and removed from profile/reports.',
        ])->assertOk();
        $this->assertSame('NOTICE_REJECTED', $rejectNoticeRes->json('data.reply_status'));
        $this->assertSame('REJECTED_REMOVED', $rejectNoticeRes->json('data.final_validity_status'));

        // Notice 1 no longer appears in PARC Teacher 1's active profile notices!
        Sanctum::actingAs($this->teacherUser1);
        $t1ActiveIds = collect($this->getJson('/api/v1/teacher/notices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($notice1Id, $t1ActiveIds);

        // 3. Second notice to Teacher 2: AH APPROVES Notice 2 -> stays Approved in teacher's profile & reports
        Sanctum::actingAs($this->wingAdminParc);
        $issue2 = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc2->id,
            'notice_date' => $today,
            'reply_due_date' => $futureDue,
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'ID Card Mandatory Notice',
            'body_html' => '<p>Please wear ID card.</p>',
        ])->assertCreated();
        $notice2Id = (int) $issue2->json('data.id');

        Sanctum::actingAs($this->teacherUser2);
        $this->postJson("/api/v1/teacher/notices/{$notice2Id}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'I forgot it in my cabin drawer temporarily.',
        ])->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $approveNoticeRes = $this->postJson("/api/v1/admin/notices/{$notice2Id}/review-reply", [
            'decision' => 'APPROVE_NOTICE',
            'ah_review_note' => 'ID card must be worn continuously on floor; notice stands approved.',
        ])->assertOk();
        $this->assertSame('NOTICE_APPROVED', $approveNoticeRes->json('data.reply_status'));
        $this->assertSame('APPROVED_BY_AH', $approveNoticeRes->json('data.final_validity_status'));

        Sanctum::actingAs($this->teacherUser2);
        $t2ActiveIds = collect($this->getJson('/api/v1/teacher/notices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($notice2Id, $t2ActiveIds);

        // After Notice 1 was rejected & removed, facParc1's active count resets to 0 -> next Ref No is No./AHO-PARC/1/
        Sanctum::actingAs($this->wingAdminParc);
        $afterRejectRef = $this->getJson("/api/v1/admin/notices/next-reference?faculty_id={$this->facParc1->id}")->assertOk();
        $this->assertSame('No./AHO-PARC/1/', $afterRejectRef->json('data.reference_no'));
        $this->assertSame(0, (int) $afterRejectRef->json('data.existing_active_count'));

        // Notice 3 with expired reply timeline and zero objection stays Approved in profile & reports & gets No./AHO-PARC/1/
        $issue3 = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $pastNoticeDate,
            'reply_due_date' => $pastDueDate,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Past Notice Window Test',
            'body_html' => '<p>Timeline check.</p>',
        ])->assertCreated();
        $notice3Id = (int) $issue3->json('data.id');
        $this->assertSame('No./AHO-PARC/1/', $issue1->json('data.reference_no'));
        $this->assertSame('No./AHO-PARC/1/', $issue2->json('data.reference_no'));
        $this->assertSame('No./AHO-PARC/1/', $issue3->json('data.reference_no'));
        $this->assertSame('APPROVED_NO_OBJECTION', $issue3->json('data.final_validity_status'));
        $this->assertTrue((bool) $issue3->json('data.is_deadline_expired'));

        // Now facParc1 has 1 active notice -> next-reference previews No./AHO-PARC/2/
        $afterNotice3Ref = $this->getJson("/api/v1/admin/notices/next-reference?faculty_id={$this->facParc1->id}")->assertOk();
        $this->assertSame('No./AHO-PARC/2/', $afterNotice3Ref->json('data.reference_no'));
        $this->assertSame(1, (int) $afterNotice3Ref->json('data.existing_active_count'));
        $this->assertSame(2, (int) $afterNotice3Ref->json('data.next_sequence'));

        // Teacher 1 sees Notice 3 (Approved - no objection) in profile, and NOT Notice 1 (Rejected)
        Sanctum::actingAs($this->teacherUser1);
        $t1AfterIds = collect($this->getJson('/api/v1/teacher/notices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($notice3Id, $t1AfterIds);
        $this->assertNotContains($notice1Id, $t1AfterIds);

        // Reports exclude Notice 1 (Rejected) and keep Notice 2 & Notice 3 (Approved)
        $reportService = app(\App\Services\ReportBuilderService::class);
        $rep = $reportService->buildOverview($this->superAdmin, [
            'mode' => 'custom',
            'date_from' => $pastNoticeDate,
            'date_to' => $today,
            'campus_id' => $this->parc->id,
        ]);
        $repTitles = collect($rep['tables']['governance_log'] ?? [])->pluck('title')->all();
        $this->assertNotContains('Dress Code Verification Notice', $repTitles);
        $this->assertContains('ID Card Mandatory Notice', $repTitles);
        $this->assertContains('Past Notice Window Test', $repTitles);
        $this->assertSame(2, $rep['headline_kpis']['notices_total'] ?? null);

        // Second active notice to facParc1 auto-generates No./AHO-PARC/2/
        Sanctum::actingAs($this->wingAdminParc);
        $issue4 = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $today,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Second Active Notice Sequence Test',
            'body_html' => '<p>Sequence check for same teacher.</p>',
        ])->assertCreated();
        $this->assertSame('No./AHO-PARC/2/', $issue4->json('data.reference_no'));

        // PIRC wing teacher starts at No./AHO-PIRC/1/ without year suffix
        Sanctum::actingAs($this->wingAdminPirc);
        $pircIssue = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facPirc->id,
            'notice_date' => $today,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'PIRC Wing Reference Number Test',
            'body_html' => '<p>PIRC independent ref check.</p>',
        ])->assertCreated();
        $this->assertSame('No./AHO-PIRC/1/', $pircIssue->json('data.reference_no'));

        Sanctum::actingAs($this->teacherUser1);
        $this->postJson("/api/v1/teacher/notices/{$notice3Id}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Trying to object after deadline.',
        ])->assertStatus(422);
    }

    public function test_notice_templates_and_dispatched_notices_link_to_fault_points_and_sync_on_ah_decision(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 12, 20, 10, 0, 0, 'Asia/Kolkata'));
        try {
        $today = now('Asia/Kolkata')->toDateString();
        $futureDue = now('Asia/Kolkata')->addDays(2)->toDateString();
        $pastDate = now('Asia/Kolkata')->subDays(4)->toDateString();
        $pastDue = now('Asia/Kolkata')->subDays(1)->toDateString();
        $month = substr($today, 0, 7);

        // 1. All 9 official system templates are automatically linked to their matching Fault Point Rule
        Sanctum::actingAs($this->superAdmin);
        $tplRes = $this->getJson('/api/v1/admin/notice-templates')->assertOk()->json('data');
        $this->assertCount(9, $tplRes);
        foreach ($tplRes as $tpl) {
            $this->assertTrue((bool) ($tpl['apply_fault_points'] ?? false), "Template {$tpl['slug']} should auto-enable fault points");
            $this->assertNotNull($tpl['penalty_rule_id'] ?? null, "Template {$tpl['slug']} should link to a penalty_rule_id");
            $this->assertNotNull($tpl['penalty_rule']['code'] ?? null);
        }

        $paperTpl = collect($tplRes)->firstWhere('slug', 'pcp-question-paper-correction');
        $uniformTpl = collect($tplRes)->firstWhere('slug', 'pcp-uniform-reminder');
        $idTpl = collect($tplRes)->firstWhere('slug', 'pcp-id-card-reminder');

        // 2. Dispatch Paper Correction Notice (qty=2 errors -> PDF tier PAPER_CORRECTION_2 = 3 pt)
        // Also attempt to spoof reference_no -> server MUST ignore client override and keep No./AHO-PARC/1/
        $issuePaper = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $today,
            'reply_due_date' => $futureDue,
            'template_id' => $paperTpl['id'],
            'reference_no' => 'FAKE/999/',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Correction in question paper (Test 12)',
            'body_html' => '<p>Two errors verified in test paper.</p>',
            'apply_fault_points' => true,
            'fault_quantity' => 2,
        ])->assertCreated();
        $paperNoticeId = (int) $issuePaper->json('data.id');
        $this->assertSame('No./CORR-PARC/1/', $issuePaper->json('data.reference_no'));
        $this->assertSame('PAPER_CORRECTION_2', $issuePaper->json('data.fault_rule_code'));
        $this->assertSame(3, (int) $issuePaper->json('data.fault_total_points'));
        $this->assertSame('PENDING_APPROVAL', $issuePaper->json('data.linked_fault_status'));
        $paperEntryId = (int) $issuePaper->json('data.linked_fault_entry_id');

        // Also check 5+ corrections PDF tier = 10 pts
        $issuePaper5 = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc2->id,
            'notice_date' => $pastDate,
            'reply_due_date' => $pastDue,
            'template_id' => $paperTpl['id'],
            'category' => 'COMPLAINT',
            'severity' => 'URGENT',
            'title' => 'Correction in question paper (5+ errors)',
            'body_html' => '<p>Five errors verified in test paper.</p>',
            'apply_fault_points' => true,
            'fault_quantity' => 6,
        ])->assertCreated();
        $this->assertSame('PAPER_CORRECTION_5_PLUS', $issuePaper5->json('data.fault_rule_code'));
        $this->assertSame(10, (int) $issuePaper5->json('data.fault_total_points'));
        $this->assertSame('ACTIVE', $issuePaper5->json('data.linked_fault_status'));

        // Hidden from Teacher 1 fault ledger before approval / window closure
        Sanctum::actingAs($this->teacherUser1);
        $this->getJson("/api/v1/teacher/penalties?month={$month}")
            ->assertOk()
            ->assertJsonPath('data.month_fault_points', 0);

        // Teacher 1 raises objection -> Governance direct approve blocked (422) so AH decides on the notice itself
        $this->postJson("/api/v1/teacher/notices/{$paperNoticeId}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Both answer key changes were approved by HOD earlier.',
        ])->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/governance/penalties/{$paperEntryId}/approve")->assertStatus(422);

        // AH rejects/removes Paper Correction notice -> linked fault point is REJECTED automatically
        $this->postJson("/api/v1/admin/notices/{$paperNoticeId}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Verified with HOD; notice and fault points removed.',
        ])->assertOk()
            ->assertJsonPath('data.reply_status', 'NOTICE_REJECTED')
            ->assertJsonPath('data.linked_fault_status', 'REJECTED');

        // 3. Dispatch Uniform Notice (PDF policy: 1 pt) to Teacher 1, teacher objects, AH APPROVES Notice -> ACTIVE (+1 pt)
        $issueUniform = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $today,
            'reply_due_date' => $futureDue,
            'template_id' => $uniformTpl['id'],
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Reminder: Not wearing designated uniform',
            'body_html' => '<p>Uniform missed on campus duty.</p>',
            'apply_fault_points' => true,
            'fault_quantity' => 1,
        ])->assertCreated();
        $uniformNoticeId = (int) $issueUniform->json('data.id');

        Sanctum::actingAs($this->teacherUser1);
        $this->postJson("/api/v1/teacher/notices/{$uniformNoticeId}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Shirt was delayed from laundry.',
        ])->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/admin/notices/{$uniformNoticeId}/review-reply", [
            'decision' => 'APPROVE_NOTICE',
            'ah_review_note' => 'Dress code mandatory; notice & fault points stand approved.',
        ])->assertOk()
            ->assertJsonPath('data.reply_status', 'NOTICE_APPROVED')
            ->assertJsonPath('data.linked_fault_status', 'ACTIVE');

        // 4. Expired ID Card notice with NO objection -> auto-activates (PDF policy: +1 pt)
        $issueId = $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->facParc1->id,
            'notice_date' => $pastDate,
            'reply_due_date' => $pastDue,
            'template_id' => $idTpl['id'],
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Reminder: Wearing of ID Card',
            'body_html' => '<p>ID card missing on duty.</p>',
            'apply_fault_points' => true,
        ])->assertCreated();
        $this->assertSame('ACTIVE', $issueId->json('data.linked_fault_status'));
        $this->assertSame('ID_CARD_MISSING', $issueId->json('data.fault_rule_code'));

        // Teacher 1 fault ledger now totals 1 (Uniform) + 1 (ID Card) = 2 pt (Paper Correction rejected = 0 pt)
        Sanctum::actingAs($this->teacherUser1);
        $this->getJson("/api/v1/teacher/penalties?month={$month}")
            ->assertOk()
            ->assertJsonPath('data.month_fault_points', 2);

        // Scoped DPR notice lookup returns exact per-teacher counts + both active & rejected rows with reply_status=ALL
        Sanctum::actingAs($this->superAdmin);
        $scopedRes = $this->getJson("/api/v1/admin/notices?faculty_id={$this->facParc1->id}&reply_status=ALL")
            ->assertOk()
            ->assertJsonPath('active_count', 2)
            ->assertJsonPath('rejected_count', 1);
        $this->assertCount(3, $scopedRes->json('data'));

        // Send monthly ledger & active notices together to CA
        $caUser = User::query()->create([
            'name' => 'CA Accounts Reviewer',
            'email' => 'ca.notices@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $caUser->role = UserRole::CA_ACCOUNTS;
        $caUser->permissions = ['ca_payroll_approval'];
        $caUser->is_active = true;
        $caUser->save();

        $sendRes = $this->postJson('/api/v1/governance/penalties/send-to-ca', [
            'billing_month' => $month,
            'dispatch_notices' => false,
        ])->assertOk();
        $this->assertSame(2, (int) $sendRes->json('data.dispatched_count'));
        $this->assertSame(3, (int) $sendRes->json('data.notices_count'));

        // CA sees ALL 3 active/approved notices together (2 for facParc1 + 1 for facParc2; rejected excluded)
        Sanctum::actingAs($caUser);
        $caRes = $this->getJson("/api/v1/ca/ledgers?billing_month={$month}")
            ->assertOk()
            ->assertJsonPath('data.summary.total_notices', 3);
        $rowsByFac = collect($caRes->json('data.rows'))->keyBy('faculty_id');
        $fac1Row = $rowsByFac->get($this->facParc1->id);
        $fac2Row = $rowsByFac->get($this->facParc2->id);
        $this->assertNotNull($fac1Row);
        $this->assertNotNull($fac2Row);
        $this->assertSame(2, (int) $fac1Row['notices_count']);
        $this->assertSame(1, (int) $fac2Row['notices_count']);
        $this->assertSame(0.5, (float) $fac2Row['cl_deducted']);
        $this->assertSame(1, (int) $fac2Row['closing_carry_forward_points']);
        $caNoticeIds = collect($fac1Row['notices'])->pluck('id')->all();
        $this->assertContains($uniformNoticeId, $caNoticeIds);
        $this->assertNotContains($paperNoticeId, $caNoticeIds);

        // CA can download active official notice PDF, blocked (403) from rejected notice PDF
        $this->get("/api/v1/notices/{$uniformNoticeId}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->get("/api/v1/notices/{$paperNoticeId}/pdf")
            ->assertStatus(403);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
