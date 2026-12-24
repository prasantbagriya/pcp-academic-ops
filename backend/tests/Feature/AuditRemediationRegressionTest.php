<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Services\DutyHoursCalculatorService;
use App\Services\LegacyDprExcelImporter;
use App\SupportDesk\Services\SupportDeskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AuditRemediationRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Campus $parc;

    private Campus $pirc;

    private Building $b4;

    private Room $roomB409;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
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

    public function test_campus_delete_uses_credit_campus_id_and_room_update_eager_loads_building(): void
    {
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        $tempRes = $this->postJson('/api/v1/ocs/campuses', [
            'code' => 'TMPW',
            'name' => 'Temp Wing',
            'short_name' => 'TMP',
        ])->assertCreated();
        $tempId = (int) $tempRes->json('data.campus.id');

        $this->deleteJson(
            "/api/v1/ocs/campuses/{$tempId}",
            $this->issueActionOtp('DELETE', 'CAMPUS', $tempId, $this->superAdmin),
        )
            ->assertOk()
            ->assertJsonPath('success', true);

        $roomRes = $this->postJson('/api/v1/ocs/rooms', [
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-199',
            'room_type' => 'CLASSROOM',
        ])->assertCreated();
        $roomId = (int) $roomRes->json('data.room.id');

        $this->putJson("/api/v1/ocs/rooms/{$roomId}", [
            'room_no' => 'B4-200',
            'room_type' => 'STUDIO',
        ])->assertOk()
            ->assertJsonPath('data.room.room_no', 'B4-200');
    }

    public function test_faculty_dpr_validates_date_and_wing_admin_profile_target_guards(): void
    {
        $wingAdminParc = new User([
            'name' => 'PARC Wing Admin',
            'email' => 'wing.reg@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $wingAdminParc->role = UserRole::SCHEDULER;
        $wingAdminParc->campus_id = $this->parc->id;
        $wingAdminParc->permissions = ['ocs_scheduler', 'faculty_dpr', 'profile_directory'];
        $wingAdminParc->save();

        $pircFac = Faculty::query()->create([
            'emp_code' => '8101',
            'faculty_code' => 'PR81',
            'name' => 'PiRC Scoped Faculty',
            'home_campus_id' => $this->pirc->id,
            'visibility_mode' => 'WING_SCOPED',
            'subject' => 'Chemistry',
        ]);

        Sanctum::actingAs($wingAdminParc, [UserRole::SCHEDULER->value]);

        $this->getJson("/api/v1/faculty/{$pircFac->id}/dpr?date=invalid-date")
            ->assertStatus(422);

        $this->getJson("/api/v1/faculty/{$pircFac->id}/dpr?date=2026-12-10")
            ->assertStatus(403);

        // Wing Admin with profile_directory cannot overwrite a Super Admin's bio-data
        $this->putJson("/api/v1/profiles/user/{$this->superAdmin->id}", [
            'name' => 'Hijacked Super Name',
        ])->assertStatus(403);

        // Non-Super-Admin cannot update a GLOBAL-visibility staff account
        $globalStaff = new User([
            'name' => 'Global Staff',
            'email' => 'gstaff@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $globalStaff->role = UserRole::BUILDING_INCHARGE;
        $globalStaff->campus_id = $this->parc->id;
        $globalStaff->visibility_mode = 'GLOBAL';
        $globalStaff->save();

        $this->putJson("/api/v1/profiles/user/{$globalStaff->id}", [
            'name' => 'Tampered Global Staff',
        ])->assertStatus(403);
    }

    public function test_firebase_phone_jwt_bypass_replay_and_owner_email_otp_blocks(): void
    {
        config([
            'services.firebase.web_api_key' => 'test-firebase-web-key',
            'services.firebase.project_id' => 'pcp-test-project',
        ]);

        $this->superAdmin->update(['phone' => '+919829012345']);

        // Even if identitytoolkit would return the user, a malformed 3-segment JWT must fail closed
        Http::fake([
            'https://identitytoolkit.googleapis.com/*' => Http::response([
                'users' => [[
                    'localId' => 'fb-uid-rkr',
                    'phoneNumber' => '+919829012345',
                ]],
            ], 200),
            'https://www.googleapis.com/robot/v1/metadata/x509/*' => Http::response([], 404),
        ]);

        $badJwt = base64_encode('{"alg":"RS256","kid":"missing"}').'.'
            .base64_encode('{"iss":"https://securetoken.google.com/pcp-test-project","aud":"pcp-test-project","sub":"uid","phone_number":"+919829012345","auth_time":1,"exp":9999999999}').'.'
            .base64_encode('bad-sig');

        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9829012345',
            'firebase_id_token' => $badJwt,
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertStatus(422);

        // Testing opaque non-JWT token works once and cannot be replayed
        $opaqueToken = str_repeat('z', 32);
        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9829012345',
            'firebase_id_token' => $opaqueToken,
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertOk();

        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9829012345',
            'firebase_id_token' => $opaqueToken,
            'password' => 'StrongPass2@2026!',
            'password_confirmation' => 'StrongPass2@2026!',
        ])->assertStatus(422);

        // PLATFORM_OWNER must be excluded from password-reset email OTP generation
        // while returning the same generic 200 response (no account enumeration).
        $owner = app(SupportDeskService::class)->ensureOwnerAccount();
        $ownerRes = $this->postJson('/api/v1/auth/forgot-password/send-email-otp', [
            'identifier' => $owner->email,
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertNull($ownerRes->json('data.debug_otp'));

        $this->assertFalse(
            \Illuminate\Support\Facades\Cache::has("pwd_reset_otp_user_{$owner->id}")
        );

        // Phone lookup enforces uniform 60s cooldown identically for unregistered and registered numbers
        config(['services.firebase.allowed_sms_prefixes' => []]);
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9111222333',
        ])->assertOk()->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9111222333',
        ])->assertStatus(429);

        // Leading-0 / +91 Indian variants share the same E.164 cooldown bucket
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '09111222333',
        ])->assertStatus(429);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '+919111222333',
        ])->assertStatus(429);

        // Different country code sharing last 10 digits does NOT collide
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '+19111222333',
        ])->assertOk()->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9829012345',
        ])->assertOk()->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9829012345',
        ])->assertStatus(429);

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9111222333',
        ])->assertOk()->assertJsonPath('success', true);

        // BrevoEmailService::isConfigured requires real SMTP creds when mail.default is smtp
        config([
            'services.brevo.api_key' => '',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.username' => '',
            'mail.mailers.smtp.password' => '',
        ]);
        $this->assertFalse(app(\App\Services\BrevoEmailService::class)->isConfigured());
    }

    public function test_custom_norm_low_duty_severity_and_exit_preserves_entry_arrival_and_warning_scope(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 8, 16, 0, 'Asia/Kolkata'));

        $fac = Faculty::query()->create([
            'emp_code' => '8201',
            'faculty_code' => 'CN1',
            'name' => 'Custom Norm Teacher',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 180,
            'monitoring_enabled' => true,
            'include_in_low_duty_audit' => true,
            'is_hod_excluded' => false,
        ]);

        // 160 minutes vs 180 norm => 20m deficit (> 6m threshold B, <= 23m threshold A) => category B
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $fac->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'batch_display' => '12th NEET Custom',
            'start_time' => '08:00:00',
            'end_time' => '10:40:00',
            'duration_minutes' => 160,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $analytics = app(DutyHoursCalculatorService::class)->buildDailyAnalytics('2026-12-08', null, $fac->id);
        $this->assertSame('B', $analytics['faculty_audits'][0]['low_duty_category']);

        // Entry log with teacher_arrived_on_time=true + actual_in_time=08:15 must be preserved when Exit is submitted
        $floorParc = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $task = FacultyDprTask::query()->where('faculty_id', $fac->id)->firstOrFail();

        Sanctum::actingAs($floorParc, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:15',
            'teacher_arrived_on_time' => true,
            'teacher_arrived_at' => '08:00',
            'delay_reason' => 'Previous batch exiting',
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 42, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_out_time' => '10:40',
            'teacher_arrived_on_time' => false,
        ])->assertOk();

        $log = MonitoringLog::query()->where('dpr_task_id', $task->id)->firstOrFail();
        $this->assertSame('08:15:00', substr((string) $log->actual_in_time, 0, 8));
        $this->assertTrue((bool) $log->teacher_arrived_on_time);
        $this->assertSame(MonitoringStatus::HELD, $log->status);

        // Building Incharge (B4 only) cannot warn a floor manager assigned to another building (B5)
        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $biB4 = new User([
            'name' => 'BI B4',
            'email' => 'bi.b4.reg@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $biB4->role = UserRole::BUILDING_INCHARGE;
        $biB4->campus_id = $this->parc->id;
        $biB4->assigned_building_id = $this->b4->id;
        $biB4->save();

        $floorB5 = new User([
            'name' => 'Floor B5',
            'email' => 'floor.b5.reg@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $floorB5->role = UserRole::FLOOR_INCHARGE;
        $floorB5->campus_id = $this->parc->id;
        $floorB5->assigned_building_id = $b5->id;
        $floorB5->save();

        Sanctum::actingAs($biB4, [UserRole::BUILDING_INCHARGE->value]);
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $floorB5->id,
            'building_id' => $b5->id,
            'category' => 'MANUAL',
            'reason' => 'Cross-building warning should be blocked.',
        ])->assertStatus(403);
    }

    public function test_weekly_flag_rule_batch_propagation_apply_text_redaction_and_support_validation(): void
    {
        $policy = OperationalPolicy::current();
        $policy->update([
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 15,
            'weekly_flag_require_both' => false,
        ]);

        // Weekly flag trigger check works when days >= 3 even if total minutes < 15 when require_both=false
        $facUser = new User([
            'name' => 'Teacher Late',
            'email' => 'tlate@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $facUser->role = UserRole::TEACHER;
        $facUser->campus_id = $this->parc->id;
        $facUser->save();

        $fac = Faculty::query()->create([
            'user_id' => $facUser->id,
            'emp_code' => '8301',
            'faculty_code' => 'TL1',
            'name' => 'Teacher Late',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        // 3 days x 4m = 12m total (< 15m), still triggers WEEKLY_LATE when weekly_flag_require_both=false
        $floorParc = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $govService = app(\App\Services\PunctualityGovernanceService::class);
        foreach (['2026-12-07', '2026-12-08', '2026-12-09'] as $day) {
            $t = FacultyDprTask::query()->create([
                'schedule_date' => $day,
                'faculty_id' => $fac->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b4->id,
                'room_id' => $this->roomB409->id,
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'batch_display' => '12th NEET W1',
                'start_time' => '08:00:00',
                'end_time' => '09:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
            $l = MonitoringLog::query()->create([
                'dpr_task_id' => $t->id,
                'logged_by_user_id' => $floorParc->id,
                'status' => MonitoringStatus::HELD->value,
                'actual_in_time' => '08:04:00',
                'actual_out_time' => '09:00:00',
                'teacher_arrived_on_time' => false,
                'credit_faculty_id' => $fac->id,
                'credit_minutes' => 60,
            ]);
            $govService->syncAndAlertForMonitoringLog($t, $l, $floorParc);
        }

        $this->assertTrue(
            TeacherPunctualityFlag::query()
                ->where('faculty_id', $fac->id)
                ->where('flag_scope', 'WEEKLY_LATE')
                ->where('status', 'OPEN')
                ->exists()
        );

        // Batch rename propagates to BOTH OcsSlot and FacultyDprTask
        $parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $batchRes = $this->postJson('/api/v1/ocs/batches', [
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $parcDiv->id,
            'code' => 'REG_BATCH_1',
            'name' => 'Old Batch Name',
            'short_class_label' => '12th NEET',
        ])->assertCreated();
        $batchId = (int) $batchRes->json('data.batch.id');

        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-10',
            'weekday' => 4,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'batch_id' => $batchId,
            'batch_display' => 'Old Batch Name',
            'short_class_label' => '12th NEET',
            'faculty_id' => $fac->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $this->parc->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $syncedDpr = FacultyDprTask::query()->create([
            'ocs_slot_id' => $slot->id,
            'schedule_date' => '2026-12-10',
            'faculty_id' => $fac->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->roomB409->id,
            'batch_id' => $batchId,
            'batch_display' => 'Old Batch Name',
            'short_class_label' => '12th NEET',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $this->putJson("/api/v1/ocs/batches/{$batchId}", [
            'name' => 'Updated Batch Name',
        ])->assertOk();
        $this->assertSame('Updated Batch Name', $slot->fresh()->batch_display);
        $this->assertSame('Updated Batch Name', $syncedDpr->fresh()->batch_display);

        // Support desk rejects oversized technical_context JSON & non-image disguised binary
        Sanctum::actingAs($floorParc, [UserRole::FLOOR_INCHARGE->value]);
        $this->post('/api/v1/support-desk/tickets', [
            'source_type' => 'MANUAL_ENQUIRY',
            'error_title' => 'Test Context Size',
            'user_message' => 'Large JSON test',
            'technical_context' => ['blob' => str_repeat('x', 40000)],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $fakeImg = UploadedFile::fake()->create('fake.png', 2, 'image/png');
        $this->post('/api/v1/support-desk/tickets', [
            'source_type' => 'MANUAL_ENQUIRY',
            'error_title' => 'Fake Image Test',
            'user_message' => 'Disguised payload',
            'screenshot' => $fakeImg,
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }
}
