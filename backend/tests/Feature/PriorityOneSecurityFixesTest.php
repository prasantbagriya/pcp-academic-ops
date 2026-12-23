<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\PushSubscription;
use App\Models\QuestionPaperTask;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

final class PriorityOneSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $admin;

    private User $teacher;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road',
            'short_name' => 'PaRC',
            'sort_order' => 1,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Sec Admin',
            'email' => 'sec.admin@pcp.local',
            'password' => 'Secret@12345',
        ]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->campus_id = $this->campus->id;
        $this->admin->is_super_admin = true;
        $this->admin->permissions = ['notices_dispatch', 'ocs_scheduler', 'faculty_dpr'];
        $this->admin->is_active = true;
        $this->admin->save();

        $this->teacher = User::query()->create([
            'name' => 'Sec Teacher',
            'email' => 'sec.teacher@pcp.local',
            'password' => 'Secret@12345',
        ]);
        $this->teacher->role = UserRole::TEACHER;
        $this->teacher->campus_id = $this->campus->id;
        $this->teacher->permissions = ['teacher_portal'];
        $this->teacher->is_active = true;
        $this->teacher->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacher->id,
            'faculty_code' => 'SECT',
            'emp_code' => '8801',
            'name' => 'Sec Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
    }

    public function test_web_push_subscription_rejects_ssrf_and_non_allowlisted_endpoints(): void
    {
        Sanctum::actingAs($this->teacher, [UserRole::TEACHER->value]);
        $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $validPubKey = $b64url("\x04".random_bytes(64));
        $validAuth = $b64url(random_bytes(16));

        $blockedEndpoints = [
            'http://fcm.googleapis.com/fcm/send/abc',
            'https://127.0.0.1/internal',
            'https://169.254.169.254/latest/meta-data/',
            'https://10.0.0.1/admin',
            'https://[::1]/admin',
            'https://evil.example.com/push',
            'https://fcm.googleapis.com.evil.com/wp',
            'https://storage.googleapis.com/bucket/obj',
            'https://user:pass@fcm.googleapis.com/wp',
            'https://fcm.googleapis.com:8443/wp',
        ];

        foreach ($blockedEndpoints as $endpoint) {
            $this->postJson('/api/v1/push-subscriptions', [
                'endpoint' => $endpoint,
                'content_encoding' => 'aes128gcm',
                'keys' => ['p256dh' => $validPubKey, 'auth' => $validAuth],
            ])->assertStatus(422);
        }

        $allowedEndpoints = [
            'https://fcm.googleapis.com/fcm/send/test-endpoint',
            'https://web.push.apple.com/QTestActiveSub',
            'https://updates.push.services.mozilla.com/wpush/v2/test',
            'https://wns2-bl2p.notify.windows.com/w/?token=abc',
        ];

        foreach ($allowedEndpoints as $endpoint) {
            $this->postJson('/api/v1/push-subscriptions', [
                'endpoint' => $endpoint,
                'content_encoding' => 'aes128gcm',
                'keys' => ['p256dh' => $validPubKey, 'auth' => $validAuth],
            ])->assertCreated();
        }
    }

    public function test_web_push_delivery_blocks_stored_disallowed_endpoint_and_sanitizes_upstream_error(): void
    {
        $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $uaCfg = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $uaKey = @openssl_pkey_new($uaCfg);
        $tmpCnf = null;
        if ($uaKey === false) {
            $tmpCnf = @tempnam(sys_get_temp_dir(), 'pcp_test_ec_');
            $this->assertNotFalse($tmpCnf);
            @chmod($tmpCnf, 0600);
            file_put_contents($tmpCnf, "openssl_conf = openssl_init\n[openssl_init]\n");
            $uaKey = openssl_pkey_new(array_merge($uaCfg, ['config' => $tmpCnf]));
        }
        if ($tmpCnf !== null) {
            @unlink($tmpCnf);
        }
        $this->assertNotFalse($uaKey);
        $uaDetails = openssl_pkey_get_details($uaKey);
        $this->assertIsArray($uaDetails);
        $validPubKey = $b64url(
            "\x04"
            .str_pad((string) $uaDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad((string) $uaDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT)
        );
        $validAuth = $b64url(random_bytes(16));

        $maliciousSub = PushSubscription::query()->create([
            'user_id' => $this->teacher->id,
            'endpoint_hash' => hash('sha256', $this->teacher->id.'|http://169.254.169.254/latest/meta-data/'),
            'endpoint' => 'http://169.254.169.254/latest/meta-data/',
            'public_key' => $validPubKey,
            'auth_token' => $validAuth,
            'content_encoding' => 'aes128gcm',
        ]);

        Http::fake([
            'https://fcm.googleapis.com/wp/error-sub' => Http::response('secret-internal-token-value', 500),
        ]);

        /** @var WebPushService $webPush */
        $webPush = app(WebPushService::class);
        $blockedResult = $webPush->sendToSubscriptions(collect([$maliciousSub]), 'Test', 'Body');
        $this->assertSame('FAILED', $blockedResult['status']);
        $this->assertSame('Push endpoint is not allowed.', $blockedResult['error']);
        Http::assertNothingSent();

        $errorSub = PushSubscription::query()->create([
            'user_id' => $this->teacher->id,
            'endpoint_hash' => hash('sha256', $this->teacher->id.'|https://fcm.googleapis.com/wp/error-sub'),
            'endpoint' => 'https://fcm.googleapis.com/wp/error-sub',
            'public_key' => $validPubKey,
            'auth_token' => $validAuth,
            'content_encoding' => 'aes128gcm',
        ]);

        $errResult = $webPush->sendToSubscriptions(collect([$errorSub]), 'Test', 'Body');
        $this->assertSame('FAILED', $errResult['status']);
        $this->assertSame('Push endpoint rejected delivery (HTTP 500).', $errResult['error']);
        $this->assertStringNotContainsString('secret-internal-token', (string) $errResult['error']);
    }

    public function test_docx_import_rejects_dtd_entities_zip_bomb_and_non_zip_files(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        // 1. Reject XML with DOCTYPE / ENTITY
        $dtdDocx = tempnam(sys_get_temp_dir(), 'pcp_dtd_').'.docx';
        $zip = new ZipArchive();
        $zip->open($dtdDocx, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE foo [<!ENTITY xxe "boom">]>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>&xxe;</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        // 2. Reject zip bomb (>10MB highly compressed document.xml)
        $bombDocx = tempnam(sys_get_temp_dir(), 'pcp_bomb_').'.docx';
        $zip2 = new ZipArchive();
        $zip2->open($bombDocx, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip2->addFromString('word/document.xml', str_repeat('A', 11 * 1024 * 1024));
        $zip2->close();

        // 3. Reject non-zip file renamed to .docx
        $fakeDocx = tempnam(sys_get_temp_dir(), 'pcp_fake_').'.docx';
        file_put_contents($fakeDocx, '<html><script>alert(1)</script></html>');

        try {
            $this->post('/api/v1/admin/notice-templates/import-docx', [
                'file' => new UploadedFile($dtdDocx, 'dtd.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true),
            ])->assertStatus(422);

            $this->post('/api/v1/admin/notice-templates/import-docx', [
                'file' => new UploadedFile($bombDocx, 'bomb.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true),
            ])->assertStatus(422);

            $this->post('/api/v1/admin/notice-templates/import-docx', [
                'file' => new UploadedFile($fakeDocx, 'fake.docx', 'text/html', null, true),
            ])->assertStatus(422);
        } finally {
            @unlink($dtdDocx);
            @unlink($bombDocx);
            @unlink($fakeDocx);
        }
    }

    public function test_question_paper_submission_link_allows_only_http_or_https_urls(): void
    {
        $task = QuestionPaperTask::query()->create([
            'campus_id' => $this->campus->id,
            'faculty_id' => $this->faculty->id,
            'assigned_by_user_id' => $this->admin->id,
            'title' => 'Mock Physics Paper',
            'due_at' => now()->addDay(),
            'status' => 'ASSIGNED',
        ]);

        Sanctum::actingAs($this->teacher, [UserRole::TEACHER->value]);

        foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'ftp://example.com/a', '//evil.com/a'] as $badUrl) {
            $this->postJson("/api/v1/question-papers/{$task->id}/submit", [
                'submission_link' => $badUrl,
            ])->assertStatus(422)->assertJsonValidationErrors(['submission_link']);
        }

        $this->postJson("/api/v1/question-papers/{$task->id}/submit", [
            'submission_link' => 'https://drive.google.com/file/d/sample',
        ])->assertOk()->assertJsonPath('data.submission_link', 'https://drive.google.com/file/d/sample');
    }
}
