<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Contracts\MailboxProviderInterface;
use App\DomainMail\Models\MailAttachment;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Services\CpanelUapiMailboxDriver;
use App\DomainMail\Services\EmailHtmlSanitizer;
use App\DomainMail\Services\ImapSocketClient;
use App\DomainMail\Services\MailSyncAndSendService;
use App\DomainMail\Services\MimeMessageParser;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FakeMailboxProvider implements MailboxProviderInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $mailboxes = [];

    /** @var list<array{email: string, domain: string, forward_to: string}> */
    public array $forwarders = [];

    public function providerName(): string
    {
        return 'FAKE_CPANEL';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function listMailDomains(): array
    {
        return ['coachingsinsikar.com', 'princeeduhub.com'];
    }

    public function listMailboxesWithUsage(?string $domain = null): array
    {
        $rows = array_values($this->mailboxes);
        if ($domain !== null && $domain !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['domain'] === strtolower($domain)));
        }

        return $rows;
    }

    public function createMailbox(string $localPart, string $domain, string $password, int $quotaMb): array
    {
        $email = strtolower("{$localPart}@{$domain}");
        $this->mailboxes[$email] = [
            'email' => $email,
            'user' => strtolower($localPart),
            'domain' => strtolower($domain),
            'quota_mb' => $quotaMb,
            'used_mb' => 0.0,
            'usage_pct' => 0.0,
            'used_bytes' => 0,
            'quota_bytes' => $quotaMb * 1048576,
            'suspended_login' => false,
            'suspended_incoming' => false,
            'suspended_outgoing' => false,
        ];

        return ['success' => true, 'message' => "Created {$email}", 'provider_account_id' => $email];
    }

    public function resetPassword(string $localPart, string $domain, string $newPassword): array
    {
        return ['success' => true, 'message' => 'Password updated.'];
    }

    public function updateQuota(string $localPart, string $domain, int $quotaMb): array
    {
        $email = strtolower("{$localPart}@{$domain}");
        if (isset($this->mailboxes[$email])) {
            $this->mailboxes[$email]['quota_mb'] = $quotaMb;
            $this->mailboxes[$email]['quota_bytes'] = $quotaMb * 1048576;
        }

        return ['success' => true, 'message' => 'Quota updated.'];
    }

    public function setSuspension(string $email, string $scope, bool $suspended): array
    {
        $key = strtolower($email);
        if (isset($this->mailboxes[$key])) {
            $field = match (strtoupper($scope)) {
                'LOGIN' => 'suspended_login',
                'INCOMING' => 'suspended_incoming',
                'OUTGOING' => 'suspended_outgoing',
            };
            $this->mailboxes[$key][$field] = $suspended;
        }

        return ['success' => true, 'message' => "Suspension {$scope} set."];
    }

    public function listForwarders(?string $domain = null): array
    {
        return $this->forwarders;
    }

    public function addForwarder(string $email, string $domain, string $forwardTo): array
    {
        $full = str_contains($email, '@') ? strtolower($email) : strtolower("{$email}@{$domain}");
        $this->forwarders[] = ['email' => $full, 'domain' => strtolower($domain), 'forward_to' => strtolower($forwardTo)];

        return ['success' => true, 'message' => 'Forwarder added.'];
    }

    public function removeForwarder(string $email, string $forwardTo): array
    {
        $this->forwarders = array_values(array_filter(
            $this->forwarders,
            static fn (array $f): bool => ! ($f['email'] === strtolower($email) && $f['forward_to'] === strtolower($forwardTo)),
        ));

        return ['success' => true, 'message' => 'Forwarder removed.'];
    }

    public function createWebmailSessionUrl(string $email, string $domain, ?string $remoteIp = null): array
    {
        return [
            'success' => true,
            'url' => 'https://mail.coachingsinsikar.com:2096/cpsess123/login/?session=abc',
            'message' => 'OK',
        ];
    }
}

final class DomainMailSystemTest extends TestCase
{
    use RefreshDatabase;

    private FakeMailboxProvider $fakeProvider;

    private User $superAdmin;

    private User $teacher;

    private User $peerStaff;

    private User $platformOwner;

