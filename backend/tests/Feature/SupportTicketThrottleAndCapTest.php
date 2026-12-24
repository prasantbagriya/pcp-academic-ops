<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SupportTicketThrottleAndCapTest extends TestCase
{
    use RefreshDatabase;

    public function test_must_change_password_user_is_capped_at_2mb_and_strictly_throttled(): void
    {
        Storage::fake('local');
        $campus = Campus::query()->create(['code' => 'SUPC', 'name' => 'Support Cap Campus', 'short_name' => 'SC', 'sort_order' => 1]);

        $flagged = new User([
            'name' => 'Flagged User',
            'email' => 'flagged.sup@pcp.local',
            'password' => Hash::make('Legacy8!'),
        ]);
        $flagged->role = UserRole::TEACHER;
        $flagged->campus_id = $campus->id;
        $flagged->is_active = true;
        $flagged->must_change_password = true;
        $flagged->save();

        $normal = new User([
            'name' => 'Normal User',
            'email' => 'normal.sup@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $normal->role = UserRole::TEACHER;
        $normal->campus_id = $campus->id;
        $normal->is_active = true;
        $normal->must_change_password = false;
        $normal->save();

        $flaggedToken = $flagged->createToken('flagged')->plainTextToken;
        $normalToken = $normal->createToken('normal')->plainTextToken;

        $oversizedForFlagged = UploadedFile::fake()->image('big.png')->size(2500);

        // Flagged user cannot exceed 2048 KB screenshot limit
        $this->withHeader('Authorization', "Bearer {$flaggedToken}")
            ->post('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Big screenshot from flagged account',
                'screenshot' => $oversizedForFlagged,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['screenshot']);

        // 2 more valid requests pass (total 3/min hits limiter bucket), 4th returns 429
        $this->withHeader('Authorization', "Bearer {$flaggedToken}")
            ->postJson('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Ticket 2',
            ])->assertCreated();

        $this->withHeader('Authorization', "Bearer {$flaggedToken}")
            ->postJson('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Ticket 3',
            ])->assertCreated();

        $this->withHeader('Authorization', "Bearer {$flaggedToken}")
            ->postJson('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Ticket 4 should throttle',
            ])->assertStatus(429);

        $this->app['auth']->forgetGuards();

        // Normal authenticated user can still upload 2500 KB (<5120 KB) and submit >3/min, then hits 429 on 11th
        $this->withHeader('Authorization', "Bearer {$normalToken}")
            ->post('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Normal 2.5MB upload',
                'screenshot' => UploadedFile::fake()->image('normal-big.png')->size(2500),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        for ($i = 2; $i <= 10; $i++) {
            $this->withHeader('Authorization', "Bearer {$normalToken}")
                ->postJson('/api/v1/support-desk/tickets', [
                    'source_type' => 'RUNTIME_BUG',
                    'error_title' => "Normal ticket {$i}",
                ])->assertCreated();
        }

        $this->withHeader('Authorization', "Bearer {$normalToken}")
            ->postJson('/api/v1/support-desk/tickets', [
                'source_type' => 'RUNTIME_BUG',
                'error_title' => 'Normal ticket 11 should throttle',
            ])->assertStatus(429);
    }
}
