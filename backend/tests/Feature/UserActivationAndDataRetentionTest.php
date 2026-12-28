<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\PublicationStage;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\TeacherDailyEodReport;
use App\Models\User;
use App\Services\DualNotificationService;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

final class UserActivationAndDataRetentionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private OcsDivision $parcNeet;

    private Building $b4;

    private Room $roomB409;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->parcNeet = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->roomB409 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-09',
            'room_type' => 'CLASSROOM',
            'floor_number' => 0,
            'floor_label' => 'Ground Floor',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unadded_member_cannot_self_register_and_excel_import_does_not_auto_activate_login(): void
    {
        // Self-registration is closed
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Unauthorized',
            'email' => 'unadded@pcp.edu',
            'password' => 'Pcp@2026',
        ])->assertStatus(404);

        // Unknown login fails
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'unadded@pcp.edu',
            'password' => 'Pcp@2026',
        ])->assertStatus(401);

        // Excel importer roster creation leaves user_id null (not active until Admin adds member)
        $importer = app(LegacyDprExcelImporter::class);
        $ref = new ReflectionMethod($importer, 'upsertFacultyIdentity');
        $ref->setAccessible(true);

        /** @var Faculty $importedFac */
        $importedFac = $ref->invoke(
            $importer,
            '9981',
            'IMP01',
            'Imported Faculty',
            'Chemistry',
            $this->parc,
            false,
            false,
            '08:00',
            '16:00',
        );

        $this->assertNull($importedFac->user_id);

        // Imported faculty cannot log in before Super Admin adds & activates them
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'IMP01',
            'password' => 'Pcp@2026',
        ])->assertStatus(401);
    }

    public function test_deactivating_teacher_blocks_all_logins_and_future_assign_while_preserving_all_past_data(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 19, 30, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->admin);

        // Admin adds teacher initially inactive
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Dr. Test Faculty',
            'email' => 'dtf@pcp.edu',
            'phone' => '9829099111',
            'password' => 'StrongPass@2026!',
            'role' => 'TEACHER',
            'campus_id' => $this->parc->id,
            'is_active' => false,
            'create_faculty_code' => 'DTF',
            'faculty_subject' => 'Physics',
        ])->assertCreated();

        $teacherId = (int) $createRes->json('data.user.id');
        $faculty = Faculty::query()->where('user_id', $teacherId)->firstOrFail();

        // Inactive teacher cannot log in or request password reset
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'dtf@pcp.edu',
            'password' => 'StrongPass@2026!',
        ])->assertStatus(403);

        $inactiveResetRes = $this->postJson('/api/v1/auth/forgot-password/send-email-otp', [
            'identifier' => 'dtf@pcp.edu',
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertNull($inactiveResetRes->json('data.debug_otp'));
        $this->assertFalse(
            \Illuminate\Support\Facades\Cache::has("pwd_reset_otp_user_{$teacherId}")
        );

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9829099111',
        ])->assertOk()->assertJsonPath('success', true);

        // Admin activates teacher
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/admin/users/{$teacherId}/toggle-active", [
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('data.user.is_active', true);

        // Teacher logs in and acquires live Sanctum bearer token
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'DTF',
            'password' => 'StrongPass@2026!',
        ])->assertOk();
        $token = (string) $loginRes->json('data.token');

        // Schedule class & publish so EOD submission applies cleanly as historical activity
        Sanctum::actingAs($this->admin);
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'batch_display' => 'N-Test Batch',
            'short_class_label' => '11th NEET',
            'faculty_id' => $faculty->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $slotId = (int) $slotRes->json('data.slot.id');
        $dprTaskId = (int) $slotRes->json('data.dpr_task.id');

        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
        ])->assertOk();

        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'remarks_by_faculty' => 'Completed Rotational Motion lecture.',
            'faculty_signature' => 'Dr. Test Faculty (DTF)',
            'entries' => [
                [
                    'dpr_task_id' => $dprTaskId,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Rotational Motion',
                    'lecture_no' => 'L-01',
                    'students_count' => 110,
                ],
            ],
        ])->assertOk();

        // Admin deactivates the teacher -> existing token revoked + login blocked + past data preserved
        Sanctum::actingAs($this->admin);
        $this->postJson(
            "/api/v1/admin/users/{$teacherId}/toggle-active",
            ['is_active' => false] + $this->issueActionOtp('DEACTIVATE', 'USER', $teacherId, $this->admin),
        )->assertOk()
            ->assertJsonPath('data.user.is_active', false);

        // Existing token is rejected cleanly by middleware/revocation
        $this->assertDatabaseCount('personal_access_tokens', 0);
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Fresh login & OTP blocked
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'DTF',
            'password' => 'StrongPass@2026!',
        ])->assertStatus(403);

        // Future slot / DPR task assignment & notifications are blocked for deactivated teacher
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'faculty_id' => $faculty->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:30',
            'end_time' => '10:50',
        ])->assertStatus(422);

        $this->postJson("/api/v1/faculty/{$faculty->id}/dpr-tasks", [
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '11:00',
            'end_time' => '12:00',
        ])->assertStatus(422);

        $alertStats = app(DualNotificationService::class)->sendScheduleUpdatedAlert(
            faculty: $faculty->fresh('user'),
            scheduleDate: '2026-12-09',
            stage: PublicationStage::TARGET_5PM,
            taskCount: 1,
            totalMinutes: 80,
            actor: $this->admin,
        );
        $this->assertSame(0, $alertStats['web_push_logged']);
        $this->assertSame(0, $alertStats['whatsapp_logged']);

        // Hard delete blocked so historical data stays protected
        $this->deleteJson(
            "/api/v1/admin/users/{$teacherId}",
            $this->issueActionOtp('DELETE', 'USER', $teacherId, $this->admin),
        )->assertStatus(422);

        // Verify ALL past historical data remains saved & visible in Admin Reports
        $this->assertDatabaseHas('ocs_slots', ['id' => $slotId, 'faculty_id' => $faculty->id]);
        $this->assertDatabaseHas('faculty_dpr_tasks', ['ocs_slot_id' => $slotId, 'faculty_id' => $faculty->id]);
        $this->assertTrue(TeacherDailyEodReport::query()->where('faculty_id', $faculty->id)->whereDate('schedule_date', '2026-12-08')->exists());
        $this->assertDatabaseHas('faculty', ['id' => $faculty->id, 'user_id' => $teacherId]);

        $report = $this->getJson('/api/v1/reports/overview?period=daily&date=2026-12-08&scope=ALL')->assertOk();
        $foundInReport = collect($report->json('data.tables.all_faculty_summary'))->firstWhere('faculty_id', $faculty->id);
        $this->assertNotNull($foundInReport);
        $this->assertSame(1, $foundInReport['tasks_count']);
    }

    public function test_deactivating_floor_manager_blocks_login_and_preserves_past_monitoring_logs(): void
    {
        Sanctum::actingAs($this->admin);

        // Create active Floor Manager
        $fmRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Floor Manager One',
            'email' => 'fm1@pcp.edu',
            'password' => 'FloorPass@2026!',
            'role' => UserRole::FLOOR_INCHARGE->value,
            'campus_id' => $this->parc->id,
            'assigned_building_id' => $this->b4->id,
            'assigned_floor' => 'Ground Floor',
            'is_active' => true,
        ])->assertCreated();

        $fmId = (int) $fmRes->json('data.user.id');

        $fmLogin = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'fm1@pcp.edu',
            'password' => 'FloorPass@2026!',
        ])->assertOk();
        $fmToken = (string) $fmLogin->json('data.token');

        // Confirm Floor Manager can access floor queue
        $this->withToken($fmToken)->getJson('/api/v1/floor/queue?date=2026-12-08')->assertOk();

        // Create slot via API + log floor monitoring status as historical data
        $fac = Faculty::query()->create([
            'faculty_code' => 'FMH01',
            'name' => 'History Check Teacher',
            'subject' => 'Maths',
            'home_campus_id' => $this->parc->id,
        ]);
        Sanctum::actingAs($this->admin);
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'faculty_id' => $fac->id,
            'batch_display' => 'N-Test Batch',
            'subject' => 'Maths',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:00',
        ])->assertCreated();
        $taskId = (int) $slotRes->json('data.dpr_task.id');

        MonitoringLog::query()->create([
            'dpr_task_id' => $taskId,
            'logged_by_user_id' => $fmId,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '10:00:00',
        ]);

        // Deactivate Floor Manager
        $this->postJson(
            "/api/v1/admin/users/{$fmId}/toggle-active",
            ['is_active' => false] + $this->issueActionOtp('DEACTIVATE', 'USER', $fmId, $this->admin),
        )->assertOk();

        app('auth')->forgetGuards();
        $this->withToken($fmToken)->getJson('/api/v1/floor/queue?date=2026-12-08')->assertStatus(401);
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'fm1@pcp.edu',
            'password' => 'FloorPass@2026!',
        ])->assertStatus(403);

        // Past monitoring log & delete guard preserved
        $this->assertDatabaseHas('monitoring_logs', ['dpr_task_id' => $taskId, 'logged_by_user_id' => $fmId]);
        Sanctum::actingAs($this->admin);
        $this->deleteJson(
            "/api/v1/admin/users/{$fmId}",
            $this->issueActionOtp('DELETE', 'USER', $fmId, $this->admin),
        )->assertStatus(422);
    }

    /**
     * @return array{otp_challenge_id: string, action_otp: string}
     */
    private function issueActionOtp(string $actionType, string $entityType, int $entityId, ?User $actor = null): array
    {
        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        if ($actor && strlen(preg_replace('/\D+/', '', (string) $actor->phone)) < 10) {
            $actor->phone = '9829011223';
            $actor->save();
        }

        $res = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ])->assertOk();

        return [
            'otp_challenge_id' => (string) $res->json('data.challenge_id'),
            'action_otp' => (string) $res->json('data.debug_otp'),
        ];
    }
}