    private Campus $parc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->fakeProvider = new FakeMailboxProvider;
        $this->fakeProvider->mailboxes['admin@coachingsinsikar.com'] = [
            'email' => 'admin@coachingsinsikar.com',
            'user' => 'admin',
            'domain' => 'coachingsinsikar.com',
            'quota_mb' => 500,
            'used_mb' => 450.0,
            'usage_pct' => 90.0,
            'used_bytes' => 450 * 1048576,
            'quota_bytes' => 500 * 1048576,
            'suspended_login' => false,
            'suspended_incoming' => false,
            'suspended_outgoing' => false,
        ];
        $this->app->instance(MailboxProviderInterface::class, $this->fakeProvider);

        $this->superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->platformOwner = app(SupportDeskService::class)->ensureOwnerAccount();

        $this->teacher = new User([
            'name' => 'Mail Test Teacher',
            'email' => 'mailteacher@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacher->role = UserRole::TEACHER;
        $this->teacher->campus_id = $this->parc->id;
        $this->teacher->save();

        $this->peerStaff = new User([
            'name' => 'Admissions Staff',
            'email' => 'admissions.staff@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->peerStaff->role = UserRole::SCHEDULER;
        $this->peerStaff->campus_id = $this->parc->id;
        $this->peerStaff->save();
    }

    public function test_email_html_sanitizer_neutralizes_xss_and_blocks_remote_images(): void
    {
        $dirty = '<p>Hello <strong onclick="alert(1)">Team</strong></p>'
            .'<script>alert("xss")</script>'
            .'<iframe src="https://evil.example"></iframe>'
            .'<a href="javascript:alert(1)">BadLink</a>'
            .'<a href="https://coachingsinsikar.com">GoodLink</a>'
            .'<img src="https://tracker.example/pixel.gif" onerror="alert(2)" alt="Pixel">';

        $res = EmailHtmlSanitizer::sanitize($dirty);

        $this->assertTrue($res['has_remote_images']);
        $this->assertStringNotContainsString('<script', $res['html']);
        $this->assertStringNotContainsString('<iframe', $res['html']);
        $this->assertStringNotContainsString('onclick', $res['html']);
        $this->assertStringNotContainsString('onerror', $res['html']);
        $this->assertStringNotContainsString('javascript:', $res['html']);
        $this->assertStringContainsString('href="https://coachingsinsikar.com"', $res['html']);
        $this->assertStringContainsString('data-blocked-src="https://tracker.example/pixel.gif"', $res['html']);
        $this->assertStringNotContainsString(' src="https://tracker.example/pixel.gif"', $res['html']);
    }

    public function test_mime_parser_decodes_encoded_headers_multipart_and_attachments(): void
    {
        $boundary = '----=_Part_12345';
        $encodedSubject = '=?UTF-8?B?'.base64_encode('Admission Enquiry — नमस्ते').'?=';
        $raw = implode("\r\n", [
            'From: "Parent Desk" <parent@example.com>',
            'To: admissions@coachingsinsikar.com',
            "Subject: {$encodedSubject}",
            'Message-ID: <msg-001@example.com>',
            'Date: Thu, 19 Dec 2026 10:15:00 +0530',
            'MIME-Version: 1.0',
            "Content-Type: multipart/mixed; boundary=\"{$boundary}\"",
            '',
            "--{$boundary}",
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Hello Team,=0D=0APlease share fee structure.',
            "--{$boundary}",
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p>Hello <b>Team</b></p><script>bad()</script>',
            "--{$boundary}",
            'Content-Type: application/pdf; name="fee_query.pdf"',
            'Content-Disposition: attachment; filename="../fee_query.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode('%PDF-1.4 fake pdf bytes')),
            "--{$boundary}--",
            '',
        ]);

        $parser = new MimeMessageParser;
        $parsed = $parser->parse($raw);

        $this->assertSame('msg-001@example.com', $parsed['message_id']);
        $this->assertSame('parent@example.com', $parsed['from_email']);
        $this->assertSame('Parent Desk', $parsed['from_name']);
        $this->assertStringContainsString('Admission Enquiry', $parsed['subject']);
        $this->assertStringContainsString('नमस्ते', $parsed['subject']);
        $this->assertStringContainsString('Please share fee structure.', $parsed['body_text']);
        $this->assertCount(1, $parsed['attachments']);
        $this->assertSame('fee_query.pdf', $parsed['attachments'][0]['name']);
        $this->assertSame('%PDF-1.4 fake pdf bytes', $parsed['attachments'][0]['content']);
        $this->assertSame('admission enquiry', MimeMessageParser::normalizeSubject('Re: Fwd: Admission Enquiry'));

        // Regression: ImapSocketClient::friendlyFolderLabel must not throw Unknown modifier on INBOX.Sent / INBOX/Archive
        $imapClient = new ImapSocketClient;
        $this->assertSame('INBOX', $imapClient->friendlyFolderLabel('INBOX'));
        $this->assertSame('Sent', $imapClient->friendlyFolderLabel('INBOX.Sent'));
        $this->assertSame('Archive', $imapClient->friendlyFolderLabel('INBOX/Archive'));
        $this->assertSame('Trash', $imapClient->friendlyFolderLabel('INBOX.Trash'));
        $this->assertSame('Spam', $imapClient->friendlyFolderLabel('INBOX.Junk'));
    }

    public function test_mail_admin_rbac_provisioning_lifecycle_and_zero_plaintext_leaks(): void
    {
        // Teacher and PLATFORM_OWNER must be strictly denied from mail-admin
        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/v1/mail-admin/overview')->assertStatus(403);
        $this->postJson('/api/v1/mail-admin/sync')->assertStatus(403);

        Sanctum::actingAs($this->platformOwner);
        $this->getJson('/api/v1/mail-admin/overview')->assertStatus(403);
        $this->getJson('/api/v1/mail/mailboxes')->assertStatus(403);

        // Super Admin syncs existing cPanel mailbox & triggers near-full quota alert (90%)
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/mail-admin/overview')->assertOk()
            ->assertJsonPath('data.domains.0', 'coachingsinsikar.com');

        $syncRes = $this->postJson('/api/v1/mail-admin/sync')->assertOk();
        $this->assertSame(1, $syncRes->json('data.created'));
        $this->assertSame(1, $syncRes->json('data.alerts_sent'));

        $this->assertDatabaseHas('staff_mailboxes', [
            'email_address' => 'admin@coachingsinsikar.com',
            'mailbox_type' => 'SHARED',
            'quota_mb' => 500,
        ]);

        // Regression check: default query and domain=ALL must return synced mailboxes (case-insensitive)
        $this->getJson('/api/v1/mail-admin/mailboxes')
            ->assertOk()
            ->assertJsonCount(1, 'data.mailboxes')
            ->assertJsonPath('data.mailboxes.0.email_address', 'admin@coachingsinsikar.com');
        $this->getJson('/api/v1/mail-admin/mailboxes?domain=ALL&type=ALL&status=ALL')
            ->assertOk()
            ->assertJsonCount(1, 'data.mailboxes');

        // Create a personal teacher mailbox with auto-generated password
        $createRes = $this->postJson('/api/v1/mail-admin/mailboxes', [
            'local_part' => 'rsz.demo',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'RSZ Official',
            'mailbox_type' => 'PERSONAL',
            'quota_mb' => 250,
            'user_id' => $this->teacher->id,
            'campus_id' => $this->parc->id,
            'enable_inapp_inbox' => true,
        ])->assertCreated();

        $mbId = (int) $createRes->json('data.mailbox.id');
        $generatedPw = (string) $createRes->json('data.generated_password');
        $this->assertNotEmpty($generatedPw);
        $this->assertArrayNotHasKey('encrypted_imap_password', $createRes->json('data.mailbox'));

        // Raw DB column must NOT contain plaintext password (stored encrypted)
        $rawRow = StaffMailbox::query()->findOrFail($mbId);
        $this->assertNotSame($generatedPw, $rawRow->getRawOriginal('encrypted_imap_password'));
        $this->assertSame($generatedPw, $rawRow->encrypted_imap_password);

        // Audit trail must never store plaintext password
        $auditDump = json_encode(AuditTrail::query()->where('entity_type', 'STAFF_MAILBOX')->get()->toArray());
        $this->assertStringNotContainsString($generatedPw, (string) $auditDump);

        // Resize quota
        $this->putJson("/api/v1/mail-admin/mailboxes/{$mbId}/quota", [
            'quota_mb' => 1024,
        ])->assertOk()->assertJsonPath('data.mailbox.quota_mb', 1024);

        // Guardrail: empty reset-password request must fail with 422 (prevents accidental resets)
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/reset-password", [])
            ->assertStatus(422);

        // Reset password with explicit auto_generate=true and without saving for in-app -> clears old encrypted credential
        $resetRes = $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/reset-password", [
            'auto_generate' => true,
            'enable_inapp_inbox' => false,
        ])->assertOk();
        $this->assertNotEmpty($resetRes->json('data.generated_password'));
        $this->assertFalse((bool) $resetRes->json('data.mailbox.has_inapp_credentials'));

        // Suspend login (never deletes mailbox!)
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/suspension", [
            'scope' => 'LOGIN',
            'suspended' => true,
        ])->assertOk()
            ->assertJsonPath('data.mailbox.suspended_login', true)
            ->assertJsonPath('data.mailbox.status', 'LOGIN_SUSPENDED');

