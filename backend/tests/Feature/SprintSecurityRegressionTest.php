<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\MailAttachment;
use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\User;
use App\Services\AdminActionOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SprintSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private Building $buildingA;

    private Building $buildingB;

    private User $superAdmin;

    private User $wingAdminA;

    private User $buildingInchargeA;

    private User $mailboxMemberA;

    private User $outsider;

    private StaffMailbox $mailboxA;

    private StaffMailbox $mailboxB;

    private MailThread $threadB;

    private MailAttachment $attachmentB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campusA = Campus::query()->create(['code' => 'SRCA', 'name' => 'Sprint Wing A', 'short_name' => 'SA', 'sort_order' => 1]);
        $this->campusB = Campus::query()->create(['code' => 'SRCB', 'name' => 'Sprint Wing B', 'short_name' => 'SB', 'sort_order' => 2]);
        $this->buildingA = Building::query()->create(['campus_id' => $this->campusA->id, 'code' => 'BA1', 'name' => 'Block A1', 'stream' => 'NEET', 'sort_order' => 1]);
        $this->buildingB = Building::query()->create(['campus_id' => $this->campusB->id, 'code' => 'BB1', 'name' => 'Block B1', 'stream' => 'NEET', 'sort_order' => 1]);

        $this->superAdmin = $this->makeUser('super.sprint@pcp.local', UserRole::ADMIN_HEAD, $this->campusA->id, true, [
            'user_access_management', 'ocs_scheduler', 'resolutions_approval', 'reports_all_faculty', 'audit_alerts', 'mailbox_management', 'mail_inbox',
        ]);
        $this->wingAdminA = $this->makeUser('winga.sprint@pcp.local', UserRole::ACADEMIC_HEAD, $this->campusA->id, false, [
            'user_access_management', 'ocs_scheduler', 'reports_all_faculty', 'audit_alerts',
        ]);
        $this->buildingInchargeA = $this->makeUser('bia.sprint@pcp.local', UserRole::BUILDING_INCHARGE, $this->campusA->id, false, [
            'building_incharge',
        ]);
        $this->buildingInchargeA->assigned_building_id = $this->buildingA->id;
        $this->buildingInchargeA->save();
        $this->buildingInchargeA->assignedBuildings()->sync([$this->buildingA->id]);

        $this->mailboxMemberA = $this->makeUser('mba.sprint@pcp.local', UserRole::SCHEDULER, $this->campusA->id, false, ['mail_inbox']);
        $this->outsider = $this->makeUser('outsider.sprint@pcp.local', UserRole::SCHEDULER, $this->campusB->id, false, ['mail_inbox']);

        $this->mailboxA = StaffMailbox::query()->create([
            'campus_id' => $this->campusA->id, 'domain' => 'coachingsinsikar.com', 'local_part' => 'sprint-a',
            'email_address' => 'sprint-a@coachingsinsikar.com', 'display_name' => 'Sprint A',
            'mailbox_type' => 'SHARED', 'provider' => 'cpanel_uapi', 'quota_mb' => 500, 'status' => 'ACTIVE', 'is_active' => true,
        ]);
        $this->mailboxB = StaffMailbox::query()->create([
            'campus_id' => $this->campusB->id, 'domain' => 'coachingsinsikar.com', 'local_part' => 'sprint-b',
            'email_address' => 'sprint-b@coachingsinsikar.com', 'display_name' => 'Sprint B',
            'mailbox_type' => 'SHARED', 'provider' => 'cpanel_uapi', 'quota_mb' => 500, 'status' => 'ACTIVE', 'is_active' => true,
        ]);
        MailMailboxMember::query()->create([
            'mailbox_id' => $this->mailboxA->id, 'user_id' => $this->mailboxMemberA->id,
            'can_view' => true, 'can_reply' => true, 'can_assign' => false, 'can_manage' => false,
            'added_by_user_id' => $this->superAdmin->id,
        ]);

        $this->threadB = MailThread::query()->create([
            'mailbox_id' => $this->mailboxB->id, 'subject' => 'Confidential Wing B Mail',
            'counterparty_email' => 'ext@example.com', 'status' => 'OPEN', 'folder' => 'INBOX',
            'priority' => 'NORMAL', 'unread_count' => 1, 'message_count' => 1, 'last_message_at' => now('Asia/Kolkata'),
        ]);
        $msgB = MailMessage::query()->create([
            'thread_id' => $this->threadB->id, 'mailbox_id' => $this->mailboxB->id, 'direction' => 'IN',
            'from_email' => 'ext@example.com', 'to_emails' => ['sprint-b@coachingsinsikar.com'],
            'subject' => 'Confidential Wing B Mail', 'body_text' => 'Private body.', 'is_read' => false, 'sent_at' => now('Asia/Kolkata'),
        ]);
        $this->attachmentB = MailAttachment::query()->create([
            'message_id' => $msgB->id, 'mailbox_id' => $this->mailboxB->id,
            'original_name' => 'secret-b.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 128,
            'storage_disk' => 'local', 'storage_path' => 'mail-attachments/nonexistent-b.pdf',
        ]);
    }

    public function test_deactivated_user_cannot_reuse_old_sanctum_api_token(): void
    {
        $token = $this->wingAdminA->createToken('pre-deactivation-device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Deactivate account directly (simulating admin deactivation) and clear cached guard user
        $this->wingAdminA->is_active = false;
        $this->wingAdminA->save();
        $this->app['auth']->forgetGuards();

        // Old bearer token must be rejected immediately by active middleware
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');
        $this->assertContains($res->getStatusCode(), [401, 403]);
    }

    public function test_otp_expiry_lockout_and_cache_failure_fail_closed(): void
    {
        config(['services.firebase.web_api_key' => '', 'services.firebase.project_id' => '']);
        $this->superAdmin->phone = '+919829001122';
        $this->superAdmin->save();

        $service = app(AdminActionOtpService::class);
        $target = $this->makeUser('otp.target@pcp.local', UserRole::SCHEDULER, $this->campusA->id, false, []);

        // 1. Expired challenge fails closed
        $ch1 = $service->issueChallenge($this->superAdmin, 'DEACTIVATE', 'USER', $target->id);
        $cid1 = (string) ($ch1->getData(true)['data']['challenge_id'] ?? '');
        $otp1 = (string) ($ch1->getData(true)['data']['debug_otp'] ?? '');
        $this->assertNotSame('', $cid1);
        $this->travel(11)->minutes();
        $err1 = $service->verifyRequest(
            Request::create('/api/v1/test', 'POST', ['otp_challenge_id' => $cid1, 'action_otp' => $otp1]),
            $this->superAdmin, 'DEACTIVATE', 'USER', $target->id,
        );
        $this->assertNotNull($err1);
        $this->assertSame(422, $err1->getStatusCode());

        // 2. Five wrong attempts purge challenge (lockout) even before real OTP is tried
        $this->travelBack();
        $ch2 = $service->issueChallenge($this->superAdmin, 'DEACTIVATE', 'USER', $target->id);
        $cid2 = (string) ($ch2->getData(true)['data']['challenge_id'] ?? '');
        $otp2 = (string) ($ch2->getData(true)['data']['debug_otp'] ?? '');
        for ($i = 0; $i < 5; $i++) {
            $bad = $service->verifyRequest(
                Request::create('/api/v1/test', 'POST', ['otp_challenge_id' => $cid2, 'action_otp' => '000000']),
                $this->superAdmin, 'DEACTIVATE', 'USER', $target->id,
            );
            $this->assertNotNull($bad);
            $this->assertSame(422, $bad->getStatusCode());
        }
        $afterLock = $service->verifyRequest(
            Request::create('/api/v1/test', 'POST', ['otp_challenge_id' => $cid2, 'action_otp' => $otp2]),
            $this->superAdmin, 'DEACTIVATE', 'USER', $target->id,
        );
        $this->assertNotNull($afterLock);
        $this->assertSame(422, $afterLock->getStatusCode());

        // 3. Cache backend failure fails closed (throws rather than silently allowing sensitive action)
        $ch3 = $service->issueChallenge($this->superAdmin, 'DEACTIVATE', 'USER', $target->id);
        $cid3 = (string) ($ch3->getData(true)['data']['challenge_id'] ?? '');
        $otp3 = (string) ($ch3->getData(true)['data']['debug_otp'] ?? '');
        $originalStore = Cache::getFacadeRoot();
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('Cache unavailable'));
        try {
            $service->verifyRequest(
                Request::create('/api/v1/test', 'POST', ['otp_challenge_id' => $cid3, 'action_otp' => $otp3]),
                $this->superAdmin, 'DEACTIVATE', 'USER', $target->id,
            );
            $this->fail('Cache failure must fail closed and never authorize sensitive OTP verification.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cache unavailable', $e->getMessage());
        } finally {
            Cache::swap($originalStore);
        }
    }

    public function test_parallel_otp_verification_executes_sensitive_action_once(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_otp_race_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $cacheDir = $tmpDir.DIRECTORY_SEPARATOR.'cache';
        mkdir($cacheDir, 0700, true);
        $dbPath = $tmpDir.DIRECTORY_SEPARATOR.'otp_race.sqlite';
        touch($dbPath);
        $goFile = $tmpDir.DIRECTORY_SEPARATOR.'go';
        $backendDir = base_path();

        $seedScript = $tmpDir.DIRECTORY_SEPARATOR.'seed.php';
        $workerScript = $tmpDir.DIRECTORY_SEPARATOR.'worker.php';

        file_put_contents($seedScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1]; $dbPath = $argv[2]; $cacheDir = $argv[3];
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath, 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'FIREBASE_WEB_API_KEY' => '', 'FIREBASE_PROJECT_ID' => ''] as $k => $v) {
    putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $dbPath, 'cache.default' => 'file', 'cache.stores.file.path' => $cacheDir, 'cache.stores.file.lock_path' => $cacheDir, 'services.firebase.web_api_key' => '', 'services.firebase.project_id' => '']);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA journal_mode=WAL;');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$campus = App\Models\Campus::query()->create(['code' => 'ORAC', 'name' => 'OTP Race', 'short_name' => 'OR', 'sort_order' => 1]);
