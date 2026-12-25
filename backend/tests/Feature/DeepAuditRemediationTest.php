<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\StaffMailbox;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\User;
use App\Services\AuthSecurityStateService;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DeepAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private Building $building;

    private Room $room;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PARC Campus',
            'short_name' => 'PARC',
            'is_active' => true,
        ]);

        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'is_active' => true,
        ]);

        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => 'B1-101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->faculty = Faculty::query()->create([
            'faculty_code' => 'TST01',
            'name' => 'Test Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
        ]);
    }

    private function makeUser(
        string $email,
        UserRole $role,
        ?int $campusId = null,
        bool $isSuperAdmin = false,
        array $permissions = [],
    ): User {
        $u = User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->is_super_admin = $isSuperAdmin;
        $u->is_active = true;
        $u->permissions = $permissions;
        $u->save();

        return $u;
    }

    public function test_passwordless_email_otp_blocks_privileged_mfa_and_locked_accounts(): void
    {
        $admin = $this->makeUser('admin.otp@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $ah = $this->makeUser('ah.otp@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id);
        $twoFaTeacher = $this->makeUser('teacher2fa.otp@pcp.test', UserRole::TEACHER, $this->campus->id);
        $twoFaTeacher->forceFill(['two_factor_otp_enabled' => true])->save();

        foreach ([$admin, $ah, $twoFaTeacher] as $u) {
            $send = $this->postJson('/api/v1/auth/login-otp/send', [
                'identifier' => $u->email,
            ])->assertOk();
            $this->assertNull($send->json('data.debug_otp'));

            Cache::put("auth_login_otp_user_{$u->id}", [
                'otp_hash' => Hash::make('123456'),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(5)->getTimestamp(),
            ], now()->addMinutes(5));

            $this->postJson('/api/v1/auth/login-otp/verify', [
                'identifier' => $u->email,
                'otp' => '123456',
            ])->assertStatus(422);
        }
    }

    public function test_unassigned_floor_incharge_without_campus_fails_closed(): void
    {
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'faculty_id' => $this->faculty->id,
            'batch_display' => '12th NEET',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        $unassignedFi = $this->makeUser('fi.none@pcp.test', UserRole::FLOOR_INCHARGE, null, false, ['floor_manager']);
        Sanctum::actingAs($unassignedFi, [UserRole::FLOOR_INCHARGE->value]);

        $res = $this->getJson('/api/v1/floor/queue?date=2026-12-10&include_completed=1')->assertOk();
        $this->assertSame([], $res->json('data.tasks'));
    }

    public function test_wing_admin_cannot_delegate_permissions_they_do_not_hold(): void
    {
        $wingAdmin = $this->makeUser('wa@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id, false, [
            'user_access_management',
            'reports_self',
        ]);
        $target = $this->makeUser('target@pcp.test', UserRole::TEACHER, $this->campus->id, false, [
            'teacher_portal',
        ]);

        Sanctum::actingAs($wingAdmin, [UserRole::ACADEMIC_HEAD->value]);

        // Cannot create user with audit_alerts (not held by wingAdmin)
        $this->postJson('/api/v1/admin/users', [
            'name' => 'Escalated User',
            'email' => 'esc@pcp.test',
            'password' => 'StrongPass@2026!',
            'role' => 'TEACHER',
            'campus_id' => $this->campus->id,
            'use_role_defaults' => false,
            'permissions' => ['audit_alerts'],
        ])->assertStatus(403);

        // Cannot update existing user to add ocs_scheduler (not held by wingAdmin)
        $this->putJson("/api/v1/admin/users/{$target->id}", [
            'permissions' => ['teacher_portal', 'ocs_scheduler'],
        ])->assertStatus(403);
    }

    public function test_wing_restricted_campus_id_fails_closed_for_unassigned_scoped_roles(): void
    {
        $unassignedAh = $this->makeUser('ah.null@pcp.test', UserRole::ACADEMIC_HEAD, null);
        $unassignedSched = $this->makeUser('sched.null@pcp.test', UserRole::SCHEDULER, null);
        $ca = $this->makeUser('ca.null@pcp.test', UserRole::CA_ACCOUNTS, null, false, ['ca_payroll_approval']);
        $super = $this->makeUser('super.null@pcp.test', UserRole::ADMIN_HEAD, null, true);

        $this->assertSame(-1, $unassignedAh->wingRestrictedCampusId());
        $this->assertSame(-1, $unassignedSched->wingRestrictedCampusId());
        $this->assertNull($ca->wingRestrictedCampusId());
        $this->assertNull($super->wingRestrictedCampusId());
    }

    public function test_analytics_export_validates_date_format_and_range_cap(): void
    {
        $admin = $this->makeUser('analytics.admin@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/exports/daily-excel?date_from=2026-99-99&date_to=2026-12-10')
            ->assertStatus(422);
        $this->getJson('/api/v1/exports/daily-excel?date_from=2026-01-01&date_to=2026-12-31')
            ->assertStatus(422);
    }

    public function test_platform_owner_excluded_from_broadcast_audience_and_lockout_alerts(): void
    {
        $owner = $this->makeUser('owner.iso@pcp.test', UserRole::PLATFORM_OWNER, null);
        $admin = $this->makeUser('school.admin@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true, ['notices_dispatch']);
        $locked = $this->makeUser('locked.user@pcp.test', UserRole::TEACHER, $this->campus->id);

        Sanctum::actingAs($admin);
        $audienceIds = collect($this->getJson('/api/v1/broadcasts/audience')->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertNotContains($owner->id, $audienceIds);

        app(AuthSecurityStateService::class)->notifyOwnerOfLockout(
            $locked,
            Request::create('/api/v1/auth/login', 'POST', server: ['REMOTE_ADDR' => '198.51.100.1']),
        );
        $this->assertDatabaseMissing('notification_logs', [
            'user_id' => $owner->id,
            'event_type' => 'SECURITY_ACCOUNT_LOCKOUT',
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $admin->id,
            'event_type' => 'SECURITY_ACCOUNT_LOCKOUT',
        ]);
    }

    public function test_subscribe_push_rejects_disallowed_endpoint_even_with_fcm_token(): void
    {
        $user = $this->makeUser('push.user@pcp.test', UserRole::TEACHER, $this->campus->id);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/push-subscriptions', [
            'fcm_token' => 'fake-fcm-token-123456',
            'endpoint' => 'https://evil.example.com/hook',
        ])->assertStatus(422);
    }

    public function test_domain_mail_rejects_invalid_recipient_and_invalid_live_folder(): void
    {
        $admin = $this->makeUser('mail.admin@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true, ['mail_inbox', 'mailbox_management']);
        $mb = StaffMailbox::query()->create([
            'email_address' => 'help@coachingsinsikar.com',
            'local_part' => 'help',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'Help Desk',
            'mailbox_type' => 'SHARED',
            'quota_mb' => 500,
            'used_mb' => 10,
            'status' => 'ACTIVE',
            'is_active' => true,
            'user_id' => $admin->id,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/mail/compose', [
            'mailbox_id' => $mb->id,
            'to' => 'good@example.com, not-an-email',
            'subject' => 'Test',
            'body_text' => 'Hello',
        ])->assertStatus(422);

        $this->postJson("/api/v1/mail/live/{$mb->id}/action", [
            'folder' => "INBOX\r\nBAD",
            'uid' => 1,
            'action' => 'MARK_READ',
        ])->assertStatus(422);
    }

    public function test_support_desk_preserves_mailbox_context_on_email_enquiry(): void
    {
        $ticket = app(SupportDeskService::class)->createTicket(
            Request::create('/api/v1/mail/threads/1/convert-ticket', 'POST'),
            [
                'source_type' => 'EMAIL_ENQUIRY',
                'reporter_name' => 'Parent',
                'reporter_email' => 'parent@example.com',
                'error_title' => 'Admission Enquiry',
                'user_message' => 'Need fee details',
                'page_url' => '/mail',
                'technical_context' => [
                    'mailbox_email' => 'admissions@coachingsinsikar.com',
                    'thread_id' => 42,
                    'dropped_key' => 'secret',
                ],
            ],
            null,
        );

        $this->assertSame('admissions@coachingsinsikar.com', $ticket->technical_context['mailbox_email'] ?? null);
        $this->assertSame(42, $ticket->technical_context['thread_id'] ?? null);
        $this->assertArrayNotHasKey('dropped_key', $ticket->technical_context ?? []);
    }

    public function test_inbound_attachment_safety_validator_blocks_executables_and_html(): void
    {
        $scanner = app(\App\DomainMail\Services\AttachmentMalwareScannerService::class);
        $tmpExe = tempnam(sys_get_temp_dir(), 'att_test_');
        $tmpSafe = tempnam(sys_get_temp_dir(), 'att_ok_');
        $this->assertNotFalse($tmpExe);
        $this->assertNotFalse($tmpSafe);

        try {
            file_put_contents($tmpExe, "MZ\x90\x00fake-binary");
            file_put_contents($tmpSafe, 'Plain safe text content');

            $this->assertNotNull($scanner->validateAttachmentSafety($tmpExe, 'invoice.pdf', 'application/pdf'));
            $this->assertNotNull($scanner->validateAttachmentSafety($tmpSafe, 'shell.php', 'text/plain'));
            $this->assertNotNull($scanner->validateAttachmentSafety($tmpSafe, 'page.txt', 'text/html'));
            $this->assertNull($scanner->validateAttachmentSafety($tmpSafe, 'notes.txt', 'text/plain'));
        } finally {
            @unlink($tmpExe);
            @unlink($tmpSafe);
        }
    }

    public function test_super_admin_can_safely_review_account_deletion_request(): void
    {
        $super = $this->makeUser('super.del@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true, ['user_access_management']);
        $member = $this->makeUser('member.del@pcp.test', UserRole::TEACHER, $this->campus->id);
        $wingAdmin = $this->makeUser('wa.del@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id, false, ['user_access_management']);

        Sanctum::actingAs($member);
        $reqRes = $this->postJson('/api/v1/profile/deletion-request', [
            'reason' => 'Leaving institute',
            'requested_via' => 'WEB_PORTAL',
        ])->assertStatus(201);
        $reqId = (int) $reqRes->json('data.id');

        // Duplicate pending blocked
        $this->postJson('/api/v1/profile/deletion-request', ['reason' => 'Again'])->assertStatus(422);

        // Wing Admin cannot review
        Sanctum::actingAs($wingAdmin);
        $this->postJson("/api/v1/admin/deletion-requests/{$reqId}/review", ['decision' => 'APPROVED'])
            ->assertStatus(403);

        // Super Admin approves -> account deactivated (NOT hard-deleted) + audit logged
        Sanctum::actingAs($super);
        $this->postJson("/api/v1/admin/deletion-requests/{$reqId}/review", [
            'decision' => 'APPROVED',
            'review_note' => 'Verified exit',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'is_active' => false]);
        $this->assertDatabaseHas('audit_trails', [
            'entity_type' => 'account_deletion_request',
            'entity_id' => $reqId,
            'action' => 'ACCOUNT_DELETION_APPROVED',
        ]);
    }

    public function test_mail_admin_reset_password_enforces_12_char_minimum(): void
    {
        $super = $this->makeUser('mail.pw@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true, ['mailbox_management']);
        $mb = StaffMailbox::query()->create([
            'email_address' => 'pwcheck@coachingsinsikar.com',
            'local_part' => 'pwcheck',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'PW Check',
            'mailbox_type' => 'PERSONAL',
            'quota_mb' => 500,
            'used_mb' => 1,
            'status' => 'ACTIVE',
            'is_active' => true,
            'user_id' => $super->id,
        ]);

        Sanctum::actingAs($super);
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mb->id}/reset-password", [
            'password' => 'Short@1234',
        ])->assertStatus(422);
    }
}
