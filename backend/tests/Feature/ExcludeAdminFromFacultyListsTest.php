<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\User;
use App\Services\ProfileDirectoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ExcludeAdminFromFacultyListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_and_platform_owner_linked_faculty_are_excluded_from_teacher_lists(): void
    {
        $campus = Campus::query()->create([
            'code' => 'T1',
            'name' => 'Test Campus',
            'short_name' => 'T1',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $superAdmin = User::factory()->create([
            'name' => 'Super Admin Person',
            'email' => 'pbb@pcp.edu',
            'phone' => '9999999901',
            'is_active' => true,
        ]);
        $superAdmin->role = UserRole::ADMIN_HEAD;
        $superAdmin->is_super_admin = true;
        $superAdmin->save();

        $adminLinkedFac = Faculty::query()->create([
            'user_id' => $superAdmin->id,
            'faculty_code' => 'ADM1',
            'name' => 'Super Admin Person',
            'subject' => 'Physics',
            'home_campus_id' => $campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        $platformOwner = User::factory()->create([
            'name' => 'Platform Owner Person',
            'email' => 'owner@pcp.edu',
            'phone' => '9999999902',
            'is_active' => true,
        ]);
        $platformOwner->role = UserRole::PLATFORM_OWNER;
        $platformOwner->save();

        $ownerLinkedFac = Faculty::query()->create([
            'user_id' => $platformOwner->id,
            'faculty_code' => 'OWN1',
            'name' => 'Platform Owner Person',
            'subject' => 'Math',
            'home_campus_id' => $campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        $teacherUser = User::factory()->create([
            'name' => 'Regular Teacher',
            'email' => 'teacher@pcp.edu',
            'phone' => '9999999903',
            'is_active' => true,
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $campus->id;
        $teacherUser->save();

        $regularFac = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'TCH1',
            'name' => 'Regular Teacher',
            'subject' => 'Chemistry',
            'home_campus_id' => $campus->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        Sanctum::actingAs($superAdmin);

        // 1. /meta/bootstrap faculty picker excludes Super Admin & Platform Owner
        $metaRes = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $metaIds = collect($metaRes->json('data.faculty'))->pluck('id')->all();
        $this->assertContains($regularFac->id, $metaIds);
        $this->assertNotContains($adminLinkedFac->id, $metaIds);
        $this->assertNotContains($ownerLinkedFac->id, $metaIds);

        // 2. /reports/overview faculty_options excludes Super Admin & Platform Owner
        $repRes = $this->getJson('/api/v1/reports/overview')->assertOk();
        $repIds = collect($repRes->json('data.faculty_options'))->pluck('id')->all();
        $this->assertContains($regularFac->id, $repIds);
        $this->assertNotContains($adminLinkedFac->id, $repIds);
        $this->assertNotContains($ownerLinkedFac->id, $repIds);

        // 3. /mail-admin/users-lookup faculty list excludes Super Admin & Platform Owner
        $mailRes = $this->getJson('/api/v1/mail-admin/users-lookup')->assertOk();
        $mailFacIds = collect($mailRes->json('data.faculty'))->pluck('id')->all();
        $this->assertContains($regularFac->id, $mailFacIds);
        $this->assertNotContains($adminLinkedFac->id, $mailFacIds);
        $this->assertNotContains($ownerLinkedFac->id, $mailFacIds);

        // 4. Direct Eloquent scope excludes both admin rows while keeping regular teacher
        $scopedIds = Faculty::query()->excludeAdminAccounts()->pluck('id')->all();
        $this->assertSame([$regularFac->id], $scopedIds);

        // 5. Profile directory TEACHER group excludes Super Admin & Platform Owner
        $dir = app(ProfileDirectoryService::class)->buildDirectoryPayload($superAdmin, ['role_group' => 'TEACHER']);
        $dirFacIds = collect($dir['profiles'])->pluck('faculty_id')->filter()->all();
        $this->assertContains($regularFac->id, $dirFacIds);
        $this->assertNotContains($adminLinkedFac->id, $dirFacIds);
        $this->assertNotContains($ownerLinkedFac->id, $dirFacIds);
    }
}
