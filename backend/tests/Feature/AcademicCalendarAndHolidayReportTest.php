<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AcademicCalendarAndHolidayReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_range_edit_soft_archive_wing_rbac_holiday_lock_and_leave_report(): void
    {
        $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PARC', 'sort_order' => 1]);
        $wingB = Campus::query()->create(['code' => 'JEC', 'name' => 'JEC Wing', 'short_name' => 'JEC', 'sort_order' => 2]);
        $bldA = Building::query()->create(['campus_id' => $wingA->id, 'code' => 'BA', 'name' => 'Block A']);
        $roomA = Room::query()->create(['campus_id' => $wingA->id, 'building_id' => $bldA->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);

        $super = User::query()->create(['name' => 'Super AH', 'email' => 'ah.cal@example.com', 'password' => Hash::make('Pcp@2026')]);
        $super->role = UserRole::ADMIN_HEAD;
        $super->is_super_admin = true;
        $super->is_active = true;
        $super->save();

        $wingAdminA = User::query()->create(['name' => 'Wing A Scheduler', 'email' => 'wsa.cal@example.com', 'password' => Hash::make('Pcp@2026')]);
        $wingAdminA->role = UserRole::SCHEDULER;
        $wingAdminA->campus_id = $wingA->id;
        $wingAdminA->permissions = ['ocs_scheduler', 'reports_all_faculty'];
        $wingAdminA->is_active = true;
        $wingAdminA->save();

        $teacherUserA = User::query()->create(['name' => 'Teacher A', 'email' => 'ta.cal@example.com', 'password' => Hash::make('Pcp@2026')]);
        $teacherUserA->role = UserRole::TEACHER;
        $teacherUserA->campus_id = $wingA->id;
        $teacherUserA->is_active = true;
        $teacherUserA->save();

        $facA = Faculty::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_code' => 'FA1',
            'name' => 'Teacher Alpha',
            'subject' => 'Physics',
            'home_campus_id' => $wingA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        // Pre-existing schedule on 2026-12-20 (MUST NEVER be deleted when holiday is declared!)
        $existingSlot = OcsSlot::query()->create([
            'schedule_date' => '2026-12-20',
            'weekday' => 7,
            'campus_id' => $wingA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'faculty_id' => $facA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'execution_campus_id' => $wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $existingTask = FacultyDprTask::query()->create([
            'ocs_slot_id' => $existingSlot->id,
            'schedule_date' => '2026-12-20',
            'faculty_id' => $facA->id,
            'campus_id' => $wingA->id,
            'credit_campus_id' => $wingA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // Wing A Admin cannot create Global or Wing B holidays
        Sanctum::actingAs($wingAdminA);
        $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => '2026-12-20',
            'campus_id' => null,
            'day_type' => 'HOLIDAY',
            'title' => 'Blocked Global',
        ])->assertForbidden();

        $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => '2026-12-20',
            'campus_id' => $wingB->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Blocked Wing B',
        ])->assertForbidden();

        // Create 3-day VACATION range for Wing A (2026-12-20 .. 2026-12-22)
        $resRange = $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => '2026-12-20',
            'end_date' => '2026-12-22',
            'campus_id' => $wingA->id,
            'day_type' => 'VACATION',
            'title' => 'Winter Break',
            'description' => 'Existing schedules preserved.',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
        ])->assertCreated()
            ->assertJsonPath('preserved_ocs_slots', 1)
            ->assertJsonPath('preserved_dpr_tasks', 1);

        $firstId = (int) $resRange->json('data.id');
        $this->assertSame(3, count($resRange->json('items')));

        // Existing slot & DPR task are STILL intact!
        $this->assertDatabaseHas('ocs_slots', ['id' => $existingSlot->id]);
        $this->assertDatabaseHas('faculty_dpr_tasks', ['id' => $existingTask->id]);

        // Locked holiday blocks creating, editing, or deleting OCS slots on 2026-12-20
        $this->postJson('/api/v1/ocs/slots', [
            'schedule_date' => '2026-12-20',
            'campus_id' => $wingA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'faculty_id' => $facA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00',
            'end_time' => '11:20',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->putJson("/api/v1/ocs/slots/{$existingSlot->id}", [
            'schedule_date' => '2026-12-20',
            'campus_id' => $wingA->id,
            'building_id' => $bldA->id,
            'room_id' => $roomA->id,
            'faculty_id' => $facA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->deleteJson("/api/v1/ocs/slots/{$existingSlot->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'HOLIDAY_LOCKED');

        // Edit & Soft-Archive / Restore (NEVER hard deleted!)
        $this->putJson("/api/v1/governance/calendar-days/{$firstId}", [
            'title' => 'Winter Break Day 1',
            'lock_schedule' => true,
        ])->assertOk()->assertJsonPath('data.title', 'Winter Break Day 1');

        $this->deleteJson("/api/v1/governance/calendar-days/{$firstId}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('academic_calendar_days', ['id' => $firstId, 'is_active' => false]);

        $this->postJson("/api/v1/governance/calendar-days/{$firstId}/restore")
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        // Super Admin adds Global Holiday on 2026-12-25, Wing A adds WORKING_OVERRIDE on 2026-12-25
        Sanctum::actingAs($super);
        $globalHolId = (int) $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => '2026-12-25',
            'campus_id' => null,
            'day_type' => 'HOLIDAY',
            'title' => 'Christmas Holiday',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($wingAdminA);
        $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => '2026-12-25',
            'campus_id' => $wingA->id,
            'day_type' => 'WORKING_OVERRIDE',
            'title' => 'Wing A Special Classes',
        ])->assertCreated();

        // Wing A Admin cannot archive Super Admin's Global Holiday
        $this->postJson("/api/v1/governance/calendar-days/{$globalHolId}/archive")
            ->assertForbidden();

        // Teacher leaves: 1.0d CL on 2026-12-23 + 0.5d SL on 2026-12-24 + 1.0d CL overlapping holiday 2026-12-21
        FacultyLeave::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_id' => $facA->id,
            'leave_date' => '2026-12-23',
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'reason' => 'Family work',
        ]);
        FacultyLeave::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_id' => $facA->id,
            'leave_date' => '2026-12-24',
            'leave_type' => 'SL',
            'leave_scope' => 'HALF_FIRST',
            'status' => 'APPROVED',
            'reason' => 'Checkup',
        ]);
        FacultyLeave::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_id' => $facA->id,
            'leave_date' => '2026-12-21',
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'reason' => 'Overlaps vacation',
        ]);

        // Summary report for 2026-12-20 .. 2026-12-25 (6 calendar days; Wing A has 3 holiday days because 25th overridden!)
        $sumRes = $this->getJson('/api/v1/governance/calendar-days/summary?date_from=2026-12-20&date_to=2026-12-25&campus_id='.$wingA->id)
            ->assertOk()
            ->assertJsonPath('data.summary.total_calendar_days', 6)
            ->assertJsonPath('data.summary.total_holiday_days', 3)
            ->assertJsonPath('data.summary.net_working_days', 3)
            ->assertJsonPath('data.summary.total_personal_leave_days', 2.5);

        $alphaRow = collect($sumRes->json('data.staff_summary'))->firstWhere('code', 'FA1');
        $this->assertNotNull($alphaRow);
        $this->assertEquals(3, $alphaRow['wing_holiday_days']);
        $this->assertEquals(2.5, $alphaRow['approved_leave_days']);
        $this->assertEquals(1.0, $alphaRow['leave_on_holiday_days']);
        $this->assertEquals(4.5, $alphaRow['total_days_off']); // 3 holiday + (2.5 - 1.0 non-overlapping leave)
        $this->assertEquals(1.5, $alphaRow['net_working_days']);

        // DPR Compliance skips 2026-12-20 holiday task!
        $overview = $this->getJson('/api/v1/reports/overview?date_from=2026-12-20&date_to=2026-12-25&campus_id='.$wingA->id)
            ->assertOk();
        $complianceRows = $overview->json('data.tables.daily_dpr_compliance.rows') ?? [];
        $dec20Flagged = collect($complianceRows)->where('date', '2026-12-20')->count();
        $this->assertSame(0, $dec20Flagged);

        // Both new CSV endpoints stream cleanly
        $this->get('/api/v1/reports/export-csv?report_type=holiday_register&date_from=2026-12-20&date_to=2026-12-25&campus_id='.$wingA->id)
            ->assertOk();
        $this->get('/api/v1/reports/export-csv?report_type=holiday_leave_summary&date_from=2026-12-20&date_to=2026-12-25&campus_id='.$wingA->id)
            ->assertOk();
        $this->get('/api/v1/reports/export-csv?report_type=sunday_duty_log&date_from=2026-12-20&date_to=2026-12-25&campus_id='.$wingA->id)
            ->assertOk();

        // 2026-12-20 is a Sunday: existing task MUST appear in Sunday Duty Log automatically
        $this->assertSame(1, $sumRes->json('data.summary.sunday_off_days'));
        $this->assertSame(1, $sumRes->json('data.summary.sunday_duty_count'));
        $this->assertSame(1, $alphaRow['sunday_duty_days']);
        $this->assertSame(80, $alphaRow['sunday_duty_minutes']);
        $this->assertSame('2026-12-20', $sumRes->json('data.sunday_duty_records.0.schedule_date'));

        // Fixed annual holidays loader is idempotent (no duplicates, zero deletes)
        $seed1 = $this->postJson('/api/v1/governance/calendar-days/load-fixed-holidays', [
            'year' => 2026,
            'campus_id' => $wingA->id,
        ])->assertCreated();
        $this->assertSame(7, $seed1->json('data.created_count'));

        $seed2 = $this->postJson('/api/v1/governance/calendar-days/load-fixed-holidays', [
            'year' => 2026,
            'campus_id' => $wingA->id,
        ])->assertCreated();
        $this->assertSame(0, $seed2->json('data.created_count'));
        $this->assertSame(7, $seed2->json('data.skipped_count'));

        // Confirm zero hard deletes occurred on AcademicCalendarDay (5 initial + 7 fixed = 12)
        $this->assertSame(12, AcademicCalendarDay::query()->count());
    }

    public function test_unlocked_exam_event_does_not_shift_dsp_and_floor_skips_holiday_overdue(): void
    {
        $campus = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'cal-ah@pcp.edu', 'password' => 'Pcp@2026']);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->is_super_admin = true;
        $admin->save();

        AcademicCalendarDay::query()->create([
            'calendar_date' => '2026-12-22',
            'end_date' => '2026-12-22',
            'campus_id' => $campus->id,
            'day_type' => 'EXAM_DAY',
            'title' => 'Minor Test (Open)',
            'applies_to' => 'ALL',
            'lock_schedule' => false,
            'is_active' => true,
            'created_by_user_id' => $admin->id,
        ]);
        AcademicCalendarDay::query()->create([
            'calendar_date' => '2026-12-23',
            'end_date' => '2026-12-23',
            'campus_id' => $campus->id,
            'day_type' => 'EXAM_DAY',
            'title' => 'Major Test (Locked)',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $admin->id,
        ]);
        AcademicCalendarDay::query()->create([
            'calendar_date' => '2026-12-21',
            'end_date' => '2026-12-21',
            'campus_id' => $campus->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Institute Holiday',
            'applies_to' => 'ALL',
            'day_weight' => 1.0,
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $admin->id,
        ]);

        $map = app(\App\Services\AcademicCalendarService::class)->holidayWeightsMap('2026-12-21', '2026-12-23', $campus->id, true);
        $this->assertArrayHasKey('2026-12-21', $map);
        $this->assertArrayNotHasKey('2026-12-22', $map);
        $this->assertArrayHasKey('2026-12-23', $map);

        $fac = Faculty::query()->create(['faculty_code' => 'FH1', 'name' => 'Fac Holiday', 'home_campus_id' => $campus->id, 'min_daily_duty_minutes' => 480]);
        $holTask = FacultyDprTask::query()->create([
            'faculty_id' => $fac->id,
            'campus_id' => $campus->id,
            'credit_campus_id' => $campus->id,
            'schedule_date' => '2026-12-21',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'NEET-H',
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($admin);
        $floorRes = $this->getJson("/api/v1/floor/queue?date=2026-12-21&campus_id={$campus->id}")->assertOk();
        $this->assertSame('HOLIDAY', $floorRes->json('data.calendar_day.day_type'));
        $this->assertSame('Institute Holiday', $floorRes->json('data.calendar_day.title'));
        $this->assertSame(0, $floorRes->json('data.queue_summary.unsubmitted_overdue_count'));

        // On locked full-day holiday, Teacher EOD, Floor log/waiting, Floor warning, and OCS publish are ALL paused (422 HOLIDAY_LOCKED)
        $this->postJson("/api/v1/teacher/dpr-tasks/{$holTask->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Should block',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-21',
            'faculty_id' => $fac->id,
            'remarks_by_faculty' => 'Should block',
            'entries' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->postJson("/api/v1/floor/dpr-tasks/{$holTask->id}/mark-waiting", [])
            ->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->postJson("/api/v1/floor/dpr-tasks/{$holTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $flrUser = User::query()->create(['name' => 'Floor User', 'email' => 'flr-hol@pcp.edu', 'password' => 'Pcp@2026']);
        $flrUser->role = UserRole::FLOOR_INCHARGE;
        $flrUser->campus_id = $campus->id;
        $flrUser->save();
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $flrUser->id,
            'dpr_task_id' => $holTask->id,
            'warning_date' => '2026-12-21',
            'category' => 'MISSED_ENTRY',
            'reason' => 'Should pause during holiday',
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');

        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => '2026-12-21',
            'campus_id' => $campus->id,
        ])->assertStatus(422)->assertJsonPath('code', 'HOLIDAY_LOCKED');
    }
}
