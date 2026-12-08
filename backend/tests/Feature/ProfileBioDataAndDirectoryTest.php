<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProfileBioDataAndDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private User $adminUser;

    private User $floorUser;

    private User $teacherUser;

    private Faculty $rsz;

    private Faculty $standaloneFaculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road Campus',
            'short_name' => 'PaRC',
            'sort_order' => 1,
        ]);

        $this->adminUser = User::query()->create([
            'name' => 'Dr. Rakesh Kumar',
            'email' => 'rkr@pcp.edu',
            'phone' => '9829000001',
            'password' => 'Pcp@2026',
        ]);
        $this->adminUser->role = UserRole::ADMIN_HEAD;
        $this->adminUser->campus_id = $this->parc->id;
        $this->adminUser->employee_code = 'EMP-0001';
        $this->adminUser->department = 'Academic Administration';
        $this->adminUser->qualification = 'Ph.D. Physics';
        $this->adminUser->city = 'Sikar';
        $this->adminUser->save();

        $this->floorUser = User::query()->create([
            'name' => 'PaRC Floor Incharge',
            'email' => 'floor.parc@pcp.edu',
            'phone' => '9829000002',
            'password' => 'Pcp@2026',
        ]);
        $this->floorUser->role = UserRole::FLOOR_INCHARGE;
        $this->floorUser->campus_id = $this->parc->id;
        $this->floorUser->employee_code = 'FLR-PARC-01';
        $this->floorUser->department = 'Floor & House Operations';
        $this->floorUser->city = 'Sikar';
        $this->floorUser->save();

        $this->teacherUser = User::query()->create([
            'name' => 'Mr. Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'phone' => '9829000099',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Mr. Rajendra Sewada',
            'subject' => 'Biology',
            'department' => 'NEET Biology',
            'phone' => '9829000099',
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $this->parc->id,
            'designation' => 'Senior Faculty',
            'qualification' => 'M.Sc. Botany',
            'experience_years' => 11,
            'default_shift_start' => '07:00:00',
            'default_shift_end' => '17:30:00',
            'min_daily_duty_minutes' => 480,
            'address' => '21 Piprali Road, Sikar',
            'city' => 'Sikar',
        ]);

        FacultyCampusAssignment::query()->create([
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'division' => 'PARC_NEET',
            'is_primary' => true,
        ]);

        $this->standaloneFaculty = Faculty::query()->create([
            'emp_code' => '9401',
            'faculty_code' => 'PMP',
            'name' => 'Mr. Pooran Mal Meena',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'designation' => 'Faculty',
            'address' => 'Confidential Home Street 44',
            'city' => 'Sikar',
        ]);
    }

    public function test_teacher_profile_endpoint_and_self_biodata_edit_syncs_user_and_faculty(): void
    {
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        $meRes = $this->getJson('/api/v1/profile');
        $meRes->assertOk()
            ->assertJsonPath('data.profile.faculty_code', 'RSZ')
            ->assertJsonPath('data.profile.emp_code', '9322')
            ->assertJsonPath('data.profile.qualification', 'M.Sc. Botany')
            ->assertJsonPath('data.profile.address', '21 Piprali Road, Sikar')
            ->assertJsonPath('data.profile.can_edit', true);

        // Self update (attempts to pass employee_code should be ignored for non-admin)
        $updateRes = $this->putJson('/api/v1/profile', [
            'name' => 'Mr. Rajendra Sewada',
            'qualification' => 'M.Sc. Botany, NET-JRF',
            'experience_years' => 12,
            'blood_group' => 'O+',
            'emergency_contact_name' => 'Suresh Sewada',
            'emergency_contact_phone' => '9829011122',
            'address' => '45 Palwas Campus Quarters',
            'city' => 'Sikar',
            'bio_notes' => 'NEET Botany Lead & Academic Mentor',
            'employee_code' => 'HACK-9999',
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.profile.qualification', 'M.Sc. Botany, NET-JRF')
            ->assertJsonPath('data.profile.experience_years', 12)
            ->assertJsonPath('data.profile.blood_group', 'O+')
            ->assertJsonPath('data.profile.emp_code', '9322');

        $this->assertDatabaseHas('faculty', [
            'id' => $this->rsz->id,
            'qualification' => 'M.Sc. Botany, NET-JRF',
            'blood_group' => 'O+',
            'emp_code' => '9322',
        ]);

        // Verify Teacher Schedule endpoint also carries complete bio-data profile
        $schedRes = $this->getJson('/api/v1/teacher/schedule?date=2026-12-08');
        $schedRes->assertOk()
            ->assertJsonPath('data.profile.qualification', 'M.Sc. Botany, NET-JRF')
            ->assertJsonPath('data.profile.blood_group', 'O+');
    }

    public function test_directory_lists_all_roles_and_enforces_privacy_and_admin_update(): void
    {
        // Teacher sees all 4 profiles (Admin, Floor, RSZ, standalone PMP), with private address masked for peers
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);

        $dirRes = $this->getJson('/api/v1/profiles');
        $dirRes->assertOk()
            ->assertJsonPath('data.counts.ALL', 4)
            ->assertJsonPath('data.counts.ADMIN_HEAD', 1)
            ->assertJsonPath('data.counts.FLOOR_INCHARGE', 1)
            ->assertJsonPath('data.counts.TEACHER', 2);

        $profiles = collect($dirRes->json('data.profiles'));
        $pmp = $profiles->firstWhere('faculty_code', 'PMP');
        $rsz = $profiles->firstWhere('faculty_code', 'RSZ');
        $floor = $profiles->firstWhere('role', 'FLOOR_INCHARGE');

        $this->assertNotNull($pmp);
        $this->assertNotNull($floor);
        $this->assertNull($pmp['address']); // Private peer address hidden from Teacher
        $this->assertSame('21 Piprali Road, Sikar', $rsz['address']); // Own address visible

        // Teacher cannot edit another user's profile
        $this->putJson("/api/v1/profiles/user/{$this->floorUser->id}", [
            'qualification' => 'Unauthorized',
        ])->assertStatus(403);

        // Floor Incharge also accesses /profile and /profiles cleanly
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('data.profile.role', 'FLOOR_INCHARGE')
            ->assertJsonPath('data.profile.employee_code', 'FLR-PARC-01');

        // Admin can see private address and edit any staff/faculty bio-data
        Sanctum::actingAs($this->adminUser, [UserRole::ADMIN_HEAD->value]);
        $adminDir = $this->getJson('/api/v1/profiles?search=PMP')->assertOk();
        $this->assertSame('Confidential Home Street 44', $adminDir->json('data.profiles.0.address'));

        $this->putJson("/api/v1/profiles/faculty/{$this->standaloneFaculty->id}", [
            'qualification' => 'B.Tech IIT Delhi',
            'experience_years' => 9,
            'employee_code' => '9401-A',
        ])
            ->assertOk()
            ->assertJsonPath('data.profile.qualification', 'B.Tech IIT Delhi')
            ->assertJsonPath('data.profile.emp_code', '9401-A');
    }
}
