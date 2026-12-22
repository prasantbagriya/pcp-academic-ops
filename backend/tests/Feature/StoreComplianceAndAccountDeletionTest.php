<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StoreComplianceAndAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_deletion_request_workflow_preserves_data_and_blocks_duplicates(): void
    {
        $teacher = User::query()->create([
            'name' => 'Demo Teacher',
            'email' => 'demo.del@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->save();

        $superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super.del@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $superAdmin->role = UserRole::ADMIN_HEAD;
        $superAdmin->is_super_admin = true;
        $superAdmin->save();

        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/profile/deletion-request')
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->postJson('/api/v1/profile/deletion-request', [
            'reason' => 'No longer working here',
            'requested_via' => 'WEB_PORTAL',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.requested_via', 'WEB_PORTAL');

        // Duplicate pending request is blocked cleanly.
        $this->postJson('/api/v1/profile/deletion-request', [
            'reason' => 'Duplicate request',
        ])->assertStatus(422);

        // User row stays intact (soft request workflow per DB protection policy).
        $this->assertDatabaseHas('users', ['id' => $teacher->id]);
        $this->assertSame(1, AccountDeletionRequest::query()->where('user_id', $teacher->id)->count());

        // Teacher cannot list all deletion requests.
        $this->getJson('/api/v1/admin/deletion-requests')->assertStatus(403);

        // Wing-scoped Academic Head cannot view cross-wing deletion requests either.
        $academicHead = User::query()->create([
            'name' => 'Wing Academic Head',
            'email' => 'ah.del@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $academicHead->role = UserRole::ACADEMIC_HEAD;
        $academicHead->is_super_admin = false;
        $academicHead->permissions = ['user_access_management'];
        $academicHead->save();

        Sanctum::actingAs($academicHead);
        $this->getJson('/api/v1/admin/deletion-requests')->assertStatus(403);

        // Super Admin can inspect pending deletion requests.
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/admin/deletion-requests')
            ->assertOk()
            ->assertJsonPath('data.0.user_email', 'demo.del@pcp.edu')
            ->assertJsonPath('data.0.status', 'PENDING');
    }

    public function test_well_known_endpoints_return_404_when_unset_and_valid_json_when_configured(): void
    {
        config([
            'services.firebase.android_package_name' => 'scheduler.app',
            'services.firebase.ios_bundle_id' => 'scheduler.app',
            'services.mobile_app.android_sha256_fingerprints' => [],
            'services.mobile_app.apple_team_id' => '',
        ]);

        $this->get('/.well-known/assetlinks.json')->assertStatus(404)->assertJsonPath('configured', false);
        $this->get('/.well-known/apple-app-site-association')->assertStatus(404)->assertJsonPath('configured', false);

        config([
            'services.mobile_app.android_sha256_fingerprints' => ['AA:BB:CC:DD'],
            'services.mobile_app.apple_team_id' => 'TEAM123456',
        ]);

        $this->get('/.well-known/assetlinks.json')
            ->assertOk()
            ->assertJsonPath('0.target.package_name', 'scheduler.app')
            ->assertJsonPath('0.target.sha256_cert_fingerprints.0', 'AA:BB:CC:DD');

        $this->get('/.well-known/apple-app-site-association')
            ->assertOk()
            ->assertJsonPath('applinks.details.0.appID', 'TEAM123456.scheduler.app');
    }
}
