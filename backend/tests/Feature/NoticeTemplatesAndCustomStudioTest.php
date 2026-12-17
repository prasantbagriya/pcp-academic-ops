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
}
