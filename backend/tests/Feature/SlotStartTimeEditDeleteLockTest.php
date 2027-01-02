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

            // Admin editing/cancelling a started OCS slot requires a mandatory reason (>= 5 chars)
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
            ])->assertStatus(422)->assertJsonPath('code', 'CHANGE_REASON_REQUIRED');

            $this->deleteJson("/api/v1/ocs/slots/{$ocsSlotId}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'CANCELLATION_REASON_REQUIRED');

            // With a reason, Admin CAN edit a started OCS slot & Floor sees admin_change_note
            $this->putJson("/api/v1/ocs/slots/{$ocsSlotId}", [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'NEET-LOCK-ADMIN-EDITED',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '10:00',
                'end_time' => '11:00',
                'change_reason' => 'Batch merged live by AH',
            ])->assertOk()
                ->assertJsonPath('data.slot.last_change_note', 'Admin Edit: Batch merged live by AH');

            // Non-admin Scheduler is still strictly locked out of started slots (422 SLOT_ALREADY_STARTED)
            $scheduler = User::query()->create([
                'name' => 'Wing Scheduler',
                'email' => 'sched.lock@pcp.edu',
                'password' => bcrypt('Secret@2026'),
                'is_active' => true,
            ]);
            $scheduler->role = UserRole::SCHEDULER;
            $scheduler->campus_id = $this->campus->id;
            $scheduler->permissions = ['ocs_scheduler', 'faculty_dpr'];
            $scheduler->save();
            Sanctum::actingAs($scheduler, [UserRole::SCHEDULER->value]);

            $this->putJson("/api/v1/ocs/slots/{$ocsSlotId}", [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-05',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'SCHED-BLOCKED',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '10:00',
                'end_time' => '11:00',
                'change_reason' => 'Attempted scheduler edit',
            ])->assertStatus(422)->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            $this->deleteJson("/api/v1/ocs/slots/{$ocsSlotId}?reason=Attempted")
                ->assertStatus(422)
                ->assertJsonPath('code', 'SLOT_ALREADY_STARTED');

            // Admin cancelling a started OCS slot soft-archives to CANCELLED (never deletes row!)
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
            $this->deleteJson("/api/v1/ocs/slots/{$ocsSlotId}?reason=Teacher+emergency+leave")
                ->assertOk()
                ->assertJsonPath('action', 'CANCELLED');
            $this->assertDatabaseHas('ocs_slots', [
                'id' => $ocsSlotId,
                'status' => ScheduleStatus::CANCELLED->value,
                'last_change_note' => 'Cancelled: Teacher emergency leave',
            ]);

            // At 12:00 IST, manual DPR task also requires reason for Admin edit/cancel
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
            ])->assertStatus(422)->assertJsonPath('code', 'CHANGE_REASON_REQUIRED');

            $this->deleteJson("/api/v1/dpr-tasks/{$manualTaskId}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'CANCELLATION_REASON_REQUIRED');

            $this->deleteJson("/api/v1/dpr-tasks/{$manualTaskId}?reason=Merged+with+evening+session")
                ->assertOk()
                ->assertJsonPath('action', 'CANCELLED');
            $this->assertDatabaseHas('faculty_dpr_tasks', [
                'id' => $manualTaskId,
                'status' => ScheduleStatus::CANCELLED->value,
            ]);

            // Floor Person cannot log On Leave (CHHUTTI) or Cancelled (CANCELLED)
            $floorUser = User::query()->create([
                'name' => 'Floor Staff',
                'email' => 'floor.lock@pcp.edu',
                'password' => bcrypt('Secret@2026'),
                'is_active' => true,
            ]);
            $floorUser->role = UserRole::FLOOR_INCHARGE;
            $floorUser->campus_id = $this->campus->id;
            $floorUser->assigned_building_id = $this->building->id;
            $floorUser->permissions = ['floor_manager'];
            $floorUser->save();

            $liveTask = FacultyDprTask::query()->create([
                'schedule_date' => '2027-01-05',
                'faculty_id' => $this->faculty->id,
                'campus_id' => $this->campus->id,
                'credit_campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'FLOOR-TEST',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '12:00:00',
                'end_time' => '13:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);

            Sanctum::actingAs($floorUser, [UserRole::FLOOR_INCHARGE->value]);
            $this->postJson("/api/v1/floor/dpr-tasks/{$liveTask->id}/log", [
                'status' => 'CHHUTTI',
                'hui_activity' => 'AS_SCHEDULED',
            ])->assertStatus(422)->assertJsonPath('code', 'FLOOR_STATUS_RESTRICTED');

            $this->postJson("/api/v1/floor/dpr-tasks/{$liveTask->id}/log", [
                'status' => 'CANCELLED',
                'hui_activity' => 'AS_SCHEDULED',
            ])->assertStatus(422)->assertJsonPath('code', 'FLOOR_STATUS_RESTRICTED');

            // Admin marks slot CHHUTTI -> Floor sees read-only badge and cannot overwrite it
            MonitoringLog::query()->create([
                'dpr_task_id' => $liveTask->id,
                'logged_by_user_id' => $this->admin->id,
                'status' => 'CHHUTTI',
            ]);
            $floorQueue = $this->getJson('/api/v1/floor/queue?date=2027-01-05&include_completed=1')->assertOk();
            $floorRow = collect($floorQueue->json('data.tasks'))->firstWhere('id', $liveTask->id);
            $this->assertTrue((bool) $floorRow['is_admin_leave_or_cancelled']);
            $this->assertFalse((bool) $floorRow['can_floor_log']);

            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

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

    public function test_started_edit_and_cancel_reconcile_monitoring_credit_penalties_flags_dsp_floor_and_notifications(): void
    {
        try {
            Carbon::setTestNow(Carbon::create(2027, 1, 6, 10, 30, 0, 'Asia/Kolkata'));
            \App\Models\PenaltyRule::ensureDefaults();

            $userA = User::query()->create(['name' => 'Fac A User', 'email' => 'fa.rec@pcp.edu', 'password' => bcrypt('Secret@2026'), 'is_active' => true]);
            $userA->role = UserRole::TEACHER;
            $userA->save();
            $this->faculty->update(['user_id' => $userA->id]);

            $userB = User::query()->create(['name' => 'Fac B User', 'email' => 'fb.rec@pcp.edu', 'password' => bcrypt('Secret@2026'), 'is_active' => true]);
            $userB->role = UserRole::TEACHER;
            $userB->save();
            $facB = Faculty::query()->create([
                'faculty_code' => 'LCKB',
                'name' => 'Second Faculty',
                'subject' => 'Physics',
                'home_campus_id' => $this->campus->id,
                'user_id' => $userB->id,
                'visibility_mode' => 'GLOBAL',
            ]);

            $floorUser = User::query()->create(['name' => 'Floor Rec', 'email' => 'fl.rec@pcp.edu', 'password' => bcrypt('Secret@2026'), 'is_active' => true]);
            $floorUser->role = UserRole::FLOOR_INCHARGE;
            $floorUser->campus_id = $this->campus->id;
            $floorUser->assigned_building_id = $this->building->id;
            $floorUser->permissions = ['floor_manager'];
            $floorUser->save();

            // Create started published OCS slot 09:00-10:20 assigned to Faculty A
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
            $slot = \App\Models\OcsSlot::query()->create([
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-06',
                'weekday' => 3,
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'NEET-REC-1',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '09:00:00',
                'end_time' => '10:20:00',
                'duration_minutes' => 80,
                'day_rule' => 'DAILY',
                'source' => 'OCS_GRID',
                'status' => ScheduleStatus::PUBLISHED->value,
                'published_at' => now(),
            ]);
            $task = app(\App\Services\OcsToDprSyncService::class)->syncSlot($slot);
            $this->assertNotNull($task);

            // Floor logged HELD 09:12-10:20 (68m credit, 12m late) -> creates late flag & AUTO_LATE penalty for Fac A
            $log = MonitoringLog::query()->create([
                'dpr_task_id' => $task->id,
                'logged_by_user_id' => $floorUser->id,
                'status' => 'HELD',
                'hui_activity' => 'AS_SCHEDULED',
                'actual_in_time' => '09:12:00',
                'actual_out_time' => '10:20:00',
                'teacher_arrived_on_time' => false,
                'credit_faculty_id' => $this->faculty->id,
                'credit_minutes' => 68,
                'late_room_join_minutes' => 12,
            ]);
            app(\App\Services\PunctualityGovernanceService::class)->syncAndAlertForMonitoringLog($task->fresh(), $log, $this->admin);
            $this->assertDatabaseHas('faculty_penalty_entries', ['dpr_task_id' => $task->id, 'faculty_id' => $this->faculty->id, 'source' => 'AUTO_LATE', 'status' => 'PENDING_APPROVAL']);

            // Link DSP session to this task
            $plan = \App\Models\DspPlan::query()->create([
                'campus_id' => $this->campus->id,
                'batch_display' => 'NEET-REC-1',
                'subject' => 'Physics',
                'title' => 'Rec Plan',
                'start_date' => '2027-01-06',
                'total_lectures' => 1,
                'status' => 'ACTIVE',
                'default_minutes_per_lecture' => 80,
            ]);
            $lec = \App\Models\DspLecture::query()->create([
                'dsp_plan_id' => $plan->id,
                'lecture_no' => 1,
                'planned_day_index' => 1,
                'topic_name' => 'Optics',
                'planned_date' => '2027-01-06',
                'planned_end_date' => '2027-01-06',
                'planned_minutes' => 80,
                'status' => 'PENDING',
            ]);
            $eod = \App\Models\EodTeachingLog::query()->create([
                'dpr_task_id' => $task->id,
                'faculty_id' => $this->faculty->id,
                'eod_status' => 'COMPLETED',
                'topic_name' => 'Optics',
                'submitted_at' => now(),
            ]);
            app(\App\Services\DspTrackingEngineService::class)->syncSessionsFromEod($task, $eod, ['dsp_lecture_ids' => [$lec->id]], $userA);

            // Admin edits started slot: Faculty A -> Faculty B AND shortens 09:00-10:20 -> 09:00-09:40
            $this->putJson("/api/v1/ocs/slots/{$slot->id}", [
                'ocs_division_id' => $this->division->id,
                'schedule_date' => '2027-01-06',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'faculty_id' => $facB->id,
                'batch_display' => 'NEET-REC-1',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '09:00',
                'end_time' => '09:40',
                'change_reason' => 'Reassigned live and trimmed to 40m',
            ])->assertOk();

            // Credit reassigned to B & clamped to 28m (09:12-09:40), A's penalty waived & flag dismissed, B gets late penalty, DSP updated to B!
            $this->assertDatabaseHas('monitoring_logs', [
                'id' => $log->id,
                'credit_faculty_id' => $facB->id,
                'credit_minutes' => 28,
            ]);
            $this->assertDatabaseHas('faculty_penalty_entries', [
                'dpr_task_id' => $task->id,
                'faculty_id' => $this->faculty->id,
                'status' => 'WAIVED',
            ]);
            $this->assertDatabaseHas('faculty_penalty_entries', [
                'dpr_task_id' => $task->id,
                'faculty_id' => $facB->id,
                'status' => 'PENDING_APPROVAL',
            ]);
            $this->assertDatabaseHas('teacher_punctuality_flags', [
                'faculty_id' => $this->faculty->id,
                'flag_scope' => 'SINGLE_LATE',
                'status' => 'DISMISSED',
            ]);
            $this->assertDatabaseHas('dsp_lecture_sessions', [
                'dpr_task_id' => $task->id,
                'taught_by_faculty_id' => $facB->id,
            ]);

            // Now Admin cancels started slot -> MonitoringLog becomes CANCELLED/0m, B's penalty waived, Floor sees read-only Cancelled (Admin)!
            $this->deleteJson("/api/v1/ocs/slots/{$slot->id}?reason=Emergency+drill")
                ->assertOk()
                ->assertJsonPath('action', 'CANCELLED');

            $this->assertDatabaseHas('monitoring_logs', [
                'id' => $log->id,
                'status' => 'CANCELLED',
                'credit_minutes' => 0,
                'credit_faculty_id' => null,
            ]);
            $this->assertDatabaseHas('faculty_penalty_entries', [
                'dpr_task_id' => $task->id,
                'faculty_id' => $facB->id,
                'status' => 'WAIVED',
            ]);
            $this->assertDatabaseHas('dsp_lecture_sessions', [
                'dpr_task_id' => $task->id,
                'dpr_status_snapshot' => 'CANCELLED',
                'mismatch_flag' => true,
            ]);

            // Floor queue shows Cancelled (Admin) read-only badge (NOT hidden!) and does not count as overdue
            Sanctum::actingAs($floorUser, [UserRole::FLOOR_INCHARGE->value]);
            $qRes = $this->getJson('/api/v1/floor/queue?date=2027-01-06&include_completed=1')->assertOk();
            $row = collect($qRes->json('data.tasks'))->firstWhere('id', $task->id);
            $this->assertNotNull($row);
            $this->assertSame('CANCELLED', $row['task_status']);
            $this->assertTrue((bool) $row['is_admin_leave_or_cancelled']);
            $this->assertFalse((bool) $row['can_floor_log']);
            $this->assertSame('Cancelled: Emergency drill', $row['admin_change_note']);
            $this->assertSame(0, (int) $qRes->json('data.queue_summary.unsubmitted_overdue_count'));

            // Manual DPR started edit/cancel sends teacher notifications
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
            $manual = FacultyDprTask::query()->create([
                'schedule_date' => '2027-01-06',
                'faculty_id' => $facB->id,
                'campus_id' => $this->campus->id,
                'credit_campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'MANUAL-NOTIFY',
                'task_type' => 'DOUBT_CLEARING',
                'start_time' => '09:00:00',
                'end_time' => '10:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
                'source' => 'MANUAL_DPR',
            ]);
            $this->putJson("/api/v1/dpr-tasks/{$manual->id}", [
                'schedule_date' => '2027-01-06',
                'campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $this->room->id,
                'batch_display' => 'MANUAL-NOTIFY-UPD',
                'task_type' => 'DOUBT_CLEARING',
                'start_time' => '09:00',
                'end_time' => '09:45',
                'change_reason' => 'Shortened live doubt session',
            ])->assertOk();
            $this->assertDatabaseHas('notification_logs', [
                'user_id' => $userB->id,
                'event_type' => 'STARTED_SLOT_EDITED',
            ]);
            $this->deleteJson("/api/v1/dpr-tasks/{$manual->id}?reason=Students+released+early")->assertOk();
            $this->assertDatabaseHas('notification_logs', [
                'user_id' => $userB->id,
                'event_type' => 'STARTED_SLOT_CANCELLED',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