$admin = new App\Models\User(['name' => 'OTP Admin', 'email' => 'otp.admin@pcp.local', 'phone' => '+919829112233', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$admin->role = App\Enums\UserRole::ADMIN_HEAD; $admin->campus_id = $campus->id; $admin->is_super_admin = true; $admin->is_active = true; $admin->permissions = ['user_access_management']; $admin->save();
$target = new App\Models\User(['name' => 'OTP Victim', 'email' => 'otp.victim@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$target->role = App\Enums\UserRole::SCHEDULER; $target->campus_id = $campus->id; $target->is_active = true; $target->save();
$ch = app(App\Services\AdminActionOtpService::class)->issueChallenge($admin, 'DEACTIVATE', 'USER', $target->id)->getData(true)['data'];
echo json_encode(['admin_id' => $admin->id, 'target_id' => $target->id, 'challenge_id' => $ch['challenge_id'], 'otp' => $ch['debug_otp']]);
PHP);

        file_put_contents($workerScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1]; $dbPath = $argv[2]; $cacheDir = $argv[3];
$adminId = (int) $argv[4]; $targetId = (int) $argv[5]; $cid = $argv[6]; $otp = $argv[7];
$readyFile = $argv[8]; $goFile = $argv[9];
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath, 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'FIREBASE_WEB_API_KEY' => '', 'FIREBASE_PROJECT_ID' => ''] as $k => $v) {
    putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $dbPath, 'cache.default' => 'file', 'cache.stores.file.path' => $cacheDir, 'cache.stores.file.lock_path' => $cacheDir, 'services.firebase.web_api_key' => '', 'services.firebase.project_id' => '']);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
