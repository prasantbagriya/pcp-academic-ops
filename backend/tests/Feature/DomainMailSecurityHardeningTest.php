<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Services\SafeMailErrorResponder;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DomainMailSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private StaffMailbox $sharedMailbox;

    private User $readOnlyUser;

    private User $replyUser;

    private User $managerUser;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'MAILT',
            'name' => 'Mail Security Wing',
            'short_name' => 'MSW',
            'sort_order' => 1,
        ]);

        $this->superAdmin = $this->makeUser('super.mail@pcp.local', UserRole::ADMIN_HEAD, true, ['mailbox_management', 'mail_inbox']);
        $this->readOnlyUser = $this->makeUser('readonly.mail@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);
        $this->replyUser = $this->makeUser('reply.mail@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);
        $this->managerUser = $this->makeUser('manager.mail@pcp.local', UserRole::SCHEDULER, false, ['mail_inbox']);

        $this->sharedMailbox = StaffMailbox::query()->create([
            'campus_id' => $this->campus->id,
            'domain' => 'coachingsinsikar.com',
            'local_part' => 'admissions-sec',
            'email_address' => 'admissions-sec@coachingsinsikar.com',
            'display_name' => 'Admissions Desk',
            'mailbox_type' => 'SHARED',
            'provider' => 'cpanel_uapi',
            'quota_mb' => 500,
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);

        MailMailboxMember::query()->create([
            'mailbox_id' => $this->sharedMailbox->id,
            'user_id' => $this->readOnlyUser->id,
            'can_view' => true,
            'can_reply' => false,
            'can_assign' => false,
            'can_manage' => false,
            'added_by_user_id' => $this->superAdmin->id,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $this->sharedMailbox->id,
            'user_id' => $this->replyUser->id,
            'can_view' => true,
            'can_reply' => true,
            'can_assign' => false,
            'can_manage' => false,
            'added_by_user_id' => $this->superAdmin->id,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $this->sharedMailbox->id,
            'user_id' => $this->managerUser->id,
            'can_view' => true,
            'can_reply' => true,
            'can_assign' => true,
            'can_manage' => true,
            'added_by_user_id' => $this->superAdmin->id,
        ]);
    }

    public function test_live_action_enforces_action_wise_permissions_for_shared_mailboxes(): void
    {
        $allActions = ['MARK_READ', 'MARK_UNREAD', 'STAR', 'UNSTAR', 'ARCHIVE', 'TRASH', 'INBOX'];

        // 1. Read-only member is denied ALL mutations (403)
        Sanctum::actingAs($this->readOnlyUser);
        foreach ($allActions as $action) {
            $this->postJson("/api/v1/mail/live/{$this->sharedMailbox->id}/action", [
                'folder' => 'INBOX',
                'uid' => 1,
                'action' => $action,
            ])->assertForbidden();
        }

        // 2. Reply-enabled member passes auth for status flags (reaches IMAP layer -> 422), blocked from move/trash (403)
        Sanctum::actingAs($this->replyUser);
        foreach (['MARK_READ', 'MARK_UNREAD', 'STAR', 'UNSTAR'] as $flagAction) {
            $res = $this->postJson("/api/v1/mail/live/{$this->sharedMailbox->id}/action", [
                'folder' => 'INBOX',
                'uid' => 1,
                'action' => $flagAction,
            ]);
            $this->assertNotSame(403, $res->getStatusCode(), "Expected {$flagAction} to pass auth for can_reply member.");
            $this->assertSame(422, $res->getStatusCode());
        }
        foreach (['ARCHIVE', 'TRASH', 'INBOX'] as $manageAction) {
            $this->postJson("/api/v1/mail/live/{$this->sharedMailbox->id}/action", [
                'folder' => 'INBOX',
                'uid' => 1,
                'action' => $manageAction,
            ])->assertForbidden();
        }

        // 3. Manager member passes auth for ARCHIVE/TRASH/INBOX (reaches IMAP layer -> 422, NOT 403)
        Sanctum::actingAs($this->managerUser);
        foreach (['ARCHIVE', 'TRASH', 'INBOX'] as $manageAction) {
            $res = $this->postJson("/api/v1/mail/live/{$this->sharedMailbox->id}/action", [
                'folder' => 'INBOX',
                'uid' => 1,
                'action' => $manageAction,
            ]);
            $this->assertNotSame(403, $res->getStatusCode(), "Expected {$manageAction} to pass auth for can_manage member.");
            $this->assertSame(422, $res->getStatusCode());
        }
    }

    public function test_mail_endpoints_hide_raw_exception_details_and_redact_logs(): void
    {
        Log::spy();

        $resp = SafeMailErrorResponder::respond(
            new \RuntimeException('IMAP connect failed host=internal.secret.local password=SuperSecret123 refreshToken=TokAbc999 Authorization: Bearer eyJhbGciOiJIUzI1NiJ9'),
            'live_folders',
            $this->sharedMailbox->id,
            'Unable to load mail folders right now. Please try again later.',
            422,
        );

        $this->assertSame(422, $resp->getStatusCode());
        $body = $resp->getContent() ?: '';
        $this->assertStringContainsString('Unable to load mail folders right now.', $body);
        $this->assertStringNotContainsString('internal.secret.local', $body);
        $this->assertStringNotContainsString('SuperSecret123', $body);
        $this->assertStringNotContainsString('TokAbc999', $body);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $body);

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $event, array $ctx): bool {
            $summary = (string) ($ctx['summary'] ?? '');

            return $event === 'domain_mail_operation_failed'
                && $ctx['action'] === 'live_folders'
                && ! str_contains($summary, 'SuperSecret123')
                && ! str_contains($summary, 'TokAbc999')
                && ! str_contains($summary, 'eyJhbGciOiJIUzI1NiJ9')
                && str_contains($summary, '[REDACTED]');
        });

        // Endpoint smoke check: unconfigured IMAP mailbox returns generic error, never internal driver details
        Sanctum::actingAs($this->readOnlyUser);
        $endpoints = [
            ['GET', "/api/v1/mail/live/{$this->sharedMailbox->id}/folders", 422],
            ['GET', "/api/v1/mail/live/{$this->sharedMailbox->id}/messages?folder=INBOX", 422],
            ['GET', "/api/v1/mail/live/{$this->sharedMailbox->id}/message?folder=INBOX&uid=1", 422],
            ['GET', "/api/v1/mail/live/{$this->sharedMailbox->id}/attachment?folder=INBOX&uid=1&index=0", 404],
        ];
        foreach ($endpoints as [$method, $uri, $expectedStatus]) {
            $res = $this->json($method, $uri);
            $this->assertSame($expectedStatus, $res->getStatusCode(), "Unexpected status for {$uri}");
            $msg = (string) $res->json('message');
            $this->assertNotSame('', $msg);
            $this->assertStringNotContainsString('encrypted_imap_password', $msg);
            $this->assertStringNotContainsString('SQLSTATE', $msg);
            $this->assertStringNotContainsString('Exception', $msg);
        }
    }

    public function test_show_thread_does_not_mark_read_for_read_only_member(): void
    {
        $thread = MailThread::query()->create([
            'mailbox_id' => $this->sharedMailbox->id,
            'subject' => 'Unread shared inquiry',
            'counterparty_email' => 'parent@example.com',
            'status' => 'OPEN',
            'folder' => 'INBOX',
            'priority' => 'NORMAL',
            'unread_count' => 1,
            'message_count' => 1,
            'last_message_at' => now('Asia/Kolkata'),
        ]);
        $msg = MailMessage::query()->create([
            'thread_id' => $thread->id,
            'mailbox_id' => $this->sharedMailbox->id,
            'direction' => 'IN',
            'from_email' => 'parent@example.com',
            'to_emails' => ['admissions-sec@coachingsinsikar.com'],
            'subject' => 'Unread shared inquiry',
            'body_text' => 'Need admission fee details.',
            'is_read' => false,
            'sent_at' => now('Asia/Kolkata'),
        ]);

        // Read-only member can read the thread, but unread_count and is_read remain untouched
        Sanctum::actingAs($this->readOnlyUser);
        $this->getJson("/api/v1/mail/threads/{$thread->id}?mark_read=1")
            ->assertOk()
            ->assertJsonPath('data.thread.unread_count', 1);
        $this->assertSame(1, (int) $thread->fresh()->unread_count);
        $this->assertFalse((bool) $msg->fresh()->is_read);

        // Reply-enabled member opening the thread with mark_read=1 marks it read
        Sanctum::actingAs($this->replyUser);
        $this->getJson("/api/v1/mail/threads/{$thread->id}?mark_read=1")
            ->assertOk()
            ->assertJsonPath('data.thread.unread_count', 0);
        $this->assertSame(0, (int) $thread->fresh()->unread_count);
        $this->assertTrue((bool) $msg->fresh()->is_read);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeUser(string $email, UserRole $role, bool $isSuper, array $permissions): User
    {
        $user = new User([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('StrongPass@123'),
        ]);
        $user->role = $role;
        $user->campus_id = $this->campus->id;
        $user->is_super_admin = $isSuper;
        $user->is_active = true;
        $user->permissions = $permissions;
        $user->save();

        return $user;
    }
}