        // Resume login
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/suspension", [
            'scope' => 'LOGIN',
            'suspended' => false,
        ])->assertOk()
            ->assertJsonPath('data.mailbox.suspended_login', false)
            ->assertJsonPath('data.mailbox.status', 'ACTIVE');

        // Forwarder add / list / remove
        $this->postJson('/api/v1/mail-admin/forwarders', [
            'email' => 'rsz.demo',
            'domain' => 'coachingsinsikar.com',
            'forward_to' => 'admin@coachingsinsikar.com',
        ])->assertCreated();

        $this->getJson('/api/v1/mail-admin/forwarders')->assertOk()
            ->assertJsonPath('data.forwarders.0.forward_to', 'admin@coachingsinsikar.com');

        $this->deleteJson('/api/v1/mail-admin/forwarders', [
            'email' => 'rsz.demo@coachingsinsikar.com',
            'forward_to' => 'admin@coachingsinsikar.com',
        ])->assertOk();

        // Webmail SSO URL
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/webmail-sso")->assertOk()
            ->assertJsonPath('data.url', 'https://mail.coachingsinsikar.com:2096/cpsess123/login/?session=abc');

        // Send Test Email from admin panel + audit trail logged
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/test-email", [
            'to' => 'admin@coachingsinsikar.com',
        ])->assertOk()->assertJsonPath('data.provider', 'test_sandbox');
        $this->assertDatabaseHas('audit_trails', [
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mbId,
            'action' => 'MAILBOX_TEST_EMAIL_SENT',
        ]);

        // Teacher cannot trigger test-email
        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/mail-admin/mailboxes/{$mbId}/test-email", [
            'to' => 'admin@coachingsinsikar.com',
        ])->assertStatus(403);
    }

    public function test_cpanel_uapi_driver_http_token_transport_and_provider_wiring(): void
    {
        config([
            'services.mail_ops.cpanel.host' => '127.0.0.1',
            'services.mail_ops.cpanel.port' => 2083,
            'services.mail_ops.cpanel.username' => 'coachtim',
            'services.mail_ops.cpanel.api_token' => 'fake-token-for-test',
            'services.mail_ops.cpanel.use_cli_fallback' => false,
            'services.mail_ops.default_domain' => 'coachingsinsikar.com',
        ]);

        Http::fake([
            'https://127.0.0.1:2083/execute/Email/list_mail_domains' => Http::response([
                'result' => [
                    'status' => 1,
                    'data' => [
                        ['domain' => 'princeeduhub.com'],
                        ['domain' => 'princeeduhub.com.coachingsinsikar.com'], // addon mirror should be skipped
                        ['domain' => 'coachingsinsikar.com'],
                    ],
                ],
            ]),
            'https://127.0.0.1:2083/execute/Email/list_pops_with_disk' => Http::response([
                'result' => [
                    'status' => 1,
                    'data' => [
                        [
                            'email' => 'admin@coachingsinsikar.com',
                            'diskquota' => '500.00',
                            '_diskquota' => '524288000',
                            '_diskused' => '21700652',
                            'suspended_login' => 0,
                            'suspended_incoming' => 0,
                            'suspended_outgoing' => 0,
                        ],
                    ],
                ],
            ]),
            'https://127.0.0.1:2083/execute/Email/add_pop' => Http::response(['result' => ['status' => 1, 'data' => 'ok']]),
            'https://127.0.0.1:2083/execute/Session/create_webmail_session_for_mail_user' => Http::response([
                'result' => [
                    'status' => 1,
                    'data' => [
                        'token' => '/cpsess999999',
                        'session' => 'admin@coachingsinsikar.com:tok123',
                        'hostname' => 'mail.coachingsinsikar.com',
                    ],
                ],
            ]),
        ]);

        $driver = new CpanelUapiMailboxDriver;
        $this->assertTrue($driver->isAvailable());
        $this->assertSame(['coachingsinsikar.com', 'princeeduhub.com'], $driver->listMailDomains());

        $pops = $driver->listMailboxesWithUsage();
        $this->assertCount(1, $pops);
        $this->assertSame(500, $pops[0]['quota_mb']);
        $this->assertSame(20.7, $pops[0]['used_mb']);

        $created = $driver->createMailbox('info', 'coachingsinsikar.com', 'Strong@Pass123', 500);
        $this->assertTrue($created['success']);

        $sso = $driver->createWebmailSessionUrl('admin@coachingsinsikar.com', 'coachingsinsikar.com');
        $this->assertTrue($sso['success']);
        $this->assertStringContainsString('https://mail.coachingsinsikar.com:2096/cpsess999999/login/', (string) $sso['url']);

        Http::assertSent(fn ($req): bool => $req->hasHeader('Authorization', 'cpanel coachtim:fake-token-for-test'));
        Http::assertSent(fn ($req): bool => str_contains($req->url(), 'create_webmail_session_for_mail_user')
            && ($req->data()['login'] ?? null) === 'admin'
            && ($req->data()['domain'] ?? null) === 'coachingsinsikar.com');

        // Verify DomainMailServiceProvider registered scheduled mail sync commands
        $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command)->all();
        $this->assertTrue(collect($events)->contains(fn (string $c): bool => str_contains($c, 'mail:sync --mode=shared')));
        $this->assertTrue(collect($events)->contains(fn (string $c): bool => str_contains($c, 'mail:sync --mode=quotas')));
    }

    public function test_shared_inbox_member_isolation_dedupe_notes_reply_attachments_and_ticket_conversion(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $mbRes = $this->postJson('/api/v1/mail-admin/mailboxes', [
            'local_part' => 'admissions',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'Admissions Desk',
            'mailbox_type' => 'SHARED',
            'quota_mb' => 1024,
        ])->assertCreated();
        $sharedId = (int) $mbRes->json('data.mailbox.id');
        $sharedMb = StaffMailbox::query()->findOrFail($sharedId);

        // Assign ONLY peerStaff (NOT teacher)
        $this->putJson("/api/v1/mail-admin/mailboxes/{$sharedId}/members", [
            'members' => [
                [
                    'user_id' => $this->peerStaff->id,
                    'can_view' => true,
                    'can_reply' => true,
                    'can_assign' => true,
                    'can_manage' => false,
                ],
            ],
        ])->assertOk()->assertJsonCount(1, 'data.members');

        // Ingest an inbound raw MIME email twice -> deduplicated by Message-ID
        $rawEmail = implode("\r\n", [
            'From: "Anil Kumar" <anil@example.com>',
            'To: admissions@coachingsinsikar.com',
            'Subject: JEE 2027 Batch Timing',
            'Message-ID: <jee-2027@example.com>',
            'Date: Thu, 19 Dec 2026 11:00:00 +0530',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p>Please share morning batch schedule.</p><script>alert(1)</script>',
        ]);

        $syncService = app(MailSyncAndSendService::class);
        $this->assertTrue($syncService->ingestParsedMessage($sharedMb, 'INBOX', 'INBOX:10', $rawEmail));
        $this->assertFalse($syncService->ingestParsedMessage($sharedMb, 'INBOX', 'INBOX:10', $rawEmail));
        $this->assertSame(1, MailMessage::query()->where('mailbox_id', $sharedId)->count());

        $thread = MailThread::query()->where('mailbox_id', $sharedId)->firstOrFail();

        // Teacher (not assigned) MUST be denied from reading/replying/ticket conversion
        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/v1/mail/mailboxes')->assertOk()->assertJsonCount(0, 'data.mailboxes');
        $this->getJson("/api/v1/mail/threads?mailbox_id={$sharedId}")->assertStatus(403);
        $this->getJson("/api/v1/mail/threads/{$thread->id}")->assertStatus(403);

        // Authorized staff member sees thread, reads it (clears unread), adds internal note, replies with attachment
        Sanctum::actingAs($this->peerStaff);
        $this->getJson('/api/v1/mail/mailboxes')->assertOk()->assertJsonCount(1, 'data.mailboxes');
        $detail = $this->getJson("/api/v1/mail/threads/{$thread->id}?mark_read=1")->assertOk();
        $this->assertStringNotContainsString('<script', (string) $detail->json('data.messages.0.body_html_sanitized'));
        $this->assertSame(0, $thread->fresh()->unread_count);

        // Add internal note
        $this->postJson("/api/v1/mail/threads/{$thread->id}/reply", [
            'mode' => 'INTERNAL_NOTE',
            'body_text' => 'Call parent after 4 PM to confirm hostel requirement.',
        ])->assertCreated();

        // Send external reply with attachment
        $file = UploadedFile::fake()->createWithContent('brochure.pdf', '%PDF-1.4 brochure');
        $this->postJson("/api/v1/mail/threads/{$thread->id}/reply", [
            'mode' => 'REPLY',
            'to' => 'anil@example.com',
            'body_text' => 'Morning batch starts at 8:00 AM. Brochure attached.',
            'attachments' => [$file],
            'mark_resolved' => true,
        ])->assertCreated();

        $this->assertSame('RESOLVED', $thread->fresh()->status);
        $this->assertSame(3, MailMessage::query()->where('thread_id', $thread->id)->count());

        $outMsg = MailMessage::query()->where('thread_id', $thread->id)->where('direction', 'OUT')->firstOrFail();
        $this->assertSame('jee-2027@example.com', $outMsg->in_reply_to);

        $att = MailAttachment::query()->where('message_id', $outMsg->id)->firstOrFail();
        $this->get("/api/v1/mail/attachments/{$att->id}/download")->assertOk();

        // Unauthorized teacher cannot download attachment
        Sanctum::actingAs($this->teacher);
        $this->getJson("/api/v1/mail/attachments/{$att->id}/download")->assertStatus(403);

        // Authorized staff converts thread to Support Ticket
        Sanctum::actingAs($this->peerStaff);
        $this->postJson("/api/v1/mail/threads/{$thread->id}/convert-ticket")->assertCreated()
            ->assertJsonPath('data.ticket_code', fn ($code): bool => is_string($code) && str_starts_with($code, 'BUG-'));
        $this->assertSame('SUPPORT_TICKET', $thread->fresh()->linked_entity_type);

        // Test personal mailbox connect/disconnect encrypted IMAP credentials
        Sanctum::actingAs($this->superAdmin);
        $pRes = $this->postJson('/api/v1/mail-admin/mailboxes', [
            'local_part' => 'teacher.personal',
            'domain' => 'coachingsinsikar.com',
            'display_name' => 'Teacher Personal',
            'mailbox_type' => 'PERSONAL',
            'user_id' => $this->teacher->id,
        ])->assertCreated();
        $personalId = (int) $pRes->json('data.mailbox.id');

        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/mail/mailboxes/{$personalId}/connect-inapp", [
            'password' => 'wrong-password',
        ])->assertStatus(422);

        $this->postJson("/api/v1/mail/mailboxes/{$personalId}/connect-inapp", [
            'password' => 'ValidMailbox@2026',
        ])->assertOk()->assertJsonPath('data.has_inapp_credentials', true);

        $this->postJson("/api/v1/mail/mailboxes/{$personalId}/disconnect-inapp")
            ->assertOk()->assertJsonPath('data.has_inapp_credentials', false);

        // Suspended mailbox must return clear suspended-login message instead of generic IMAP auth error
        $personalMb = StaffMailbox::query()->findOrFail($personalId);
        $personalMb->suspended_login = true;
        $personalMb->status = 'LOGIN_SUSPENDED';
        $personalMb->save();

        $this->postJson("/api/v1/mail/mailboxes/{$personalId}/connect-inapp", [
            'password' => 'ValidMailbox@2026',
        ])->assertStatus(422)->assertJsonFragment([
            'message' => 'Login access for this mailbox is currently suspended. Ask admin to click Resume in Email Accounts (/mail-admin) first.',
        ]);
        $this->getJson("/api/v1/mail/live/{$personalId}/folders")
            ->assertStatus(422)->assertJsonFragment([
                'message' => 'Login access for this mailbox is currently suspended. Click Resume in Email Accounts (/mail-admin) first.',
            ]);

        // Strict domain SMTP mode: suspended login or outgoing must NOT fall back to Brevo
        $outboundSuspended = app(MailSyncAndSendService::class)->sendOutbound(
            mailbox: $personalMb,
            to: ['someone@example.com'],
            subject: 'Blocked test',
            bodyText: 'Should not send via Brevo.',
        );
        $this->assertFalse($outboundSuspended['success']);
        $this->assertSame('blocked_suspended', $outboundSuspended['provider']);

        $personalMb->suspended_login = false;
        $personalMb->suspended_outgoing = true;
        $personalMb->save();
        $outboundHeld = app(MailSyncAndSendService::class)->sendOutbound(
            mailbox: $personalMb,
            to: ['someone@example.com'],
            subject: 'Held test',
            bodyText: 'Should not send via Brevo.',
        );
        $this->assertFalse($outboundHeld['success']);
        $this->assertSame('blocked_outgoing', $outboundHeld['provider']);
    }
}
