<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\Services\StaffPenaltyLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ForwardOnlyPolicySnapshotTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $floorUser;

    private Campus $parc;

    private Building $b4;

    private Room $room;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-01',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => 'Ground Floor',
        ]);

        $this->superAdmin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->floorUser = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $this->floorUser->assigned_building_id = $this->b4->id;
        $this->floorUser->save();

        $teacherUser = new User([
            'name' => 'Snapshot Faculty',
            'email' => 'snap.fac@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $this->parc->id;
        $teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'emp_code' => '8101',
            'faculty_code' => 'SNAPF',
            'name' => 'Snapshot Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePolicyPayload(array $overrides = []): array
    {
        return array_merge([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'cross_wing_transit_max_minutes' => 20,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'weekly_flag_require_both' => false,
            'floor_submission_window_minutes' => 120,
            'eod_on_time_cutoff' => '20:00',
            'scheduler_submission_cutoff' => '16:30',
            'cl_deduction_enabled' => true,
            'staff_cl_deduction_enabled' => false,
            'penalty_points_per_half_cl' => 9,
            'staff_penalty_points_per_half_cl' => 9,
        ], $overrides);
    }

    public function test_policy_changes_apply_forward_only_and_preserve_past_dates_and_months(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));

        // Seed initial state before any versioned edit
        OperationalPolicy::current()->forceFill([
            'floor_submission_window_minutes' => 120,
            'eod_on_time_cutoff' => '20:00',
            'scheduler_submission_cutoff' => '16:30',
            'single_class_late_flag_minutes' => 5,
            'mid_break_max_minutes' => 40,
            'cl_deduction_enabled' => true,
            'staff_cl_deduction_enabled' => false,
            'penalty_points_per_half_cl' => 9,
        ])->save();

        $this->parc->update([
            'lunch_window_start' => '12:45',
            'lunch_window_end' => '13:30',
            'mid_break_max_minutes' => 35,
        ]);

        // 1. Past effective_from must be rejected with 422
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-28',
            'floor_submission_window_minutes' => 1440,
        ]))->assertStatus(422);

        // 2. Save new rules effective TODAY (2026-12-29), including wing override change
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'policy_change_note' => 'Expanded floor window for forward dates',
            'floor_submission_window_minutes' => 1440,
            'eod_on_time_cutoff' => '23:59',
            'scheduler_submission_cutoff' => '18:00',
            'single_class_late_flag_minutes' => 10,
            'mid_break_max_minutes' => 60,
            'cl_deduction_enabled' => false,
            'staff_cl_deduction_enabled' => true,
            'penalty_points_per_half_cl' => 12,
            'wing_policies' => [
                [
                    'campus_id' => $this->parc->id,
                    'lunch_window_start' => '13:15',
                    'lunch_window_end' => '14:00',
                    'mid_break_max_minutes' => 50,
                ],
            ],
        ]))->assertOk()
            ->assertJsonPath('data.floor_submission_window_minutes', 1440);

        // Past date (yesterday) stays frozen to baseline rules
        $yesterday = OperationalPolicy::forDate('2026-12-28');
        $this->assertSame(120, (int) $yesterday->floor_submission_window_minutes);
        $this->assertSame('20:00', (string) $yesterday->eod_on_time_cutoff);
        $this->assertSame('16:30', (string) $yesterday->scheduler_submission_cutoff);
        $this->assertSame(5, (int) $yesterday->single_class_late_flag_minutes);
        $this->assertSame(40, (int) $yesterday->mid_break_max_minutes);
        $this->assertTrue((bool) $yesterday->cl_deduction_enabled);
        $this->assertFalse((bool) $yesterday->staff_cl_deduction_enabled);

        $yesterdayWing = $this->parc->fresh()->effectiveBreakPolicy($yesterday, '2026-12-28');
        $this->assertSame('12:45', $yesterdayWing['lunch_window_start']);
        $this->assertSame('13:30', $yesterdayWing['lunch_window_end']);
        $this->assertSame(35, $yesterdayWing['mid_break_max_minutes']);

        // Today uses the new rules
        $today = OperationalPolicy::forDate('2026-12-29');
        $this->assertSame(1440, (int) $today->floor_submission_window_minutes);
        $this->assertSame('23:59', (string) $today->eod_on_time_cutoff);
        $this->assertSame('18:00', (string) $today->scheduler_submission_cutoff);
        $this->assertSame(10, (int) $today->single_class_late_flag_minutes);
        $this->assertFalse((bool) $today->cl_deduction_enabled);
        $this->assertTrue((bool) $today->staff_cl_deduction_enabled);

        $todayWing = $this->parc->fresh()->effectiveBreakPolicy($today, '2026-12-29');
        $this->assertSame('13:15', $todayWing['lunch_window_start']);
        $this->assertSame('14:00', $todayWing['lunch_window_end']);
        $this->assertSame(50, $todayWing['mid_break_max_minutes']);

        // Past billing month stays frozen to baseline CL policy (both Teacher & Staff)
        $novPolicy = OperationalPolicy::forBillingMonth('2026-11');
        $this->assertTrue((bool) $novPolicy->cl_deduction_enabled);
        $this->assertSame(9, (int) $novPolicy->penalty_points_per_half_cl);

        $staffSvc = app(StaffPenaltyLedgerService::class);
        $this->assertFalse($staffSvc->policyConfig('2026-11')['enabled']);
        $this->assertTrue($staffSvc->policyConfig('2026-12')['enabled']);

        // 3. Floor Monitoring queue enforces 120m on yesterday's task & 1440m on today's task
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-28',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Batch Y',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-29',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Batch T',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->getJson('/api/v1/floor/queue?date=2026-12-28')
            ->assertOk()
            ->assertJsonPath('data.floor_submission_window_minutes', 120);
        $this->getJson('/api/v1/floor/queue?date=2026-12-29')
            ->assertOk()
            ->assertJsonPath('data.floor_submission_window_minutes', 1440);

        // 4. Future scheduled change (2026-12-30) does NOT alter live row #1 or today, and activates on 2026-12-30
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-30',
            'policy_change_note' => 'Tighten window tomorrow',
            'floor_submission_window_minutes' => 90,
            'eod_on_time_cutoff' => '21:30',
            'scheduler_submission_cutoff' => '17:15',
        ]))->assertOk()
            ->assertJsonPath('data.floor_submission_window_minutes', 1440)
            ->assertJsonPath('data.scheduled_changes.0.effective_from', '2026-12-30')
            ->assertJsonPath('data.scheduled_changes.0.floor_submission_window_minutes', 90);

        $this->assertSame(1440, (int) OperationalPolicy::current()->floor_submission_window_minutes);
        $this->assertSame(1440, (int) OperationalPolicy::forDate('2026-12-29')->floor_submission_window_minutes);
        $this->assertSame(90, (int) OperationalPolicy::forDate('2026-12-30')->floor_submission_window_minutes);
        $this->assertSame('21:30', (string) OperationalPolicy::forDate('2026-12-30')->eod_on_time_cutoff);
        $this->assertSame('17:15', (string) OperationalPolicy::forDate('2026-12-30')->scheduler_submission_cutoff);
    }
}
