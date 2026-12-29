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

    public function test_deep_forward_only_protection_for_wing_lunch_ledgers_penalty_rules_task_types_and_slots(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        // Seed baseline policy + wing override
        OperationalPolicy::current()->forceFill([
            'floor_submission_window_minutes' => 120,
            'cl_deduction_enabled' => true,
            'penalty_points_per_half_cl' => 9,
            'penalty_cl_step' => 0.50,
            'penalty_carry_forward_enabled' => true,
            'staff_cl_deduction_enabled' => true,
            'staff_penalty_points_per_half_cl' => 9,
            'staff_penalty_cl_step' => 0.50,
            'staff_penalty_carry_forward_enabled' => true,
        ])->save();

        $this->parc->update([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'default_period_minutes' => 80,
        ]);

        // 1. Scheduled wing lunch override (tomorrow 2026-12-30) leaves live Campus & today untouched
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->parc->id,
            'effective_from' => '2026-12-30',
            'lunch_window_start' => '13:30',
            'lunch_window_end' => '14:15',
            'default_period_minutes' => 90,
        ])->assertOk()
            ->assertJsonPath('data.effective_lunch_window_start', '13:00')
            ->assertJsonPath('data.effective_default_period_minutes', 80);

        $this->assertSame('13:00', $this->parc->fresh()->lunch_window_start);
        $this->assertSame('13:00', $this->parc->fresh()->effectiveBreakPolicy(OperationalPolicy::forDate('2026-12-29'), '2026-12-29')['lunch_window_start']);
        $this->assertSame('13:30', $this->parc->fresh()->effectiveBreakPolicy(OperationalPolicy::forDate('2026-12-30'), '2026-12-30')['lunch_window_start']);
        $this->assertSame(90, $this->parc->fresh()->effectiveDefaultPeriodMinutes(OperationalPolicy::forDate('2026-12-30'), '2026-12-30'));

        // 2. Teacher & Staff monthly ledgers freeze cl_deduction_enabled, cl_step, carry_forward_enabled
        \App\Models\FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'rule_code' => 'DPR_PENDING',
            'rule_name' => 'DPR Not Filled',
            'entry_date' => '2026-12-10',
            'billing_month' => '2026-12',
            'quantity' => 10,
            'points' => 1,
            'total_points' => 10,
            'source' => 'MANUAL',
            'status' => 'ACTIVE',
            'reason' => 'Test ledger freeze',
            'recorded_by_user_id' => $this->superAdmin->id,
        ]);

        $tLedgerSvc = app(\App\Services\PenaltyLedgerService::class);
        $tLedgerSvc->generateMonthlyLedgers('2026-12', $this->superAdmin, $this->parc->id, false);
        $tLedger = \App\Models\FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('billing_month', '2026-12')
            ->firstOrFail();
        $this->assertSame(0.5, (float) $tLedger->cl_step);
        $this->assertTrue((bool) $tLedger->carry_forward_enabled);

        $staffSvc = app(StaffPenaltyLedgerService::class);
        $staffSvc->recordManualFault($this->floorUser, $this->superAdmin, '2026-12-10', 10, 'Staff test freeze', null, 1, 'Missed check');
        $staffSvc->generateMonthlyLedgers('2026-12', $this->superAdmin, $this->parc->id);
        $sLedger = \App\Models\StaffPenaltyMonthlyLedger::query()
            ->where('recipient_user_id', $this->floorUser->id)
            ->where('billing_month', '2026-12')
            ->firstOrFail();
        $this->assertSame(0.5, (float) $sLedger->cl_step);
        $this->assertTrue((bool) $sLedger->carry_forward_enabled);

        // Mutate policy same month: cl_step 0.5 -> 1.0, carry_forward -> false, cl_deduction_enabled -> false
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'cl_deduction_enabled' => false,
            'penalty_cl_step' => 1.0,
            'penalty_carry_forward_enabled' => false,
            'staff_cl_deduction_enabled' => false,
            'staff_penalty_cl_step' => 1.0,
            'staff_penalty_carry_forward_enabled' => false,
        ]))->assertOk();

        // Already-generated ledger PDF data MUST retain frozen 0.5 step & carry_forward=true!
        $tPdf = $tLedgerSvc->buildNoticePdfData($this->faculty, '2026-12', $tLedger->fresh());
        $this->assertSame(0.5, (float) $tPdf['cl_step']);
        $this->assertTrue((bool) $tPdf['carry_forward_enabled']);

        $sPdf = $staffSvc->buildNoticePdfData($this->floorUser, '2026-12', $sLedger->fresh());
        $this->assertSame(0.5, (float) $sPdf['cl_step']);
        $this->assertTrue((bool) $sPdf['carry_forward_enabled']);
        $this->assertTrue((bool) $sPdf['cl_deduction_enabled']);

        // 3. Updating PenaltyRule default_points today does NOT alter yesterday's auto-late resolution
        \App\Models\PenaltyRule::ensureDefaults();
        $r5 = \App\Models\PenaltyRule::query()->where('code', 'LATE_5M')->firstOrFail();
        $origPts = (int) $r5->default_points;
        $this->putJson("/api/v1/governance/penalty-rules/{$r5->id}", [
            'default_points' => $origPts + 4,
        ])->assertOk();

        $this->assertSame($origPts, (int) \App\Models\PenaltyRule::resolveAutoLateRuleForMinutes(7, '2026-12-28')?->default_points);
        $this->assertSame($origPts + 4, (int) \App\Models\PenaltyRule::resolveAutoLateRuleForMinutes(7, '2026-12-29')?->default_points);

        // 4. Updating TaskTypeOption counts_toward_duty_hours today keeps yesterday's duty hours untouched
        \App\Models\TaskTypeOption::ensureDefaults();
        $dcType = \App\Models\TaskTypeOption::query()->where('code', 'DOUBT_CLEARING')->firstOrFail();
        $this->putJson("/api/v1/ocs/task-types/{$dcType->id}", [
            'counts_toward_duty_hours' => false,
        ])->assertOk();

        $this->assertTrue(\App\Models\TaskTypeOption::countsTowardDutyHoursFor('DOUBT_CLEARING', '2026-12-28'));
        $this->assertFalse(\App\Models\TaskTypeOption::countsTowardDutyHoursFor('DOUBT_CLEARING', '2026-12-29'));

        // 5. Deleting a WingTimeSlot referenced in past schedules soft-closes instead of hard-deleting
        $slot = \App\Models\WingTimeSlot::query()->create([
            'campus_id' => $this->parc->id,
            'label' => 'Morning Slot 1',
            'start_time' => '08:00',
            'end_time' => '09:20',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-20',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Past Batch',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $this->deleteJson("/api/v1/ocs/wing-time-slots/{$slot->id}")->assertOk();
        $archivedSlot = \App\Models\WingTimeSlot::query()->find($slot->id);
        $this->assertNotNull($archivedSlot);
        $this->assertFalse((bool) $archivedSlot->is_active);
        $this->assertSame('2026-12-28', $archivedSlot->effective_to?->toDateString());

        // 6. FloorAccountabilityReportService exposes per-day window_minutes across changed range
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'floor_submission_window_minutes' => 1440,
        ]))->assertOk();
        $acc = app(\App\Services\FloorAccountabilityReportService::class)->buildWeeklyReport(
            viewer: $this->superAdmin,
            dateFrom: '2026-12-28',
            dateTo: '2026-12-29',
            campusFilterId: $this->parc->id,
        );
        $this->assertTrue((bool) $acc['floor_window_changed_in_range']);
        $this->assertSame(120, $acc['floor_submission_window_by_date']['2026-12-28']);
        $this->assertSame(1440, $acc['floor_submission_window_by_date']['2026-12-29']);
    }

    public function test_admin_settings_endpoint_is_strictly_super_admin_only(): void
    {
        $roles = [
            UserRole::ACADEMIC_HEAD,
            UserRole::SCHEDULER,
            UserRole::BUILDING_INCHARGE,
            UserRole::FLOOR_INCHARGE,
            UserRole::TEACHER,
            UserRole::CA_ACCOUNTS,
        ];

        foreach ($roles as $idx => $role) {
            $nonSuper = new User([
                'name' => "NonSuper {$role->value}",
                'email' => "nonsuper{$idx}@pcp.edu",
                'password' => 'Pcp@2026',
            ]);
            $nonSuper->role = $role;
            $nonSuper->is_super_admin = false;
            $nonSuper->is_active = true;
            $nonSuper->campus_id = $this->parc->id;
            $nonSuper->permissions = ['ocs_scheduler', 'user_access_management', 'reports_all_faculty'];
            $nonSuper->save();

            Sanctum::actingAs($nonSuper, [$role->value]);
            $this->getJson('/api/v1/admin/settings')->assertStatus(403);
            $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload())->assertStatus(403);
        }

        // Super Admin retains full GET + PUT access
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $this->getJson('/api/v1/admin/settings')->assertOk();
    }

    public function test_faculty_norms_staff_scope_and_recurring_room_breaks_stay_frozen_for_past_dates(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        // 1. Create a second building + room so we can move the Floor Incharge today
        $b5 = Building::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'B99',
            'name' => 'Block 99',
            'sort_order' => 99,
        ]);
        $this->room->update(['floor_label' => 'Ground Floor']);
        $this->floorUser->assigned_building_id = $this->b4->id;
        $this->floorUser->assigned_floor = 'Ground Floor';
        $this->floorUser->assigned_floors = ['Ground Floor'];
        $this->floorUser->save();
        $this->floorUser->assignedBuildings()->sync([$this->b4->id]);

        // Create yesterday (2026-12-28) & today (2026-12-29) unlogged tasks in B4 Ground Floor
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

        // Create recurring room break for B4-01 (13:00-13:40) on 2026-12-28 (yesterday), then edit on 2026-12-29 (today)
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 10, 0, 0, 'Asia/Kolkata'));
        $breakRes = $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->room->id,
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'Old Lunch',
            'start_time' => '13:00',
            'end_time' => '13:40',
        ])->assertCreated();
        $breakId = (int) $breakRes->json('data.room_break.id');
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));

        // 2. Move Floor Incharge from B4 Ground Floor -> B5 First Floor today
        $this->putJson("/api/v1/admin/users/{$this->floorUser->id}", [
            'assigned_building_ids' => [$b5->id],
            'assigned_floors' => ['First Floor'],
        ])->assertOk();

        // Change Faculty norm from 480 -> 240 and disable monitoring today
        $this->faculty->update([
            'min_daily_duty_minutes' => 240,
            'monitoring_enabled' => false,
        ]);

        // Edit recurring break today -> should version (soft-close old on 2026-12-28, new from 2026-12-29)
        $this->putJson("/api/v1/ocs/room-breaks/{$breakId}", [
            'label' => 'New Lunch',
            'start_time' => '13:30',
            'end_time' => '14:15',
        ])->assertOk();

        // Verify Faculty duty norm freeze: yesterday=480 & monitoring=true, today=240 & monitoring=false
        $dutySvc = app(\App\Services\DutyHoursCalculatorService::class);
        $yDuty = $dutySvc->buildDailyAnalytics('2026-12-28', $this->parc->id, $this->faculty->id);
        $tDuty = $dutySvc->buildDailyAnalytics('2026-12-29', $this->parc->id, $this->faculty->id);
        $this->assertSame(480, $yDuty['faculty_audits'][0]['base_norm_minutes']);
        $this->assertTrue((bool) $yDuty['faculty_audits'][0]['monitoring_enabled']);
        $this->assertSame(240, $tDuty['faculty_audits'][0]['base_norm_minutes']);
        $this->assertFalse((bool) $tDuty['faculty_audits'][0]['monitoring_enabled']);

        // Verify Floor Incharge scope freeze: yesterday's unlogged B4 task stays assigned to floorUser, today's does NOT
        $acc = app(\App\Services\FloorAccountabilityReportService::class)->buildWeeklyReport(
            viewer: $this->superAdmin,
            targetFloorUserId: $this->floorUser->id,
            dateFrom: '2026-12-28',
            dateTo: '2026-12-29',
            campusFilterId: $this->parc->id,
        );
        $dailyByDate = collect($acc['daily_rows'])->keyBy('date');
        $this->assertSame(1, $dailyByDate['2026-12-28']['assigned_slots']);
        $this->assertSame(0, $dailyByDate['2026-12-29']['assigned_slots']);

        // Verify recurring RoomBreakSlot versioning: yesterday keeps Old Lunch (13:00-13:40), today gets New Lunch (13:30-14:15)
        $rbSvc = app(\App\Services\RoomBreakSlotService::class);
        $yBreaks = $rbSvc->effectiveBreaksByRoomIds([$this->room->id], '2026-12-28')[$this->room->id] ?? [];
        $tBreaks = $rbSvc->effectiveBreaksByRoomIds([$this->room->id], '2026-12-29')[$this->room->id] ?? [];
        $this->assertCount(1, $yBreaks);
        $this->assertSame('Old Lunch', $yBreaks[0]['label']);
        $this->assertSame('13:00', $yBreaks[0]['start_time']);
        $this->assertCount(1, $tBreaks);
        $this->assertSame('New Lunch', $tBreaks[0]['label']);
        $this->assertSame('13:30', $tBreaks[0]['start_time']);

        // Verify DspTrackingEngineService::defaultPeriodMinutesForCampus respects dated snapshots
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'default_period_minutes' => 95,
        ]))->assertOk();
        $this->assertSame(80, \App\Services\DspTrackingEngineService::defaultPeriodMinutesForCampus($this->parc->id, '2026-12-28'));
        $this->assertSame(95, \App\Services\DspTrackingEngineService::defaultPeriodMinutesForCampus($this->parc->id, '2026-12-29'));
    }

    public function test_hiding_default_lunch_break_suppresses_banners_forward_only_across_matrix_and_teacher_grid(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        // Seed yesterday & today OCS division + slot
        $div = \App\Models\OcsDivision::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PARC_DIV_L',
            'name' => 'PARC Lunch Test Div',
            'stream' => 'NEET',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        foreach (['2026-12-28', '2026-12-29'] as $d) {
            \App\Models\OcsSlot::query()->create([
                'ocs_division_id' => $div->id,
                'schedule_date' => $d,
                'weekday' => strtoupper(Carbon::parse($d, 'Asia/Kolkata')->format('D')),
                'campus_id' => $this->parc->id,
                'execution_campus_id' => $this->parc->id,
                'building_id' => $this->b4->id,
                'room_id' => $this->room->id,
                'faculty_id' => $this->faculty->id,
                'batch_display' => 'Lunch Test Batch',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '12:00:00',
                'end_time' => '13:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
                'is_published' => true,
            ]);
            FacultyDprTask::query()->create([
                'schedule_date' => $d,
                'faculty_id' => $this->faculty->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b4->id,
                'room_id' => $this->room->id,
                'batch_display' => 'Lunch Test Batch',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '12:00:00',
                'end_time' => '13:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
        }

        // Hide default lunch banner globally effective TODAY (2026-12-29)
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'lunch_break_enabled' => false,
        ]))->assertOk()->assertJsonPath('data.lunch_break_enabled', false);

        // Yesterday (2026-12-28) keeps the lunch break banner
        $yMatrix = $this->getJson("/api/v1/ocs/matrix?division_id={$div->id}&date=2026-12-28")->assertOk();
        $this->assertNotEmpty($yMatrix->json('data.lunch_breaks'));
        $this->assertNotNull($yMatrix->json('data.pdf_divisions.0.lunch_label'));

        // Today (2026-12-29) hides BOTH lunch_breaks AND pdf_divisions[].lunch_label
        $tMatrix = $this->getJson("/api/v1/ocs/matrix?division_id={$div->id}&date=2026-12-29")->assertOk();
        $this->assertSame([], $tMatrix->json('data.lunch_breaks'));
        $this->assertNull($tMatrix->json('data.pdf_divisions.0.lunch_label'));
        $this->assertFalse((bool) $tMatrix->json('data.pdf_divisions.0.lunch_break_enabled'));

        // Period break report & punctuality alert thresholds stay aligned with disabled lunch banner
        $periodReport = app(\App\Services\CrossWingBreakAnalysisService::class)->buildPeriodReport(
            \App\Support\DateFilter::eq(FacultyDprTask::query()->with(['campus', 'faculty.homeCampus']), 'schedule_date', '2026-12-29')->get(),
            null,
            '2026-12-29',
        );
        $this->assertFalse((bool) $periodReport['policy']['lunch_break_enabled']);
        $this->assertSame('Off', $periodReport['policy']['lunch_window']);

        $postLunchTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-29',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Post Lunch Test',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '13:45:00',
            'end_time' => '15:00:00',
            'duration_minutes' => 75,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $pgSvc = app(\App\Services\PunctualityGovernanceService::class);
        $this->assertFalse($pgSvc->isPostLunchTask($postLunchTask, OperationalPolicy::forDate('2026-12-29'), null, $this->parc, '2026-12-29'));

        // Teacher weekly rectangular grid omits LUNCH_BREAK row when disabled
        $pdfData = app(\App\Services\TeacherReportPdfService::class)->buildReportData($this->faculty, '2026-12-29');
        $this->assertSame('Off', $pdfData['weekly_rect_grid']['lunch_window']);
        $lunchRows = array_filter($pdfData['weekly_rect_grid']['rows'], static fn (array $r): bool => ($r['row_type'] ?? '') === 'LUNCH_BREAK');
        $this->assertSame([], array_values($lunchRows));

        // Yesterday's post-lunch check stays TRUE (forward-only alignment!)
        $yPostTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-28',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Y Post Lunch Test',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '13:45:00',
            'end_time' => '15:00:00',
            'duration_minutes' => 75,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $this->assertTrue($pgSvc->isPostLunchTask($yPostTask, OperationalPolicy::forDate('2026-12-28'), null, $this->parc, '2026-12-28'));
    }

    public function test_room_break_teacher_slot_and_cross_wing_lunch_precedence_stay_aligned(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        // Global lunch OFF; PARC explicitly ON (13:15-14:00); PIRC inherits Global OFF
        $this->putJson('/api/v1/admin/settings', $this->basePolicyPayload([
            'effective_from' => '2026-12-29',
            'lunch_break_enabled' => false,
            'wing_policies' => [
                [
                    'campus_id' => $this->parc->id,
                    'lunch_break_enabled' => true,
                    'lunch_window_start' => '13:15',
                    'lunch_window_end' => '14:00',
                    'mid_break_max_minutes' => 45,
                ],
                [
                    'campus_id' => $pirc->id,
                    'lunch_break_enabled' => null,
                    'lunch_window_start' => null,
                    'lunch_window_end' => null,
                ],
            ],
        ]))->assertOk();

        // Move faculty homeCampus to PIRC (Global OFF), while teaching in PARC (ON 13:15-14:00)
        $this->faculty->update(['home_campus_id' => $pirc->id]);

        $mTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-29',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'PARC Morning',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:30:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $aTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-29',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'PARC Afternoon',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '14:00:00',
            'end_time' => '15:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // 1. Cross-wing teacher whose homeCampus=PIRC (OFF) teaches in PARC (ON 13:15-14:00) -> Weekly PDF grid MUST show PARC 13:15-14:00!
        $pdfData = app(\App\Services\TeacherReportPdfService::class)->buildReportData($this->faculty->fresh(), '2026-12-29');
        $this->assertSame('13:15–14:00', $pdfData['weekly_rect_grid']['lunch_window']);
        $lunchRows = array_values(array_filter($pdfData['weekly_rect_grid']['rows'], static fn (array $r): bool => ($r['row_type'] ?? '') === 'LUNCH_BREAK'));
        $this->assertCount(1, $lunchRows);

        // 2. Room-level LUNCH_BREAK stays strictly system/room-level (2026-12-29 rule) and MUST NOT override wing policy OFF
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->parc->id,
            'effective_from' => '2026-12-29',
            'lunch_break_enabled' => false,
            'lunch_window_start' => null,
            'lunch_window_end' => null,
        ])->assertOk();
        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->room->id,
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'Room Custom Lunch',
            'start_time' => '12:45',
            'end_time' => '13:20',
        ])->assertCreated();

        $breakSvc = app(\App\Services\CrossWingBreakAnalysisService::class);
        $pgSvc = app(\App\Services\PunctualityGovernanceService::class);
        $tasks = collect([$mTask->fresh(['campus', 'faculty']), $aTask->fresh(['campus', 'faculty'])]);
        $analysis = $breakSvc->analyzeDayTasks($tasks, null, '2026-12-29');
        $this->assertFalse((bool) $analysis['lunch_break_enabled']);
        $this->assertSame('WING_POLICY', $analysis['lunch_source']);
        $this->assertFalse($pgSvc->isPostLunchTask($aTask->fresh(['campus', 'creditCampus']), OperationalPolicy::forDate('2026-12-29'), $tasks, $this->parc, '2026-12-29'));

        // 3. Explicit teacher LUNCH_BREAK slot (13:30-14:00) takes highest priority over Room break
        $tLunch = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-29',
            'faculty_id' => $this->faculty->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'Personal Lunch Break',
            'subject' => 'Lunch',
            'task_type' => TaskType::LUNCH_BREAK->value,
            'start_time' => '13:30:00',
            'end_time' => '14:00:00',
            'duration_minutes' => 30,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $tasksWithExplicit = $tasks->push($tLunch->fresh(['campus', 'faculty']));
        $explicitAnalysis = $breakSvc->analyzeDayTasks($tasksWithExplicit, null, '2026-12-29');
        $this->assertSame('13:30–14:00', $explicitAnalysis['lunch_window']);
    }

    public function test_wing_lunch_change_preserves_past_and_future_scheduled_data_across_all_surfaces(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);

        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $bPirc = Building::query()->where('campus_id', $pirc->id)->firstOrFail();
        $roomPirc = Room::query()->create([
            'campus_id' => $pirc->id,
            'building_id' => $bPirc->id,
            'room_no' => 'PR-201',
            'room_type' => 'CLASSROOM',
        ]);
        $parcDiv = \App\Models\OcsDivision::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PARC_SNAP_L',
            'name' => 'PaRC Snap Lunch',
            'stream' => 'NEET',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Baseline: global & PARC lunch = 13:00-13:40 enabled
        OperationalPolicy::current()->forceFill([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => true,
        ])->save();
        $this->parc->update([
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'lunch_break_enabled' => true,
        ]);
        $pirc->update([
            'lunch_window_start' => null,
            'lunch_window_end' => null,
            'lunch_break_enabled' => null,
        ]);

        // Seed identical cross-wing schedule on 2026-12-28 (yesterday) and 2026-12-29 (today):
        // PARC 11:30-13:00 (90m) -> gap 13:00-13:40 (40m) -> PIRC 13:40-15:00 (80m)
        // Plus add a 15:00-16:00 PARC class so majority wing stays PARC (2 tasks in PARC vs 1 in PIRC)!
        $tasksByDate = [];
        foreach (['2026-12-28', '2026-12-29'] as $d) {
            $t1 = FacultyDprTask::query()->create([
                'schedule_date' => $d,
                'faculty_id' => $this->faculty->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b4->id,
                'room_id' => $this->room->id,
                'batch_display' => 'PARC AM',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '11:30:00',
                'end_time' => '13:00:00',
                'duration_minutes' => 90,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
            $t2 = FacultyDprTask::query()->create([
                'schedule_date' => $d,
                'faculty_id' => $this->faculty->id,
                'campus_id' => $pirc->id,
                'credit_campus_id' => $pirc->id,
                'building_id' => $bPirc->id,
                'room_id' => $roomPirc->id,
                'batch_display' => 'PIRC Mid',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '13:40:00',
                'end_time' => '15:00:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
            $t3 = FacultyDprTask::query()->create([
                'schedule_date' => $d,
                'faculty_id' => $this->faculty->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b4->id,
                'room_id' => $this->room->id,
                'batch_display' => 'PARC Late',
                'subject' => 'Physics',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '15:00:00',
                'end_time' => '16:00:00',
                'duration_minutes' => 60,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
            $tasksByDate[$d] = [$t1, $t2, $t3];
        }

        // Change PARC lunch effective TODAY (2026-12-29) to 14:00-14:40
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->parc->id,
            'effective_from' => '2026-12-29',
            'lunch_window_start' => '14:00',
            'lunch_window_end' => '14:40',
            'lunch_break_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.effective_lunch_window_start', '14:00')
            ->assertJsonPath('data.effective_lunch_window_end', '14:40');

        // Schedule TWO DIFFERENT wings for TOMORROW (2026-12-30) sequentially — PIRC edit MUST NOT wipe PARC's scheduled 2026-12-30 override!
        $parcFut = $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $this->parc->id,
            'effective_from' => '2026-12-30',
            'lunch_window_start' => '14:30',
            'lunch_window_end' => '15:10',
            'lunch_break_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.effective_lunch_window_start', '14:00');
        $this->assertStringContainsString('effective 2026-12-30', (string) $parcFut->json('message'));

        $pircFut = $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $pirc->id,
            'effective_from' => '2026-12-30',
            'lunch_window_start' => '13:30',
            'lunch_window_end' => '14:10',
            'lunch_break_enabled' => true,
        ])->assertOk();
        $this->assertStringContainsString('effective 2026-12-30', (string) $pircFut->json('message'));

        // 1. Multi-day Reports API (2026-12-28..2026-12-29): yesterday = LUNCH_AS_TRAVEL (40m), today = WING_TRAVEL (40m)
        $rep = $this->getJson('/api/v1/reports/overview?scope=ALL&date_from=2026-12-28&date_to=2026-12-29')
            ->assertOk()
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_class_minutes', 460)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_lunch_travel_minutes', 40)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_direct_travel_minutes', 40)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_cross_wing_transit_minutes', 80)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_room_break_minutes', 0)
            ->assertJsonPath('data.tables.wing_break_analysis.summary.total_admin_working_minutes', 540);
        $facRow = collect($rep->json('data.tables.wing_break_analysis.rows'))->firstWhere('faculty_id', $this->faculty->id);
        $gapsByDate = collect($facRow['gap_samples'])->keyBy('date');
        $this->assertSame('LUNCH_AS_TRAVEL', $gapsByDate['2026-12-28']['gap_kind']);
        $this->assertSame(40, $gapsByDate['2026-12-28']['lunch_travel_minutes']);
        $this->assertSame('WING_TRAVEL', $gapsByDate['2026-12-29']['gap_kind']);
        $this->assertSame(40, $gapsByDate['2026-12-29']['direct_travel_minutes']);

        // 2. Empty historical report header (2026-12-27) still resolves PARC = 13:00-13:40 (not today's 14:00-14:40!)
        $emptyHist = $this->getJson('/api/v1/reports/overview?scope=ALL&date_from=2026-12-27&date_to=2026-12-27')->assertOk();
        $histParcPolicy = collect($emptyHist->json('data.tables.wing_break_analysis.wing_policies'))->firstWhere('code', 'PARC');
        $this->assertSame('13:00–13:40', $histParcPolicy['lunch_window']);

        // 3. Teacher Portal keeps yesterday frozen to 13:00-13:40 (Lunch+Transfer) and today on 14:00-14:40 (Direct Transfer)
        $teacherUser = User::query()->findOrFail($this->faculty->user_id);
        Sanctum::actingAs($teacherUser, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/teacher/schedule?date=2026-12-28')
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.lunch_window', '13:00–13:40')
            ->assertJsonPath('data.summary.lunch_travel_minutes', 40)
            ->assertJsonPath('data.summary.direct_travel_minutes', 0)
            ->assertJsonPath('data.summary.effective_duty_minutes', 270);
        $this->getJson('/api/v1/teacher/schedule?date=2026-12-29')
            ->assertOk()
            ->assertJsonPath('data.daily_pattern.lunch_window', '14:00–14:40')
            ->assertJsonPath('data.summary.lunch_travel_minutes', 0)
            ->assertJsonPath('data.summary.direct_travel_minutes', 40)
            ->assertJsonPath('data.summary.effective_duty_minutes', 270);

        // 4. Teacher PDF for 2026-12-28 does NOT leak 2026-12-29's lunch change backwards from the same Mon-Sun week!
        $pdfSvc = app(\App\Services\TeacherReportPdfService::class);
        $pdfY = $pdfSvc->buildReportData($this->faculty->fresh(), '2026-12-28');
        $pdfT = $pdfSvc->buildReportData($this->faculty->fresh(), '2026-12-29');
        $this->assertSame('13:00–13:40', $pdfY['weekly_rect_grid']['lunch_window']);
        $this->assertSame('13:00–13:40', $pdfY['daily_pattern']['lunch_window']);
        $this->assertSame(270, $pdfY['daily_summary']['effective_duty_minutes']);
        $this->assertSame('14:00–14:40', $pdfT['weekly_rect_grid']['lunch_window']);
        $this->assertSame('14:00–14:40', $pdfT['daily_pattern']['lunch_window']);
        $this->assertSame(270, $pdfT['daily_summary']['effective_duty_minutes']);

        // 5. OCS Matrix reflects exact per-date wing lunch windows across yesterday, today, AND both future overrides tomorrow!
        Sanctum::actingAs($this->superAdmin, [UserRole::ADMIN_HEAD->value]);
        $m28 = $this->getJson("/api/v1/ocs/matrix?division_id={$parcDiv->id}&date=2026-12-28")->assertOk();
        $m29 = $this->getJson("/api/v1/ocs/matrix?division_id={$parcDiv->id}&date=2026-12-29")->assertOk();
        $m30 = $this->getJson('/api/v1/ocs/matrix?division_id=ALL&all=1&date=2026-12-30')->assertOk();
        $this->assertSame('13:00–13:40', collect($m28->json('data.wing_lunch_policies'))->firstWhere('campus_code', 'PARC')['lunch_window']);
        $this->assertSame('14:00–14:40', collect($m29->json('data.wing_lunch_policies'))->firstWhere('campus_code', 'PARC')['lunch_window']);
        $this->assertSame('14:30–15:10', collect($m30->json('data.wing_lunch_policies'))->firstWhere('campus_code', 'PARC')['lunch_window']);
        $this->assertSame('13:30–14:10', collect($m30->json('data.wing_lunch_policies'))->firstWhere('campus_code', 'PIRC')['lunch_window']);

        // 6. PunctualityGovernanceService: 13:40 task is post-lunch on 2026-12-28, NOT post-lunch on 2026-12-29
        $pgSvc = app(\App\Services\PunctualityGovernanceService::class);
        $ySet = collect($tasksByDate['2026-12-28'])->map->fresh(['campus', 'creditCampus']);
        $tSet = collect($tasksByDate['2026-12-29'])->map->fresh(['campus', 'creditCampus']);
        $this->assertTrue($pgSvc->isPostLunchTask($ySet[1], OperationalPolicy::forDate('2026-12-28'), $ySet, $this->parc, '2026-12-28'));
        $this->assertFalse($pgSvc->isPostLunchTask($tSet[1], OperationalPolicy::forDate('2026-12-29'), $tSet, $this->parc, '2026-12-29'));
    }
}
