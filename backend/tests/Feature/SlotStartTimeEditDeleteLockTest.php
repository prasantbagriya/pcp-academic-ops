<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SlotStartTimeEditDeleteLockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $campus;

    private Building $building;

    private Room $room;

    private OcsDivision $division;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'LOCKW',
            'name' => 'Lock Wing',
            'short_name' => 'LW',
            'is_active' => true,
        ]);

        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'LB1',
            'name' => 'Lock Building',
            'stream' => 'NEET',
            'is_active' => true,
        ]);

        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => 'L-101',
            'room_type' => 'CLASSROOM',
            'is_active' => true,
        ]);

        $this->division = OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'LOCK_NEET',
            'name' => 'Lock NEET',
            'stream' => 'NEET',
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super.lock@pcp.edu',
            'password' => bcrypt('Secret@2026'),
            'is_active' => true,
        ]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->save();

        $this->faculty = Faculty::query()->create([
            'faculty_code' => 'LCKF',
            'name' => 'Lock Test Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'GLOBAL',
        ]);
    }

    public function test_admin_can_edit_and_delete_before_class_start_and_is_blocked_at_start_time(): void
    {
        try {
            Carbon::setTestNow(Carbon::create(2027, 1, 5, 9, 59, 0, 'Asia/Kolkata'));
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

            // Create OCS slot at 10:00-11:00 IST (starts in 1 minute)
            $createOcs = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'NEET-LOCK-1',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])->assertCreated();
            $ocsSlotId = (int) $createOcs->json('data.slot.id');

            // Create manual DPR slot at 12:00-13:00 IST
            $createManual = $this->postJson("/api/v1/faculty/{$this->faculty->id}/dpr-tasks", [
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'MANUAL-LOCK-1',
                'task_type' => 'DOUBT_CLEARING',
                'start_time' => '12:00',
                'end_time' => '13:00',
            ])->assertCreated();
            $manualTaskId = (int) $createManual->json('data.id');

            // Before start: API payloads expose has_started = false
            $matrixBefore = $this->getJson("/api/v1/ocs/matrix?division_id={$this->division->id}&date=2027-01-05")->assertOk();
            $this->assertFalse((bool) collect($matrixBefore->json('data.slots'))->firstWhere('id', $ocsSlotId)['has_started']);

            $dprBefore = $this->getJson("/api/v1/faculty/{$this->faculty->id}/dpr?date=2027-01-05")->assertOk();
            $this->assertFalse((bool) collect($dprBefore->json('data.tasks'))->firstWhere('ocs_slot_id', $ocsSlotId)['has_started']);

            // Before start: Admin CAN edit both OCS and manual slots
            $this->putJson("/api/v1/ocs/slots/{$ocsSlotId}", [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'NEET-LOCK-UPDATED',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])->assertOk();

            $this->putJson("/api/v1/dpr-tasks/{$manualTaskId}", [
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'MANUAL-LOCK-UPDATED',
                'task_type' => 'DOUBT_CLEARING',
                'start_time' => '12:00',
                'end_time' => '13:00',
            ])->assertOk();

            // Advance clock to exact start time (10:00 IST): OCS slot is now LOCKED, manual (12:00) is still editable
            Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0, 'Asia/Kolkata'));

            $matrixStarted = $this->getJson("/api/v1/ocs/matrix?division_id={$this->division->id}&date=2027-01-05")->assertOk();
            $this->assertTrue((bool) collect($matrixStarted->json('data.slots'))->firstWhere('id', $ocsSlotId)['has_started']);

            $upcomingStarted = $this->getJson("/api/v1/faculty/{$this->faculty->id}/upcoming-schedule?date_from=2027-01-05&date_to=2027-01-05")->assertOk();
            $dayTasks = collect($upcomingStarted->json('data.days.0.tasks'));
            $this->assertTrue((bool) $dayTasks->firstWhere('ocs_slot_id', $ocsSlotId)['has_started']);
            $this->assertFalse((bool) $dayTasks->firstWhere('id', $manualTaskId)['has_started']);

            // Even Super Admin cannot edit or delete OCS slot once class starts
            $this->putJson("/api/v1/ocs/slots/{$ocsSlotId}", [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'SHOULD-BLOCK',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])->assertStatus(422)->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            $this->deleteJson("/api/v1/ocs/slots/{$ocsSlotId}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            // At 12:00 IST, manual DPR task also locks for edit and delete
            Carbon::setTestNow(Carbon::create(2027, 1, 5, 12, 0, 0, 'Asia/Kolkata'));

            $this->putJson("/api/v1/dpr-tasks/{$manualTaskId}", [
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'SHOULD-BLOCK-MANUAL',
                'task_type' => 'DOUBT_CLEARING',
                'start_time' => '12:00',
                'end_time' => '13:00',
            ])->assertStatus(422)->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            $this->deleteJson("/api/v1/dpr-tasks/{$manualTaskId}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            // Future slot (14:00) can still be deleted before start, unless historical monitoring exists
            $futureClean = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'FUTURE-CLEAN',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '14:00',
                'end_time' => '15:00',
            ])->assertCreated();
            $futureCleanId = (int) $futureClean->json('data.slot.id');

            $this->deleteJson("/api/v1/ocs/slots/{$futureCleanId}")->assertOk();
            $this->assertDatabaseMissing('ocs_slots', ['id' => $futureCleanId]);

            $futureWithLog = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'FUTURE-LOGGED',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '15:30',
                'end_time' => '16:30',
                'status' => ScheduleStatus::PUBLISHED->value,
            ])->assertCreated();
            $futureWithLogId = (int) $futureWithLog->json('data.slot.id');
            $linkedTask = FacultyDprTask::query()->where('ocs_slot_id', $futureWithLogId)->firstOrFail();
            MonitoringLog::query()->create([
                'dpr_task_id' => $linkedTask->id,
                'logged_by_user_id' => $this->admin->id,
                'status' => 'HELD',
            ]);

            $matrixHist = $this->getJson("/api/v1/ocs/matrix?division_id={$this->division->id}&date=2027-01-05")->assertOk();
            $this->assertTrue((bool) collect($matrixHist->json('data.slots'))->firstWhere('id', $futureWithLogId)['has_historical_records']);

            $this->deleteJson("/api/v1/ocs/slots/{$futureWithLogId}")->assertStatus(422);
            $this->assertDatabaseHas('ocs_slots', ['id' => $futureWithLogId]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
