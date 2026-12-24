<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\CustomPushBroadcast;
use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PriorityTwoSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $parcBuilding;

    private Building $pircBuilding;

    private User $superAdmin;

    private User $parcAdmin;

    private User $parcTeacherUser;

    private Faculty $parcFaculty;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $this->parcBuilding = Building::query()->create(['campus_id' => $this->parc->id, 'code' => 'B1', 'name' => 'PARC B1', 'is_active' => true, 'sort_order' => 1]);
        $this->pircBuilding = Building::query()->create(['campus_id' => $this->pirc->id, 'code' => 'B2', 'name' => 'PIRC B2', 'is_active' => true, 'sort_order' => 1]);

        $this->superAdmin = new User([
            'name' => 'Super Admin',
            'email' => 'sa.p2@pcp.local',
            'phone' => '9829000111',
            'password' => Hash::make('AdminPass@123'),
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->is_active = true;
        $this->superAdmin->save();

        $this->parcAdmin = new User([
            'name' => 'PARC Wing Admin',
            'email' => 'wa.parc.p2@pcp.local',
            'phone' => '9829000222',
            'password' => Hash::make('WingPass@123'),
        ]);
        $this->parcAdmin->role = UserRole::ACADEMIC_HEAD;
        $this->parcAdmin->campus_id = $this->parc->id;
        $this->parcAdmin->is_super_admin = false;
        $this->parcAdmin->permissions = ['user_access_management', 'notices_dispatch'];
        $this->parcAdmin->is_active = true;
        $this->parcAdmin->save();

        $this->parcTeacherUser = new User([
            'name' => 'PARC Teacher',
            'email' => 'teacher.parc.p2@pcp.local',
            'phone' => '9829000333',
            'password' => Hash::make('TeacherPass@123'),
        ]);
        $this->parcTeacherUser->role = UserRole::TEACHER;
        $this->parcTeacherUser->campus_id = $this->parc->id;
        $this->parcTeacherUser->permissions = ['teacher_portal'];
        $this->parcTeacherUser->is_active = true;
        $this->parcTeacherUser->save();

        $this->parcFaculty = Faculty::query()->create([
            'user_id' => $this->parcTeacherUser->id,
            'faculty_code' => 'PT2',
            'emp_code' => '7002',
            'name' => 'PARC Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
        ]);
    }

    public function test_ip_scoped_lockout_prevents_cross_ip_account_lockout_dos(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->postJson('/api/v1/auth/login', [
                    'identifier' => 'teacher.parc.p2@pcp.local',
                    'password' => 'WrongPassword',
                ])->assertStatus(401);
        }

        // Attacker IP is locked on the 5th failed attempt
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'teacher.parc.p2@pcp.local',
                'password' => 'WrongPassword',
            ])->assertStatus(423)->assertJsonPath('code', 'ACCOUNT_LOCKED');

        // Attacker IP remains blocked even with valid password
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'teacher.parc.p2@pcp.local',
                'password' => 'TeacherPass@123',
            ])->assertStatus(423);

        // Legitimate user on another IP is NOT locked out
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'teacher.parc.p2@pcp.local',
                'password' => 'TeacherPass@123',
            ])->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
    }

    public function test_change_password_revokes_other_sanctum_tokens_and_preserves_current_token(): void
    {
        $oldDeviceToken = $this->parcTeacherUser->createToken('stolen-device')->plainTextToken;
        $activeDeviceToken = $this->parcTeacherUser->createToken('current-device')->plainTextToken;

        $oldTokenModel = PersonalAccessToken::findToken($oldDeviceToken);
        $activeTokenModel = PersonalAccessToken::findToken($activeDeviceToken);
        $this->assertNotNull($oldTokenModel);
        $this->assertNotNull($activeTokenModel);

        $this->withHeader('Authorization', "Bearer {$activeDeviceToken}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'TeacherPass@123',
                'password' => 'UpdatedPass@456',
                'password_confirmation' => 'UpdatedPass@456',
            ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldTokenModel->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $activeTokenModel->id]);

        // Refresh auth guard between requests to confirm active session stays usable
        $this->withHeader('Authorization', "Bearer {$activeDeviceToken}")
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_auth_otp_is_hashed_and_expiry_is_not_extended_by_failed_attempts(): void
    {
        $sendRes = $this->postJson('/api/v1/auth/login-otp/send', [
            'identifier' => 'teacher.parc.p2@pcp.local',
        ])->assertOk();

        $otp = (string) $sendRes->json('data.debug_otp');
        $cached = Cache::get("auth_login_otp_user_{$this->parcTeacherUser->id}");
        $this->assertIsArray($cached);
        $this->assertArrayNotHasKey('otp', $cached);
        $this->assertArrayHasKey('otp_hash', $cached);
        $this->assertNotSame($otp, $cached['otp_hash']);
        $this->assertTrue(Hash::check($otp, (string) $cached['otp_hash']));
        $originalExpiry = (int) $cached['expires_at'];

        // Failed attempt at +9m must NOT extend original expires_at
        $this->travel(9)->minutes();
        $wrongOtp = $otp === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/login-otp/verify', [
            'identifier' => 'teacher.parc.p2@pcp.local',
            'otp' => $wrongOtp,
        ])->assertStatus(422);

        $afterFail = Cache::get("auth_login_otp_user_{$this->parcTeacherUser->id}");
        $this->assertSame($originalExpiry, (int) ($afterFail['expires_at'] ?? 0));

        // At +11m (past original 10m TTL), even the correct OTP must be rejected
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/login-otp/verify', [
            'identifier' => 'teacher.parc.p2@pcp.local',
            'otp' => $otp,
        ])->assertStatus(422);
    }

    public function test_admin_action_otp_invalidates_prior_challenge_fixes_expiry_checks_scope_and_burst_limit(): void
    {
        Sanctum::actingAs($this->parcAdmin);

        // Wing Admin cannot issue OTP challenge for out-of-wing building or missing entity
        $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DELETE',
            'entity_type' => 'BUILDING',
            'entity_id' => $this->pircBuilding->id,
        ])->assertForbidden();

        $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DELETE',
            'entity_type' => 'BUILDING',
            'entity_id' => 999999,
        ])->assertNotFound();

        // Resend invalidates previous challenge for same (actor, action, entity, id)
        $first = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->parcTeacherUser->id,
        ])->assertOk();
        $firstChallengeId = (string) $first->json('data.challenge_id');
        $firstOtp = (string) $first->json('data.debug_otp');

        $second = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->parcTeacherUser->id,
        ])->assertOk();
        $secondChallengeId = (string) $second->json('data.challenge_id');
        $secondOtp = (string) $second->json('data.debug_otp');

        $this->assertNotSame($firstChallengeId, $secondChallengeId);

        // First challenge is immediately invalidated
        $this->postJson("/api/v1/admin/users/{$this->parcTeacherUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $firstChallengeId,
            'action_otp' => $firstOtp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Wrong attempt on second challenge must preserve original expires_at
        $secondCache = Cache::get("admin_action_otp_{$secondChallengeId}");
        $origExpiry = (int) ($secondCache['expires_at'] ?? 0);
        $this->travel(9)->minutes();
        $wrongOtp = $secondOtp === '000000' ? '111111' : '000000';
        $this->postJson("/api/v1/admin/users/{$this->parcTeacherUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $secondChallengeId,
            'action_otp' => $wrongOtp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        $afterFail = Cache::get("admin_action_otp_{$secondChallengeId}");
        $this->assertSame($origExpiry, (int) ($afterFail['expires_at'] ?? 0));

        // Past original 10m TTL, second challenge is expired
        $this->travel(2)->minutes();
        $this->postJson("/api/v1/admin/users/{$this->parcTeacherUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $secondChallengeId,
            'action_otp' => $secondOtp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Atomic burst cap on service layer: 15 issued in a minute succeeds, 16th returns 429
        $otpService = app(\App\Services\AdminActionOtpService::class);
        for ($i = 1; $i <= 15; $i++) {
            $res = $otpService->issueChallenge($this->parcAdmin, 'DEACTIVATE', 'USER', $this->parcTeacherUser->id);
            $this->assertSame(200, $res->getStatusCode(), "Expected HTTP 200 on burst call {$i}");
        }
        $overflow = $otpService->issueChallenge($this->parcAdmin, 'DEACTIVATE', 'USER', $this->parcTeacherUser->id);
        $this->assertSame(429, $overflow->getStatusCode());
    }

    public function test_push_broadcast_summary_matches_effective_campus_scope(): void
    {
        CustomPushBroadcast::query()->create([
            'created_by_user_id' => $this->superAdmin->id,
            'campus_id' => $this->parc->id,
            'title' => 'PARC Sent',
            'body' => 'Body',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'NOW',
            'status' => 'SENT',
            'recipients_count' => 10,
            'push_delivered_count' => 8,
        ]);
        CustomPushBroadcast::query()->create([
            'created_by_user_id' => $this->superAdmin->id,
            'campus_id' => null,
            'title' => 'Global Scheduled',
            'body' => 'Body',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'SCHEDULED',
            'scheduled_for' => now()->addHour(),
            'status' => 'SCHEDULED',
            'recipients_count' => 5,
            'push_delivered_count' => 0,
        ]);
        CustomPushBroadcast::query()->create([
            'created_by_user_id' => $this->superAdmin->id,
            'campus_id' => $this->pirc->id,
            'title' => 'PIRC Sent',
            'body' => 'Body',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'NOW',
            'status' => 'SENT',
            'recipients_count' => 100,
            'push_delivered_count' => 90,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->getJson("/api/v1/broadcasts?campus_id={$this->parc->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.summary.sent_count', 1)
            ->assertJsonPath('data.summary.scheduled_count', 1)
            ->assertJsonPath('data.summary.total_recipients', 15)
            ->assertJsonPath('data.summary.total_delivered', 8);
    }

    public function test_wing_admin_cannot_assign_foreign_building_in_store_list(): void
    {
        Sanctum::actingAs($this->parcAdmin);

        $this->postJson('/api/v1/admin/users', [
            'name' => 'Cross Wing Manager',
            'email' => 'cross.bld@pcp.local',
            'password' => 'StrongPass@123',
            'role' => UserRole::BUILDING_INCHARGE->value,
            'campus_id' => $this->parc->id,
            'assigned_building_ids' => [$this->parcBuilding->id, $this->pircBuilding->id],
        ])->assertForbidden();
    }

    public function test_teacher_dsp_change_request_enforces_wing_and_lecture_parent_scope(): void
    {
        $parcPlan = DspPlan::query()->create([
            'campus_id' => $this->parc->id,
            'batch_display' => 'PARC-A1',
            'subject' => 'Physics',
            'title' => 'PARC Physics Plan',
            'start_date' => now()->toDateString(),
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $parcLecture = DspLecture::query()->create([
            'dsp_plan_id' => $parcPlan->id,
            'lecture_no' => 1,
            'topic_name' => 'Kinematics',
            'topic_planned_days' => 1,
            'planned_day_index' => 1,
            'planned_date' => now()->toDateString(),
        ]);

        $pircPlan = DspPlan::query()->create([
            'campus_id' => $this->pirc->id,
            'batch_display' => 'PIRC-B1',
            'subject' => 'Physics',
            'title' => 'PIRC Physics Plan',
            'start_date' => now()->toDateString(),
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $pircLecture = DspLecture::query()->create([
            'dsp_plan_id' => $pircPlan->id,
            'lecture_no' => 1,
            'topic_name' => 'Optics',
            'topic_planned_days' => 1,
            'planned_day_index' => 1,
            'planned_date' => now()->toDateString(),
        ]);

        $masterPlan = DspPlan::query()->create([
            'campus_id' => $this->parc->id,
            'batch_display' => 'MASTER',
            'subject' => 'Physics',
            'title' => 'Master Template',
            'start_date' => now()->toDateString(),
            'total_lectures' => 1,
            'total_planned_days' => 1,
            'status' => 'ACTIVE',
            'is_master_plan' => true,
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);

        Sanctum::actingAs($this->parcTeacherUser);

        // Cross-wing plan rejected
        $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $pircPlan->id,
            'request_type' => 'EXTENSION',
            'reason' => 'Need extra session for optics',
        ])->assertForbidden();

        // Master template rejected
        $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $masterPlan->id,
            'request_type' => 'EXTENSION',
            'reason' => 'Trying to edit master plan',
        ])->assertStatus(422);

        // Mismatched lecture from another plan rejected
        $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $parcPlan->id,
            'dsp_lecture_id' => $pircLecture->id,
            'request_type' => 'EXTENSION',
            'reason' => 'Mismatched lecture ID attempt',
        ])->assertStatus(422);

        // Own wing active plan + matching lecture succeeds
        $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $parcPlan->id,
            'dsp_lecture_id' => $parcLecture->id,
            'request_type' => 'EXTENSION',
            'requested_extra_sessions' => 2,
            'reason' => 'Need extra numerical practice class',
        ])->assertCreated();
    }
}
