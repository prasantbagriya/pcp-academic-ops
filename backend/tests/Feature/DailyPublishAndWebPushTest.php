<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\PushSubscription;
use App\Models\Room;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DailyPublishAndWebPushTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_web_push_auto_generates_vapid_keys_encrypts_aes128gcm_delivers_and_prunes_expired(): void
    {
        $clientConfig = $this->getJson('/api/v1/auth/client-config')->assertOk();
        $vapidPub = (string) $clientConfig->json('data.firebase.vapid_public_key');
        $clientConfig->assertJsonPath('data.web_push_ready', true);
        $this->assertNotEmpty($vapidPub);

        $rawVapidPub = base64_decode(strtr($vapidPub, '-_', '+/').str_repeat('=', (4 - strlen($vapidPub) % 4) % 4), true);
        $this->assertIsString($rawVapidPub);
        $this->assertSame(65, strlen($rawVapidPub));
        $this->assertSame(0x04, ord($rawVapidPub[0]));

        // Generate a real client EC P-256 subscription keypair (simulating Chrome / iOS Safari PushManager)
        $uaCfg = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $uaKey = @openssl_pkey_new($uaCfg);
        if ($uaKey === false) {
            $tmpCnf = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_webpush_openssl.cnf';
            @file_put_contents($tmpCnf, "openssl_conf = openssl_init\n[openssl_init]\n");
            $uaKey = openssl_pkey_new(array_merge($uaCfg, ['config' => $tmpCnf]));
        }
        $this->assertNotFalse($uaKey);
        $uaDetails = openssl_pkey_get_details($uaKey);
        $this->assertIsArray($uaDetails);
        $uaPubRaw = "\x04"
            .str_pad((string) $uaDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad((string) $uaDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $uaAuth = random_bytes(16);

        $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        // Verify RFC 8291 ciphertext framing and VAPID ES256 signature directly
        /** @var WebPushService $webPush */
        $webPush = app(WebPushService::class);
        $encrypted = $webPush->encryptPayload('{"title":"PCP Test"}', $uaPubRaw, $uaAuth);
        $this->assertNotNull($encrypted);
        $this->assertGreaterThan(86, strlen($encrypted));
        // Header byte 20 is server public key length (65), byte 21 is 0x04
        $this->assertSame(65, ord($encrypted[20]));
        $this->assertSame(0x04, ord($encrypted[21]));

        $this->postJson('/api/v1/push-subscriptions', [
            'endpoint' => 'https://web.push.apple.com/QTestActiveSub',
            'content_encoding' => 'aes128gcm',
            'keys' => [
                'p256dh' => $b64url($uaPubRaw),
                'auth' => $b64url($uaAuth),
            ],
        ])->assertCreated();

        Http::fake([
            'https://web.push.apple.com/QTestActiveSub' => Http::response('', 201),
            'https://fcm.googleapis.com/wp/expired-sub' => Http::response('Gone', 410),
        ]);

        $testRes = $this->postJson('/api/v1/push-subscriptions/test')->assertOk();
        $testRes->assertJsonPath('data.delivery_status', 'SENT');

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://web.push.apple.com/QTestActiveSub'
                && $request->hasHeader('Content-Encoding', 'aes128gcm')
                && str_starts_with((string) $request->header('Authorization')[0], 'vapid t=');
        });

        // Verify expired 410 subscription gets pruned cleanly
        $expiredSub = PushSubscription::query()->create([
            'user_id' => $this->superAdmin->id,
            'endpoint_hash' => hash('sha256', $this->superAdmin->id.'|https://fcm.googleapis.com/wp/expired-sub'),
            'endpoint' => 'https://fcm.googleapis.com/wp/expired-sub',
            'public_key' => $b64url($uaPubRaw),
            'auth_token' => $b64url($uaAuth),
            'content_encoding' => 'aes128gcm',
        ]);

        $pruneResult = $webPush->sendToSubscriptions(
            collect([$expiredSub]),
            'Expired Check',
            'Testing 410 cleanup',
        );
        $this->assertSame('FAILED', $pruneResult['status']);
        $this->assertDatabaseMissing('push_subscriptions', ['id' => $expiredSub->id]);
    }

    public function test_pre_cutoff_wing_publish_queues_alerts_until_super_admin_time_then_dispatches_and_subsequent_edits_notify_only_edited_teachers(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 14, 15, 0, 'Asia/Kolkata'));
        $targetDate = '2026-12-16';

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $parcDiv = OcsDivision::query()->where('campus_id', $parc->id)->firstOrFail();
        $pircDiv = OcsDivision::query()->where('campus_id', $pirc->id)->firstOrFail();
        $parcBld = Building::query()->where('campus_id', $parc->id)->firstOrFail();
        $pircBld = Building::query()->where('campus_id', $pirc->id)->firstOrFail();

        $r1 = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $parcBld->id, 'room_no' => 'P-101', 'room_type' => 'CLASSROOM']);
        $r2 = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $parcBld->id, 'room_no' => 'P-102', 'room_type' => 'CLASSROOM']);
        $r3 = Room::query()->create(['campus_id' => $pirc->id, 'building_id' => $pircBld->id, 'room_no' => 'I-201', 'room_type' => 'CLASSROOM']);

        $makeTeacher = function (string $code, string $email, int $campusId): Faculty {
            $u = new User([
                'name' => "Teacher {$code}",
                'email' => $email,
                'password' => 'Pcp@2026',
            ]);
            $u->role = UserRole::TEACHER;
            $u->campus_id = $campusId;
            $u->is_active = true;
            $u->is_super_admin = false;
            $u->save();

            return Faculty::query()->create([
                'user_id' => $u->id,
                'faculty_code' => $code,
                'name' => "Teacher {$code}",
                'subject' => 'Physics',
                'home_campus_id' => $campusId,
                'visibility_mode' => 'WING_SCOPED',
            ]);
        };

        $t1 = $makeTeacher('T1_PARC', 't1.parc@pcp.edu', $parc->id);
        $t2 = $makeTeacher('T2_PARC', 't2.parc@pcp.edu', $parc->id);
        $t3 = $makeTeacher('T3_PIRC', 't3.pirc@pcp.edu', $pirc->id);

        // Super Admin sets daily auto-publish cutoff to 18:00 IST
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:15',
            'lunch_window_end' => '14:00',
            'mid_break_max_minutes' => 15,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'daily_publish_time' => '18:00',
            'auto_publish_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.daily_publish_time', '18:00')
            ->assertJsonPath('data.auto_publish_enabled', true);

        // Wing Scheduler for PARC (non-Super-Admin) schedules T1 and T2
        $parcScheduler = new User([
            'name' => 'PARC Wing Scheduler',
            'email' => 'sched.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $parcScheduler->role = UserRole::FLOOR_INCHARGE;
        $parcScheduler->campus_id = $parc->id;
        $parcScheduler->permissions = ['ocs_scheduler'];
        $parcScheduler->is_active = true;
        $parcScheduler->is_super_admin = false;
        $parcScheduler->save();

        // Schedule PARC slots as Super Admin first or PARC scheduler directly
        Sanctum::actingAs($parcScheduler, [UserRole::FLOOR_INCHARGE->value]);
        $slot1Res = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => $targetDate,
            'campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $r1->id,
            'faculty_id' => $t1->id,
            'batch_display' => 'PARC-A1',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $slot1Id = (int) $slot1Res->json('data.slot.id');

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => $targetDate,
            'campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $r2->id,
            'faculty_id' => $t2->id,
            'batch_display' => 'PARC-A2',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        // Another wing (PIRC) prepares its schedule as DRAFT (does not press Publish yet)
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $pircDiv->id,
            'schedule_date' => $targetDate,
            'campus_id' => $pirc->id,
            'building_id' => $pircBld->id,
            'room_id' => $r3->id,
            'faculty_id' => $t3->id,
            'batch_display' => 'PIRC-B1',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        // At 14:15 IST (< 18:00), PARC scheduler clicks Publish Wing -> stamps PARC publish time and queues alerts!
        Sanctum::actingAs($parcScheduler, [UserRole::FLOOR_INCHARGE->value]);
        $pubParc = $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $targetDate,
            'campus_id' => $parc->id,
        ])->assertOk();

        $pubParc->assertJsonPath('data.notifications_dispatched', false);
        $this->assertSame(0, (int) $pubParc->json('data.notified_teachers_count'));
        $this->assertSame(0, NotificationLog::query()->where('event_type', 'SCHEDULE_UPDATED')->count());

        // Matrix reflects exact QUEUED_FOR_CUTOFF status with IST publish timestamp for PARC and DRAFT_PENDING for PIRC
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $matrixBefore = $this->getJson("/api/v1/ocs/matrix?division_id=ALL&all=1&date={$targetDate}")->assertOk();
        $wingMetaBefore = collect($matrixBefore->json('data.publication_meta.wing_publications'));
        $this->assertSame('QUEUED_FOR_CUTOFF', $wingMetaBefore->firstWhere('campus_id', $parc->id)['status']);
        $this->assertSame('02:15 PM IST', $wingMetaBefore->firstWhere('campus_id', $parc->id)['published_at_ist']);
        $this->assertSame('DRAFT_PENDING', $wingMetaBefore->firstWhere('campus_id', $pirc->id)['status']);

        // Advance time to 18:02 IST (past Super Admin 18:00 cutoff) and run scheduled auto-dispatch command
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 18, 2, 0, 'Asia/Kolkata'));
        $this->artisan('ocs:dispatch-daily-publish')->assertExitCode(0);

        // Both PARC (queued T1+T2) AND PIRC (auto-published T3) received their initial alerts cleanly!
        $notifiedUserIds = NotificationLog::query()
            ->where('event_type', 'SCHEDULE_UPDATED')
            ->where('channel', NotificationChannel::WEB_PUSH->value)
            ->pluck('user_id')
            ->unique()
            ->sort()
            ->values()
            ->all();
        $expectedInitialUsers = collect([$t1->user_id, $t2->user_id, $t3->user_id])->sort()->values()->all();
        $this->assertSame($expectedInitialUsers, $notifiedUserIds);

        // Verify SchedulePublication flags updated cleanly
        $this->assertTrue(
            SchedulePublication::query()
                ->where('campus_id', $parc->id)
                ->whereDate('schedule_date', $targetDate)
                ->where('notifications_dispatched', true)
                ->exists(),
        );
        $this->assertTrue(
            SchedulePublication::query()
                ->where('campus_id', $pirc->id)
                ->whereDate('schedule_date', $targetDate)
                ->where('is_auto_dispatched', true)
                ->where('notifications_dispatched', true)
                ->exists(),
        );

        // Post-dispatch: edit ONLY T1's slot in PARC and republish -> STRICTLY ONLY T1 gets alerted!
        Sanctum::actingAs($parcScheduler, [UserRole::FLOOR_INCHARGE->value]);
        $this->putJson("/api/v1/ocs/slots/{$slot1Id}", [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => $targetDate,
            'campus_id' => $parc->id,
            'building_id' => $parcBld->id,
            'room_id' => $r1->id,
            'faculty_id' => $t1->id,
            'batch_display' => 'PARC-A1',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30',
            'end_time' => '10:50',
            'change_reason' => 'Post-dispatch timing adjustment',
        ])->assertOk();

        $maxLogBeforeDelta = (int) NotificationLog::query()->max('id');
        $deltaPub = $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $targetDate,
            'campus_id' => $parc->id,
        ])->assertOk();

        $deltaPub->assertJsonPath('data.publish_kind', 'EDIT_DELTA');
        $this->assertSame(1, (int) $deltaPub->json('data.notified_teachers_count'));

        $deltaAlertUsers = NotificationLog::query()
            ->where('id', '>', $maxLogBeforeDelta)
            ->where('event_type', 'SCHEDULE_UPDATED')
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
        $this->assertSame([$t1->user_id], $deltaAlertUsers);
    }

    public function test_wing_scheduler_can_manage_own_wing_slots_in_settings_api_while_blocked_from_global_policy_and_other_wings(): void
    {
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        $wingScheduler = new User([
            'name' => 'Wing Svc Scheduler',
            'email' => 'svc.parc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $wingScheduler->role = UserRole::FLOOR_INCHARGE;
        $wingScheduler->campus_id = $parc->id;
        $wingScheduler->permissions = ['ocs_scheduler'];
        $wingScheduler->is_active = true;
        $wingScheduler->is_super_admin = false;
        $wingScheduler->save();

        Sanctum::actingAs($wingScheduler, [UserRole::FLOOR_INCHARGE->value]);

        // Can read global policy cutoff display & manage own wing slots
        $this->getJson('/api/v1/meta/policies')
            ->assertOk()
            ->assertJsonStructure(['data' => ['daily_publish_time', 'auto_publish_enabled']]);

        $this->getJson('/api/v1/ocs/wing-config')
            ->assertOk()
            ->assertJsonCount(1, 'data.campuses')
            ->assertJsonPath('data.campuses.0.campus_id', $parc->id);

        $created = $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $parc->id,
            'start_time' => '08:00',
            'end_time' => '09:20',
            'label' => 'Period 1',
        ])->assertCreated();
        $slotId = (int) $created->json('data.id');

        // Blocked from adding/viewing other wings' slots and blocked from editing Super Admin settings
        $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $pirc->id,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(403);

        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:15',
            'lunch_window_end' => '14:00',
            'mid_break_max_minutes' => 15,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'daily_publish_time' => '17:30',
        ])->assertStatus(403);

        // Can delete own wing slot cleanly
        $this->deleteJson("/api/v1/ocs/wing-time-slots/{$slotId}")->assertOk();
    }
}
