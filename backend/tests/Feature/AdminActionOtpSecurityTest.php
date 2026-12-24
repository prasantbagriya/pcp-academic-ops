<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaskTypeOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AdminActionOtpSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $otherAdmin;

    private User $noPhoneAdmin;

    private User $targetUser;

    private Campus $campus;

    private OcsDivision $division;

    private Building $building;

    private Room $room;

    private Batch $batch;

    private RoomType $customRoomType;

    private TaskTypeOption $customTaskType;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        TaskTypeOption::ensureDefaults();
        RoomType::ensureDefaults();

        $this->superAdmin = new User([
            'name' => 'Super Admin Phone',
            'email' => 'sa-otp@pcp.edu',
            'phone' => '9829011223',
            'password' => Hash::make('Secret@123'),
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->is_active = true;
        $this->superAdmin->save();

        $this->otherAdmin = new User([
            'name' => 'Second Admin',
            'email' => 'sa2-otp@pcp.edu',
            'phone' => '9829099887',
            'password' => Hash::make('Secret@123'),
        ]);
        $this->otherAdmin->role = UserRole::ADMIN_HEAD;
        $this->otherAdmin->is_super_admin = true;
        $this->otherAdmin->is_active = true;
        $this->otherAdmin->save();

        $this->noPhoneAdmin = new User([
            'name' => 'No Phone Admin',
            'email' => 'nophone@pcp.edu',
            'phone' => null,
            'password' => Hash::make('Secret@123'),
        ]);
        $this->noPhoneAdmin->role = UserRole::ADMIN_HEAD;
        $this->noPhoneAdmin->is_super_admin = true;
        $this->noPhoneAdmin->is_active = true;
        $this->noPhoneAdmin->save();

        $this->targetUser = new User([
            'name' => 'Target Scheduler',
            'email' => 'target-sch@pcp.edu',
            'phone' => '9829055667',
            'password' => Hash::make('Secret@123'),
        ]);
        $this->targetUser->role = UserRole::SCHEDULER;
        $this->targetUser->is_active = true;
        $this->targetUser->save();

        $this->campus = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PaRC Wing',
            'short_name' => 'PaRC',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->division = OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PARC_NEET',
            'name' => 'PaRC NEET',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'B9',
            'name' => 'Block 9',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => '901',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->batch = Batch::query()->create([
            'campus_id' => $this->campus->id,
            'ocs_division_id' => $this->division->id,
            'code' => 'TEST_BATCH',
            'name' => 'Test Alpha Batch',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);

        $this->customRoomType = RoomType::query()->create([
            'code' => 'SEMINAR_LAB',
            'name' => 'Seminar Lab',
            'is_system' => false,
            'is_active' => true,
            'sort_order' => 99,
        ]);

        $this->customTaskType = TaskTypeOption::query()->create([
            'code' => 'WORKSHOP_TEST',
            'name' => 'Workshop Test',
            'scope' => 'ALL',
            'color' => '#DDF4FF',
            'counts_toward_duty_hours' => true,
            'occupies_room' => true,
            'is_batch_conflict_eligible' => false,
            'priority_rank' => 60,
            'is_system' => false,
            'is_active' => true,
            'sort_order' => 99,
        ]);
    }

    public function test_direct_deactivate_and_delete_blocked_without_mobile_otp_across_users_and_setup(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Users & Access: direct deactivate (both toggle-active and PUT update) & delete blocked
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_REQUIRED')
            ->assertJsonPath('requires_otp', true);

        $this->putJson("/api/v1/admin/users/{$this->targetUser->id}", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_REQUIRED');

        $this->deleteJson("/api/v1/admin/users/{$this->targetUser->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_REQUIRED');

        // Campus, Divisions & Setup: direct deactivate & delete blocked across every entity
        $setupDeactivatePaths = [
            "/api/v1/ocs/campuses/{$this->campus->id}",
            "/api/v1/ocs/divisions/{$this->division->id}",
            "/api/v1/ocs/buildings/{$this->building->id}",
            "/api/v1/ocs/rooms/{$this->room->id}",
            "/api/v1/ocs/batches/{$this->batch->id}",
            "/api/v1/ocs/room-types/{$this->customRoomType->id}",
            "/api/v1/ocs/task-types/{$this->customTaskType->id}",
        ];
        foreach ($setupDeactivatePaths as $path) {
            $this->putJson($path, ['is_active' => false])
                ->assertStatus(422)
                ->assertJsonPath('code', 'OTP_REQUIRED');

            $this->deleteJson($path)
                ->assertStatus(422)
                ->assertJsonPath('code', 'OTP_REQUIRED');
        }

        // Ordinary non-deactivating edits remain friction-free
        $this->putJson("/api/v1/ocs/rooms/{$this->room->id}", ['capacity' => 90])->assertOk();
        $this->putJson("/api/v1/admin/users/{$this->targetUser->id}", ['name' => 'Target Renamed'])->assertOk();
    }

    public function test_admin_without_registered_mobile_number_cannot_issue_otp_challenge(): void
    {
        Sanctum::actingAs($this->noPhoneAdmin);

        $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->targetUser->id,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'NO_REGISTERED_PHONE');

        // Non-admin cannot request action OTP challenge
        Sanctum::actingAs($this->targetUser);
        $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->targetUser->id,
        ])->assertStatus(403);
    }

    public function test_server_otp_challenge_binds_actor_action_target_and_single_use(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $ch = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'USER',
            'entity_id' => $this->targetUser->id,
        ])->assertOk()
            ->assertJsonPath('data.mode', 'SERVER_OTP')
            ->assertJsonPath('data.masked_phone', '+91 ******1223');

        $challengeId = (string) $ch->json('data.challenge_id');
        $otp = (string) $ch->json('data.debug_otp');
        $this->assertSame(6, strlen($otp));

        // Wrong OTP fails cleanly
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $challengeId,
            'action_otp' => '000000',
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Another admin cannot steal superAdmin's challenge
        Sanctum::actingAs($this->otherAdmin);
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $challengeId,
            'action_otp' => $otp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Original admin cannot reuse DEACTIVATE challenge for DELETE
        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson("/api/v1/admin/users/{$this->targetUser->id}", [
            'otp_challenge_id' => $challengeId,
            'action_otp' => $otp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Valid matching action succeeds
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $challengeId,
            'action_otp' => $otp,
        ])->assertOk()->assertJsonPath('data.user.is_active', false);

        // Single-use replay blocked
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", [
            'is_active' => false,
            'otp_challenge_id' => $challengeId,
            'action_otp' => $otp,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        // Reactivating does NOT require OTP
        $this->postJson("/api/v1/admin/users/{$this->targetUser->id}/toggle-active", [
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.user.is_active', true);
    }

    public function test_firebase_phone_jwt_verification_works_via_headers_and_blocks_wrong_phone_and_replay(): void
    {
        config([
            'services.firebase.web_api_key' => 'test-firebase-key',
            'services.firebase.project_id' => 'pcp-test-proj',
        ]);

        // Ephemeral RS256 keypair + public cert registered as Google cert cache
        $sslConfigPath = collect([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/extras/openssl.cnf',
        ])->first(fn (?string $p): bool => is_string($p) && $p !== '' && is_file($p));
        $tempConfig = null;
        if (! is_string($sslConfigPath)) {
            $tempConfig = tempnam(sys_get_temp_dir(), 'pcp_ssl_');
            if ($tempConfig !== false) {
                file_put_contents($tempConfig, "[req]\ndistinguished_name = dn\n[dn]\n");
                $sslConfigPath = $tempConfig;
            }
        }

        try {
            $keyOpts = [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ];
            if (is_string($sslConfigPath) && $sslConfigPath !== '') {
                $keyOpts['config'] = $sslConfigPath;
            }

            $res = openssl_pkey_new($keyOpts);
            $this->assertNotFalse($res);
            openssl_pkey_export($res, $privateKeyPem, null, $keyOpts);
            $details = openssl_pkey_get_details($res);
            $this->assertIsArray($details);
            $csr = openssl_csr_new(['commonName' => 'test-firebase'], $res, $keyOpts);
            $this->assertNotFalse($csr);
            $x509 = openssl_csr_sign($csr, null, $res, 1, $keyOpts);
            $this->assertNotFalse($x509);
            openssl_x509_export($x509, $certPem);
        } finally {
            if (is_string($tempConfig) && is_file($tempConfig)) {
                @unlink($tempConfig);
            }
        }
        Cache::put('firebase_securetoken_x509_certs', ['test-kid-1' => $certPem], now()->addMinutes(10));

        Sanctum::actingAs($this->superAdmin);

        $ch = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DELETE',
            'entity_type' => 'BATCH',
            'entity_id' => $this->batch->id,
        ])->assertOk()
            ->assertJsonPath('data.mode', 'FIREBASE_PHONE')
            ->assertJsonPath('data.phone_e164', '+919829011223');

        $challengeId = (string) $ch->json('data.challenge_id');

        $wrongPhoneJwt = $this->signJwt([
            'iss' => 'https://securetoken.google.com/pcp-test-proj',
            'aud' => 'pcp-test-proj',
            'sub' => 'uid-wrong',
            'auth_time' => time() - 10,
            'iat' => time() - 10,
            'exp' => time() + 600,
            'phone_number' => '+919829000000',
            'firebase' => ['sign_in_provider' => 'phone'],
        ], $privateKeyPem, 'test-kid-1');

        $this->deleteJson("/api/v1/ocs/batches/{$this->batch->id}", [], [
            'X-Action-Otp-Challenge' => $challengeId,
            'X-Action-Firebase-Token' => $wrongPhoneJwt,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');

        $matchingJwt = $this->signJwt([
            'iss' => 'https://securetoken.google.com/pcp-test-proj',
            'aud' => 'pcp-test-proj',
            'sub' => 'uid-admin',
            'auth_time' => time() - 5,
            'iat' => time() - 5,
            'exp' => time() + 600,
            'phone_number' => '+919829011223',
            'firebase' => ['sign_in_provider' => 'phone'],
        ], $privateKeyPem, 'test-kid-1');

        // Delete succeeds when sent via HTTP headers + verified matching phone JWT
        $this->deleteJson("/api/v1/ocs/batches/{$this->batch->id}", [], [
            'X-Action-Otp-Challenge' => $challengeId,
            'X-Action-Firebase-Token' => $matchingJwt,
        ])->assertOk()->assertJsonPath('archived', false);

        // Fresh challenge cannot replay the already-consumed Firebase JWT
        $roomCh = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => 'DEACTIVATE',
            'entity_type' => 'ROOM',
            'entity_id' => $this->room->id,
        ])->assertOk();
        $this->putJson("/api/v1/ocs/rooms/{$this->room->id}", [
            'is_active' => false,
            'otp_challenge_id' => $roomCh->json('data.challenge_id'),
            'firebase_id_token' => $matchingJwt,
        ])->assertStatus(422)->assertJsonPath('code', 'OTP_INVALID');
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signJwt(array $claims, string $privateKeyPem, string $kid): string
    {
        $b64Url = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $header = $b64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]));
        $payload = $b64Url((string) json_encode($claims));
        $signingInput = "{$header}.{$payload}";
        openssl_sign($signingInput, $signature, $privateKeyPem, OPENSSL_ALGO_SHA256);

        return "{$signingInput}.".$b64Url($signature);
    }
}
