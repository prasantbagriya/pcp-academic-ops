<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\ClashDetectionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SmdpMultiTeacherRoomTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private Building $building;

    private Room $classroom;

    private OcsDivision $division;

    private Faculty $fac1;

    private Faculty $fac2;

    private Faculty $fac3;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2027, 1, 4, 8, 0, 0, 'Asia/Kolkata'));
        RoomType::ensureDefaults();
        TaskTypeOption::ensureDefaults();

        $this->campus = Campus::query()->create([
            'code' => 'PB',
            'name' => 'PB Wing',
            'short_name' => 'PB',
            'is_active' => true,
        ]);
        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PB_MAIN',
            'name' => 'PB Main',
            'is_active' => true,
        ]);
        $this->classroom = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => 'PB-101',
            'room_type' => 'CLASSROOM',
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);
        $this->division = OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PB_NEET',
            'name' => 'PB NEET',
            'is_active' => true,
        ]);

        $this->fac1 = Faculty::query()->create([
            'faculty_code' => 'SM1',
            'name' => 'Teacher One',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);
        $this->fac2 = Faculty::query()->create([
            'faculty_code' => 'SM2',
            'name' => 'Teacher Two',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);
        $this->fac3 = Faculty::query()->create([
            'faculty_code' => 'SM3',
            'name' => 'Teacher Three',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);

        $this->admin = User::query()->forceCreate([
            'name' => 'Super Admin',
            'email' => 'admin@pcp.edu',
            'phone' => '9876543210',
            'password' => Hash::make('Password#12345'),
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ]);
    }

    public function test_multiple_teachers_can_be_allotted_smdp_in_same_exclusive_room_without_clash(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ([$this->fac1, $this->fac2, $this->fac3] as $fac) {
            $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-04',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->classroom->id,
                'faculty_id' => $fac->id,
                'batch_display' => 'SMDP-TEAM',
                'task_type' => 'SMDP',
                'start_time' => '09:00',
                'end_time' => '10:30',
            ])->assertCreated();
        }

        // Also allow an unassigned SMDP slot in the exact same room & window
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => null,
            'batch_display' => 'SMDP-TEAM',
            'task_type' => 'SMDP',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertCreated();

        $summary = app(ClashDetectionService::class)->recomputeForDate('2027-01-04');
        $this->assertSame(0, $summary['fac_clash_tasks']);
        $this->assertSame(0, $summary['room_clash_tasks']);
        $this->assertSame(0, $summary['batch_clash_tasks']);
        $this->assertSame(0, $summary['unassigned_clash_slots']);

        $this->assertSame(
            0,
            FacultyDprTask::query()
                ->where('has_room_clash', true)
                ->orWhere('has_batch_clash', true)
                ->orWhere('has_fac_clash', true)
                ->count()
        );
    }

    public function test_same_teacher_double_booking_and_offline_class_room_clash_remain_blocked(): void
    {
        Sanctum::actingAs($this->admin);

        // First SMDP slot for Teacher 1 in PB-101
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac1->id,
            'task_type' => 'SMDP',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertCreated();

        // Same teacher overlapping SMDP slot MUST still be blocked (409 faculty clash)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac1->id,
            'task_type' => 'SMDP',
            'start_time' => '09:30',
            'end_time' => '11:00',
        ])->assertStatus(409);

        // Different teacher booking OFFLINE_CLASS in the same exclusive room MUST still clash (409)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac2->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:30',
        ])->assertStatus(409);

        // Dry-run overlap prediction for another SMDP teacher in the same room reports 0 room/batch clash
        $pred = app(ClashDetectionService::class)->predictDryRunOverlaps('2027-01-04', [
            [
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->classroom->id,
                'faculty_id' => $this->fac3->id,
                'batch_display' => 'SMDP-TEAM',
                'task_type' => 'SMDP',
                'start_time' => '09:00',
                'end_time' => '10:30',
            ],
        ]);
        $this->assertFalse($pred['has_clash']);
        $this->assertSame(0, $pred['room_clash_tasks']);
        $this->assertSame(0, $pred['batch_clash_tasks']);
    }

    public function test_multiple_doubt_clearing_and_mixed_smdp_slots_share_any_room_without_clash(): void
    {
        Sanctum::actingAs($this->admin);

        // Two teachers on DOUBT_CLEARING + one teacher on SMDP in the same exclusive classroom & same batch_display
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac1->id,
            'batch_display' => 'NEET-DC',
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac2->id,
            'batch_display' => 'NEET-DC',
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac3->id,
            'batch_display' => 'NEET-DC',
            'task_type' => 'SMDP',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertCreated();

        // Same teacher overlapping DOUBT_CLEARING must STILL be blocked (409)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $this->fac1->id,
            'batch_display' => 'NEET-DC',
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '11:30',
            'end_time' => '13:00',
        ])->assertStatus(409);

        // Fixed DOUBT_HALL and SMTP room types stay non-exclusive (shared)
        $this->assertSame(
            0,
            RoomType::query()->whereIn('code', ['DOUBT_HALL', 'SMTP'])->where('is_exclusive', true)->count()
        );

        $summary = app(ClashDetectionService::class)->recomputeForDate('2027-01-04');
        $this->assertSame(0, $summary['fac_clash_tasks']);
        $this->assertSame(0, $summary['room_clash_tasks']);
        $this->assertSame(0, $summary['batch_clash_tasks']);

        // Regular OFFLINE_CLASS in the same exclusive classroom at 11:00–12:30 must STILL clash (409)
        $fac4 = Faculty::query()->create([
            'faculty_code' => 'CL4',
            'name' => 'Teacher Four',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => '2027-01-04',
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->classroom->id,
            'faculty_id' => $fac4->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ])->assertStatus(409);
    }
}
