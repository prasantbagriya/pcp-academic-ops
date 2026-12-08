<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PushAuditAndPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Faculty $rsz;

    /** @var array<int, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->admin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $b4 = Building::query()->where('campus_id', $parc->id)->where('code', 'B4')->firstOrFail();

        $this->rooms = [
            Room::query()->create([
                'campus_id' => $parc->id,
                'building_id' => $b4->id,
                'room_no' => 'B4-09',
                'room_type' => 'CLASSROOM',
            ]),
            Room::query()->create([
                'campus_id' => $parc->id,
                'building_id' => $b4->id,
                'room_no' => 'B4-10',
                'room_type' => 'CLASSROOM',
            ]),
        ];

        $teacherUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'phone' => '9800009322',
            'password' => 'Pcp@2026',
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $parc->id;
        $teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'phone' => '9800009322',
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $parc->id,
        ]);
    }

    public function test_ocs_slot_create_and_update_logs_explicit_reason_and_change_diff(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $b4 = Building::query()->where('campus_id', $parc->id)->where('code', 'B4')->firstOrFail();
        $div = OcsDivision::query()->where('campus_id', $parc->id)->firstOrFail();

        $createRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[0]->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => '12th NEET Alpha',
            'short_class_label' => '12th NEET',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ]);
        $createRes->assertCreated();
        $slotId = (int) $createRes->json('data.slot.id');

        $updateRes = $this->putJson("/api/v1/ocs/slots/{$slotId}", [
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[1]->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => '12th NEET Alpha',
            'short_class_label' => '12th NEET',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30',
            'end_time' => '10:50',
        ]);
        $updateRes->assertOk();

        $latestLog = NotificationLog::query()
            ->where('faculty_id', $this->rsz->id)
            ->where('event_type', 'SLOT_UPDATED')
            ->latest('id')
            ->first();

        $this->assertNotNull($latestLog);
        $this->assertSame('OCS timetable slot updated', $latestLog->payload['reason']);
        $this->assertSame($this->admin->name, $latestLog->payload['actor_name']);

        $changedFields = collect($latestLog->payload['changes'])->pluck('field')->all();
        $this->assertContains('Time', $changedFields);
        $this->assertContains('Room / Location', $changedFields);

        $teacherUser = $this->rsz->user;
        $this->assertNotNull($teacherUser);
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);

        $notifRes = $this->getJson('/api/v1/notifications');
        $notifRes->assertOk()
            ->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(2, count($notifRes->json('data.notification_logs')));
    }

    public function test_email_otp_password_reset_and_login_flow(): void
    {
        Mail::fake();

        $sendRes = $this->postJson('/api/v1/auth/forgot-password/send-email-otp', [
            'identifier' => 'RSZ',
        ]);
        $sendRes->assertOk()
            ->assertJsonPath('success', true);

        $debugOtp = (string) $sendRes->json('data.debug_otp');
        $this->assertSame(6, strlen($debugOtp));

        $wrongRes = $this->postJson('/api/v1/auth/forgot-password/verify-email-reset', [
            'identifier' => 'RSZ',
            'otp' => '000000',
            'password' => 'NewPass@2026',
            'password_confirmation' => 'NewPass@2026',
        ]);
        $wrongRes->assertStatus(422);

        $verifyRes = $this->postJson('/api/v1/auth/forgot-password/verify-email-reset', [
            'identifier' => 'RSZ',
            'otp' => $debugOtp,
            'password' => 'NewPass@2026',
            'password_confirmation' => 'NewPass@2026',
        ]);
        $verifyRes->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'RSZ',
            'password' => 'NewPass@2026',
        ])->assertOk()->assertJsonPath('success', true);
    }

    public function test_mobile_firebase_phone_lookup_and_verified_token_password_reset(): void
    {
        config([
            'services.firebase.web_api_key' => 'test-firebase-web-key',
            'services.firebase.project_id' => 'pcp-test-project',
        ]);

        $this->admin->update(['phone' => '+919829012345']);

        $lookupRes = $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => '9829012345',
        ]);
        $lookupRes->assertOk()
            ->assertJsonPath('data.e164_phone', '+919829012345')
            ->assertJsonPath('data.firebase_phone_ready', true);

        Http::fake([
            'https://identitytoolkit.googleapis.com/*' => Http::sequence()
                ->push([
                    'users' => [[
                        'localId' => 'fb-uid-other',
                        'phoneNumber' => '+919999999999',
                    ]],
                ], 200)
                ->push([
                    'users' => [[
                        'localId' => 'fb-uid-rkr',
                        'phoneNumber' => '+919829012345',
                    ]],
                ], 200),
        ]);

        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9829012345',
            'firebase_id_token' => str_repeat('a', 32),
            'password' => 'PhonePass@2026',
            'password_confirmation' => 'PhonePass@2026',
        ])->assertStatus(422);

        $this->postJson('/api/v1/auth/forgot-password/firebase-phone-reset', [
            'phone' => '9829012345',
            'firebase_id_token' => str_repeat('b', 32),
            'password' => 'PhonePass@2026',
            'password_confirmation' => 'PhonePass@2026',
        ])->assertOk()->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '9829012345',
            'password' => 'PhonePass@2026',
        ])->assertOk()->assertJsonPath('data.user.email', 'rkr@pcp.edu');
    }

    public function test_client_config_and_push_test_endpoint(): void
    {
        $cfgRes = $this->getJson('/api/v1/auth/client-config');
        $cfgRes->assertOk()
            ->assertJsonPath('data.firebase.sender_id', '811192298061')
            ->assertJsonPath(
                'data.firebase.vapid_public_key',
                'BHtIyujiPnevX63uqPqDVxUWXH8dcmdXQ89itZVMgjegS4yMzb1bLQnWI7pcSWdYIU-Nkm735_wN2yRzNKA7cdU'
            );

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $this->postJson('/api/v1/push-subscriptions', [
            'fcm_token' => 'demo-fcm-token-123456',
        ])->assertCreated()->assertJsonPath('data.mode', 'fcm');

        $this->postJson('/api/v1/push-subscriptions/test')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $this->admin->id,
            'event_type' => 'PUSH_TEST',
        ]);
    }
}