$admin = App\Models\User::query()->findOrFail($adminId);
$req = Illuminate\Http\Request::create('/api/v1/test', 'POST', ['otp_challenge_id' => $cid, 'action_otp' => $otp]);
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile) && microtime(true) < $deadline) { usleep(2000); }
$err = app(App\Services\AdminActionOtpService::class)->verifyRequest($req, $admin, 'DEACTIVATE', 'USER', $targetId);
echo json_encode(['status' => $err === null ? 200 : $err->getStatusCode()]);
PHP);

        try {
            $sp = proc_open([PHP_BINARY, $seedScript, $backendDir, $dbPath, $cacheDir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sPipes);
            $this->assertIsResource($sp);
            $sOut = (string) stream_get_contents($sPipes[1]);
            $sErr = (string) stream_get_contents($sPipes[2]);
            fclose($sPipes[1]); fclose($sPipes[2]);
            $this->assertSame(0, proc_close($sp), "Seed failed: {$sErr} {$sOut}");
            $seed = json_decode($sOut, true, 512, JSON_THROW_ON_ERROR);

            $r1File = $tmpDir.DIRECTORY_SEPARATOR.'r1';
            $r2File = $tmpDir.DIRECTORY_SEPARATOR.'r2';
            $p1 = proc_open([PHP_BINARY, $workerScript, $backendDir, $dbPath, $cacheDir, (string) $seed['admin_id'], (string) $seed['target_id'], $seed['challenge_id'], $seed['otp'], $r1File, $goFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
            $p2 = proc_open([PHP_BINARY, $workerScript, $backendDir, $dbPath, $cacheDir, (string) $seed['admin_id'], (string) $seed['target_id'], $seed['challenge_id'], $seed['otp'], $r2File, $goFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
            $this->assertIsResource($p1); $this->assertIsResource($p2);

            $deadline = microtime(true) + 10.0;
            while ((! file_exists($r1File) || ! file_exists($r2File)) && microtime(true) < $deadline) { usleep(5000); }
            file_put_contents($goFile, 'go');

            $o1 = (string) stream_get_contents($pipes1[1]); $e1 = (string) stream_get_contents($pipes1[2]);
            $o2 = (string) stream_get_contents($pipes2[1]); $e2 = (string) stream_get_contents($pipes2[2]);
            fclose($pipes1[1]); fclose($pipes1[2]); fclose($pipes2[1]); fclose($pipes2[2]);
            $this->assertSame(0, proc_close($p1), "Worker 1 failed: {$e1} {$o1}");
            $this->assertSame(0, proc_close($p2), "Worker 2 failed: {$e2} {$o2}");

            $statuses = [(int) json_decode($o1, true, 512, JSON_THROW_ON_ERROR)['status'], (int) json_decode($o2, true, 512, JSON_THROW_ON_ERROR)['status']];
            sort($statuses);
            $this->assertSame([200, 422], $statuses, "Expected single OTP winner [200, 422], got {$o1} | {$o2}");
        } finally {
            if (is_dir($tmpDir)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );
                foreach ($it as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($tmpDir);
            }
        }
    }

    public function test_mailbox_membership_and_attachment_isolation_and_cross_building_scope(): void
    {
        // Member of Mailbox A cannot read Mailbox B thread, mutate it, or download Mailbox B attachment
        Sanctum::actingAs($this->mailboxMemberA);
        $this->getJson("/api/v1/mail/threads/{$this->threadB->id}")->assertForbidden();
        $this->patchJson("/api/v1/mail/threads/{$this->threadB->id}", ['status' => 'CLOSED'])->assertForbidden();
        $this->postJson("/api/v1/mail/threads/{$this->threadB->id}/reply", ['body_text' => 'Unauthorized reply'])->assertForbidden();
        $this->postJson("/api/v1/mail/threads/{$this->threadB->id}/convert-ticket")->assertForbidden();
        $this->getJson("/api/v1/mail/attachments/{$this->attachmentB->id}/download")->assertForbidden();
        $this->getJson("/api/v1/mail/live/{$this->mailboxB->id}/folders")->assertForbidden();
        $this->getJson("/api/v1/mail/live/{$this->mailboxB->id}/attachment?folder=INBOX&uid=1&index=0")->assertForbidden();

        // Non-member outsider is also denied
        Sanctum::actingAs($this->outsider);
        $this->getJson("/api/v1/mail/attachments/{$this->attachmentB->id}/download")->assertForbidden();

        // Building Incharge A cannot mutate cross-campus Building B
        Sanctum::actingAs($this->buildingInchargeA);
        $this->putJson("/api/v1/ocs/buildings/{$this->buildingB->id}", ['name' => 'Tampered'])->assertForbidden();

        // Wing A admin cannot mutate cross-campus Building B or list Wing B outsider user, and pagination is ON by default
        Sanctum::actingAs($this->wingAdminA);
        $this->putJson("/api/v1/ocs/buildings/{$this->buildingB->id}", ['name' => 'Tampered'])->assertForbidden();
        $usersRes = $this->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonPath('data.meta.paginated', true)
            ->assertJsonPath('data.meta.per_page', 50);
        $emails = array_column($usersRes->json('data.users') ?? [], 'email');
        $this->assertNotContains('outsider.sprint@pcp.local', $emails);
    }

    public function test_report_csv_export_sets_bounded_row_limit_headers(): void
    {
        config(['services.exports.max_csv_rows' => 100]);
        Sanctum::actingAs($this->superAdmin);

        $res = $this->get('/api/v1/reports/export-csv?report_type=daily&date_from=2026-12-20&date_to=2026-12-20')
            ->assertOk();
        $this->assertSame('100', $res->headers->get('X-Export-Row-Limit'));
        $this->assertSame('false', $res->headers->get('X-Export-Truncated'));
    }

    public function test_end_to_end_parallel_http_otp_deactivate_executes_once(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_otp_e2e_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $cacheDir = $tmpDir.DIRECTORY_SEPARATOR.'cache';
        mkdir($cacheDir, 0700, true);
        $dbPath = $tmpDir.DIRECTORY_SEPARATOR.'otp_e2e.sqlite';
        touch($dbPath);
        $goFile = $tmpDir.DIRECTORY_SEPARATOR.'go';
        $backendDir = base_path();

        $seedScript = $tmpDir.DIRECTORY_SEPARATOR.'seed.php';
        $workerScript = $tmpDir.DIRECTORY_SEPARATOR.'worker.php';

        file_put_contents($seedScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1]; $dbPath = $argv[2]; $cacheDir = $argv[3];
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath, 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'FIREBASE_WEB_API_KEY' => '', 'FIREBASE_PROJECT_ID' => ''] as $k => $v) {
    putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $dbPath, 'cache.default' => 'file', 'cache.stores.file.path' => $cacheDir, 'cache.stores.file.lock_path' => $cacheDir, 'services.firebase.web_api_key' => '', 'services.firebase.project_id' => '']);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA journal_mode=WAL;');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$campus = App\Models\Campus::query()->create(['code' => 'E2EA', 'name' => 'OTP E2E', 'short_name' => 'E2', 'sort_order' => 1]);
$admin = new App\Models\User(['name' => 'E2E Admin', 'email' => 'e2e.admin@pcp.local', 'phone' => '+919829223344', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@2026!')]);
$admin->role = App\Enums\UserRole::ADMIN_HEAD; $admin->campus_id = $campus->id; $admin->is_super_admin = true; $admin->is_active = true; $admin->permissions = ['user_access_management']; $admin->save();
$token = $admin->createToken('e2e-otp')->plainTextToken;
$target = new App\Models\User(['name' => 'E2E Target', 'email' => 'e2e.target@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@2026!')]);
$target->role = App\Enums\UserRole::SCHEDULER; $target->campus_id = $campus->id; $target->is_active = true; $target->save();
$ch = app(App\Services\AdminActionOtpService::class)->issueChallenge($admin, 'DEACTIVATE', 'USER', $target->id)->getData(true)['data'];
echo json_encode(['token' => $token, 'target_id' => $target->id, 'challenge_id' => $ch['challenge_id'], 'otp' => $ch['debug_otp']]);
PHP);

        file_put_contents($workerScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1]; $dbPath = $argv[2]; $cacheDir = $argv[3];
$token = $argv[4]; $targetId = (int) $argv[5]; $cid = $argv[6]; $otp = $argv[7];
$readyFile = $argv[8]; $goFile = $argv[9];
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath, 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'FIREBASE_WEB_API_KEY' => '', 'FIREBASE_PROJECT_ID' => ''] as $k => $v) {
    putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $dbPath, 'cache.default' => 'file', 'cache.stores.file.path' => $cacheDir, 'cache.stores.file.lock_path' => $cacheDir, 'services.firebase.web_api_key' => '', 'services.firebase.project_id' => '']);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile) && microtime(true) < $deadline) { usleep(2000); }
