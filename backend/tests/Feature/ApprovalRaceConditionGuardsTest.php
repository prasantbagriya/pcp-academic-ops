<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\NotificationLog;
use App\Models\PenaltyRule;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ApprovalRaceConditionGuardsTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private User $superAdmin;

    private User $wingAdminA;

    private Faculty $facultyA;

    private Faculty $facultyB;

    private PenaltyRule $rule;

    protected function setUp(): void
    {
        parent::setUp();

        PenaltyRule::ensureDefaults();
        $this->rule = PenaltyRule::query()->where('code', 'PAPER_CORRECTION')->firstOrFail();

        $this->campusA = Campus::query()->create([
            'code' => 'WINGA',
            'name' => 'Wing A Campus',
            'short_name' => 'WA',
            'sort_order' => 1,
        ]);
        $this->campusB = Campus::query()->create([
            'code' => 'WINGB',
            'name' => 'Wing B Campus',
            'short_name' => 'WB',
            'sort_order' => 2,
        ]);

        $this->superAdmin = new User([
            'name' => 'Super Admin',
            'email' => 'super.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->campus_id = $this->campusA->id;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->is_active = true;
        $this->superAdmin->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts', 'user_access_management'];
        $this->superAdmin->save();

        $this->wingAdminA = new User([
            'name' => 'Wing Admin A',
            'email' => 'winga.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->wingAdminA->role = UserRole::ACADEMIC_HEAD;
        $this->wingAdminA->campus_id = $this->campusA->id;
        $this->wingAdminA->is_super_admin = false;
        $this->wingAdminA->is_active = true;
        $this->wingAdminA->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts'];
        $this->wingAdminA->save();

        $teacherUserA = new User([
            'name' => 'Teacher A',
            'email' => 'teacher.a.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $teacherUserA->role = UserRole::TEACHER;
        $teacherUserA->campus_id = $this->campusA->id;
        $teacherUserA->is_active = true;
        $teacherUserA->save();

        $this->facultyA = Faculty::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_code' => 'RFA1',
            'name' => 'Faculty Race A',
            'subject' => 'Physics',
            'home_campus_id' => $this->campusA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $this->facultyB = Faculty::query()->create([
            'faculty_code' => 'RFB1',
            'name' => 'Faculty Race B',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campusB->id,
            'min_daily_duty_minutes' => 480,
        ]);
    }

    public function test_approve_dsp_is_idempotent_without_duplicate_notification_and_rejects_archived(): void
    {
        $pendingPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A1',
            'subject' => 'Physics',
            'title' => 'Pending DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 4,
            'total_planned_days' => 4,
            'status' => 'PENDING_APPROVAL',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
            'submitted_by_faculty_id' => $this->facultyA->id,
        ]);

        $archivedPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A2',
            'subject' => 'Physics',
            'title' => 'Archived DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 4,
            'total_planned_days' => 4,
            'status' => 'ARCHIVED',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
            'submitted_by_faculty_id' => $this->facultyA->id,
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->putJson("/api/v1/governance/dsp/{$pendingPlan->id}/approve", [
            'approval_note' => 'First approval',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $notifCountAfterFirst = NotificationLog::query()
            ->where('event_type', 'DSP_PLAN_APPROVED')
            ->where('faculty_id', $this->facultyA->id)
            ->count();
        $this->assertSame(1, $notifCountAfterFirst);

        // Second approval attempt is idempotent and does NOT emit a duplicate notification
        $this->putJson("/api/v1/governance/dsp/{$pendingPlan->id}/approve", [
            'approval_note' => 'Duplicate retry',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $this->assertSame(
            1,
            NotificationLog::query()
                ->where('event_type', 'DSP_PLAN_APPROVED')
                ->where('faculty_id', $this->facultyA->id)
                ->count(),
        );
        $this->assertSame('First approval', $pendingPlan->fresh()->approval_note);

        // Archived DSP plans cannot be re-activated via approve endpoint
        $this->putJson("/api/v1/governance/dsp/{$archivedPlan->id}/approve")
            ->assertStatus(422);
        $this->assertSame('ARCHIVED', $archivedPlan->fresh()->status);

        // Non-pending draft plans are also rejected with 422
        $draftPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A3',
            'subject' => 'Physics',
            'title' => 'Draft DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 2,
            'total_planned_days' => 2,
            'status' => 'DRAFT',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $this->putJson("/api/v1/governance/dsp/{$draftPlan->id}/approve")
            ->assertStatus(422);
        $this->assertSame('DRAFT', $draftPlan->fresh()->status);
    }

    public function test_penalty_approve_and_reject_cannot_double_transition_or_cross_reverse(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Case 1: Double approve + reject after approve
        $entryOne = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL');

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/approve", [
            'note' => 'Verified',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/approve", [
            'note' => 'Duplicate retry',
        ])->assertStatus(422);

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/reject", [
            'reason' => 'Attempted reversal after approval',
        ])->assertStatus(422);

        $this->assertSame('ACTIVE', $entryOne->fresh()->status);
        $this->assertSame(
            1,
            AuditTrail::query()
                ->where('entity_type', 'FacultyPenaltyEntry')
                ->where('entity_id', $entryOne->id)
                ->where('action', 'APPROVE_PENALTY_FAULT')
                ->count(),
        );
        $this->assertSame(
            1,
            NotificationLog::query()
                ->where('event_type', 'PENALTY_POINT_ADDED')
                ->where('faculty_id', $this->facultyA->id)
                ->count(),
        );

        // Case 2: Reject atomically updates linked notice, then approve is blocked
        $notice = TeacherNotice::query()->create([
            'faculty_id' => $this->facultyA->id,
            'campus_id' => $this->campusA->id,
            'issued_by_user_id' => $this->superAdmin->id,
            'notice_date' => '2026-12-20',
            'week_start_date' => '2026-12-14',
            'reference_no' => 'PCP/RACE/001',
            'category' => 'LATE_ENTRY',
            'severity' => 'WARNING',
            'title' => 'Race Test Notice',
            'message' => 'Linked notice for reject/approve guard.',
            'reply_status' => 'NONE',
        ]);
        $entryTwo = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL', $notice->id);

        $this->postJson("/api/v1/governance/penalties/{$entryTwo->id}/reject", [
            'reason' => 'Dismissed after verification',
        ])->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);

        $this->postJson("/api/v1/governance/penalties/{$entryTwo->id}/approve")
            ->assertStatus(422);

        $this->assertSame('REJECTED', $entryTwo->fresh()->status);
        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);
    }

    public function test_waive_penalty_enforces_active_state_single_transition_and_wing_scope(): void
    {
        $pendingEntry = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL');
        $activeEntryA = $this->createPenaltyEntry($this->facultyA, 'ACTIVE');
        $activeEntryB = $this->createPenaltyEntry($this->facultyB, 'ACTIVE');

        // Wing A admin cannot waive Wing B entry
        Sanctum::actingAs($this->wingAdminA);
        $this->postJson("/api/v1/governance/penalties/{$activeEntryB->id}/waive", [
            'reason' => 'Cross-wing attempt',
        ])->assertForbidden();
        $this->assertSame('ACTIVE', $activeEntryB->fresh()->status);

        Sanctum::actingAs($this->superAdmin);

        // Cannot waive PENDING_APPROVAL entry
        $this->postJson("/api/v1/governance/penalties/{$pendingEntry->id}/waive", [
            'reason' => 'Not yet active',
        ])->assertStatus(422);
        $this->assertSame('PENDING_APPROVAL', $pendingEntry->fresh()->status);

        // First waive succeeds; second waive fails cleanly
        $this->postJson("/api/v1/governance/penalties/{$activeEntryA->id}/waive", [
            'reason' => 'Approved waiver',
        ])->assertOk()->assertJsonPath('data.status', 'WAIVED');

        $this->postJson("/api/v1/governance/penalties/{$activeEntryA->id}/waive", [
            'reason' => 'Duplicate waiver retry',
        ])->assertStatus(422);

        $this->assertSame('WAIVED', $activeEntryA->fresh()->status);
        $this->assertSame(
            1,
            AuditTrail::query()
                ->where('entity_type', 'FacultyPenaltyEntry')
                ->where('entity_id', $activeEntryA->id)
                ->where('action', 'WAIVE_PENALTY_FAULT')
                ->count(),
        );
    }

    public function test_parallel_http_penalty_approve_creates_single_approval_audit_and_notification(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_race_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $cacheDir = $tmpDir.DIRECTORY_SEPARATOR.'cache';
        mkdir($cacheDir, 0700, true);
        $dbPath = $tmpDir.DIRECTORY_SEPARATOR.'race.sqlite';
        touch($dbPath);
        $barrierGo = $tmpDir.DIRECTORY_SEPARATOR.'go';
        $backendDir = base_path();

        $workerScript = $tmpDir.DIRECTORY_SEPARATOR.'worker.php';
        $seedScript = $tmpDir.DIRECTORY_SEPARATOR.'seed.php';

        file_put_contents($seedScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1];
$dbPath = $argv[2];
$cacheDir = $argv[3];
foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $dbPath,
    'CACHE_STORE' => 'file',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $dbPath,
    'cache.default' => 'file',
    'cache.stores.file.path' => $cacheDir,
    'cache.stores.file.lock_path' => $cacheDir,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA journal_mode=WAL;');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
App\Models\PenaltyRule::ensureDefaults();
$rule = App\Models\PenaltyRule::query()->where('code', 'PAPER_CORRECTION')->firstOrFail();
$campus = App\Models\Campus::query()->create(['code' => 'PARC', 'name' => 'Parallel Wing', 'short_name' => 'PW', 'sort_order' => 1]);
$admin = new App\Models\User(['name' => 'Race Admin', 'email' => 'race.admin@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$admin->role = App\Enums\UserRole::ADMIN_HEAD;
$admin->campus_id = $campus->id;
$admin->is_super_admin = true;
$admin->is_active = true;
$admin->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts', 'user_access_management'];
$admin->save();
$token = $admin->createToken('race-worker')->plainTextToken;
$teacher = new App\Models\User(['name' => 'Race Teacher', 'email' => 'race.teacher@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$teacher->role = App\Enums\UserRole::TEACHER;
$teacher->campus_id = $campus->id;
$teacher->is_active = true;
$teacher->save();
$faculty = App\Models\Faculty::query()->create(['user_id' => $teacher->id, 'faculty_code' => 'PR1', 'name' => 'Parallel Faculty', 'subject' => 'Physics', 'home_campus_id' => $campus->id, 'min_daily_duty_minutes' => 480]);
$entry = App\Models\FacultyPenaltyEntry::query()->create([
    'faculty_id' => $faculty->id, 'campus_id' => $campus->id, 'penalty_rule_id' => $rule->id,
    'entry_date' => '2026-12-20', 'billing_month' => '2026-12', 'rule_code' => $rule->code,
    'rule_name' => $rule->name, 'points' => 2, 'quantity' => 1, 'total_points' => 2,
    'source' => 'MANUAL', 'status' => 'PENDING_APPROVAL', 'reason' => 'Parallel race test',
    'recorded_by_user_id' => $admin->id,
]);
echo json_encode(['token' => $token, 'entry_id' => $entry->id, 'faculty_id' => $faculty->id]);
PHP);

        file_put_contents($workerScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1];
$dbPath = $argv[2];
$token = $argv[3];
$entryId = (int) $argv[4];
$readyFile = $argv[5];
$goFile = $argv[6];
$cacheDir = $argv[7];
foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $dbPath,
    'CACHE_STORE' => 'file',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $dbPath,
    'cache.default' => 'file',
    'cache.stores.file.path' => $cacheDir,
    'cache.stores.file.lock_path' => $cacheDir,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile) && microtime(true) < $deadline) {
    usleep(2000);
}
$request = Illuminate\Http\Request::create(
    "/api/v1/governance/penalties/{$entryId}/approve",
    'POST',
    ['note' => 'Concurrent approval'],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => "Bearer {$token}",
    ],
);
$response = $httpKernel->handle($request);
$httpKernel->terminate($request, $response);
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()]);
PHP);

        try {
            $seedProc = proc_open(
                [PHP_BINARY, $seedScript, $backendDir, $dbPath, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $seedPipes,
            );
            $this->assertIsResource($seedProc);
            $seedOut = (string) stream_get_contents($seedPipes[1]);
            $seedErr = (string) stream_get_contents($seedPipes[2]);
            fclose($seedPipes[1]);
            fclose($seedPipes[2]);
            $seedExit = proc_close($seedProc);
            $this->assertSame(0, $seedExit, "Seed subprocess failed: {$seedErr} {$seedOut}");

            /** @var array{token: string, entry_id: int, faculty_id: int} $seed */
            $seed = json_decode($seedOut, true, 512, JSON_THROW_ON_ERROR);

            $ready1 = $tmpDir.DIRECTORY_SEPARATOR.'ready1';
            $ready2 = $tmpDir.DIRECTORY_SEPARATOR.'ready2';

            $p1 = proc_open(
                [PHP_BINARY, $workerScript, $backendDir, $dbPath, $seed['token'], (string) $seed['entry_id'], $ready1, $barrierGo, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes1,
            );
            $p2 = proc_open(
                [PHP_BINARY, $workerScript, $backendDir, $dbPath, $seed['token'], (string) $seed['entry_id'], $ready2, $barrierGo, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes2,
            );
            $this->assertIsResource($p1);
            $this->assertIsResource($p2);

            $deadline = microtime(true) + 10.0;
            while ((! file_exists($ready1) || ! file_exists($ready2)) && microtime(true) < $deadline) {
                usleep(5000);
            }
            $this->assertTrue(file_exists($ready1) && file_exists($ready2), 'Both parallel workers must reach the start barrier.');

            // Release both HTTP requests simultaneously
            file_put_contents($barrierGo, 'go');

            $out1 = (string) stream_get_contents($pipes1[1]);
            $err1 = (string) stream_get_contents($pipes1[2]);
            $out2 = (string) stream_get_contents($pipes2[1]);
            $err2 = (string) stream_get_contents($pipes2[2]);
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $exit1 = proc_close($p1);
            $exit2 = proc_close($p2);

            $this->assertSame(0, $exit1, "Worker 1 failed: {$err1} {$out1}");
            $this->assertSame(0, $exit2, "Worker 2 failed: {$err2} {$out2}");

            $r1 = json_decode($out1, true, 512, JSON_THROW_ON_ERROR);
            $r2 = json_decode($out2, true, 512, JSON_THROW_ON_ERROR);
            $statuses = [(int) $r1['status'], (int) $r2['status']];
            sort($statuses);

            $this->assertSame([200, 422], $statuses, "Expected [200, 422], got: {$out1} | {$out2}");

            $pdo = new \PDO("sqlite:{$dbPath}");
            $status = (string) $pdo->query("SELECT status FROM faculty_penalty_entries WHERE id = {$seed['entry_id']}")->fetchColumn();
            $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_trails WHERE entity_type = 'FacultyPenaltyEntry' AND entity_id = {$seed['entry_id']} AND action = 'APPROVE_PENALTY_FAULT'")->fetchColumn();
            $notifCount = (int) $pdo->query("SELECT COUNT(*) FROM notification_logs WHERE event_type = 'PENALTY_POINT_ADDED' AND faculty_id = {$seed['faculty_id']}")->fetchColumn();

            $this->assertSame('ACTIVE', $status);
            $this->assertSame(1, $auditCount);
            $this->assertSame(1, $notifCount);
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

    public function test_parallel_http_dsp_approve_and_ocs_slot_create_are_race_safe(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_race2_'.bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $cacheDir = $tmpDir.DIRECTORY_SEPARATOR.'cache';
        mkdir($cacheDir, 0700, true);
        $dbPath = $tmpDir.DIRECTORY_SEPARATOR.'race2.sqlite';
        touch($dbPath);
        $backendDir = base_path();

        $seedScript = $tmpDir.DIRECTORY_SEPARATOR.'seed.php';
        $workerScript = $tmpDir.DIRECTORY_SEPARATOR.'worker.php';

        file_put_contents($seedScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1];
$dbPath = $argv[2];
$cacheDir = $argv[3];
foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $dbPath,
    'CACHE_STORE' => 'file',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $dbPath,
    'cache.default' => 'file',
    'cache.stores.file.path' => $cacheDir,
    'cache.stores.file.lock_path' => $cacheDir,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA journal_mode=WAL;');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
App\Models\TaskTypeOption::ensureDefaults();
$campus = App\Models\Campus::query()->create(['code' => 'PAR2', 'name' => 'Parallel Wing 2', 'short_name' => 'P2', 'sort_order' => 1]);
$building = App\Models\Building::query()->create(['campus_id' => $campus->id, 'code' => 'PB1', 'name' => 'Main Block', 'total_floors' => 2, 'is_active' => true]);
$room = App\Models\Room::query()->create(['campus_id' => $campus->id, 'building_id' => $building->id, 'room_no' => '101', 'floor_number' => 1, 'floor_label' => '1st Floor', 'room_type' => 'CLASSROOM', 'capacity' => 60, 'is_active' => true]);
$admin = new App\Models\User(['name' => 'Race Admin 2', 'email' => 'race2.admin@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$admin->role = App\Enums\UserRole::ADMIN_HEAD;
$admin->campus_id = $campus->id;
$admin->is_super_admin = true;
$admin->is_active = true;
$admin->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts', 'user_access_management'];
$admin->save();
$token = $admin->createToken('race2-worker')->plainTextToken;
$teacher = new App\Models\User(['name' => 'Race Teacher 2', 'email' => 'race2.teacher@pcp.local', 'password' => Illuminate\Support\Facades\Hash::make('StrongPass@123')]);
$teacher->role = App\Enums\UserRole::TEACHER;
$teacher->campus_id = $campus->id;
$teacher->is_active = true;
$teacher->save();
$faculty = App\Models\Faculty::query()->create(['user_id' => $teacher->id, 'faculty_code' => 'PR2', 'name' => 'Parallel Faculty 2', 'subject' => 'Physics', 'home_campus_id' => $campus->id, 'min_daily_duty_minutes' => 480]);
$plan = App\Models\DspPlan::query()->create([
    'campus_id' => $campus->id, 'batch_display' => 'RACE-B1', 'subject' => 'Physics',
    'title' => 'Parallel Pending DSP', 'start_date' => '2026-12-22', 'total_lectures' => 4,
    'total_planned_days' => 4, 'status' => 'PENDING_APPROVAL', 'is_master_plan' => false,
    'uploaded_by_user_id' => $admin->id, 'submitted_by_faculty_id' => $faculty->id,
]);
echo json_encode([
    'token' => $token,
    'plan_id' => $plan->id,
    'faculty_id' => $faculty->id,
    'campus_id' => $campus->id,
    'building_id' => $building->id,
    'room_id' => $room->id,
]);
PHP);

        file_put_contents($workerScript, <<<'PHP'
<?php
declare(strict_types=1);
$backendDir = $argv[1];
$dbPath = $argv[2];
$token = $argv[3];
$method = $argv[4];
$uri = $argv[5];
$payload = json_decode($argv[6], true, 512, JSON_THROW_ON_ERROR);
$readyFile = $argv[7];
$goFile = $argv[8];
$cacheDir = $argv[9];
foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $dbPath,
    'CACHE_STORE' => 'file',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
require $backendDir . '/vendor/autoload.php';
$app = require $backendDir . '/bootstrap/app.php';
$httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $dbPath,
    'cache.default' => 'file',
    'cache.stores.file.path' => $cacheDir,
    'cache.stores.file.lock_path' => $cacheDir,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=5000;');
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile) && microtime(true) < $deadline) {
    usleep(2000);
}
$request = Illuminate\Http\Request::create(
    $uri,
    $method,
    $payload,
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => "Bearer {$token}",
    ],
);
$response = $httpKernel->handle($request);
$httpKernel->terminate($request, $response);
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()]);
PHP);

        $runPair = function (string $label, string $method, string $uri, array $payloadA, array $payloadB) use ($workerScript, $backendDir, $dbPath, $cacheDir, $tmpDir): array {
            $ready1 = $tmpDir.DIRECTORY_SEPARATOR."{$label}_r1";
            $ready2 = $tmpDir.DIRECTORY_SEPARATOR."{$label}_r2";
            $goFile = $tmpDir.DIRECTORY_SEPARATOR."{$label}_go";

            $p1 = proc_open(
                [PHP_BINARY, $workerScript, $backendDir, $dbPath, $payloadA['_token'], $method, $uri, json_encode($payloadA['body']), $ready1, $goFile, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes1,
            );
            $p2 = proc_open(
                [PHP_BINARY, $workerScript, $backendDir, $dbPath, $payloadB['_token'], $method, $uri, json_encode($payloadB['body']), $ready2, $goFile, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes2,
            );
            $this->assertIsResource($p1);
            $this->assertIsResource($p2);

            $deadline = microtime(true) + 10.0;
            while ((! file_exists($ready1) || ! file_exists($ready2)) && microtime(true) < $deadline) {
                usleep(5000);
            }
            $this->assertTrue(file_exists($ready1) && file_exists($ready2), "Both {$label} workers must reach barrier.");
            file_put_contents($goFile, 'go');

            $out1 = (string) stream_get_contents($pipes1[1]);
            $err1 = (string) stream_get_contents($pipes1[2]);
            $out2 = (string) stream_get_contents($pipes2[1]);
            $err2 = (string) stream_get_contents($pipes2[2]);
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $this->assertSame(0, proc_close($p1), "{$label} worker 1 failed: {$err1} {$out1}");
            $this->assertSame(0, proc_close($p2), "{$label} worker 2 failed: {$err2} {$out2}");

            return [
                json_decode($out1, true, 512, JSON_THROW_ON_ERROR),
                json_decode($out2, true, 512, JSON_THROW_ON_ERROR),
            ];
        };

        try {
            $seedProc = proc_open(
                [PHP_BINARY, $seedScript, $backendDir, $dbPath, $cacheDir],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $seedPipes,
            );
            $this->assertIsResource($seedProc);
            $seedOut = (string) stream_get_contents($seedPipes[1]);
            $seedErr = (string) stream_get_contents($seedPipes[2]);
            fclose($seedPipes[1]);
            fclose($seedPipes[2]);
            $this->assertSame(0, proc_close($seedProc), "Seed2 failed: {$seedErr} {$seedOut}");

            /** @var array{token: string, plan_id: int, faculty_id: int, campus_id: int, building_id: int, room_id: int} $seed */
            $seed = json_decode($seedOut, true, 512, JSON_THROW_ON_ERROR);

            // 1) Parallel DSP approval: idempotent [200, 200], single notification, first winning note retained
            [$d1, $d2] = $runPair(
                'dsp',
                'PUT',
                "/api/v1/governance/dsp/{$seed['plan_id']}/approve",
                ['_token' => $seed['token'], 'body' => ['approval_note' => 'Winner Note A']],
                ['_token' => $seed['token'], 'body' => ['approval_note' => 'Winner Note B']],
            );
            $this->assertSame([200, 200], [(int) $d1['status'], (int) $d2['status']], "Unexpected DSP statuses: {$d1['body']} | {$d2['body']}");

            $pdo = new \PDO("sqlite:{$dbPath}");
            $dspStatus = (string) $pdo->query("SELECT status FROM dsp_plans WHERE id = {$seed['plan_id']}")->fetchColumn();
            $dspNote = (string) $pdo->query("SELECT approval_note FROM dsp_plans WHERE id = {$seed['plan_id']}")->fetchColumn();
            $dspNotifCount = (int) $pdo->query("SELECT COUNT(*) FROM notification_logs WHERE event_type = 'DSP_PLAN_APPROVED' AND faculty_id = {$seed['faculty_id']}")->fetchColumn();
            $this->assertSame('ACTIVE', $dspStatus);
            $this->assertContains($dspNote, ['Winner Note A', 'Winner Note B']);
            $this->assertSame(1, $dspNotifCount);

            // 2) Parallel OCS slot creation with identical faculty/room/time: strictly [201, 409] and 1 row
            $slotPayload = [
                'schedule_date' => '2026-12-23',
                'campus_id' => $seed['campus_id'],
                'building_id' => $seed['building_id'],
                'room_id' => $seed['room_id'],
                'faculty_id' => $seed['faculty_id'],
                'batch_display' => 'RACE-OCS-1',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '09:00',
                'end_time' => '10:00',
            ];
            [$s1, $s2] = $runPair(
                'ocs',
                'POST',
                '/api/v1/ocs/slots',
                ['_token' => $seed['token'], 'body' => $slotPayload],
                ['_token' => $seed['token'], 'body' => $slotPayload],
            );
            $slotStatuses = [(int) $s1['status'], (int) $s2['status']];
            sort($slotStatuses);
            $this->assertSame([201, 409], $slotStatuses, "Expected [201, 409] for concurrent OCS clash, got: {$s1['body']} | {$s2['body']}");

            $slotCount = (int) $pdo->query("SELECT COUNT(*) FROM ocs_slots WHERE schedule_date LIKE '2026-12-23%' AND faculty_id = {$seed['faculty_id']}")->fetchColumn();
            $this->assertSame(1, $slotCount);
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

    private function createPenaltyEntry(
        Faculty $faculty,
        string $status,
        ?int $teacherNoticeId = null,
    ): FacultyPenaltyEntry {
        return FacultyPenaltyEntry::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $faculty->home_campus_id,
            'penalty_rule_id' => $this->rule->id,
            'teacher_notice_id' => $teacherNoticeId,
            'entry_date' => '2026-12-20',
            'billing_month' => '2026-12',
            'rule_code' => $this->rule->code,
            'rule_name' => $this->rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'MANUAL',
            'status' => $status,
            'reason' => 'Race condition guard test entry',
            'recorded_by_user_id' => $this->superAdmin->id,
        ]);
    }
}
