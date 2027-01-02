<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\NoticeTemplate;
use App\Models\StaffNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RoleNoticesAndStaffTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $parcB1;

    private Building $pircB1;

    private User $superAdmin;

    private User $wingAdminParc;

    private User $floorParc;

    private User $floorPirc;

    private User $buildingParc;

    private User $schedulerParc;

    private User $teacherUser;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PaRC Wing',
            'short_name' => 'PaRC',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $this->pirc = Campus::query()->create([
            'code' => 'PIRC',
            'name' => 'PiRC Wing',
            'short_name' => 'PiRC',
            'sort_order' => 2,
            'is_active' => true,
        ]);
        $this->parcB1 = Building::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PB',
            'name' => 'PB Block',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $this->pircB1 = Building::query()->create([
            'campus_id' => $this->pirc->id,
            'code' => 'PI',
            'name' => 'PiRC Block',
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $this->superAdmin = $this->makeUser('Super Admin', '9999000001', 'sa.role.notices@pcp.edu', UserRole::ADMIN_HEAD, [
            'is_super_admin' => true,
        ]);
        $this->wingAdminParc = $this->makeUser('Wing Admin PARC', '9999000002', 'ah.parc.rn@pcp.edu', UserRole::ACADEMIC_HEAD, [
            'campus_id' => $this->parc->id,
        ]);
        $this->floorParc = $this->makeUser('Ravi Floor', '9999000003', 'floor.parc.rn@pcp.edu', UserRole::FLOOR_INCHARGE, [
            'campus_id' => $this->parc->id,
            'assigned_building_id' => $this->parcB1->id,
            'assigned_floor' => '1st Floor',
        ]);
        $this->floorPirc = $this->makeUser('Sunil Floor PiRC', '9999000004', 'floor.pirc.rn@pcp.edu', UserRole::FLOOR_INCHARGE, [
            'campus_id' => $this->pirc->id,
            'assigned_building_id' => $this->pircB1->id,
            'assigned_floor' => '2nd Floor',
        ]);
        $this->buildingParc = $this->makeUser('Meena Building', '9999000005', 'bi.parc.rn@pcp.edu', UserRole::BUILDING_INCHARGE, [
            'campus_id' => $this->parc->id,
            'assigned_building_id' => $this->parcB1->id,
        ]);
        $this->schedulerParc = $this->makeUser('Arjun Scheduler', '9999000006', 'ocs.parc.rn@pcp.edu', UserRole::SCHEDULER, [
            'campus_id' => $this->parc->id,
        ]);
        $this->teacherUser = $this->makeUser('Teacher User', '9999000007', 't.rn@pcp.edu', UserRole::TEACHER, [
            'campus_id' => $this->parc->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeUser(string $name, string $phone, string $email, UserRole $role, array $extra = []): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => 'Secret@123',
        ]);
        $user->forceFill([
            'role' => $role,
            'is_active' => true,
            ...$extra,
        ])->save();

        return $user->fresh();
    }

    public function test_role_based_system_templates_seed_cleanly_and_keep_teacher_default(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Default remains strictly 9 TEACHER formats (backward compatible)
        $this->getJson('/api/v1/admin/notice-templates')
            ->assertOk()
            ->assertJsonCount(9, 'data');

        $this->getJson('/api/v1/admin/notice-templates?target_role=FLOOR_INCHARGE')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->getJson('/api/v1/admin/notice-templates?target_role=BUILDING_INCHARGE')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->getJson('/api/v1/admin/notice-templates?target_role=SCHEDULER')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->getJson('/api/v1/admin/notice-templates?target_role=QA_MANAGER')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->getJson('/api/v1/admin/notice-templates?target_role=ALL')
            ->assertOk()
            ->assertJsonCount(24, 'data');

        // Custom Floor Incharge template stays isolated from Teacher default list
        $createRes = $this->postJson('/api/v1/admin/notice-templates', [
            'target_role' => 'FLOOR_INCHARGE',
            'name' => 'Corridor Quiet Hours Circular',
            'category' => 'CUSTOM',
            'custom_type_label' => 'Floor Circular',
            'severity' => 'INFO',
            'default_subject' => 'Maintain silent transition on {{assigned_floor}}',
            'body_html' => '<p>Please ensure quiet batch transitions in {{building_name}}.</p>',
        ])->assertCreated();

        $this->assertSame('FLOOR_INCHARGE', $createRes->json('data.target_role'));
        $this->assertSame('No./AHO-FI/', $createRes->json('data.reference_prefix'));

        $this->getJson('/api/v1/admin/notice-templates')->assertOk()->assertJsonCount(9, 'data');
        $this->getJson('/api/v1/admin/notice-templates?target_role=FLOOR_INCHARGE')->assertOk()->assertJsonCount(5, 'data');
    }

    public function test_staff_notice_dispatch_pdf_objection_review_and_wing_isolation(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $futureDate = now('Asia/Kolkata')->addDays(2)->toDateString();

        Sanctum::actingAs($this->wingAdminParc);

        // Fetch templates to pick real IDs
        $fiTpl = $this->getJson('/api/v1/admin/notice-templates?target_role=FLOOR_INCHARGE')->assertOk()->json('data.0');
        $biTpl = $this->getJson('/api/v1/admin/notice-templates?target_role=BUILDING_INCHARGE')->assertOk()->json('data.0');
        $ocsTpl = $this->getJson('/api/v1/admin/notice-templates?target_role=SCHEDULER')->assertOk()->json('data.0');

        // Future date lock
        $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->floorParc->id,
            'notice_date' => $futureDate,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Future Notice',
            'body_html' => '<p>Blocked.</p>',
        ])->assertStatus(422);

        // Reject Teacher as staff notice recipient
        $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->teacherUser->id,
            'notice_date' => $today,
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Wrong Role',
            'body_html' => '<p>Blocked.</p>',
        ])->assertStatus(422);

        // Wing isolation: PARC AH cannot issue to PiRC Floor Incharge
        $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->floorPirc->id,
            'notice_date' => $today,
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Cross Wing Block',
            'body_html' => '<p>Blocked.</p>',
        ])->assertStatus(403);

        // Issue official notices to Floor Incharge, Building Incharge, and OCS Scheduler
        $fiRes = $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->floorParc->id,
            'notice_date' => $today,
            'template_id' => $fiTpl['id'],
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => $fiTpl['default_subject'],
            'body_html' => $fiTpl['body_html'],
            'structured_table_json' => $fiTpl['structured_table_json'],
            'send_email' => true,
            'send_push' => true,
            'context' => [
                'slot_window' => '09:40 AM - 11:10 AM',
                'late_minutes' => '45',
            ],
        ])->assertCreated();

        $fiNoticeId = (int) $fiRes->json('data.id');
        $this->assertSame('No./AHO-FI-PARC/1/', $fiRes->json('data.reference_no'));
        $this->assertStringContainsString('PB', (string) $fiRes->json('data.body_html'));
        $this->assertStringContainsString('1st Floor', (string) $fiRes->json('data.body_html'));

        $biRes = $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->buildingParc->id,
            'notice_date' => $today,
            'template_id' => $biTpl['id'],
            'category' => 'COMPLAINT',
            'severity' => 'URGENT',
            'title' => $biTpl['default_subject'],
            'body_html' => $biTpl['body_html'],
            'send_email' => false,
            'send_push' => true,
        ])->assertCreated();
        $this->assertSame('No./AHO-BI-PARC/1/', $biRes->json('data.reference_no'));

        $ocsRes = $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->schedulerParc->id,
            'notice_date' => $today,
            'template_id' => $ocsTpl['id'],
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => $ocsTpl['default_subject'],
            'body_html' => $ocsTpl['body_html'],
            'send_email' => false,
            'send_push' => true,
        ])->assertCreated();
        $this->assertSame('No./AHO-OCS-PARC/1/', $ocsRes->json('data.reference_no'));

        // PDF preview + download returns real PDF bytes
        $pdfRes = $this->get("/api/v1/staff/notices/{$fiNoticeId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfRes->getContent());

        // Cross-user isolation: another Floor Incharge cannot read or download Ravi's notice
        Sanctum::actingAs($this->floorPirc);
        $this->get("/api/v1/staff/notices/{$fiNoticeId}/pdf")->assertStatus(403);
        $this->postJson("/api/v1/staff/notices/{$fiNoticeId}/reply", [
            'action' => 'ACKNOWLEDGE',
        ])->assertStatus(403);

        // Recipient views own inbox & submits objection
        Sanctum::actingAs($this->floorParc);
        $this->getJson('/api/v1/staff/notices')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/staff/notices/{$fiNoticeId}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Internet outage occurred on 1st floor during that slot.',
        ])->assertOk()->assertJsonPath('data.reply_status', 'OBJECTION_PENDING');

        // Academic Head accepts objection -> notice removed from active inbox
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson("/api/v1/admin/staff-notices/{$fiNoticeId}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'review_note' => 'Network outage confirmed with IT desk.',
        ])->assertOk()->assertJsonPath('data.reply_status', 'NOTICE_REJECTED');

        Sanctum::actingAs($this->floorParc);
        $this->getJson('/api/v1/staff/notices')->assertOk()->assertJsonCount(0, 'data');

        // Building Incharge can simply acknowledge their notice
        Sanctum::actingAs($this->buildingParc);
        $biId = (int) $biRes->json('data.id');
        $this->postJson("/api/v1/staff/notices/{$biId}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.reply_status', 'ACKNOWLEDGED');

        // Confirm zero fault penalty entries were created for staff notices
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('faculty_penalty_entries')->count());
        $this->assertSame(3, StaffNotice::query()->count());
        $this->assertTrue(NoticeTemplate::query()->where('target_role', 'SCHEDULER')->exists());

        // AuditTrail recorded across issue -> objection -> AH decision -> acknowledge
        $this->assertTrue(\App\Models\AuditTrail::query()->where('action', 'STAFF_NOTICE_ISSUED')->exists());
        $this->assertTrue(\App\Models\AuditTrail::query()->where('action', 'STAFF_NOTICE_OBJECTION_SUBMITTED')->exists());
        $this->assertTrue(\App\Models\AuditTrail::query()->where('action', 'STAFF_NOTICE_REJECTED_BY_AH')->exists());
        $this->assertTrue(\App\Models\AuditTrail::query()->where('action', 'STAFF_NOTICE_ACKNOWLEDGED')->exists());

        // Academic Head / issuer notified when staff submitted objection
        $this->assertTrue(
            \App\Models\NotificationLog::query()
                ->where('event_type', 'STAFF_NOTICE_OBJECTION')
                ->where('user_id', $this->wingAdminParc->id)
                ->exists()
        );

        // Staff profile stats reflect active staff notices count
        Sanctum::actingAs($this->buildingParc);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.stats.notices_count', 1);

        // Super Admin cannot hard-delete staff user who has StaffNotice history
        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson("/api/v1/admin/users/{$this->buildingParc->id}")
            ->assertStatus(422);
    }

    public function test_staff_fault_points_cl_system_defaults_off_toggles_cleanly_and_supports_ah_warnings(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $month = substr($today, 0, 7);

        // 1. Default policy has staff_cl_deduction_enabled = FALSE
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/meta/policies')
            ->assertOk()
            ->assertJsonPath('data.staff_cl_deduction_enabled', false);

        // 2. 11 separate staff fault rules seed cleanly (Teacher penalty_rules untouched)
        $rulesRes = $this->getJson('/api/v1/governance/staff-penalty-rules')->assertOk();
        $this->assertCount(11, $rulesRes->json('data'));
        $fiRule = collect($rulesRes->json('data'))->firstWhere('code', 'FI_MISSED_WINDOW');
        $this->assertNotNull($fiRule);

        // 3. AH can warn Building Incharge inside own wing; BI cannot warn BI
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $this->buildingParc->id,
            'building_id' => $this->parcB1->id,
            'category' => 'MANUAL',
            'reason' => 'Follow up on pending floor defaults in PB.',
        ])->assertCreated();

        Sanctum::actingAs($this->buildingParc);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $this->buildingParc->id,
            'building_id' => $this->parcB1->id,
            'category' => 'MANUAL',
            'reason' => 'Should be blocked for BI target.',
        ])->assertStatus(422);

        // 4. Record 12 pts for Floor Incharge while staff CL deduction is OFF -> 0 CL deducted
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson('/api/v1/governance/staff-penalties', [
            'recipient_user_id' => $this->floorParc->id,
            'staff_penalty_rule_id' => $fiRule['id'],
            'entry_date' => $today,
            'quantity' => 12,
            'reason' => 'Repeated missed window events tracked for policy review.',
        ])->assertCreated();

        $genOff = $this->postJson('/api/v1/governance/staff-penalties/generate-monthly', [
            'billing_month' => $month,
        ])->assertOk();
        $this->assertSame(0.0, (float) $genOff->json('data.0.cl_deducted'));
        $this->assertSame(12, (int) $genOff->json('data.0.gross_points'));

        // PDF renders cleanly while OFF
        $pdfOff = $this->get("/api/v1/staff/penalty-notice/{$this->floorParc->id}/pdf?billing_month={$month}")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfOff->getContent());

        // Cross-user isolation: PiRC Floor Incharge cannot download Ravi's statement PDF
        Sanctum::actingAs($this->floorPirc);
        $this->get("/api/v1/staff/penalty-notice/{$this->floorParc->id}/pdf?billing_month={$month}")->assertStatus(403);

        // Self summary works
        Sanctum::actingAs($this->floorParc);
        $this->getJson("/api/v1/staff/penalty-summary?billing_month={$month}")
            ->assertOk()
            ->assertJsonPath('data.staff_cl_deduction_enabled', false)
            ->assertJsonPath('data.gross_points', 12)
            ->assertJsonPath('data.projected_cl_deduction', 0);

        // 5. Turn ON Staff CL deduction later (6 pts = 0.5 CL) -> 12 pts calculates 1.0 CL
        Sanctum::actingAs($this->superAdmin);
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'staff_cl_deduction_enabled' => true,
            'staff_penalty_points_per_half_cl' => 6,
            'staff_penalty_cl_step' => 0.5,
            'staff_penalty_cycle_day' => 10,
            'staff_penalty_carry_forward_enabled' => true,
        ])->assertOk()->assertJsonPath('data.staff_cl_deduction_enabled', true);

        $genOn = $this->postJson('/api/v1/governance/staff-penalties/generate-monthly', [
            'billing_month' => $month,
        ])->assertOk();
        $this->assertSame(1.0, (float) $genOn->json('data.0.cl_deducted'));
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('faculty_penalty_entries')->count());
    }

    public function test_deep_audit_security_and_validation_fixes(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $month = substr($today, 0, 7);
        $nextMonth = now('Asia/Kolkata')->addMonthNoOverflow()->format('Y-m');

        // 1. Malformed & future billing_month validation returns 422 (no 500)
        Sanctum::actingAs($this->wingAdminParc);
        $this->getJson('/api/v1/governance/staff-penalties?billing_month=2026-13')->assertStatus(422);
        $this->getJson('/api/v1/governance/staff-penalties?billing_month=invalid')->assertStatus(422);
        $this->postJson('/api/v1/governance/staff-penalties/generate-monthly', [
            'billing_month' => $nextMonth,
        ])->assertStatus(422);
        $this->getJson('/api/v1/staff/penalty-summary?billing_month=2026-99')->assertStatus(422);
        $this->get("/api/v1/staff/penalty-notice/{$this->floorParc->id}/pdf?billing_month=bad")->assertStatus(422);

        // 2. selfSummary returns recipient_user_id even with 0 entries
        Sanctum::actingAs($this->floorParc);
        $this->getJson("/api/v1/staff/penalty-summary?billing_month={$month}")
            ->assertOk()
            ->assertJsonPath('data.recipient_user_id', $this->floorParc->id);

        // 3. Multi-building BI (campus_id=NULL, pivot to PARC) is visible to PARC AH & blocked for PiRC AH
        $multiBi = $this->makeUser('Multi BI', '9999000010', 'multi.bi@pcp.edu', UserRole::BUILDING_INCHARGE, [
            'campus_id' => null,
            'assigned_building_id' => null,
        ]);
        $multiBi->assignedBuildings()->sync([$this->parcB1->id]);
        $ahPirc = $this->makeUser('Wing Admin PiRC', '9999000011', 'ah.pirc.rn@pcp.edu', UserRole::ACADEMIC_HEAD, [
            'campus_id' => $this->pirc->id,
        ]);

        Sanctum::actingAs($this->wingAdminParc);
        $entryRes = $this->postJson('/api/v1/governance/staff-penalties', [
            'recipient_user_id' => $multiBi->id,
            'custom_rule_name' => 'Audit Check Fault',
            'points_override' => 3,
            'entry_date' => $today,
            'reason' => 'Testing multi-building BI wing lookup.',
        ])->assertCreated();
        $entryId = (int) $entryRes->json('data.id');

        $this->getJson("/api/v1/governance/staff-penalties?billing_month={$month}")
            ->assertOk()
            ->assertJsonFragment(['recipient_user_id' => $multiBi->id]);
        $pdfOk = $this->get("/api/v1/staff/penalty-notice/{$multiBi->id}/pdf?billing_month={$month}")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfOk->getContent());

        Sanctum::actingAs($ahPirc);
        $this->get("/api/v1/staff/penalty-notice/{$multiBi->id}/pdf?billing_month={$month}")->assertStatus(403);

        // 4. Waive idempotency (409) & CA-locked waive guard (422)
        Sanctum::actingAs($this->wingAdminParc);
        $this->postJson("/api/v1/governance/staff-penalties/{$entryId}/waive", [
            'reason' => 'First waive approved by AH.',
        ])->assertOk();
        $this->postJson("/api/v1/governance/staff-penalties/{$entryId}/waive", [
            'reason' => 'Duplicate waive attempt should fail.',
        ])->assertStatus(409);

        $entry2 = (int) $this->postJson('/api/v1/governance/staff-penalties', [
            'recipient_user_id' => $this->floorParc->id,
            'custom_rule_name' => 'CA Lock Check',
            'points_override' => 2,
            'entry_date' => $today,
            'reason' => 'Checking CA sent lock on waive.',
        ])->assertCreated()->json('data.id');

        \App\Models\StaffPenaltyMonthlyLedger::query()->create([
            'recipient_user_id' => $this->floorParc->id,
            'recipient_role' => UserRole::FLOOR_INCHARGE->value,
            'billing_month' => $month,
            'ca_status' => 'SENT_TO_CA',
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 2,
            'gross_points' => 2,
            'points_per_half_cl' => 9,
            'half_cl_units' => 0,
            'cl_deducted' => 0,
            'closing_carry_forward_points' => 0,
        ]);
        $this->postJson("/api/v1/governance/staff-penalties/{$entry2}/waive", [
            'reason' => 'Should be blocked after CA dispatch.',
        ])->assertStatus(422);

        // 5. StaffNotice nextReference wing check + wrong target_role template rejection
        $this->getJson("/api/v1/admin/staff-notices/next-reference?recipient_user_id={$this->floorPirc->id}")
            ->assertStatus(403);

        $teacherTpl = $this->getJson('/api/v1/admin/notice-templates?target_role=TEACHER')->assertOk()->json('data.0');
        $fiTpl = $this->getJson('/api/v1/admin/notice-templates?target_role=FLOOR_INCHARGE')->assertOk()->json('data.0');

        $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $this->floorParc->id,
            'notice_date' => $today,
            'template_id' => $teacherTpl['id'],
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Mismatch Template',
            'body_html' => '<p>Should reject teacher template on staff.</p>',
        ])->assertStatus(422);

        // 6. System template target_role lock + Teacher notice rejects staff template
        Sanctum::actingAs($this->superAdmin);
        $this->putJson("/api/v1/admin/notice-templates/{$teacherTpl['id']}", [
            'target_role' => 'FLOOR_INCHARGE',
            'name' => $teacherTpl['name'],
            'category' => $teacherTpl['category'],
            'severity' => $teacherTpl['severity'],
            'default_subject' => $teacherTpl['default_subject'],
            'body_html' => $teacherTpl['body_html'],
        ])->assertStatus(422);

        $fac = \App\Models\Faculty::query()->create([
            'faculty_code' => 'FAC-RN-1',
            'name' => 'Test Faculty',
            'home_campus_id' => $this->parc->id,
            'designation' => 'FACULTY',
        ]);
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $fac->id,
            'notice_date' => $today,
            'template_id' => $fiTpl['id'],
            'category' => 'NOTICE',
            'severity' => 'INFO',
            'title' => 'Wrong Staff Template on Teacher',
            'body_html' => '<p>Should reject FI template on teacher notice.</p>',
        ])->assertStatus(422);

        // 7. Deactivated staff cannot receive floor warnings
        $inactiveFi = $this->makeUser('Inactive FI', '9999000012', 'inact.fi@pcp.edu', UserRole::FLOOR_INCHARGE, [
            'campus_id' => $this->parc->id,
            'assigned_building_id' => $this->parcB1->id,
            'is_active' => false,
        ]);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $inactiveFi->id,
            'building_id' => $this->parcB1->id,
            'category' => 'MANUAL',
            'reason' => 'Should fail for deactivated user.',
        ])->assertStatus(422);

        // 8. AdminUserController::destroy blocks deleting user who has StaffPenaltyMonthlyLedger only
        $ledgerOnlyUser = $this->makeUser('Ledger Only FI', '9999000013', 'ledger.fi@pcp.edu', UserRole::FLOOR_INCHARGE, [
            'campus_id' => $this->parc->id,
        ]);
        \App\Models\StaffPenaltyMonthlyLedger::query()->create([
            'recipient_user_id' => $ledgerOnlyUser->id,
            'recipient_role' => UserRole::FLOOR_INCHARGE->value,
            'billing_month' => $month,
            'ca_status' => 'DRAFT',
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 0,
            'gross_points' => 0,
            'points_per_half_cl' => 9,
            'half_cl_units' => 0,
            'cl_deducted' => 0,
            'closing_carry_forward_points' => 0,
        ]);
        $this->deleteJson("/api/v1/admin/users/{$ledgerOnlyUser->id}")->assertStatus(422);
    }
}