$req = Illuminate\Http\Request::create(
    "/api/v1/admin/users/{$targetId}/toggle-active",
    'POST',
    ['is_active' => false, 'otp_challenge_id' => $cid, 'action_otp' => $otp],
    [], [],
    ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}"],
);
$res = $httpKernel->handle($req);
$httpKernel->terminate($req, $res);
echo json_encode(['status' => $res->getStatusCode()]);
PHP);

        try {
            $sp = proc_open([PHP_BINARY, $seedScript, $backendDir, $dbPath, $cacheDir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sPipes);
            $this->assertIsResource($sp);
            $sOut = (string) stream_get_contents($sPipes[1]); $sErr = (string) stream_get_contents($sPipes[2]);
            fclose($sPipes[1]); fclose($sPipes[2]);
            $this->assertSame(0, proc_close($sp), "Seed failed: {$sErr} {$sOut}");
            $seed = json_decode($sOut, true, 512, JSON_THROW_ON_ERROR);

            $r1 = $tmpDir.DIRECTORY_SEPARATOR.'r1';
            $r2 = $tmpDir.DIRECTORY_SEPARATOR.'r2';
            $p1 = proc_open([PHP_BINARY, $workerScript, $backendDir, $dbPath, $cacheDir, $seed['token'], (string) $seed['target_id'], $seed['challenge_id'], $seed['otp'], $r1, $goFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
            $p2 = proc_open([PHP_BINARY, $workerScript, $backendDir, $dbPath, $cacheDir, $seed['token'], (string) $seed['target_id'], $seed['challenge_id'], $seed['otp'], $r2, $goFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
            $this->assertIsResource($p1); $this->assertIsResource($p2);

            $deadline = microtime(true) + 10.0;
            while ((! file_exists($r1) || ! file_exists($r2)) && microtime(true) < $deadline) { usleep(5000); }
            file_put_contents($goFile, 'go');

            $o1 = (string) stream_get_contents($pipes1[1]); $e1 = (string) stream_get_contents($pipes1[2]);
            $o2 = (string) stream_get_contents($pipes2[1]); $e2 = (string) stream_get_contents($pipes2[2]);
            fclose($pipes1[1]); fclose($pipes1[2]); fclose($pipes2[1]); fclose($pipes2[2]);
            $this->assertSame(0, proc_close($p1), "Worker 1 failed: {$e1} {$o1}");
            $this->assertSame(0, proc_close($p2), "Worker 2 failed: {$e2} {$o2}");

            $statuses = [(int) json_decode($o1, true, 512, JSON_THROW_ON_ERROR)['status'], (int) json_decode($o2, true, 512, JSON_THROW_ON_ERROR)['status']];
            sort($statuses);
            $this->assertSame([200, 422], $statuses, "Expected single HTTP OTP winner [200, 422], got {$o1} | {$o2}");

            $pdo = new \PDO("sqlite:{$dbPath}");
            $isActive = (int) $pdo->query("SELECT is_active FROM users WHERE id = {$seed['target_id']}")->fetchColumn();
            $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_trails WHERE entity_type = 'user' AND entity_id = {$seed['target_id']} AND action = 'ADMIN_USER_DEACTIVATED'")->fetchColumn();
            $this->assertSame(0, $isActive);
            $this->assertSame(1, $auditCount);
        } finally {
            if (is_dir($tmpDir)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );
                foreach ($it as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($tmpDir);
            }
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeUser(string $email, UserRole $role, int $campusId, bool $isSuper, array $permissions): User
    {
        $user = new User([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('StrongPass@123'),
        ]);
        $user->role = $role;
        $user->campus_id = $campusId;
        $user->is_super_admin = $isSuper;
        $user->is_active = true;
        $user->permissions = $permissions;
        $user->save();

        return $user;
    }
}
