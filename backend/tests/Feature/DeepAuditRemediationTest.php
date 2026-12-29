<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\StaffMailbox;
use App\Enums\MonitoringStatus;
use App\Enums\ObjectionStatus;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyPenaltyEntry;
use App\Models\MonitoringLog;
use App\Models\PenaltyRule;
use App\Models\PunctualityObjection;
use App\Models\QuestionPaperTask;
use App\Models\Room;
use App\Models\TeacherNotice;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\AuthSecurityStateService;
use App\Services\QuestionPaperTaskService;
use App\Services\ResolutionWindowService;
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

    public function test_approving_time_resolution_withdraws_linked_notice_and_dismisses_weekly_flag(): void
    {
        PenaltyRule::ensureDefaults();
        $today = now('Asia/Kolkata')->toDateString();
        $weekStart = app(ResolutionWindowService::class)->windowForDate($today)['week_start'];

        $admin = $this->makeUser('ah.res@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $lateRule = PenaltyRule::query()->where('code', 'LATE_10M')->firstOrFail();

        $task = FacultyDprTask::query()->create([
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'faculty_id' => $this->faculty->id,
            'schedule_date' => $today,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'batch_display' => 'NEET-A1',
            'task_type' => 'OFFLINE_CLASS',
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $task->id,
            'logged_by_user_id' => $admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '09:15:00',
            'actual_out_time' => '10:00:00',
            'teacher_arrived_on_time' => false,
            'credit_faculty_id' => $this->faculty->id,
            'credit_minutes' => 45,
        ]);

        $warningNotice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'notice_date' => $today,
            'week_start_date' => $weekStart,
            'reference_no' => 'No./AHO/PARC/TST-AUTO-01',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Late Entry Warning',
            'message' => 'Recorded 15 minutes late.',
            'reply_status' => 'NONE',
        ]);

        $penalty = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $lateRule->id,
            'dpr_task_id' => $task->id,
            'teacher_notice_id' => $warningNotice->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $lateRule->code,
            'rule_name' => $lateRule->name,
            'points' => $lateRule->default_points,
            'quantity' => 1,
            'total_points' => $lateRule->default_points,
            'source' => 'AUTO_LATE',
            'status' => 'ACTIVE',
            'reason' => 'Auto late entry.',
            'recorded_by_user_id' => $admin->id,
        ]);

        $singleFlag = TeacherPunctualityFlag::query()->create([
            'faculty_id' => $this->faculty->id,
            'flag_scope' => 'SINGLE_LATE',
            'trigger_mode' => 'AUTO_DETECTED',
            'flag_date' => $today,
            'week_start_date' => $weekStart,
            'late_days_count' => 1,
            'late_minutes_total' => 15,
            'trigger_reason' => 'Late 15m',
            'status' => 'OPEN',
        ]);

        $weeklyFlag = TeacherPunctualityFlag::query()->create([
            'faculty_id' => $this->faculty->id,
            'flag_scope' => 'WEEKLY_LATE',
            'trigger_mode' => 'AUTO_DETECTED',
            'flag_date' => $today,
            'week_start_date' => $weekStart,
            'late_days_count' => 1,
            'late_minutes_total' => 15,
            'trigger_reason' => 'Weekly 15m',
            'status' => 'OPEN',
        ]);

        $obj = PunctualityObjection::query()->create([
            'faculty_id' => $this->faculty->id,
            'dpr_task_id' => $task->id,
            'monitoring_log_id' => $log->id,
            'task_date' => $today,
            'week_start_date' => $weekStart,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'I arrived on time at 09:00 verified on CCTV.',
            'requested_status' => 'HELD',
            'requested_in_time' => '09:00:00',
            'requested_out_time' => '10:00:00',
            'auto_accept_deadline' => now('Asia/Kolkata')->addDays(2),
            'status' => ObjectionStatus::PENDING_AH->value,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/resolutions/{$obj->id}/resolve", [
            'decision' => 'APPROVE',
            'ah_resolution_note' => 'Verified on CCTV — arrived at 09:00 sharp.',
            'adjusted_status' => 'HELD',
            'adjusted_in_time' => '09:00',
            'adjusted_out_time' => '10:00',
        ])->assertOk();

        $this->assertTrue((bool) $log->fresh()->teacher_arrived_on_time);
        $this->assertSame('WAIVED', $penalty->fresh()->status);
        $this->assertSame('NOTICE_REJECTED', $warningNotice->fresh()->reply_status);
        $this->assertFalse(
            TeacherNotice::query()->whereKey($warningNotice->id)->activeForProfileAndReports()->exists()
        );
        $this->assertSame('DISMISSED', $singleFlag->fresh()->status);
        $this->assertSame('DISMISSED', $weeklyFlag->fresh()->status);
        $this->assertTrue(
            AuditTrail::query()
                ->where('entity_type', 'TeacherNotice')
                ->where('entity_id', $warningNotice->id)
                ->where('action', 'AUTO_WITHDRAW_NOTICE_ON_RESOLUTION')
                ->exists()
        );
    }

    public function test_question_paper_notice_links_matching_penalty_and_clears_it_on_notice_rejection(): void
    {
        PenaltyRule::ensureDefaults();
        $today = now('Asia/Kolkata')->toDateString();
        $weekStart = app(ResolutionWindowService::class)->windowForDate($today)['week_start'];

        $admin = $this->makeUser('ah.qp@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $corrRule = PenaltyRule::query()->where('code', 'PAPER_CORRECTION')->firstOrFail();
        $delayRule = PenaltyRule::query()->where('code', 'PAPER_DELAY')->firstOrFail();

        $corrEntry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $corrRule->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $corrRule->code,
            'rule_name' => $corrRule->name,
            'points' => $corrRule->default_points,
            'quantity' => 1,
            'total_points' => $corrRule->default_points,
            'source' => 'PAPER_CORRECTION',
            'status' => 'PENDING_APPROVAL',
            'reason' => '1 correction reported.',
            'recorded_by_user_id' => $admin->id,
        ]);

        $delayEntry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $delayRule->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $delayRule->code,
            'rule_name' => $delayRule->name,
            'points' => $delayRule->default_points,
            'quantity' => 1,
            'total_points' => $delayRule->default_points,
            'source' => 'PAPER_TASK_DELAY',
            'status' => 'PENDING_APPROVAL',
            'reason' => 'Delay reported separately.',
            'recorded_by_user_id' => $admin->id,
        ]);

        $paper = QuestionPaperTask::query()->create([
            'campus_id' => $this->campus->id,
            'faculty_id' => $this->faculty->id,
            'assigned_by_user_id' => $admin->id,
            'title' => 'Minor Test 5 Physics',
            'exam_type' => 'Minor Test',
            'due_at' => now('Asia/Kolkata')->addDay(),
            'status' => 'SUBMITTED_ON_TIME',
            'correction_penalty_entry_id' => $corrEntry->id,
            'delay_penalty_entry_id' => $delayEntry->id,
        ]);

        $notice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'penalty_rule_id' => $corrRule->id,
            'fault_rule_code' => $corrRule->code,
            'notice_date' => $today,
            'week_start_date' => $weekStart,
            'reference_no' => 'No./AHO/PARC/TST-QP-01',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Question Paper Correction Notice',
            'message' => 'Please verify error.',
            'reply_status' => 'OBJECTION_PENDING',
        ]);

        app(QuestionPaperTaskService::class)->linkNotice($paper, $notice);

        $this->assertSame($notice->id, $corrEntry->fresh()->teacher_notice_id);
        $this->assertNull($delayEntry->fresh()->teacher_notice_id);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/notices/{$notice->id}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Teacher was right — question key had no error.',
        ])->assertOk();

        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);
        $this->assertSame('REJECTED', $corrEntry->fresh()->status);
        $this->assertSame('PENDING_APPROVAL', $delayEntry->fresh()->status);
    }

    public function test_waiving_fault_keeps_linked_notice_active_and_rejecting_pending_withdraws_if_last_open_entry(): void
    {
        PenaltyRule::ensureDefaults();
        $today = now('Asia/Kolkata')->toDateString();
        $weekStart = app(ResolutionWindowService::class)->windowForDate($today)['week_start'];

        $admin = $this->makeUser('ah.waive@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $rule = PenaltyRule::query()->where('code', 'LATE_10M')->firstOrFail();

        $waiveNotice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'notice_date' => $today,
            'week_start_date' => $weekStart,
            'reference_no' => 'No./AHO/PARC/TST-WAIVE-01',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Waived Fault Notice',
            'message' => 'Notice must stay on record when points are waived.',
            'reply_status' => 'NONE',
        ]);

        $activeEntry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'teacher_notice_id' => $waiveNotice->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'MANUAL_AH',
            'status' => 'ACTIVE',
            'reason' => 'Points excused on discretion.',
            'recorded_by_user_id' => $admin->id,
        ]);

        Sanctum::actingAs($admin);
        // Manual Waive excuses points ONLY — official notice remains active on record.
        $this->postJson("/api/v1/governance/penalties/{$activeEntry->id}/waive", [
            'reason' => 'Points waived as first-time exception.',
        ])->assertOk();
        $this->assertSame('WAIVED', $activeEntry->fresh()->status);
        $this->assertSame('NONE', $waiveNotice->fresh()->reply_status);
        $this->assertTrue(
            TeacherNotice::query()->whereKey($waiveNotice->id)->activeForProfileAndReports()->exists()
        );

        // Rejecting pending entries removes linked notice only after the last open entry is rejected.
        $rejectNotice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'notice_date' => $today,
            'week_start_date' => $weekStart,
            'reference_no' => 'No./AHO/PARC/TST-REJ-01',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Shared Pending Fault Notice',
            'message' => 'Pending notice.',
            'reply_status' => 'NONE',
        ]);

        $pending1 = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'teacher_notice_id' => $rejectNotice->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'SCHEDULER_DPR',
            'status' => 'PENDING_APPROVAL',
            'reason' => 'Pending 1',
            'recorded_by_user_id' => $admin->id,
        ]);

        $pending2 = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'teacher_notice_id' => $rejectNotice->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'SCHEDULER_DPR',
            'status' => 'PENDING_APPROVAL',
            'reason' => 'Pending 2',
            'recorded_by_user_id' => $admin->id,
        ]);

        $this->postJson("/api/v1/governance/penalties/{$pending1->id}/reject", [
            'reason' => 'First pending entry invalid.',
        ])->assertOk();
        $this->assertSame('NONE', $rejectNotice->fresh()->reply_status);

        $this->postJson("/api/v1/governance/penalties/{$pending2->id}/reject", [
            'reason' => 'Second pending entry invalid too.',
        ])->assertOk();
        $this->assertSame('NOTICE_REJECTED', $rejectNotice->fresh()->reply_status);
        $this->assertTrue(
            AuditTrail::query()
                ->where('entity_type', 'TeacherNotice')
                ->where('entity_id', $rejectNotice->id)
                ->where('action', 'AUTO_WITHDRAW_NOTICE_ON_FAULT_REJECT')
                ->exists()
        );
    }

    public function test_unpublished_draft_slots_are_hidden_from_teacher_floor_and_live_until_published(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 9, 5, 0, 'Asia/Kolkata'));
        $today = '2026-12-28';
        $div = \App\Models\OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'NEET',
            'name' => 'NEET',
            'is_active' => true,
        ]);

        $admin = $this->makeUser('ah.pub@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $teacher = $this->makeUser('teach.pub@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        $this->faculty->forceFill(['user_id' => $teacher->id, 'monitoring_enabled' => true])->save();

        $floorUser = $this->makeUser('floor.pub@pcp.test', UserRole::FLOOR_INCHARGE, $this->campus->id, false, ['floor_manager']);
        $floorUser->forceFill([
            'assigned_building_id' => $this->building->id,
            'assigned_floor' => '1st Floor',
        ])->save();

        // Admin adds a brand-new slot (DRAFT — NOT published yet)
        Sanctum::actingAs($admin);
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $div->id,
            'schedule_date' => $today,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'faculty_id' => $this->faculty->id,
            'batch_display' => 'NEET-PUB-1',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertCreated();
        $dprTaskId = (int) $slotRes->json('data.dpr_task.id');
        $this->assertSame('DRAFT', $slotRes->json('data.dpr_task.status'));

        // Teacher must NOT see DRAFT task, history, summary hours, or be allowed to log EOD/resolution
        Sanctum::actingAs($teacher);
        $schedDraft = $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $this->assertSame([], $schedDraft->json('data.tasks'));
        $this->assertSame(0, (int) ($schedDraft->json('data.summary.effective_duty_minutes') ?? 0));
        $this->assertSame([], $this->getJson('/api/v1/teacher/history')->assertOk()->json('data.daily_history'));
        $this->postJson("/api/v1/teacher/dpr-tasks/{$dprTaskId}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Draft Leak Test',
        ])->assertStatus(422);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $dprTaskId,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Should fail on draft slot.',
        ])->assertStatus(422);

        // Floor Incharge must NOT see DRAFT task in queue or Live Classes, and cannot log/mark waiting
        Sanctum::actingAs($floorUser);
        $this->assertSame([], $this->getJson("/api/v1/floor/queue?date={$today}")->assertOk()->json('data.tasks'));
        $this->assertSame([], $this->getJson("/api/v1/ocs/live-classes?date={$today}")->assertOk()->json('data.all_day_slots'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$dprTaskId}/mark-waiting", [])->assertStatus(422);
        $this->postJson("/api/v1/floor/dpr-tasks/{$dprTaskId}/log", [
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
        ])->assertStatus(422);

        // Once Admin publishes, BOTH Teacher and Floor Incharge immediately see the task
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $today,
            'campus_id' => $this->campus->id,
        ])->assertOk();

        Sanctum::actingAs($teacher);
        $schedPub = $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $this->assertSame([$dprTaskId], array_column($schedPub->json('data.tasks'), 'id'));

        Sanctum::actingAs($floorUser);
        $queuePub = $this->getJson("/api/v1/floor/queue?date={$today}")->assertOk();
        $this->assertSame([$dprTaskId], array_column($queuePub->json('data.tasks'), 'id'));
        $livePub = $this->getJson("/api/v1/ocs/live-classes?date={$today}")->assertOk();
        $this->assertCount(1, $livePub->json('data.all_day_slots'));
        \Carbon\Carbon::setTestNow();
    }

    public function test_faculty_dpr_reports_and_profile_stats_hide_drafts_and_use_ist_overdue_clock(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Kolkata'));
        $today = '2026-12-28';

        $admin = $this->makeUser('ah.audit@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $teacher = $this->makeUser('teach.audit@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        $this->faculty->forceFill(['user_id' => $teacher->id, 'monitoring_enabled' => true])->save();

        // Unpublished DRAFT task on TODAY
        $draftTask = FacultyDprTask::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'schedule_date' => $today,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'NEET-DRAFT-1',
            'subject' => 'Physics',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::DRAFT,
        ]);

        // Question Paper due at 10:00 IST today (2h overdue in IST, yet 3.5h BEFORE now('UTC') = 06:30 UTC)
        QuestionPaperTask::query()->create([
            'campus_id' => $this->campus->id,
            'faculty_id' => $this->faculty->id,
            'assigned_by_user_id' => $admin->id,
            'title' => 'Overdue IST Check Paper',
            'exam_type' => 'Minor Test',
            'due_at' => \App\Services\QuestionPaperTaskService::toStorageTz(
                \Carbon\Carbon::create(2026, 12, 28, 10, 0, 0, 'Asia/Kolkata')
            ),
            'status' => 'ASSIGNED',
        ]);

        // 1. FacultyDprController hides DRAFT task AND zeroes draft summary minutes on TODAY for teachers
        Sanctum::actingAs($teacher);
        $dprRes = $this->getJson("/api/v1/faculty/{$this->faculty->id}/dpr?date={$today}")->assertOk();
        $this->assertSame([], $dprRes->json('data.tasks'));
        $this->assertSame(0, (int) ($dprRes->json('data.summary.task_count') ?? 0));
        $this->assertSame(0, (int) ($dprRes->json('data.summary.raw_scheduled_minutes') ?? 0));
        $this->assertSame(0, (int) ($dprRes->json('data.summary.pure_class_minutes') ?? 0));
        $this->assertSame(0, (int) ($dprRes->json('data.summary.effective_duty_minutes') ?? 0));

        // 2. ReportBuilderService hides DRAFT tasks from non-admin/non-scheduler viewers
        $teacherReport = app(\App\Services\ReportBuilderService::class)->buildOverview($teacher, [
            'scope' => 'SELF',
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertSame([], $teacherReport['tables']['daily_attendance']);

        $adminReport = app(\App\Services\ReportBuilderService::class)->buildOverview($admin, [
            'scope' => 'FACULTY',
            'faculty_id' => $this->faculty->id,
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertCount(0, $adminReport['tables']['daily_attendance']);

        $adminDraftPreview = app(\App\Services\ReportBuilderService::class)->buildOverview($admin, [
            'scope' => 'FACULTY',
            'faculty_id' => $this->faculty->id,
            'date_from' => $today,
            'date_to' => $today,
            'include_drafts' => true,
        ]);
        $this->assertCount(1, $adminDraftPreview['tables']['daily_attendance']);

        // 3. ProfileDirectoryService hides DRAFT task count from teacher AND flags IST-overdue paper
        $teacherProfile = app(\App\Services\ProfileDirectoryService::class)->serializeFacultyProfile($this->faculty, $teacher, true);
        $this->assertSame(0, (int) ($teacherProfile['stats']['total_scheduled_tasks'] ?? -1));
        $this->assertSame(1, (int) ($teacherProfile['stats']['question_papers_overdue'] ?? -1));

        $adminProfile = app(\App\Services\ProfileDirectoryService::class)->serializeFacultyProfile($this->faculty, $admin, true);
        $this->assertSame(1, (int) ($adminProfile['stats']['total_scheduled_tasks'] ?? -1));
        $this->assertSame(1, (int) ($adminProfile['stats']['question_papers_overdue'] ?? -1));

        // Once published, teacher immediately sees the task in FacultyDprController, Reports, and Profile stats
        $draftTask->forceFill(['status' => ScheduleStatus::PUBLISHED])->save();
        $dprPub = $this->getJson("/api/v1/faculty/{$this->faculty->id}/dpr?date={$today}")->assertOk();
        $this->assertSame([$draftTask->id], array_column($dprPub->json('data.tasks'), 'id'));
        $this->assertSame(60, (int) ($dprPub->json('data.summary.pure_class_minutes') ?? 0));

        $teacherReportPub = app(\App\Services\ReportBuilderService::class)->buildOverview($teacher, [
            'scope' => 'SELF',
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertCount(1, $teacherReportPub['tables']['daily_attendance']);

        $teacherProfilePub = app(\App\Services\ProfileDirectoryService::class)->serializeFacultyProfile($this->faculty, $teacher, true);
        $this->assertSame(1, (int) ($teacherProfilePub['stats']['total_scheduled_tasks'] ?? -1));

        \Carbon\Carbon::setTestNow();
    }

    public function test_meta_dates_and_eod_window_ignore_drafts_and_notice_reject_clears_points(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Kolkata'));
        PenaltyRule::ensureDefaults();
        $today = '2026-12-28';
        $weekStart = app(ResolutionWindowService::class)->windowForDate($today)['week_start'];

        $admin = $this->makeUser('ah.meta@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $teacher = $this->makeUser('teach.meta@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        $this->faculty->forceFill(['user_id' => $teacher->id, 'monitoring_enabled' => true])->save();

        // 1. Unpublished DRAFT slot on TODAY must NOT appear in Meta available_dates or shift EOD cutoff
        $draftTask = FacultyDprTask::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'schedule_date' => $today,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'NEET-META-1',
            'subject' => 'Chemistry',
            'start_time' => '15:00:00',
            'end_time' => '16:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::DRAFT,
        ]);

        Sanctum::actingAs($teacher);
        $metaDraft = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertNotContains($today, $metaDraft->json('data.available_dates') ?? []);
        $this->assertNull(app(ResolutionWindowService::class)->resolveLastClassEndTimeForFaculty($this->faculty->id, $today));

        // Once published, both Meta available_dates and EOD cutoff include the slot
        $draftTask->forceFill(['status' => ScheduleStatus::PUBLISHED])->save();
        $metaPub = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $this->assertContains($today, $metaPub->json('data.available_dates') ?? []);
        $this->assertSame('16:30', app(ResolutionWindowService::class)->resolveLastClassEndTimeForFaculty($this->faculty->id, $today));

        // 2. Notice rejection via review-reply atomically clears linked ACTIVE penalty points
        $rule = PenaltyRule::query()->where('code', 'LATE_10M')->firstOrFail();
        $notice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'penalty_rule_id' => $rule->id,
            'fault_rule_code' => $rule->code,
            'notice_date' => $today,
            'week_start_date' => $weekStart,
            'reference_no' => 'No./AHO/PARC/TST-ATOM-01',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Atomic Reject Notice Test',
            'message' => 'Should reject notice and points together.',
            'reply_status' => 'OBJECTION_PENDING',
        ]);
        $entry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'teacher_notice_id' => $notice->id,
            'entry_date' => $today,
            'billing_month' => substr($today, 0, 7),
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'NOTICE_LINKED',
            'status' => 'ACTIVE',
            'reason' => 'Linked to notice objection test.',
            'recorded_by_user_id' => $admin->id,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/notices/{$notice->id}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Verified teacher explanation — cancelling notice and points.',
        ])->assertOk();

        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);
        $this->assertSame('REJECTED', $entry->fresh()->status);

        \Carbon\Carbon::setTestNow();
    }

    public function test_ca_permissions_broadcast_routes_and_draft_monthly_ledger_sync(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Kolkata'));
        PenaltyRule::ensureDefaults();
        $today = '2026-12-28';
        $month = '2026-12';

        $admin = $this->makeUser('ah.align@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $ca = $this->makeUser('ca.align@pcp.test', UserRole::CA_ACCOUNTS, $this->campus->id, false, ['ca_payroll_approval']);
        $acadHead = $this->makeUser('acad.align@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id, false, ['reports_all_faculty']);

        // 1. CA user can read Academic Calendar API (previously 403 due to ca_accounts typo)
        Sanctum::actingAs($ca);
        $this->getJson('/api/v1/governance/calendar-days')->assertOk();
        $broadcastSvc = app(\App\Services\CustomBroadcastService::class);
        $this->assertSame('/calendar', $broadcastSvc->resolveTargetUrlForUser('/calendar', $ca));
        $this->assertSame('/ca', $broadcastSvc->resolveTargetUrlForUser('/ca', $ca));

        // 2. Academic Head (reports_all_faculty) has read-only access to /ca/ledgers, blocked from approve-month
        Sanctum::actingAs($acadHead);
        $this->getJson("/api/v1/ca/ledgers?billing_month={$month}")->assertOk();
        $this->postJson('/api/v1/ca/ledgers/approve-month', ['billing_month' => $month])->assertForbidden();

        // 3. DRAFT ledger auto-syncs on waive/reject, CL notice carries campus_id + reference_no, SENT_TO_CA stays locked
        $rule = PenaltyRule::query()->where('code', 'LATE_20M')->firstOrFail();
        $entry = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => $today,
            'billing_month' => $month,
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 9,
            'quantity' => 1,
            'total_points' => 9,
            'source' => 'MANUAL_AH',
            'status' => 'ACTIVE',
            'reason' => 'Initial fault for ledger test.',
            'recorded_by_user_id' => $admin->id,
        ]);

        $svc = app(\App\Services\PenaltyLedgerService::class);
        $svc->generateMonthlyLedgers($month, $admin, $this->campus->id, dispatchNotices: true);

        $ledger = \App\Models\FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('billing_month', $month)
            ->firstOrFail();
        $this->assertSame(9, (int) $ledger->month_fault_points);
        $this->assertEquals(0.5, (float) $ledger->cl_deducted);

        $clNotice = TeacherNotice::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('category', 'CL_DEDUCTION_NOTICE')
            ->firstOrFail();
        $this->assertSame($this->campus->id, (int) $clNotice->campus_id);
        $this->assertNotEmpty($clNotice->reference_no);

        // Waiving on a DRAFT ledger immediately recalculates points & CL to 0
        $svc->waiveEntry($entry, 'Excused before CA dispatch.', $admin);
        $ledger->refresh();
        $this->assertSame(0, (int) $ledger->month_fault_points);
        $this->assertEquals(0.0, (float) $ledger->cl_deducted);

        // 4. SENT_TO_CA ledger stays locked when a fault entry is waived/approved
        $ledger->update(['ca_status' => 'SENT_TO_CA', 'month_fault_points' => 9, 'gross_points' => 9, 'cl_deducted' => 0.5]);
        $entry->update(['status' => 'ACTIVE']);
        $svc->waiveEntry($entry->fresh(), 'Post-dispatch waive should not alter locked snapshot.', $admin);
        $this->assertSame(9, (int) $ledger->fresh()->month_fault_points);

        \Carbon\Carbon::setTestNow();
    }

    public function test_floor_warnings_wing_scope_test_push_url_and_substitute_resolution(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Kolkata'));
        $today = '2026-12-28';
        $weekStart = app(ResolutionWindowService::class)->windowForDate($today)['week_start'];

        // Create second wing + building + floor user
        $campus2 = Campus::query()->create(['code' => 'PIRC2', 'short_name' => 'PIRC2', 'name' => 'PIRC Wing 2', 'is_active' => true]);
        $bld2 = Building::query()->create(['campus_id' => $campus2->id, 'code' => 'B99', 'name' => 'Block 99', 'is_active' => true]);
        $admin = $this->makeUser('ah.gap@pcp.test', UserRole::ADMIN_HEAD, $this->campus->id, true);
        $wingAh = $this->makeUser('wah.gap@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id, false, ['reports_all_faculty', 'audit_alerts']);
        $flr1 = $this->makeUser('flr1.gap@pcp.test', UserRole::FLOOR_INCHARGE, $this->campus->id, false, ['floor_manager']);
        $flr2 = $this->makeUser('flr2.gap@pcp.test', UserRole::FLOOR_INCHARGE, $campus2->id, false, ['floor_manager']);

        $w1 = \App\Models\FloorInchargeWarning::query()->create([
            'floor_user_id' => $flr1->id,
            'issued_by_user_id' => $admin->id,
            'building_id' => $this->building->id,
            'warning_date' => $today,
            'week_start_date' => $weekStart,
            'category' => 'MISSING_LOG',
            'reason' => 'Wing 1 warning',
            'status' => 'OPEN',
        ]);
        \App\Models\FloorInchargeWarning::query()->create([
            'floor_user_id' => $flr2->id,
            'issued_by_user_id' => $admin->id,
            'building_id' => $bld2->id,
            'warning_date' => $today,
            'week_start_date' => $weekStart,
            'category' => 'MISSING_LOG',
            'reason' => 'Wing 2 warning (must be hidden)',
            'status' => 'OPEN',
        ]);

        // 1. Wing-scoped ACADEMIC_HEAD sees ONLY their own wing's warnings
        Sanctum::actingAs($wingAh);
        $warnRes = $this->getJson('/api/v1/floor/warnings')->assertOk();
        $this->assertSame([$w1->id], array_column($warnRes->json('data.warnings'), 'id'));

        // 2. CA_ACCOUNTS test push uses /ca targetUrl (not /analytics) and IST date
        $ca = $this->makeUser('ca.push@pcp.test', UserRole::CA_ACCOUNTS, $this->campus->id, false, ['ca_payroll_approval']);
        Sanctum::actingAs($ca);
        $this->postJson('/api/v1/push-subscriptions/test')->assertOk();
        $log = \App\Models\NotificationLog::query()
            ->where('user_id', $ca->id)
            ->where('event_type', 'PUSH_TEST')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($today, $log->schedule_date->toDateString());
        $this->assertSame('/ca', $log->payload['target_url'] ?? $log->payload['url'] ?? null);

        // 3. Approved leave + substitute teacher:
        //    - Main teacher blocked (can_raise_resolution=false, 422 on submit)
        //    - Substitute teacher allowed (can_raise_resolution=true, 201 on submit)
        //    - AH approval with no prior MonitoringLog credits substitute teacher (NOT absent main teacher)
        //    - Report clearly notes "On Leave (CL)" on both views
        \App\Models\FacultyLeave::query()->create([
            'faculty_id' => $this->faculty->id,
            'leave_date' => $today,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'reason' => 'Personal leave',
            'approved_by_user_id' => $admin->id,
        ]);

        $ownerUser = $this->makeUser('own.res@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        $this->faculty->forceFill(['user_id' => $ownerUser->id])->save();

        $subUser = $this->makeUser('sub.res@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        $subFac = Faculty::query()->create([
            'user_id' => $subUser->id,
            'home_campus_id' => $this->campus->id,
            'faculty_code' => 'SUB-RES-1',
            'name' => 'Substitute Teacher',
            'subject' => 'Physics',
            'monitoring_enabled' => true,
        ]);
        $otherUser = $this->makeUser('oth.res@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal', 'resolutions_self']);
        Faculty::query()->create([
            'user_id' => $otherUser->id,
            'home_campus_id' => $this->campus->id,
            'faculty_code' => 'OTH-RES-1',
            'name' => 'Unrelated Teacher',
            'subject' => 'Chemistry',
            'monitoring_enabled' => true,
        ]);
        $coveredTask = FacultyDprTask::query()->create([
            'faculty_id' => $this->faculty->id,
            'substitute_faculty_id' => $subFac->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'schedule_date' => $today,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'NEET-SUB-1',
            'subject' => 'Physics',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED,
        ]);

        Sanctum::actingAs($otherUser);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $coveredTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Not my class.',
        ])->assertForbidden();

        Sanctum::actingAs($ownerUser);
        $ownerSched = $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $this->assertFalse((bool) ($ownerSched->json('data.tasks.0.can_raise_resolution') ?? true));
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $coveredTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'I was on approved leave.',
        ])->assertStatus(422);

        Sanctum::actingAs($subUser);
        $subSched = $this->getJson("/api/v1/teacher/schedule?date={$today}")->assertOk();
        $this->assertTrue((bool) ($subSched->json('data.tasks.0.can_raise_resolution') ?? false));
        $this->assertTrue((bool) ($subSched->json('data.tasks.0.faculty_on_leave') ?? false));
        $createdRes = $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $coveredTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'I covered this class and entered on time.',
        ])->assertCreated();
        $objId = (int) $createdRes->json('data.id');
        $resList = $this->getJson('/api/v1/teacher/resolutions')->assertOk();
        $this->assertCount(1, $resList->json('data'));

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/resolutions/{$objId}/resolve", [
            'decision' => 'APPROVE',
            'ah_resolution_note' => 'Substitute teacher took the class on time.',
            'adjusted_status' => 'HELD',
            'adjusted_in_time' => '09:00',
            'adjusted_out_time' => '10:00',
        ])->assertOk();
        $this->assertSame($subFac->id, (int) \App\Models\MonitoringLog::query()->where('dpr_task_id', $coveredTask->id)->value('credit_faculty_id'));

        $subReport = app(\App\Services\ReportBuilderService::class)->buildOverview($subUser, [
            'scope' => 'SELF',
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertStringContainsString('On Leave: CL', (string) ($subReport['tables']['daily_attendance'][0]['coverage_note'] ?? ''));

        $ownerReport = app(\App\Services\ReportBuilderService::class)->buildOverview($ownerUser, [
            'scope' => 'SELF',
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertStringContainsString('On Leave (CL)', (string) ($ownerReport['tables']['daily_attendance'][0]['coverage_note'] ?? ''));
        $this->assertStringContainsString('SUB-RES-1', (string) ($ownerReport['tables']['daily_attendance'][0]['coverage_note'] ?? ''));

        // 4. queueLateDprPendingEntry de-duplicates safely via DateFilter::eq
        PenaltyRule::ensureDefaults();
        $pSvc = app(\App\Services\PenaltyLedgerService::class);
        $e1 = $pSvc->queueLateDprPendingEntry($this->faculty, $today, 30, $admin);
        $e2 = $pSvc->queueLateDprPendingEntry($this->faculty, $today, 45, $admin);
        $this->assertNotNull($e1);
        $this->assertSame($e1->id, $e2->id);

        \Carbon\Carbon::setTestNow();
    }

    public function test_deep_audit_rbac_cron_dsp_qp_ca_and_anonymity_fixes(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $month = substr($today, 0, 7);

        $admin = $this->makeUser('sa.deep2@pcp.test', UserRole::ADMIN_HEAD, null, true);
        $caUser = $this->makeUser('ca.deep2@pcp.test', UserRole::CA_ACCOUNTS, null, false, ['ca_payroll_approval']);
        $wingAh = $this->makeUser('ah.deep2@pcp.test', UserRole::ACADEMIC_HEAD, $this->campus->id, false, [
            'ocs_scheduler', 'building_incharge', 'floor_manager', 'user_access_management', 'reports_all_faculty', 'notices_dispatch',
        ]);
        $scheduler = $this->makeUser('sch.deep2@pcp.test', UserRole::SCHEDULER, $this->campus->id, false, ['ocs_scheduler', 'faculty_dpr']);
        $bi = $this->makeUser('bi.deep2@pcp.test', UserRole::BUILDING_INCHARGE, $this->campus->id, false, ['building_incharge', 'floor_manager', 'reports_self']);
        $bi->assigned_building_id = $this->building->id;
        $bi->save();
        $fi = $this->makeUser('fi.deep2@pcp.test', UserRole::FLOOR_INCHARGE, $this->campus->id, false, ['floor_manager', 'reports_self']);
        $fi->assigned_building_id = $this->building->id;
        $fi->assigned_floor = 'Ground Floor';
        $fi->save();
        $supportOwner = $this->makeUser('sup.deep2@pcp.test', UserRole::PLATFORM_OWNER, null, false, ['support_owner_panel']);

        // 1. CA_ACCOUNTS receives full calendar summary (fixed ca_accounts -> ca_payroll_approval typo)
        Sanctum::actingAs($caUser);
        $calSum = $this->getJson("/api/v1/governance/calendar-days/summary?date_from={$today}&date_to={$today}")->assertOk();
        $this->assertNotSame('SELF', $calSum->json('data.scope'));

        // 2. CA_ACCOUNTS blocked from unrelated active notice PDF outside submitted payroll month
        $unrelatedNotice = TeacherNotice::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'issued_by_user_id' => $admin->id,
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Unsubmitted month notice',
            'message' => 'Should be hidden from CA.',
            'notice_date' => $today,
            'week_start_date' => \Carbon\Carbon::parse($today, 'Asia/Kolkata')->startOfWeek(\Carbon\Carbon::MONDAY)->toDateString(),
            'reply_status' => 'NONE',
        ]);
        $this->get("/api/v1/notices/{$unrelatedNotice->id}/pdf")->assertForbidden();

        // 3. PLATFORM_OWNER blocked from /meta/policies and /profile/deletion-request
        Sanctum::actingAs($supportOwner);
        $this->getJson('/api/v1/meta/policies')->assertForbidden();
        $this->postJson('/api/v1/profile/deletion-request', ['reason' => 'test'])->assertForbidden();

        // 4. Non-admin cannot self-approve leave via POST /governance/leaves or approve own leave via PUT
        Sanctum::actingAs($scheduler);
        $selfLeave = $this->postJson('/api/v1/governance/leaves', [
            'user_id' => $scheduler->id,
            'leave_date' => $today,
            'leave_type' => 'CL',
            'status' => 'APPROVED',
        ]);
        $selfLeave->assertForbidden();

        $pendingSelf = \App\Models\FacultyLeave::query()->create([
            'user_id' => $scheduler->id,
            'leave_date' => $today,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'PENDING',
            'role_snapshot' => 'SCHEDULER',
        ]);
        $this->putJson("/api/v1/governance/leaves/{$pendingSelf->id}/status", [
            'status' => 'APPROVED',
        ])->assertForbidden();

        // 5. SCHEDULER / BUILDING_INCHARGE cannot delegate staff-coverage overrides
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => $today,
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->campus->id,
            'original_user_id' => $scheduler->id,
            'replacement_user_id' => $bi->id,
        ])->assertForbidden();

        // 6. BUILDING_INCHARGE / FLOOR_INCHARGE cannot view other teachers' Question Paper reports
        \App\Models\QuestionPaperTask::query()->create([
            'campus_id' => $this->campus->id,
            'faculty_id' => $this->faculty->id,
            'assigned_by_user_id' => $admin->id,
            'title' => 'Confidential NEET Paper',
            'exam_type' => 'MAJOR',
            'subject' => 'Physics',
            'due_at' => now('Asia/Kolkata')->addDays(2),
            'status' => 'ASSIGNED',
        ]);
        Sanctum::actingAs($bi);
        $biQp = $this->getJson('/api/v1/question-papers/report')->assertOk();
        $this->assertCount(0, $biQp->json('data.tasks') ?? []);

        // 7. ACADEMIC_HEAD can issue warning & mark waiting in own wing (previously 403)
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::createFromFormat('Y-m-d H:i:s', "{$today} 09:05:00", 'Asia/Kolkata'));
        $task = FacultyDprTask::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'credit_campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'schedule_date' => $today,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'NEET-AH-1',
            'subject' => 'Physics',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED,
        ]);
        Sanctum::actingAs($wingAh);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $fi->id,
            'building_id' => $this->building->id,
            'warning_date' => $today,
            'category' => 'MISSED_ENTRY',
            'reason' => 'Follow up on delayed submission.',
        ])->assertCreated();
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/mark-waiting", [
            'waiting_reason' => 'Teacher ready outside room.',
        ])->assertOk();

        // 8. FLOOR_INCHARGE_ANONYMOUS redacts names in floor_warnings and blocks peer CSV sub_types
        \App\Models\FloorInchargeWarning::query()->create([
            'floor_user_id' => $fi->id,
            'issued_by_user_id' => $admin->id,
            'building_id' => $this->building->id,
            'warning_date' => $today,
            'week_start_date' => \Carbon\Carbon::parse($today, 'Asia/Kolkata')->startOfWeek(\Carbon\Carbon::MONDAY)->toDateString(),
            'category' => 'MISSING_LOG',
            'reason' => 'Self warning',
            'status' => 'OPEN',
        ]);
        Sanctum::actingAs($fi);
        $anonReport = $this->getJson("/api/v1/reports/floor-building?date_from={$today}&date_to={$today}")->assertOk();
        $this->assertSame('FLOOR_INCHARGE_ANONYMOUS', $anonReport->json('data.viewer_mode'));
        $this->assertSame('Self', $anonReport->json('data.floor_warnings.0.floor_user_name'));
        $this->assertSame('Building Oversight', $anonReport->json('data.floor_warnings.0.issued_by_name'));
        $this->assertSame([], $anonReport->json('data.room_delay_events'));

        // 9. Re-submitting an on-time Question Paper after due_at keeps SUBMITTED_ON_TIME status
        $teacherUser = $this->makeUser('t.qp@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal']);
        $this->faculty->forceFill(['user_id' => $teacherUser->id])->save();
        $qpOnTime = \App\Models\QuestionPaperTask::query()->create([
            'campus_id' => $this->campus->id,
            'faculty_id' => $this->faculty->id,
            'assigned_by_user_id' => $admin->id,
            'title' => 'On-Time Paper',
            'exam_type' => 'MINOR',
            'subject' => 'Physics',
            'due_at' => now('Asia/Kolkata')->subHour(),
            'submitted_at' => now('Asia/Kolkata')->subHours(2),
            'late_by_minutes' => 0,
            'status' => 'SUBMITTED_ON_TIME',
        ]);
        Sanctum::actingAs($teacherUser);
        $this->postJson("/api/v1/question-papers/{$qpOnTime->id}/submit", [
            'submission_note' => 'Added final formatting note.',
        ])->assertOk()->assertJsonPath('data.status', 'SUBMITTED_ON_TIME');

        // 10. DispatchMonthlyCaLedgerCommand skips automatic re-dispatch when month already has RETURNED ledger
        \App\Models\OperationalPolicy::current()->update([
            'auto_send_ca_enabled' => true,
            'ca_dispatch_day' => (int) now('Asia/Kolkata')->day,
            'ca_dispatch_time' => '00:00',
        ]);
        \App\Models\FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'billing_month' => $month,
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 9,
            'gross_points' => 9,
            'points_per_half_cl' => 9,
            'half_cl_units' => 1,
            'cl_deducted' => 0.5,
            'closing_carry_forward_points' => 0,
            'ca_status' => 'RETURNED',
            'sent_to_ca_at' => now()->subMinute(),
        ]);
        $this->artisan('penalties:dispatch-monthly-ca', ['--month' => $month])->assertSuccessful();
        $this->assertSame(
            'RETURNED',
            \App\Models\FacultyPenaltyMonthlyLedger::query()
                ->where('faculty_id', $this->faculty->id)
                ->where('billing_month', $month)
                ->value('ca_status')
        );

        // 11. Duplicate mail:sync schedule removed from routes/console.php (DomainMailServiceProvider owns it)
        $mailSyncEvents = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(static fn ($ev): bool => str_contains((string) $ev->command, 'mail:sync'))
            ->values();
        $this->assertCount(2, $mailSyncEvents); // strictly --mode=shared + --mode=quotas

        // 12. Teacher cannot submit DSP change request on a plan explicitly owned by another teacher
        $otherTeacherUser = $this->makeUser('t.other@pcp.test', UserRole::TEACHER, $this->campus->id, false, ['teacher_portal']);
        $otherFac = Faculty::query()->create([
            'user_id' => $otherTeacherUser->id,
            'home_campus_id' => $this->campus->id,
            'faculty_code' => 'OTH-DSP-1',
            'name' => 'Other DSP Teacher',
            'subject' => 'Chemistry',
            'monitoring_enabled' => true,
        ]);
        $ownedPlan = \App\Models\DspPlan::query()->create([
            'campus_id' => $this->campus->id,
            'owner_faculty_id' => $otherFac->id,
            'batch_display' => 'OWNED-B1',
            'subject' => 'Chemistry',
            'title' => 'Owned Plan',
            'start_date' => $today,
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $admin->id,
        ]);
        Sanctum::actingAs($teacherUser);
        $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $ownedPlan->id,
            'request_type' => 'EXTENSION',
            'reason' => 'Trying to edit another teacher plan.',
        ])->assertForbidden();

        // 13. Approving EXTENSION change request also increments planned_minutes
        $lec = \App\Models\DspLecture::query()->create([
            'dsp_plan_id' => $ownedPlan->id,
            'lecture_no' => 1,
            'topic_name' => 'Mole Concept',
            'topic_planned_days' => 1,
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'planned_day_index' => 1,
            'planned_date' => $today,
        ]);
        $changeReq = \App\Models\DspChangeRequest::query()->create([
            'dsp_plan_id' => $ownedPlan->id,
            'dsp_lecture_id' => $lec->id,
            'requested_by_faculty_id' => $otherFac->id,
            'request_type' => 'EXTENSION',
            'requested_extra_sessions' => 2,
            'reason' => 'Need 2 extra sessions.',
            'status' => 'PENDING',
        ]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/governance/dsp-change-requests/{$changeReq->id}/review", [
            'decision' => 'APPROVED',
        ])->assertOk();
        $lec->refresh();
        $this->assertSame(3, (int) $lec->planned_sessions);
        $this->assertSame(240, (int) $lec->planned_minutes);

        \Carbon\Carbon::setTestNow();
    }

    public function test_cl_deduction_toggle_disables_cl_and_accepts_zero_thresholds(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $month = substr($today, 0, 7);
        $admin = $this->makeUser('sa.cltoggle@pcp.test', UserRole::ADMIN_HEAD, null, true);

        $basePayload = [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
        ];

        Sanctum::actingAs($admin);
        // Disable CL deduction while sending 0 for disabled threshold inputs -> 200 OK
        $this->putJson('/api/v1/admin/settings', array_merge($basePayload, [
            'cl_deduction_enabled' => false,
            'penalty_points_per_half_cl' => 0,
            'penalty_cl_step' => 0,
            'penalty_cycle_day' => 0,
            'ca_dispatch_day' => 0,
            'auto_send_ca_enabled' => false,
        ]))->assertOk()->assertJsonPath('data.cl_deduction_enabled', false);

        \App\Models\FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'entry_date' => $today,
            'billing_month' => $month,
            'rule_code' => 'UNIFORM',
            'rule_name' => 'Uniform Missing',
            'points' => 18,
            'quantity' => 1,
            'total_points' => 18,
            'source' => 'MANUAL_AH',
            'status' => 'ACTIVE',
            'recorded_by_user_id' => $admin->id,
        ]);

        $svc = app(\App\Services\PenaltyLedgerService::class);
        $summaryOff = $svc->summaryForFaculty($this->faculty->id, $month);
        $this->assertFalse($summaryOff['cl_deduction_enabled']);
        $this->assertSame(18, (int) $summaryOff['month_fault_points']);
        $this->assertSame(0.0, (float) $summaryOff['projected_cl_deduction']);
        $this->assertSame(0, (int) $summaryOff['projected_carry_forward_points']);

        $generatedOff = $svc->generateMonthlyLedgers($month, $admin, null, true, false);
        $rowOff = collect($generatedOff)->firstWhere('faculty_id', $this->faculty->id);
        $this->assertNotNull($rowOff);
        $this->assertSame(0, (int) $rowOff['half_cl_units']);
        $this->assertSame(0.0, (float) $rowOff['cl_deducted']);
        $this->assertSame(0, TeacherNotice::query()->where('category', 'CL_DEDUCTION_NOTICE')->count());

        // Re-enable CL deduction -> 18 pts / 9 = 2 units = 1.0 CL
        $this->putJson('/api/v1/admin/settings', array_merge($basePayload, [
            'cl_deduction_enabled' => true,
            'penalty_points_per_half_cl' => 9,
            'penalty_cl_step' => 0.5,
        ]))->assertOk()->assertJsonPath('data.cl_deduction_enabled', true);

        $summaryOn = $svc->summaryForFaculty($this->faculty->id, $month);
        $this->assertTrue($summaryOn['cl_deduction_enabled']);
        $this->assertSame(1.0, (float) $summaryOn['projected_cl_deduction']);
    }
}
