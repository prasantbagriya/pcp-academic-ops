<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\CustomPushBroadcast;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CustomPushBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_custom_push_broadcast_wing_isolation_schedule_and_dispatch(): void
    {
        $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road Campus', 'short_name' => 'PARC']);
        $wingB = Campus::query()->create(['code' => 'JEC', 'name' => 'JEC Campus', 'short_name' => 'JEC']);

        $adminA = User::query()->create([
            'name' => 'Wing A Admin',
            'email' => 'winga.push@example.com',
            'password' => Hash::make('password123'),
        ]);
        $adminA->role = UserRole::SCHEDULER;
        $adminA->campus_id = $wingA->id;
        $adminA->permissions = ['notices_dispatch', 'ocs_scheduler'];
        $adminA->is_active = true;
        $adminA->save();

        $teacherA = User::query()->create([
            'name' => 'Teacher A',
            'email' => 'teachera.push@example.com',
            'password' => Hash::make('password123'),
        ]);
        $teacherA->role = UserRole::TEACHER;
        $teacherA->campus_id = $wingA->id;
        $teacherA->is_active = true;
        $teacherA->save();

        $teacherB = User::query()->create([
            'name' => 'Teacher B',
            'email' => 'teacherb.push@example.com',
            'password' => Hash::make('password123'),
        ]);
        $teacherB->role = UserRole::TEACHER;
        $teacherB->campus_id = $wingB->id;
        $teacherB->is_active = true;
        $teacherB->save();

        // Wing A Admin cannot broadcast to Wing B or pick Teacher B
        Sanctum::actingAs($adminA);
        $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingB->id,
            'title' => 'Blocked Cross Wing',
            'body' => 'Should fail',
            'category' => 'URGENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'NOW',
        ])->assertForbidden();

        $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Blocked User',
            'body' => 'Should fail',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'SELECTED_USERS',
            'target_user_ids' => [$teacherB->id],
            'dispatch_mode' => 'NOW',
        ])->assertForbidden();

        // Immediate broadcast reaches only Wing A users (Admin A + Teacher A = 2)
        $resNow = $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Wing A Assembly',
            'body' => 'Assemble at 07:45 AM sharp.',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ROLES',
            'target_roles' => ['TEACHER'],
            'dispatch_mode' => 'NOW',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'SENT')
            ->assertJsonPath('data.recipients_count', 1);

        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $teacherA->id,
            'title' => 'Wing A Assembly',
        ]);
        $this->assertDatabaseMissing('notification_logs', [
            'user_id' => $teacherB->id,
            'title' => 'Wing A Assembly',
        ]);

        // Scheduled broadcast -> due command dispatches cleanly
        $schedId = (int) $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Scheduled Reminder',
            'body' => 'Submit EOD before 11 PM.',
            'category' => 'REMINDER',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'SCHEDULED',
            'scheduled_date' => now('Asia/Kolkata')->addDay()->toDateString(),
            'scheduled_time' => '21:00',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->json('data.id');

        CustomPushBroadcast::query()->where('id', $schedId)->update(['scheduled_for' => now()->subMinute()]);
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();
        $this->assertSame('SENT', CustomPushBroadcast::query()->find($schedId)?->status);

        // Cancel test
        $cancelId = (int) $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'To Cancel',
            'body' => 'Draft',
            'category' => 'MEETING',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'SCHEDULED',
            'scheduled_date' => now('Asia/Kolkata')->addDays(2)->toDateString(),
            'scheduled_time' => '10:00',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/broadcasts/{$cancelId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        // Reject invalid arbitrary target_url
        $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Bad URL',
            'body' => 'Should fail',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ROLES',
            'target_roles' => ['TEACHER'],
            'target_url' => '/random-fake-page',
            'dispatch_mode' => 'NOW',
        ])->assertStatus(422);

        // Role-safe fallback: sending /ca to TEACHER safely routes tap to /teacher
        $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Safe Tap Routing',
            'body' => 'Check fallback.',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ROLES',
            'target_roles' => ['TEACHER'],
            'target_url' => '/ca',
            'dispatch_mode' => 'NOW',
        ])->assertCreated();
        $safeLog = \App\Models\NotificationLog::query()
            ->where('user_id', $teacherA->id)
            ->where('title', 'Safe Tap Routing')
            ->first();
        $this->assertSame('/teacher', $safeLog?->payload['url'] ?? null);

        // PLATFORM_OWNER must be excluded from ALL_WING operational broadcasts
        $platformOwner = User::query()->create([
            'name' => 'Platform Owner',
            'email' => 'owner.push@example.com',
            'password' => Hash::make('password123'),
        ]);
        $platformOwner->role = UserRole::PLATFORM_OWNER;
        $platformOwner->campus_id = $wingA->id;
        $platformOwner->is_active = true;
        $platformOwner->save();

        $this->postJson('/api/v1/broadcasts', [
            'campus_id' => $wingA->id,
            'title' => 'Exclude Owner Test',
            'body' => 'Operational message.',
            'category' => 'ANNOUNCEMENT',
            'target_mode' => 'ALL_WING',
            'dispatch_mode' => 'NOW',
        ])->assertCreated()
            ->assertJsonPath('data.recipients_count', 2);

        $this->assertDatabaseMissing('notification_logs', [
            'user_id' => $platformOwner->id,
            'title' => 'Exclude Owner Test',
        ]);

        $this->assertNotEmpty($resNow->json('data.id'));
    }
}
