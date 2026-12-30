<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\DspLecture;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FutureSlotPlanningAndWeekCloneTest extends TestCase
{
    use RefreshDatabase;

    private Campus $wingA;

    private Campus $wingB;

    private Building $bldA;

    private Building $bldB;

    private Room $roomA;

    private Room $roomB;

    private OcsDivision $divA;

    private OcsDivision $divB;

    private Faculty $facultyA;

    private User $teacherUserA;

    private User $superAdmin;

    private User $wingBAdmin;

    private DspPlan $planA;

    private DspLecture $lec1;

    private DspLecture $lec2;

    private DspLecture $lec3;

    private DspPlan $planB;

    private DspLecture $lecB1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wingA = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PARC Wing',
            'short_name' => 'PARC',
            'is_active' => true,
        ]);
        $this->wingB = Campus::query()->create([
            'code' => 'PIRC',
            'name' => 'PIRC Wing',
            'short_name' => 'PIRC',
            'is_active' => true,
        ]);

        $this->bldA = Building::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'B5',
            'name' => 'PARC Block 5',
            'is_active' => true,
        ]);
        $this->bldB = Building::query()->create([
            'campus_id' => $this->wingB->id,
            'code' => 'B1',
            'name' => 'PIRC Block 1',
            'is_active' => true,
        ]);

        $this->roomA = Room::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_no' => '305',
            'floor_number' => 3,
            'floor_label' => '3rd Floor',
            'room_type' => 'CLASSROOM',
            'is_active' => true,
        ]);
        $this->roomB = Room::query()->create([
            'campus_id' => $this->wingB->id,
            'building_id' => $this->bldB->id,
            'room_no' => '101',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'room_type' => 'CLASSROOM',
            'is_active' => true,
        ]);

        $this->divA = OcsDivision::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'PARC_NEET',
            'name' => 'PARC NEET',
            'stream' => 'NEET',
            'is_active' => true,
        ]);
        $this->divB = OcsDivision::query()->create([
            'campus_id' => $this->wingB->id,
            'code' => 'PIRC_JEE',
            'name' => 'PIRC JEE',
            'stream' => 'JEE',
            'is_active' => true,
        ]);

        $this->superAdmin = $this->makeUser('Super Admin', 'sa.future@pcp.edu', UserRole::ADMIN_HEAD, null, true);
        $this->wingBAdmin = $this->makeUser('Wing B Scheduler', 'wb.future@pcp.edu', UserRole::SCHEDULER, $this->wingB->id, false);
        $this->teacherUserA = $this->makeUser('Teacher A', 'ta.future@pcp.edu', UserRole::TEACHER, $this->wingA->id, false);

        $this->facultyA = Faculty::query()->create([
            'user_id' => $this->teacherUserA->id,
            'faculty_code' => 'FPLAN1',
            'name' => 'Planner Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
            'is_active' => true,
        ]);
        $this->facultyA->campusAssignments()->create([
            'campus_id' => $this->wingA->id,
            'division' => 'NEET',
            'is_primary' => true,
        ]);

        $this->planA = DspPlan::query()->create([
            'campus_id' => $this->wingA->id,
            'batch_display' => 'N-Alpha',
            'class_label' => '11th NEET',
            'subject' => 'Physics',
            'title' => 'Electrostatics DSP',
            'start_date' => now('Asia/Kolkata')->toDateString(),
            'plan_mode' => 'WEEKLY',
            'default_minutes_per_lecture' => 80,
            'owner_faculty_id' => $this->facultyA->id,
            'total_lectures' => 3,
            'status' => 'ACTIVE',
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $this->lec1 = DspLecture::query()->create([
            'dsp_plan_id' => $this->planA->id,
            'lecture_no' => 1,
            'week_no' => 1,
            'planned_day_index' => 1,
            'lecture_name' => 'Coulomb Law',
            'topic_name' => 'Electrostatics Basics',
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'status' => 'PENDING',
        ]);
        $this->lec2 = DspLecture::query()->create([
            'dsp_plan_id' => $this->planA->id,
            'lecture_no' => 2,
            'week_no' => 1,
            'planned_day_index' => 2,
            'lecture_name' => 'Electric Field',
            'topic_name' => 'Field Lines',
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'status' => 'PENDING',
        ]);
        $this->lec3 = DspLecture::query()->create([
            'dsp_plan_id' => $this->planA->id,
            'lecture_no' => 3,
            'week_no' => 1,
            'planned_day_index' => 3,
            'lecture_name' => 'Gauss Law',
            'topic_name' => 'Flux',
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'status' => 'PENDING',
        ]);

        $this->planB = DspPlan::query()->create([
            'campus_id' => $this->wingB->id,
            'batch_display' => 'J-Beta',
            'class_label' => '11th JEE',
            'subject' => 'Maths',
            'title' => 'Wing B Plan',
            'start_date' => now('Asia/Kolkata')->toDateString(),
            'plan_mode' => 'WEEKLY',
            'default_minutes_per_lecture' => 80,
            'total_lectures' => 1,
            'status' => 'ACTIVE',
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $this->lecB1 = DspLecture::query()->create([
            'dsp_plan_id' => $this->planB->id,
            'lecture_no' => 1,
            'week_no' => 1,
            'planned_day_index' => 1,
            'lecture_name' => 'Limits',
            'topic_name' => 'Calculus',
            'planned_sessions' => 1,
            'planned_minutes' => 80,
            'status' => 'PENDING',
        ]);
    }

    private function makeUser(string $name, string $email, UserRole $role, ?int $campusId, bool $isSuperAdmin): User
    {
        $u = new User([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('StrongPass@1234'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->is_super_admin = $isSuperAdmin;
        $u->visibility_mode = $isSuperAdmin ? 'GLOBAL' : 'WING_SCOPED';
        $u->is_active = true;
        $u->save();

        return $u;
    }

    public function test_bulk_dates_skips_holiday_leave_and_clash_and_maps_sequential_lectures(): void
    {
        $base = Carbon::now('Asia/Kolkata')->addDays(5)->startOfDay();
        $dValid1 = $base->copy()->toDateString();
        $dHoliday = $base->copy()->addDay()->toDateString();
        $dLeave = $base->copy()->addDays(2)->toDateString();
        $dClash = $base->copy()->addDays(3)->toDateString();
        $dValid2 = $base->copy()->addDays(4)->toDateString();

        AcademicCalendarDay::query()->create([
            'campus_id' => $this->wingA->id,
            'calendar_date' => $dHoliday,
            'end_date' => $dHoliday,
            'day_type' => 'HOLIDAY',
            'title' => 'Festival Break',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        FacultyLeave::query()->create([
            'user_id' => $this->teacherUserA->id,
            'faculty_id' => $this->facultyA->id,
            'leave_date' => $dLeave,
            'leave_type' => 'CL',
            'leave_scope' => 'FULL_DAY',
            'status' => 'APPROVED',
            'approved_by_user_id' => $this->superAdmin->id,
            'requested_by_user_id' => $this->superAdmin->id,
        ]);

        $clashSlot = OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $dClash,
            'weekday' => Carbon::createFromFormat('Y-m-d', $dClash)->dayOfWeekIso,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Other',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'day_rule' => 'DAILY',
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'OCS_GRID',
        ]);
        app(\App\Services\OcsToDprSyncService::class)->syncSlot($clashSlot->fresh());

        Sanctum::actingAs($this->superAdmin);

        $res = $this->postJson('/api/v1/ocs/slots/bulk-dates', [
            'dates' => [$dValid1, $dHoliday, $dLeave, $dClash, $dValid2],
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'short_class_label' => '11th NEET',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'planned_lecture_ids' => [$this->lec1->id, $this->lec2->id, $this->lec3->id],
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.skipped_count', 3)
            ->assertJsonPath('data.created.0.date', $dValid1)
            ->assertJsonPath('data.created.0.planned_dsp_lecture_id', $this->lec1->id)
            ->assertJsonPath('data.created.0.topic_name', 'L1: Coulomb Law')
            ->assertJsonPath('data.created.1.date', $dValid2)
            ->assertJsonPath('data.created.1.planned_dsp_lecture_id', $this->lec2->id)
            ->assertJsonPath('data.created.1.topic_name', 'L2: Electric Field');

        $reasons = collect($res->json('data.skipped'))->pluck('reason_code', 'date')->all();
        $this->assertSame('HOLIDAY_LOCKED', $reasons[$dHoliday]);
        $this->assertSame('FACULTY_ON_LEAVE', $reasons[$dLeave]);
        $this->assertSame('FACULTY_CLASH', $reasons[$dClash]);

        $this->assertNotNull(OcsSlot::query()
            ->whereDate('schedule_date', $dValid1)
            ->where('faculty_id', $this->facultyA->id)
            ->where('status', ScheduleStatus::DRAFT->value)
            ->where('planned_dsp_lecture_id', $this->lec1->id)
            ->first());

        // Admin/Scheduler immediately sees future DRAFT planned slots in DPR & upcoming-schedule.
        $dprRes = $this->getJson("/api/v1/faculty/{$this->facultyA->id}/dpr?date={$dValid2}");
        $dprRes->assertOk()
            ->assertJsonPath('data.tasks.0.status', 'DRAFT')
            ->assertJsonPath('data.tasks.0.planned_dsp_lecture_id', $this->lec2->id)
            ->assertJsonPath('data.tasks.0.dsp_target.lecture_id', $this->lec2->id)
            ->assertJsonPath('data.tasks.0.dsp_target.is_explicitly_planned', true);

        $upcomingRes = $this->getJson("/api/v1/faculty/{$this->facultyA->id}/upcoming-schedule?date_from={$dValid1}&date_to={$dValid2}");
        $upcomingRes->assertOk()
            ->assertJsonPath('data.total_slots', 3); // dValid1 + dClash + dValid2

        // Teacher Portal must NOT expose future DRAFT slots (> tomorrow).
        Sanctum::actingAs($this->teacherUserA);
        $portalRes = $this->getJson("/api/v1/teacher/schedule?date={$dValid1}");
        if ($portalRes->getStatusCode() === 200) {
            $this->assertCount(0, $portalRes->json('data.tasks') ?? []);
        } else {
            $this->assertContains($portalRes->getStatusCode(), [403, 422]);
        }

        // Floor Monitoring must NOT expose future dates (> today).
        $floorUser = $this->makeUser('Floor A', 'fl.future@pcp.edu', UserRole::FLOOR_INCHARGE, $this->wingA->id, false);
        Sanctum::actingAs($floorUser);
        $floorRes = $this->getJson("/api/v1/floor/queue?date={$dValid1}");
        if ($floorRes->getStatusCode() === 200) {
            $this->assertCount(0, $floorRes->json('data.tasks') ?? []);
        } else {
            $this->assertContains($floorRes->getStatusCode(), [403, 422]);
        }
    }

    public function test_bulk_dates_rejects_cross_wing_planned_lecture_with_zero_partial_rows(): void
    {
        $d1 = Carbon::now('Asia/Kolkata')->addDays(6)->toDateString();
        $d2 = Carbon::now('Asia/Kolkata')->addDays(7)->toDateString();

        Sanctum::actingAs($this->superAdmin);
        $res = $this->postJson('/api/v1/ocs/slots/bulk-dates', [
            'dates' => [$d1, $d2],
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'planned_lecture_ids' => [$this->lec1->id, $this->lecB1->id],
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '10:00',
            'end_time' => '11:20',
        ]);

        $this->assertContains($res->getStatusCode(), [403, 422]);
        $this->assertSame(0, OcsSlot::query()->whereDate('schedule_date', $d1)->count());
        $this->assertSame(0, OcsSlot::query()->whereDate('schedule_date', $d2)->count());
    }

    public function test_manual_dpr_bulk_dates_skips_conflicts_and_blocks_cross_wing(): void
    {
        $d1 = Carbon::now('Asia/Kolkata')->addDays(8)->toDateString();
        $d2 = Carbon::now('Asia/Kolkata')->addDays(9)->toDateString();

        AcademicCalendarDay::query()->create([
            'campus_id' => $this->wingA->id,
            'calendar_date' => $d2,
            'end_date' => $d2,
            'day_type' => 'HOLIDAY',
            'title' => 'Wing Off',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        Sanctum::actingAs($this->wingBAdmin);
        $this->postJson("/api/v1/faculty/{$this->facultyA->id}/dpr-tasks/bulk-dates", [
            'dates' => [$d1],
            'campus_id' => $this->wingA->id,
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '14:00',
            'end_time' => '15:00',
        ])->assertStatus(403);

        $this->getJson("/api/v1/dsp-plans/{$this->planA->id}/lectures")->assertStatus(403);
        $this->getJson("/api/v1/faculty/{$this->facultyA->id}/upcoming-schedule")->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);
        $res = $this->postJson("/api/v1/faculty/{$this->facultyA->id}/dpr-tasks/bulk-dates", [
            'dates' => [$d1, $d2],
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'subject' => 'Physics',
            'planned_lecture_ids' => [$this->lec3->id],
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '14:00',
            'end_time' => '15:20',
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.skipped.0.date', $d2);

        $this->assertNotNull(FacultyDprTask::query()
            ->whereDate('schedule_date', $d1)
            ->where('faculty_id', $this->facultyA->id)
            ->where('planned_dsp_lecture_id', $this->lec3->id)
            ->where('status', ScheduleStatus::DRAFT->value)
            ->first());
    }

    public function test_clone_week_clones_draft_clears_planned_lecture_skips_empty_and_holiday(): void
    {
        $srcMon = Carbon::now('Asia/Kolkata')->startOfWeek(Carbon::MONDAY)->addWeeks(2);
        $tgtMon = $srcMon->copy()->addWeek();
        $srcWed = $srcMon->copy()->addDays(2);
        $tgtWed = $tgtMon->copy()->addDays(2);
        $srcThu = $srcMon->copy()->addDays(3);
        $tgtThu = $tgtMon->copy()->addDays(3);

        OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $srcMon->toDateString(),
            'weekday' => 1,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'topic_name' => 'L1: Coulomb Law',
            'planned_dsp_lecture_id' => $this->lec1->id,
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'OCS_GRID',
        ]);

        OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $srcWed->toDateString(),
            'weekday' => 3,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'OCS_GRID',
        ]);

        OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $srcThu->toDateString(),
            'weekday' => 4,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'OCS_GRID',
        ]);

        AcademicCalendarDay::query()->create([
            'campus_id' => $this->wingA->id,
            'calendar_date' => $tgtWed->toDateString(),
            'end_date' => $tgtWed->toDateString(),
            'day_type' => 'HOLIDAY',
            'title' => 'Target Holiday',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
            'is_active' => true,
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        // Cross-wing clone denied.
        Sanctum::actingAs($this->wingBAdmin);
        $this->postJson('/api/v1/ocs/clone-week', [
            'source_week_start' => $srcMon->toDateString(),
            'target_week_start' => $tgtMon->toDateString(),
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'days' => 6,
        ])->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);
        $res = $this->postJson('/api/v1/ocs/clone-week', [
            'source_week_start' => $srcMon->toDateString(),
            'target_week_start' => $tgtMon->toDateString(),
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'days' => 6,
            'mode' => 'REPLACE_SCOPE',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.created_count', 2); // Mon + Thu (Wed holiday skipped, Tue/Fri/Sat empty)

        $byDay = collect($res->json('data.day_results'))->keyBy('source_date');
        $this->assertSame('CLONED', $byDay[$srcMon->toDateString()]['status']);
        $this->assertSame('SKIPPED_EMPTY', $byDay[$srcMon->copy()->addDay()->toDateString()]['status']);
        $this->assertSame('SKIPPED_HOLIDAY', $byDay[$srcWed->toDateString()]['status']);
        $this->assertSame('CLONED', $byDay[$srcThu->toDateString()]['status']);

        $clonedMon = OcsSlot::query()->whereDate('schedule_date', $tgtMon->toDateString())->first();
        $this->assertNotNull(OcsSlot::query()->whereDate('schedule_date', $tgtMon->toDateString())->first());
        $this->assertSame(ScheduleStatus::DRAFT, $clonedMon->status);
        $this->assertNull($clonedMon->planned_dsp_lecture_id);
        $this->assertSame(0, OcsSlot::query()->whereDate('schedule_date', $tgtWed->toDateString())->count());
    }

    public function test_bulk_dates_and_clone_week_skip_past_dates_mid_week(): void
    {
        $yesterday = Carbon::now('Asia/Kolkata')->subDay()->toDateString();
        $tomorrow = Carbon::now('Asia/Kolkata')->addDay()->toDateString();
        $lastWeekSameDay = Carbon::now('Asia/Kolkata')->subDays(8)->toDateString();
        $lastWeekTomorrow = Carbon::now('Asia/Kolkata')->subDays(6)->toDateString();

        Sanctum::actingAs($this->superAdmin);

        // OCS bulk-dates skips past date and assigns L1 strictly to tomorrow.
        $ocsRes = $this->postJson('/api/v1/ocs/slots/bulk-dates', [
            'dates' => [$yesterday, $tomorrow],
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'planned_lecture_ids' => [$this->lec1->id, $this->lec2->id],
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:30',
            'end_time' => '12:50',
        ]);
        $ocsRes->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.created.0.date', $tomorrow)
            ->assertJsonPath('data.created.0.planned_dsp_lecture_id', $this->lec1->id)
            ->assertJsonPath('data.skipped.0.date', $yesterday)
            ->assertJsonPath('data.skipped.0.reason_code', 'PAST_DATE');
        $this->assertSame(0, OcsSlot::query()->whereDate('schedule_date', $yesterday)->count());

        // Manual DPR bulk-dates skips past date as well.
        $dprRes = $this->postJson("/api/v1/faculty/{$this->facultyA->id}/dpr-tasks/bulk-dates", [
            'dates' => [$yesterday, $tomorrow],
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'subject' => 'Physics',
            'planned_lecture_ids' => [$this->lec2->id],
            'task_type' => 'DOUBT_CLEARING',
            'start_time' => '15:00',
            'end_time' => '16:00',
        ]);
        $dprRes->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.skipped.0.date', $yesterday)
            ->assertJsonPath('data.skipped.0.reason_code', 'PAST_DATE');
        $this->assertSame(0, FacultyDprTask::query()->whereDate('schedule_date', $yesterday)->where('source', 'MANUAL_DPR')->count());

        // Mid-week clone skips past target date (SKIPPED_PAST) and clones upcoming date cleanly.
        OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $lastWeekSameDay,
            'weekday' => Carbon::createFromFormat('Y-m-d', $lastWeekSameDay)->dayOfWeekIso,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'duration_minutes' => 80,
            'day_rule' => 'DAILY',
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'OCS_GRID',
        ]);
        OcsSlot::query()->create([
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $lastWeekTomorrow,
            'weekday' => Carbon::createFromFormat('Y-m-d', $lastWeekTomorrow)->dayOfWeekIso,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->wingA->id,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'duration_minutes' => 80,
            'day_rule' => 'DAILY',
            'status' => ScheduleStatus::PUBLISHED->value,
            'source' => 'OCS_GRID',
        ]);

        $cwRes = $this->postJson('/api/v1/ocs/clone-week', [
            'source_week_start' => $lastWeekSameDay,
            'target_week_start' => $yesterday,
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'days' => 3,
            'mode' => 'REPLACE_SCOPE',
        ]);
        $cwRes->assertOk()
            ->assertJsonPath('data.created_count', 1);
        $byTarget = collect($cwRes->json('data.day_results'))->keyBy('target_date');
        $this->assertSame('SKIPPED_PAST', $byTarget[$yesterday]['status']);
        $this->assertSame('CLONED', $byTarget[$tomorrow]['status']);
        $this->assertSame(0, OcsSlot::query()->whereDate('schedule_date', $yesterday)->count());
    }

    public function test_matrix_includes_planned_lecture_clone_rejects_overlap_and_past_and_future_publish_queues_for_day_before(): void
    {
        $dFuture = Carbon::now('Asia/Kolkata')->addDays(10)->toDateString();
        $dPrev = Carbon::now('Asia/Kolkata')->addDays(9)->toDateString();
        $yesterday = Carbon::now('Asia/Kolkata')->subDay()->toDateString();

        Sanctum::actingAs($this->superAdmin);

        $created = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divA->id,
            'schedule_date' => $dFuture,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA->id,
            'batch_display' => 'N-Alpha',
            'faculty_id' => $this->facultyA->id,
            'subject' => 'Physics',
            'planned_dsp_lecture_id' => $this->lec1->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();
        $slotId = (int) $created->json('data.slot.id');

        // /ocs/matrix must serialize planned_dsp_lecture_id so editing on /ocs never wipes it.
        $matrix = $this->getJson("/api/v1/ocs/matrix?date={$dFuture}&division_id={$this->divA->id}")->assertOk();
        $slotRow = collect($matrix->json('data.slots'))->firstWhere('id', $slotId);
        $this->assertNotNull($slotRow);
        $this->assertSame($this->lec1->id, $slotRow['planned_dsp_lecture_id']);

        // Overlapping clone-week window rejected (422).
        $this->postJson('/api/v1/ocs/clone-week', [
            'source_week_start' => $dFuture,
            'target_week_start' => Carbon::createFromFormat('Y-m-d', $dFuture)->addDays(2)->toDateString(),
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
            'days' => 6,
        ])->assertStatus(422);

        // Single-day clone-set into past date rejected (422).
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $dFuture,
            'target_date' => $yesterday,
            'ocs_division_id' => $this->divA->id,
            'campus_id' => $this->wingA->id,
        ])->assertStatus(422);

        // Pre-cutoff publish for > tomorrow queues dispatch on schedule_date - 1 (not today).
        $pub = app(\App\Services\SchedulePublicationService::class)->publishForDate(
            scheduleDate: $dFuture,
            stage: null,
            actorUserId: $this->superAdmin->id,
            campusId: $this->wingA->id,
            dispatchMode: 'AT_SCHEDULED_TIME',
        );
        $this->assertNotNull($pub->scheduled_dispatch_at);
        $this->assertSame($dPrev, $pub->scheduled_dispatch_at->copy()->setTimezone('Asia/Kolkata')->toDateString());
    }
}
