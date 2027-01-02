<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\SupportDesk\Services\SupportDeskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SupportAdminAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $adminHead;

    private User $teacherLive;

    private User $teacherDormant;

    private Campus $campusA;

    private Campus $campusB;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.support_desk.owner_name' => 'Support Owner Test',
            'services.support_desk.owner_phone' => '9000000001',
            'services.support_desk.owner_email' => 'owner@support.test',
        ]);
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->owner = app(SupportDeskService::class)->ensureOwnerAccount();
        $this->adminHead = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();

        $campuses = Campus::query()->orderBy('id')->get();
        $this->campusA = $campuses->firstOrFail();
        $this->campusB = $campuses->count() > 1 ? $campuses->get(1) : $this->campusA;

        $this->teacherLive = (new User)->forceFill([
            'name' => '=SUM(1,2) Live Teacher',
            'email' => 'live.teacher@pcp.test',
            'phone' => '9888800001',
            'password' => Hash::make('StrongPass!1234'),
            'role' => UserRole::TEACHER,
            'campus_id' => $this->campusA->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $this->teacherLive->save();

        $this->teacherDormant = (new User)->forceFill([
            'name' => 'Dormant Teacher',
            'email' => 'dormant.teacher@pcp.test',
            'phone' => '9888800002',
            'password' => Hash::make('StrongPass!1234'),
            'role' => UserRole::TEACHER,
            'campus_id' => $this->campusB->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $this->teacherDormant->save();
    }

    public function test_analytics_endpoints_require_isolated_platform_owner(): void
    {
        $paths = [
            '/api/v1/support-desk/admin/analytics/overview',
            '/api/v1/support-desk/admin/analytics/users',
            "/api/v1/support-desk/admin/analytics/users/{$this->teacherLive->id}",
            '/api/v1/support-desk/admin/analytics/notifications',
            '/api/v1/support-desk/admin/analytics/export-csv?type=users',
        ];

        // Unauthenticated -> 401
        foreach ($paths as $path) {
            $this->getJson($path)->assertStatus(401);
        }

        // Non-owner roles -> 403
        $nonOwners = [
            $this->adminHead,
            $this->teacherLive,
            User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail(),
        ];

        foreach ($nonOwners as $actor) {
            Sanctum::actingAs($actor, [$actor->role->value]);
            foreach ($paths as $path) {
                $this->getJson($path)->assertStatus(403);
            }
        }

        // Owner cannot inspect PLATFORM_OWNER account via userDetail
        Sanctum::actingAs($this->owner, [UserRole::PLATFORM_OWNER->value]);
        $this->getJson("/api/v1/support-desk/admin/analytics/users/{$this->owner->id}")->assertStatus(403);
    }

    public function test_login_records_device_classified_events_and_owner_analytics_are_accurate_without_leaking_secrets(): void
    {
        // Login 1: Android WebView app UA
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8; wv) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
        ])->postJson('/api/v1/auth/login', [
            'identifier' => 'live.teacher@pcp.test',
            'password' => 'StrongPass!1234',
        ])->assertOk();

        // Login 2: Desktop Windows Chrome UA
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
        ])->postJson('/api/v1/auth/login', [
            'identifier' => 'live.teacher@pcp.test',
            'password' => 'StrongPass!1234',
        ])->assertOk();

        $this->assertDatabaseHas('user_login_events', [
            'user_id' => $this->teacherLive->id,
            'device_type' => 'ANDROID_APP',
            'device_label' => 'Android App',
        ]);
        $this->assertDatabaseHas('user_login_events', [
            'user_id' => $this->teacherLive->id,
            'device_type' => 'DESKTOP_WEB',
            'device_label' => 'Windows · Chrome',
        ]);

        // Seed FCM push subscription for live teacher (secret fields must NEVER appear in API JSON)
        $secretEndpoint = 'https://fcm.googleapis.com/fcm/send/SECRET_FCM_ENDPOINT_TOKEN_999';
        $secretPubKey = 'SECRET_PUBLIC_KEY_P256DH_999';
        $secretAuth = 'SECRET_AUTH_TOKEN_999';
        DB::table('push_subscriptions')->insert([
            'user_id' => $this->teacherLive->id,
            'endpoint' => $secretEndpoint,
            'endpoint_hash' => hash('sha256', $secretEndpoint),
            'public_key' => $secretPubKey,
            'auth_token' => $secretAuth,
            'content_encoding' => 'fcm',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14; wv)',
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Seed active session for live teacher (should mark live_now = true)
        DB::table('sessions')->insert([
            'id' => 'sess_live_test_123',
            'user_id' => $this->teacherLive->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14; wv)',
            'payload' => base64_encode('SECRET_SESSION_PAYLOAD_999'),
            'last_activity' => now()->getTimestamp(),
        ]);

        // Seed delivered & failed notifications + broadcast campaign
        DB::table('notification_logs')->insert([
            [
                'user_id' => $this->teacherLive->id,
                'channel' => 'WEB_PUSH',
                'event_type' => 'SLOT_CHANGED',
                'schedule_date' => Carbon::now('Asia/Kolkata')->toDateString(),
                'recipient' => $this->teacherLive->email,
                'title' => '=CMD|Class Moved',
                'body' => 'Moved to Room 204',
                'status' => 'SENT',
                'error_message' => null,
                'sent_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => $this->teacherDormant->id,
                'channel' => 'WHATSAPP',
                'event_type' => 'NOTICE_ISSUED',
                'schedule_date' => Carbon::now('Asia/Kolkata')->toDateString(),
                'recipient' => $this->teacherDormant->phone,
                'title' => 'Notice Issued',
                'body' => 'Please review notice',
                'status' => 'FAILED',
                'error_message' => 'Gateway rejected',
                'sent_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('custom_push_broadcasts')->insert([
            'created_by_user_id' => $this->adminHead->id,
            'campus_id' => $this->campusA->id,
            'title' => 'Morning Ops Alert',
            'body' => 'Check updated timings',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'NOW',
            'status' => 'SENT',
            'sent_at' => now(),
            'recipients_count' => 2,
            'push_attempted_count' => 2,
            'push_delivered_count' => 1,
            'fcm_configured' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->owner, [UserRole::PLATFORM_OWNER->value]);

        // 1. Overview API
        $today = Carbon::now('Asia/Kolkata')->toDateString();
        $overview = $this->getJson("/api/v1/support-desk/admin/analytics/overview?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.kpis.notifications_total', 2)
            ->assertJsonPath('data.kpis.notifications_delivered', 1)
            ->assertJsonPath('data.kpis.notifications_failed', 1)
            ->assertJsonPath('data.kpis.notifications_unique_recipients', 2)
            ->assertJsonPath('data.kpis.broadcasts_total', 1)
            ->assertJsonPath('data.kpis.login_events_in_range', 2);

        $this->assertGreaterThanOrEqual(1, (int) $overview->json('data.kpis.live_now_users'));
        $this->assertGreaterThanOrEqual(1, (int) $overview->json('data.kpis.app_installed_users'));
        $this->assertGreaterThanOrEqual(1, (int) $overview->json('data.kpis.push_on_users'));
        $this->assertGreaterThanOrEqual(1, (int) $overview->json('data.kpis.push_off_users'));

        // Wing filter works cleanly without SQL column errors (including teacher_notices / staff_notices)
        $this->getJson("/api/v1/support-desk/admin/analytics/overview?date_from={$today}&date_to={$today}&campus_id={$this->campusA->id}")
            ->assertOk()
            ->assertJsonPath('data.kpis.broadcasts_total', 1);

        // 2. Users API filters
        $liveRes = $this->getJson("/api/v1/support-desk/admin/analytics/users?date_from={$today}&date_to={$today}&login_status=LIVE_NOW")
            ->assertOk();
        $liveIds = collect($liveRes->json('data.users'))->pluck('id')->all();
        $this->assertContains($this->teacherLive->id, $liveIds);
        $this->assertNotContains($this->teacherDormant->id, $liveIds);
        $this->assertNotContains($this->owner->id, $liveIds);

        $pushOffRes = $this->getJson("/api/v1/support-desk/admin/analytics/users?date_from={$today}&date_to={$today}&push_status=PUSH_OFF")
            ->assertOk();
        $pushOffIds = collect($pushOffRes->json('data.users'))->pluck('id')->all();
        $this->assertContains($this->teacherDormant->id, $pushOffIds);
        $this->assertNotContains($this->teacherLive->id, $pushOffIds);

        // 3. User Detail API (assert ZERO secrets leaked!)
        $detailRes = $this->getJson("/api/v1/support-desk/admin/analytics/users/{$this->teacherLive->id}")
            ->assertOk();
        $rawDetail = (string) $detailRes->getContent();
        $this->assertStringNotContainsString($secretEndpoint, $rawDetail);
        $this->assertStringNotContainsString($secretPubKey, $rawDetail);
        $this->assertStringNotContainsString($secretAuth, $rawDetail);
        $this->assertStringNotContainsString('SECRET_SESSION_PAYLOAD_999', $rawDetail);
        $this->assertStringNotContainsString('"password"', $rawDetail);
        $this->assertCount(1, $detailRes->json('data.push_devices'));
        $this->assertCount(2, $detailRes->json('data.login_history'));
        $this->assertCount(1, $detailRes->json('data.recent_notifications'));

        // 4. Notifications API filters
        $this->getJson("/api/v1/support-desk/admin/analytics/notifications?date_from={$today}&date_to={$today}&channel=WHATSAPP&notif_status=FAILED")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.notifications.0.event_type', 'NOTICE_ISSUED');

        // 5. CSV Export with formula injection neutralization
        $usersCsvRes = $this->get("/api/v1/support-desk/admin/analytics/export-csv?type=users&date_from={$today}&date_to={$today}")
            ->assertOk();
        $usersCsv = $usersCsvRes->streamedContent();
        $this->assertStringContainsString("'=SUM(1,2) Live Teacher", $usersCsv);

        $notifsCsvRes = $this->get("/api/v1/support-desk/admin/analytics/export-csv?type=notifications&date_from={$today}&date_to={$today}")
            ->assertOk();
        $notifsCsv = $notifsCsvRes->streamedContent();
        $this->assertStringContainsString("'=CMD|Class Moved", $notifsCsv);

        $pushOffCsvRes = $this->get("/api/v1/support-desk/admin/analytics/export-csv?type=push_off&date_from={$today}&date_to={$today}")
            ->assertOk();
        $pushOffCsv = $pushOffCsvRes->streamedContent();
        $this->assertStringContainsString('Dormant Teacher', $pushOffCsv);
        $this->assertStringNotContainsString('live.teacher@pcp.test', $pushOffCsv);
    }
}
