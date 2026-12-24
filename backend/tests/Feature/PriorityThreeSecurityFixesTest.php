<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailSyncLog;
use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Services\CpanelUapiMailboxDriver;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\CustomPushBroadcast;
use App\Models\DspChangeRequest;
use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\PenaltyRule;
use App\Models\User;
use App\Services\PenaltyLedgerService;
use App\SupportDesk\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PriorityThreeSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $admin;

    private User $caUser;

    private User $teacherUser;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->campus = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);

        $this->admin = new User([
            'name' => 'Admin P3',
            'email' => 'admin.p3@pcp.local',
            'password' => Hash::make('AdminPass@123'),
        ]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->permissions = ['ocs_scheduler', 'notices_dispatch', 'resolutions_approval', 'mailbox_management', 'mail_inbox'];
        $this->admin->is_active = true;
        $this->admin->save();

        $this->caUser = new User([
            'name' => 'CA P3',
            'email' => 'ca.p3@pcp.local',
            'password' => Hash::make('CaPass@123'),
        ]);
        $this->caUser->role = UserRole::CA_ACCOUNTS;
        $this->caUser->permissions = ['ca_payroll_approval'];
        $this->caUser->is_active = true;
        $this->caUser->save();

        $this->teacherUser = new User([
            'name' => 'Teacher P3',
            'email' => 'teacher.p3@pcp.local',
            'password' => Hash::make('TeacherPass@123'),
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->campus->id;
        $this->teacherUser->permissions = ['teacher_portal', 'mail_inbox'];
        $this->teacherUser->is_active = true;
        $this->teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'faculty_code' => 'TP3',
            'emp_code' => '7003',
            'name' => 'Teacher P3',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
    }

    public function test_domain_mail_blocks_cross_domain_forwarder_and_executable_attachments_and_view_only_notes(): void
    {
        $driver = app(CpanelUapiMailboxDriver::class);
        $crossRes = $driver->addForwarder('user@otherdomain.com', 'coachingsinsikar.com', 'dest@coachingsinsikar.com');
        $this->assertFalse($crossRes['success']);

        $mailbox = StaffMailbox::query()->create([
            'email_address' => 'help@coachingsinsikar.com',
            'local_part' => 'help',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'Help Desk',
            'mailbox_type' => 'SHARED_TEAM',
            'status' => 'ACTIVE',
            'campus_id' => $this->campus->id,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $mailbox->id,
            'user_id' => $this->teacherUser->id,
            'can_view' => true,
            'can_reply' => false,
            'can_assign' => false,
        ]);
        $thread = MailThread::query()->create([
            'mailbox_id' => $mailbox->id,
            'thread_key' => hash('sha256', 'p3-test-thread'),
            'subject' => 'Enquiry',
            'counterparty_email' => 'parent@example.com',
            'status' => 'OPEN',
            'folder' => 'INBOX',
            'priority' => 'NORMAL',
            'message_count' => 1,
        ]);

        // View-only member cannot add internal note or assign to inactive/owner user
        Sanctum::actingAs($this->teacherUser);
        $this->postJson("/api/v1/mail/threads/{$thread->id}/reply", [
            'mode' => 'INTERNAL_NOTE',
            'body_text' => 'Unauthorized note attempt',
        ])->assertForbidden();

        // Admin cannot send executable .php attachment
        Sanctum::actingAs($this->admin);
        $badFile = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
        $this->post("/api/v1/mail/threads/{$thread->id}/reply", [
            'mode' => 'REPLY',
            'body_text' => 'Please see attached.',
            'attachments' => [$badFile],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // Sync log secrets are redacted in admin overview response
        MailSyncLog::query()->create([
            'mailbox_id' => $mailbox->id,
            'action' => 'SYNC_SHARED_INBOX',
            'status' => 'ERROR',
            'items_processed' => 0,
            'error_message' => 'Login failed password=SuperSecret123 Bearer abcdef.token.val',
        ]);
        $logsRes = $this->getJson('/api/v1/mail-admin/overview')->assertOk();
        $errMsg = (string) $logsRes->json('data.sync_logs.0.error_message');
        $this->assertStringNotContainsString('SuperSecret123', $errMsg);
        $this->assertStringNotContainsString('abcdef.token.val', $errMsg);
    }

    public function test_support_desk_public_upload_limit_and_telemetry_secret_redaction(): void
    {
        $oversizedPublic = UploadedFile::fake()->image('huge.png', 100, 100)->size(2500);
        $this->post('/api/v1/support-desk/public-tickets', [
            'error_title' => 'Huge upload',
            'screenshot' => $oversizedPublic,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $res = $this->postJson('/api/v1/support-desk/public-tickets', [
            'error_title' => 'Auth error with Bearer mySecretToken99',
            'user_message' => 'Failed with "client_secret":"SuperClientSec" refreshToken=RefTok77 xApiKey=XKey99 Authorization: Basic dXNlcjpwYXNz Cookie: session=SessVal42',
            'page_url' => '/login?token=abc123&tab=otp',
            'error_details' => 'password=MyRealPass&otp=654321',
            'technical_context' => [
                'kind' => 'api_5xx',
                'status' => 500,
                'authorization' => 'Bearer topSecret',
                'refreshToken' => 'RefCtx99',
                'client_secret' => 'CliSec88',
                'customUnknownField' => 'ShouldBeDropped',
                'endpoint' => '/api/v1/x?api_key=XYZ',
            ],
        ])->assertCreated();

        $ticket = SupportTicket::query()->findOrFail((int) $res->json('data.ticket.id'));
        $this->assertStringNotContainsString('mySecretToken99', (string) $ticket->error_title);
        $this->assertStringNotContainsString('SuperClientSec', (string) $ticket->user_message);
        $this->assertStringNotContainsString('RefTok77', (string) $ticket->user_message);
        $this->assertStringNotContainsString('XKey99', (string) $ticket->user_message);
        $this->assertStringNotContainsString('dXNlcjpwYXNz', (string) $ticket->user_message);
        $this->assertStringNotContainsString('SessVal42', (string) $ticket->user_message);
        $this->assertSame('/login', $ticket->page_url);
        $this->assertStringNotContainsString('MyRealPass', (string) $ticket->error_details);
        $this->assertStringNotContainsString('654321', (string) $ticket->error_details);
        $this->assertSame('api_5xx', $ticket->technical_context['kind'] ?? null);
        $this->assertSame('/api/v1/x', $ticket->technical_context['endpoint'] ?? null);
        $this->assertArrayNotHasKey('authorization', $ticket->technical_context ?? []);
        $this->assertArrayNotHasKey('refreshToken', $ticket->technical_context ?? []);
        $this->assertArrayNotHasKey('client_secret', $ticket->technical_context ?? []);
        $this->assertArrayNotHasKey('customUnknownField', $ticket->technical_context ?? []);

        // CLI fallback must refuse sensitive credential keys in process argv
        $driver = app(CpanelUapiMailboxDriver::class);
        $cliRef = new \ReflectionMethod($driver, 'executeViaCli');
        $cliRes = $cliRef->invoke($driver, 'Email', 'add_pop', ['email' => 'test', 'password' => 'NeverInArgv123']);
        $this->assertFalse($cliRes['success']);
        $this->assertStringNotContainsString('NeverInArgv123', (string) $cliRes['message']);
    }

    public function test_dsp_change_request_cannot_be_double_approved_and_cancelled_broadcast_cannot_send(): void
    {
        $plan = DspPlan::query()->create([
            'campus_id' => $this->campus->id,
            'batch_display' => 'PARC-A1',
            'subject' => 'Chemistry',
            'title' => 'Chem Plan',
            'start_date' => now()->toDateString(),
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->admin->id,
        ]);
        $lecture = DspLecture::query()->create([
            'dsp_plan_id' => $plan->id,
            'lecture_no' => 1,
            'topic_name' => 'Mole Concept',
            'topic_planned_days' => 1,
            'planned_sessions' => 1,
            'planned_day_index' => 1,
            'planned_date' => now()->toDateString(),
        ]);
        $cr = DspChangeRequest::query()->create([
            'dsp_plan_id' => $plan->id,
            'dsp_lecture_id' => $lecture->id,
            'requested_by_faculty_id' => $this->faculty->id,
            'request_type' => 'EXTENSION',
            'requested_extra_sessions' => 2,
            'reason' => 'Extra numerical session required',
            'status' => 'PENDING',
        ]);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/governance/dsp-change-requests/{$cr->id}/review", [
            'decision' => 'APPROVED',
        ])->assertOk();
        $this->assertSame(3, (int) $lecture->fresh()->planned_sessions);

        // Second approval attempt is rejected and does NOT add another 2 sessions
        $this->postJson("/api/v1/governance/dsp-change-requests/{$cr->id}/review", [
            'decision' => 'APPROVED',
        ])->assertStatus(422);
        $this->assertSame(3, (int) $lecture->fresh()->planned_sessions);

        $cancelled = CustomPushBroadcast::query()->create([
            'created_by_user_id' => $this->admin->id,
            'campus_id' => $this->campus->id,
            'title' => 'Cancelled Broadcast',
            'body' => 'Should never send',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'SCHEDULED',
            'scheduled_for' => now()->addDay(),
            'status' => 'CANCELLED',
        ]);

        $this->postJson("/api/v1/broadcasts/{$cancelled->id}/send-now")->assertStatus(422);
    }

    public function test_penalty_ledger_preserves_sent_to_ca_and_blocks_invalid_ca_status_review(): void
    {
        PenaltyRule::ensureDefaults();
        $rule = PenaltyRule::query()->firstOrFail();

        FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->campus->id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => '2026-11-10',
            'billing_month' => '2026-11',
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 6,
            'quantity' => 1,
            'total_points' => 6,
            'source' => 'MANUAL',
            'status' => 'ACTIVE',
            'reason' => 'Initial entry',
            'recorded_by_user_id' => $this->admin->id,
        ]);

        $ledger = FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $this->faculty->id,
            'billing_month' => '2026-11',
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 3,
            'gross_points' => 3,
            'points_per_half_cl' => 9,
            'half_cl_units' => 0,
            'cl_deducted' => 0,
            'closing_carry_forward_points' => 3,
            'ca_status' => 'SENT_TO_CA',
            'cc_accounts' => true,
            'generated_by_user_id' => $this->admin->id,
        ]);

        app(PenaltyLedgerService::class)->generateMonthlyLedgers(
            billingMonth: '2026-11',
            actor: $this->admin,
            preserveApproved: true,
        );
        // SENT_TO_CA ledger must NOT be overwritten
        $this->assertSame(3, (int) $ledger->fresh()->month_fault_points);

        // DRAFT ledger cannot be reviewed directly by CA
        $draftLedger = FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $this->faculty->id,
            'billing_month' => '2026-10',
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 3,
            'gross_points' => 3,
            'points_per_half_cl' => 9,
            'half_cl_units' => 0,
            'cl_deducted' => 0,
            'closing_carry_forward_points' => 3,
            'ca_status' => 'DRAFT',
            'cc_accounts' => true,
            'generated_by_user_id' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->caUser);
        $this->postJson("/api/v1/ca/ledgers/{$draftLedger->id}/review", [
            'decision' => 'APPROVED',
        ])->assertStatus(422);
    }
}
