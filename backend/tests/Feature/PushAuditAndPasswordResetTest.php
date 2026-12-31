<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\PublicationStage;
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

    public function test_ocs_slot_and_dpr_task_changes_stay_silent_until_manual_profile_notify(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 8, 7, 0, 0, 'Asia/Kolkata'));
        try {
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

        // Adding/editing a manual DPR task must also stay silent
        $dprTaskRes = $this->postJson("/api/v1/faculty/{$this->rsz->id}/dpr-tasks", [
            'schedule_date' => '2026-12-08',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[0]->id,
            'batch_display' => 'Doubt Desk',
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '11:00',
            'end_time' => '12:00',
        ])->assertCreated();
        $dprTaskId = (int) $dprTaskRes->json('data.id');
        $this->deleteJson("/api/v1/dpr-tasks/{$dprTaskId}")->assertOk();

        // Zero auto notifications fired during routine slot/DPR editing
        $this->assertSame(
            0,
            NotificationLog::query()
                ->where('faculty_id', $this->rsz->id)
                ->whereIn('event_type', ['SLOT_CREATED', 'SLOT_UPDATED', 'SLOT_REASSIGNED', 'SLOT_REMOVED', 'DPR_TASK_ADDED', 'DPR_TASK_REMOVED'])
                ->count()
        );

        // Manual notification from teacher's profile/DPR page fires exactly once with custom note
        $this->postJson("/api/v1/faculty/{$this->rsz->id}/notify-schedule", [
            'schedule_date' => '2026-12-08',
            'note' => 'Room shifted to B4 second floor.',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tasks_count', 1);

        $latestLog = NotificationLog::query()
            ->where('faculty_id', $this->rsz->id)
            ->where('event_type', 'SCHEDULE_MANUAL_UPDATE')
            ->latest('id')
            ->first();

        $this->assertNotNull($latestLog);
        $this->assertSame('Room shifted to B4 second floor.', $latestLog->payload['reason']);
        $this->assertSame($this->admin->name, $latestLog->payload['actor_name']);

        // Deleting OCS slot also stays silent
        $this->deleteJson("/api/v1/ocs/slots/{$slotId}")->assertOk();
        $this->assertSame(
            0,
            NotificationLog::query()
                ->where('faculty_id', $this->rsz->id)
                ->where('event_type', 'SLOT_REMOVED')
                ->count()
        );

        // Teacher cannot trigger admin manual schedule notify endpoint
        $teacherUser = $this->rsz->user;
        $this->assertNotNull($teacherUser);
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);

        $this->postJson("/api/v1/faculty/{$this->rsz->id}/notify-schedule", [
            'schedule_date' => '2026-12-08',
        ])->assertStatus(403);

        $notifRes = $this->getJson('/api/v1/notifications');
        $notifRes->assertOk()
            ->assertJsonPath('success', true);
        $this->assertCount(1, $notifRes->json('data.notification_logs'));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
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
            ->assertJsonMissingPath('data.e164_phone')
            ->assertJsonPath('data.masked_phone', '+91 ******2345')
            ->assertJsonPath('data.firebase_phone_ready', true);

        // Bare faculty code lookup must NOT disclose private mobile numbers unauthenticated
        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', [
            'phone' => 'RKR',
        ])->assertStatus(422);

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
            ->assertJsonPath('data.firebase.sender_id', '1049460003770')
            ->assertJsonPath('data.web_push_ready', true)
            ->assertJsonPath(
                'data.firebase.vapid_public_key',
                app(\App\Services\WebPushService::class)->getPublicKey(),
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

    public function test_urgent_morning_emergency_publish_notifies_only_modified_teachers(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 9, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $b4 = Building::query()->where('campus_id', $parc->id)->where('code', 'B4')->firstOrFail();
        $div = OcsDivision::query()->where('campus_id', $parc->id)->firstOrFail();

        $fac2User = User::query()->create([
            'name' => 'Unaffected Teacher',
            'email' => 'unaffected@pcp.edu',
            'password' => bcrypt('Secret@2026'),
            'is_active' => true,
            'is_super_admin' => false,
            'campus_id' => $parc->id,
        ]);
        $fac2User->role = UserRole::TEACHER;
        $fac2User->save();

        $fac2 = Faculty::query()->create([
            'user_id' => $fac2User->id,
            'faculty_code' => 'UNAF1',
            'name' => 'Unaffected Teacher',
            'subject' => 'Chemistry',
            'home_campus_id' => $parc->id,
        ]);

        // Create two slots on 2026-12-09 (Teacher 1: RSZ, Teacher 2: UNAF1)
        $slot1Res = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[0]->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => 'Batch Alpha',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $slot1Id = (int) $slot1Res->json('data.slot.id');

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[1]->id,
            'faculty_id' => $fac2->id,
            'batch_display' => 'Batch Beta',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        // Initial evening publish notifies all scheduled teachers (RSZ + UNAF1)
        $initialPub = $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => '2026-12-09',
            'stage' => PublicationStage::TARGET_5PM->value,
            'campus_id' => $parc->id,
        ])->assertOk();
        $this->assertGreaterThanOrEqual(2, (int) $initialPub->json('data.notified_teachers_count'));

        // Edit ONLY RSZ's room, then fire urgent MORNING_EMERGENCY publish
        $maxBefore = (int) NotificationLog::query()->max('id');

        $this->putJson("/api/v1/ocs/slots/{$slot1Id}", [
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $this->rooms[1]->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => 'Batch Alpha',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30',
            'end_time' => '10:50',
            'allow_clash_override' => true,
            'change_reason' => 'Urgent room & timing shift for RSZ',
        ])->assertOk();

        $beforePublishMax = (int) NotificationLog::query()->max('id');
        $urgentPub = $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => '2026-12-09',
            'stage' => PublicationStage::MORNING_EMERGENCY->value,
            'campus_id' => $parc->id,
        ])->assertOk();

        // Strictly ONLY RSZ was alerted by the urgent publish, NOT UNAF1
        $this->assertSame(1, (int) $urgentPub->json('data.notified_teachers_count'));

        $pubLogs = NotificationLog::query()
            ->where('id', '>', $beforePublishMax)
            ->where('event_type', 'SCHEDULE_UPDATED')
            ->get();

        $this->assertNotEmpty($pubLogs);
        $this->assertSame([$this->rsz->user_id], $pubLogs->pluck('user_id')->unique()->values()->all());
        $this->assertSame(
            0,
            NotificationLog::query()->where('id', '>', $maxBefore)->where('user_id', $fac2->user_id)->count(),
        );
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_users_can_mark_seen_dismiss_single_and_clear_all_notifications_without_deleting_audit_logs(): void
    {
        $teacherUser = $this->rsz->user;
        $this->assertNotNull($teacherUser);

        $log1 = NotificationLog::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_id' => $this->rsz->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => 'SCHEDULE_UPDATED',
            'schedule_date' => '2026-12-12',
            'recipient' => $teacherUser->email,
            'title' => 'First Update',
            'body' => 'Room changed to B5-305',
            'status' => 'SENT',
            'sent_at' => now()->subMinutes(10),
        ]);
        $log2 = NotificationLog::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_id' => $this->rsz->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => 'SLOT_UPDATED',
            'schedule_date' => '2026-12-12',
            'recipient' => $teacherUser->email,
            'title' => 'Second Update',
            'body' => 'Time shifted to 10:00',
            'status' => 'SENT',
            'sent_at' => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);

        // Unread count reflects both alerts initially
        $initial = $this->getJson('/api/v1/notifications?exclude_dismissed=1')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2);
        $this->assertCount(2, $initial->json('data.notification_logs'));

        // Opening the drawer marks alerts seen (unread_count -> 0) while leaving items readable
        $this->postJson('/api/v1/notifications/seen', ['up_to_id' => $log2->id])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $afterSeen = $this->getJson('/api/v1/notifications?exclude_dismissed=1')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
        $this->assertCount(2, $afterSeen->json('data.notification_logs'));

        // Dismissing a single alert removes only that alert from the user's bell feed
        $this->postJson('/api/v1/notifications/dismiss', ['notification_id' => $log1->id])
            ->assertOk();

        $afterSingle = $this->getJson('/api/v1/notifications?exclude_dismissed=1')->assertOk();
        $visibleIds = collect($afterSingle->json('data.notification_logs'))->pluck('id')->all();
        $this->assertSame([$log2->id], $visibleIds);

        // Admin audit view (without exclude_dismissed) and DB rows remain completely preserved
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $auditIds = collect($this->getJson('/api/v1/notifications')->assertOk()->json('data.notification_logs'))
            ->pluck('id')
            ->all();
        $this->assertContains($log1->id, $auditIds);
        $this->assertContains($log2->id, $auditIds);

        // Teacher clears all remaining alerts
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);
        $this->postJson('/api/v1/notifications/dismiss', ['clear_all' => true, 'up_to_id' => $log2->id])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $afterClear = $this->getJson('/api/v1/notifications?exclude_dismissed=1')->assertOk();
        $this->assertCount(0, $afterClear->json('data.notification_logs'));

        // A subsequent new alert still arrives and surfaces as unread (1)
        $log3 = NotificationLog::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_id' => $this->rsz->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => 'SLOT_ADDED',
            'schedule_date' => '2026-12-12',
            'recipient' => $teacherUser->email,
            'title' => 'Third Update',
            'body' => 'Extra class added',
            'status' => 'SENT',
            'sent_at' => now(),
        ]);

        $afterNew = $this->getJson('/api/v1/notifications?exclude_dismissed=1')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);
        $this->assertSame([$log3->id], collect($afterNew->json('data.notification_logs'))->pluck('id')->all());

        // Support owner remains blocked (403) from notification endpoints
        $supportOwner = new User([
            'name' => 'Support Owner',
            'email' => 'owner.notif@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $supportOwner->role = UserRole::PLATFORM_OWNER;
        $supportOwner->save();

        Sanctum::actingAs($supportOwner, [UserRole::PLATFORM_OWNER->value]);
        $this->postJson('/api/v1/notifications/seen')->assertStatus(403);
        $this->postJson('/api/v1/notifications/dismiss', ['clear_all' => true])->assertStatus(403);
    }
}
