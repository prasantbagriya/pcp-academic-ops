<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailSyncLog;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyEntry;
use App\Models\PenaltyRule;
use App\Models\User;
use App\Services\FirebasePhoneAuthService;
use App\Services\LegacyDprExcelImporter;
use App\Services\WingRosterExcelImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

final class SecurityAuditFixesRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'AUD1',
            'name' => 'Audit Wing',
            'short_name' => 'AUD',
            'sort_order' => 1,
        ]);

        $this->superAdmin = $this->makeUser('audit.super@pcp.local', UserRole::ADMIN_HEAD, true, ['mailbox_management', 'mail_inbox', 'reports_all_faculty']);
    }

    public function test_shared_mailbox_thread_mutation_and_assignee_membership_are_enforced(): void
    {
        $readOnly = $this->makeUser('audit.ro@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);
        $replyUser = $this->makeUser('audit.reply@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);
        $manager = $this->makeUser('audit.mgr@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);
        $outsider = $this->makeUser('audit.out@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);

        $mb = StaffMailbox::query()->create([
            'campus_id' => $this->campus->id,
            'domain' => 'coachingsinsikar.com',
            'local_part' => 'audit-shared',
            'email_address' => 'audit-shared@coachingsinsikar.com',
            'display_name' => 'Audit Shared',
            'mailbox_type' => 'SHARED',
            'provider' => 'cpanel_uapi',
            'quota_mb' => 500,
            'status' => 'ACTIVE',
            'is_active' => true,
            'encrypted_imap_password' => 'secret-pass',
        ]);

        MailMailboxMember::query()->create([
            'mailbox_id' => $mb->id,
            'user_id' => $readOnly->id,
            'can_view' => true,
            'can_reply' => false,
            'can_assign' => false,
            'can_manage' => false,
            'added_by_user_id' => $this->superAdmin->id,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $mb->id,
            'user_id' => $replyUser->id,
            'can_view' => true,
            'can_reply' => true,
            'can_assign' => false,
            'can_manage' => false,
            'added_by_user_id' => $this->superAdmin->id,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $mb->id,
            'user_id' => $manager->id,
            'can_view' => true,
            'can_reply' => true,
            'can_assign' => true,
            'can_manage' => true,
            'added_by_user_id' => $this->superAdmin->id,
        ]);

        $thread = MailThread::query()->create([
            'mailbox_id' => $mb->id,
            'subject' => 'Parent Enquiry',
            'folder' => 'INBOX',
            'status' => 'OPEN',
            'priority' => 'NORMAL',
            'counterparty_email' => 'parent@example.com',
            'snippet' => 'Need timings',
            'message_count' => 1,
            'unread_count' => 1,
            'last_message_at' => now('Asia/Kolkata'),
        ]);
        MailMessage::query()->create([
            'thread_id' => $thread->id,
            'mailbox_id' => $mb->id,
            'direction' => 'IN',
            'from_email' => 'parent@example.com',
            'to_emails_json' => [$mb->email_address],
            'subject' => 'Parent Enquiry',
            'body_text' => 'Need timings',
            'sent_at' => now('Asia/Kolkata'),
        ]);

        // Read-only member MUST be denied status/folder/metadata mutations & ticket conversion.
        Sanctum::actingAs($readOnly);
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['status' => 'RESOLVED'])->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['folder' => 'TRASH'])->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['priority' => 'URGENT'])->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['is_starred' => true])->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['labels' => ['vip']])->assertForbidden();
        $this->postJson("/api/v1/mail/threads/{$thread->id}/convert-ticket")->assertForbidden();

        // Reply member can triage status/priority/labels/star, cannot move to TRASH/ARCHIVED.
        Sanctum::actingAs($replyUser);
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", [
            'status' => 'RESOLVED',
            'priority' => 'HIGH',
            'is_starred' => true,
            'labels' => ['followup'],
        ])->assertOk();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['folder' => 'TRASH'])->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", ['status' => 'ARCHIVED'])->assertForbidden();

        // Manager cannot assign to non-member outsider, CAN assign to member & move folder.
        Sanctum::actingAs($manager);
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", [
            'assigned_to_user_id' => $outsider->id,
        ])->assertStatus(422);
        $this->patchJson("/api/v1/mail/threads/{$thread->id}", [
            'assigned_to_user_id' => $replyUser->id,
            'folder' => 'ARCHIVED',
        ])->assertOk()
            ->assertJsonPath('data.thread.assigned_to_user_id', $replyUser->id)
            ->assertJsonPath('data.thread.folder', 'ARCHIVED');

        // IMAP live parameter validation blocks control chars and oversized folder/search.
        $this->getJson("/api/v1/mail/live/{$mb->id}/messages?folder=INBOX%0D%0AX")->assertStatus(422);
        $this->getJson("/api/v1/mail/live/{$mb->id}/messages?folder=".str_repeat('A', 101))->assertStatus(422);
        $this->getJson("/api/v1/mail/live/{$mb->id}/messages?search=".str_repeat('s', 201))->assertStatus(422);
    }

    public function test_mail_admin_logs_redacts_bearer_jwt_and_credential_keys(): void
    {
        MailSyncLog::query()->create([
            'mailbox_id' => null,
            'action' => 'SYNC_QUOTAS',
            'status' => 'ERROR',
            'items_processed' => 0,
            'error_message' => 'Failed Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc.def passwd=supersecret api_key=sk_12345 access_token=tok99',
            'triggered_by_user_id' => $this->superAdmin->id,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $res = $this->getJson('/api/v1/mail-admin/logs')->assertOk();
        $errMsg = (string) $res->json('data.sync_logs.0.error_message');

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $errMsg);
        $this->assertStringNotContainsString('supersecret', $errMsg);
        $this->assertStringNotContainsString('sk_12345', $errMsg);
        $this->assertStringNotContainsString('tok99', $errMsg);
        $this->assertStringContainsString('[REDACTED]', $errMsg);
    }

    public function test_self_leave_request_cannot_overwrite_or_downgrade_approved_leave_and_blocks_past_self_cancel(): void
    {
        $teacherUser = $this->makeUser('audit.teacher@pcp.local', UserRole::TEACHER, false, ['teacher_portal', 'resolutions_self']);
        $faculty = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'AUDT1',
            'name' => 'Audit Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
        ]);

        $date = now('Asia/Kolkata')->addDay()->toDateString();
        $approved = FacultyLeave::query()->create([
            'faculty_id' => $faculty->id,
            'user_id' => $teacherUser->id,
            'leave_date' => $date,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'source' => 'MANUAL',
            'reason' => 'Approved medical day',
            'approved_by_user_id' => $this->superAdmin->id,
            'requested_by_user_id' => $this->superAdmin->id,
        ]);

        Sanctum::actingAs($teacherUser);
        $this->postJson('/api/v1/my-leaves', [
            'leave_date' => $date,
            'leave_type' => 'LWP',
            'reason' => 'Trying to overwrite approved leave',
        ])->assertCreated();

        $fresh = $approved->fresh();
        $this->assertSame('APPROVED', $fresh->status);
        $this->assertSame('CL', $fresh->leave_type);
        $this->assertSame('Approved medical day', $fresh->reason);

        // Self-cancel on today's APPROVED leave MUST be forbidden.
        $this->putJson("/api/v1/governance/leaves/{$approved->id}/status", [
            'status' => 'CANCELLED',
        ])->assertForbidden();
    }

    public function test_repeated_two_factor_login_invalidates_prior_challenge_and_password_reset_clears_login_otp(): void
    {
        config([
            'auth.admin_require_mfa' => true,
            'services.brevo.api_key' => 'test-key',
            'services.brevo.sender_email' => 'ops@pcp.local',
        ]);
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 'ok'], 201)]);

        $admin = User::query()->create([
            'name' => 'MFA Admin',
            'email' => 'mfa.audit@pcp.local',
            'password' => Hash::make('StrongPass#1234'),
            'campus_id' => $this->campus->id,
        ]);
        $admin->forceFill([
            'role' => UserRole::ADMIN_HEAD->value,
            'is_super_admin' => true,
            'is_active' => true,
            'two_factor_otp_enabled' => true,
        ])->save();

        $first = $this->postJson('/api/v1/auth/login', [
            'identifier' => $admin->email,
            'password' => 'StrongPass#1234',
        ])->assertOk();
        $token1 = (string) $first->json('data.challenge_token');
        $otp1 = (string) $first->json('data.debug_otp');

        $second = $this->postJson('/api/v1/auth/login', [
            'identifier' => $admin->email,
            'password' => 'StrongPass#1234',
        ])->assertOk();
        $token2 = (string) $second->json('data.challenge_token');
        $otp2 = (string) $second->json('data.debug_otp');

        $this->assertNotSame($token1, $token2);
        // Prior challenge token MUST be invalidated immediately.
        $this->postJson('/api/v1/auth/login/verify-otp', [
            'challenge_token' => $token1,
            'otp' => $otp1,
        ])->assertStatus(422);

        // Seed pending login OTP, then change password -> login OTP must be cleared.
        Cache::put("auth_login_otp_user_{$admin->id}", [
            'otp_hash' => Hash::make('654321'),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ], now()->addMinutes(10));

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'StrongPass#1234',
            'password' => 'NewStrongPass#5678',
            'password_confirmation' => 'NewStrongPass#5678',
        ])->assertOk();

        $this->assertNull(Cache::get("auth_login_otp_user_{$admin->id}"));
        $this->assertNull(Cache::get("auth_2fa_challenge_{$token2}"));
        $this->assertNotEmpty($otp2);
    }

    public function test_firebase_phone_verifier_fails_closed_when_sign_in_provider_claim_is_missing(): void
    {
        config(['services.firebase.project_id' => 'demo-audit-proj']);
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'kid' => 'test-kid'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'iss' => 'https://securetoken.google.com/demo-audit-proj',
            'aud' => 'demo-audit-proj',
            'sub' => 'uid-123',
            'exp' => time() + 600,
            'iat' => time() - 10,
            'auth_time' => time() - 10,
            'phone_number' => '+919999988888',
        ])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode('fake-signature'), '+/', '-_'), '=');

        $verifier = app(FirebasePhoneAuthService::class);
        $ref = new ReflectionMethod($verifier, 'verifyJwtAgainstGoogleCerts');
        $res = $ref->invoke($verifier, $header, $payload, $sig, 'demo-audit-proj');
        $this->assertFalse($res['valid']);
        $this->assertSame('invalid_claims', $res['reason_code']);
        $this->assertStringContainsString('Phone SMS', (string) $res['error']);
    }

    public function test_issue_notice_for_penalty_blocks_duplicate_linked_notice_with_409(): void
    {
        $teacherUser = $this->makeUser('audit.pen@pcp.local', UserRole::TEACHER, false, ['teacher_portal']);
        $faculty = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'AUDP1',
            'name' => 'Penalty Teacher',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campus->id,
        ]);
        $rule = PenaltyRule::query()->create([
            'code' => 'AUD_LATE',
            'name' => 'Audit Late',
            'category' => 'PUNCTUALITY',
            'default_points' => 1,
            'is_active' => true,
        ]);
        $entry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 1,
            'quantity' => 1,
            'total_points' => 1,
            'entry_date' => now('Asia/Kolkata')->toDateString(),
            'billing_month' => now('Asia/Kolkata')->format('Y-m'),
            'source' => 'MANUAL',
            'status' => 'ACTIVE',
            'reason' => 'Audit regression test',
            'recorded_by_user_id' => $this->superAdmin->id,
            'approved_by_user_id' => $this->superAdmin->id,
            'approved_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/governance/penalties/{$entry->id}/issue-notice", [
            'send_email' => false,
            'send_push' => false,
        ])->assertCreated();

        $this->postJson("/api/v1/governance/penalties/{$entry->id}/issue-notice", [
            'send_email' => false,
            'send_push' => false,
        ])->assertStatus(409);
    }

    public function test_excel_importers_reject_dtd_and_excessive_zip_entries(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pcp_xlsx_audit_').'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe "bad">]><workbook/>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships/>');
        $zip->close();

        try {
            $legacy = app(LegacyDprExcelImporter::class);
            $refLegacy = new ReflectionMethod($legacy, 'readWorkbookFast');
            $thrownLegacy = false;
            try {
                $refLegacy->invoke($legacy, $tmpFile);
            } catch (RuntimeException) {
                $thrownLegacy = true;
            }
            $this->assertTrue($thrownLegacy, 'LegacyDprExcelImporter must reject DOCTYPE/ENTITY XML.');

            $roster = app(WingRosterExcelImportService::class);
            $refRoster = new ReflectionMethod($roster, 'readWorkbookSheets');
            $thrownRoster = false;
            try {
                $refRoster->invoke($roster, $tmpFile, true);
            } catch (RuntimeException) {
                $thrownRoster = true;
            }
            $this->assertTrue($thrownRoster, 'WingRosterExcelImportService must reject DOCTYPE/ENTITY XML.');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_root_htaccess_and_capacitor_config_allow_turnstile_origin(): void
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__, 3).'/.htaccess');
        $cap = (string) file_get_contents(dirname(__DIR__, 3).'/mobile/capacitor.config.json');

        $this->assertStringContainsString('https://challenges.cloudflare.com', $htaccess);
        $this->assertStringContainsString('"challenges.cloudflare.com"', $cap);
        $this->assertMatchesRegularExpression('/script-src\s+[^;]*;/', $htaccess);
        preg_match('/script-src\s+([^;]*);/', $htaccess, $m);
        $this->assertStringNotContainsString("'unsafe-inline'", $m[1] ?? '');
    }

    public function test_production_security_config_audit_logs_critical_on_weak_defaults(): void
    {
        config([
            'app.debug' => true,
            'session.encrypt' => false,
            'auth.admin_require_mfa' => false,
            'cache.default' => 'array',
            'services.malware_scan.enabled' => false,
        ]);
        Cache::store('array')->forget('prod_sec_config_alert_v1');

        \Illuminate\Support\Facades\Log::shouldReceive('critical')
            ->once()
            ->withArgs(static function (string $msg, array $ctx): bool {
                $issues = $ctx['issues'] ?? [];

                return $msg === 'production_security_config_weak'
                    && in_array('APP_DEBUG=true', $issues, true)
                    && in_array('SESSION_ENCRYPT=false', $issues, true)
                    && in_array('ADMIN_REQUIRE_MFA=false', $issues, true)
                    && in_array('CACHE_STORE=array', $issues, true)
                    && in_array('MAIL_AV_ENABLED=false', $issues, true);
            });

        $provider = new \App\Providers\AppServiceProvider($this->app);
        $ref = new ReflectionMethod($provider, 'auditProductionSecurityConfig');
        $ref->invoke($provider);
    }

    public function test_ca_ledger_review_locks_and_blocks_double_approval(): void
    {
        $teacherUser = $this->makeUser('audit.ca.t@pcp.local', UserRole::TEACHER, false, ['teacher_portal']);
        $faculty = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'AUDCA',
            'name' => 'CA Audit Teacher',
            'subject' => 'Maths',
            'home_campus_id' => $this->campus->id,
        ]);

        $ledger = \App\Models\FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $faculty->id,
            'billing_month' => now('Asia/Kolkata')->format('Y-m'),
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 3,
            'gross_points' => 3,
            'points_per_half_cl' => 3,
            'half_cl_units' => 1,
            'cl_deducted' => 0.5,
            'closing_carry_forward_points' => 0,
            'cc_accounts' => true,
            'ca_status' => 'SENT_TO_CA',
            'sent_to_ca_at' => now(),
            'sent_to_ca_by_user_id' => $this->superAdmin->id,
            'generated_by_user_id' => $this->superAdmin->id,
        ]);

        $service = app(\App\Services\PenaltyLedgerService::class);
        $approved = $service->reviewLedgerByCa($ledger, 'APPROVED', 'Verified ok', $this->superAdmin);
        $this->assertSame('APPROVED', $approved->ca_status);

        // Stale model instance attempting concurrent double-approval MUST fail with DomainException.
        $this->expectException(\DomainException::class);
        $service->reviewLedgerByCa($ledger, 'APPROVED', 'Duplicate approve', $this->superAdmin);
    }

    public function test_assign_dpr_task_substitute_blocks_deactivated_and_overlapping_faculty(): void
    {
        $origUser = $this->makeUser('audit.sub.orig@pcp.local', UserRole::TEACHER, false, ['teacher_portal']);
        $subUser = $this->makeUser('audit.sub.act@pcp.local', UserRole::TEACHER, false, ['teacher_portal']);
        $subUser->forceFill(['is_active' => false])->save();

        $origFac = Faculty::query()->create([
            'user_id' => $origUser->id,
            'faculty_code' => 'ASORIG',
            'name' => 'Orig Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
        ]);
        $inactiveSub = Faculty::query()->create([
            'user_id' => $subUser->id,
            'faculty_code' => 'ASDEAD',
            'name' => 'Inactive Sub',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
        ]);
        $busyUser = $this->makeUser('audit.sub.busy@pcp.local', UserRole::TEACHER, false, ['teacher_portal']);
        $busySub = Faculty::query()->create([
            'user_id' => $busyUser->id,
            'faculty_code' => 'ASBUSY',
            'name' => 'Busy Sub',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
        ]);

        $date = now('Asia/Kolkata')->addDay()->toDateString();
        $targetTask = \App\Models\FacultyDprTask::query()->create([
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'faculty_id' => $origFac->id,
            'schedule_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'task_type' => 'CLASS',
            'status' => 'PUBLISHED',
        ]);
        \App\Models\FacultyDprTask::query()->create([
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'faculty_id' => $busySub->id,
            'schedule_date' => $date,
            'start_time' => '09:30:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 60,
            'task_type' => 'CLASS',
            'status' => 'PUBLISHED',
        ]);

        $leaveService = app(\App\Services\LeaveAndCoverageService::class);
        $deactivatedRes = $leaveService->assignDprTaskSubstitute($targetTask, $inactiveSub, $this->superAdmin);
        $this->assertFalse($deactivatedRes['ok']);
        $this->assertSame(422, $deactivatedRes['status']);

        $clashRes = $leaveService->assignDprTaskSubstitute($targetTask, $busySub, $this->superAdmin);
        $this->assertFalse($clashRes['ok']);
        $this->assertSame(409, $clashRes['status']);
        $this->assertSame('SUBSTITUTE_CLASH', $clashRes['code']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeUser(string $email, UserRole $role, bool $isSuper, array $permissions): User
    {
        $u = User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('StrongPass#1234'),
            'campus_id' => $this->campus->id,
        ]);
        $u->forceFill([
            'role' => $role->value,
            'is_super_admin' => $isSuper,
            'is_active' => true,
            'permissions' => $permissions,
        ])->save();

        return $u;
    }
}
