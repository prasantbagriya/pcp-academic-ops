<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\NotificationLog;
use App\Models\PenaltyRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CaPayrollDspAndClNoticeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private User $adminHead;

    private User $caUser;

    private User $teacherUser;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road',
            'short_name' => 'PaRC',
            'sort_order' => 1,
        ]);

        $this->adminHead = User::query()->create([
            'name' => 'Academic Head',
            'email' => 'ah@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->adminHead->role = UserRole::ADMIN_HEAD;
        $this->adminHead->is_super_admin = true;
        $this->adminHead->save();

        $this->caUser = User::query()->create([
            'name' => 'CA Accounts',
            'email' => 'ca@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->caUser->role = UserRole::CA_ACCOUNTS;
        $this->caUser->save();

        $this->teacherUser = User::query()->create([
            'name' => 'Teacher A',
            'email' => 'ta@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9101',
            'faculty_code' => 'FT-A',
            'name' => 'Faculty Alpha',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
    }

    public function test_full_dsp_penalty_carry_forward_ca_approval_and_pdf_notice_workflow(): void
    {
        PenaltyRule::ensureDefaults();

        // 1. Teachers cannot create Master Plans directly (must submit Revision Request); AH owns Master Plans
        Sanctum::actingAs($this->teacherUser);
        $this->postJson('/api/v1/teacher/dsp-plans', [
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'title' => 'Electrostatics DSP',
            'start_date' => '2026-11-02',
            'raw_text' => "1 | Coulomb Law | Basics | 1\n2 | Electric Field | Dipole | 1",
        ])->assertForbidden();

        Sanctum::actingAs($this->adminHead);
        $dspRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'title' => 'Electrostatics DSP',
            'start_date' => '2026-11-02',
            'owner_faculty_id' => $this->faculty->id,
            'raw_text' => "1 | Coulomb Law | Basics | 1\n2 | Electric Field | Dipole | 1",
        ])->assertCreated()
            ->assertJsonPath('data.status', 'ACTIVE');

        $planId = (int) $dspRes->json('data.id');
        Sanctum::actingAs($this->teacherUser);
        $this->getJson('/api/v1/teacher/dsp-plans')
            ->assertOk()
            ->assertJsonPath('data.plans.0.id', $planId);

        // 2. Super Admin configures policy & rule in Settings
        Sanctum::actingAs($this->adminHead);
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'penalty_points_per_half_cl' => 9,
            'penalty_cl_step' => 0.5,
            'penalty_carry_forward_enabled' => true,
            'penalty_cycle_day' => 10,
            'ca_dispatch_day' => 1,
            'ca_dispatch_time' => '09:00',
            'auto_send_ca_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.ca_dispatch_day', 1)
            ->assertJsonPath('data.penalty_carry_forward_enabled', true);

        $rule = PenaltyRule::query()->where('code', 'PAPER_CORRECTION')->firstOrFail();
        $this->putJson("/api/v1/governance/penalty-rules/{$rule->id}", [
            'default_points' => 3,
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.default_points', 3);

        // 3. AH approves teacher-submitted DSP plan -> ACTIVE
        $this->putJson("/api/v1/governance/dsp/{$planId}/approve", [
            'approval_note' => 'Approved for Nov batch',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->assertSame('ACTIVE', DspPlan::query()->find($planId)?->status);

        // 4. AH records 12 fault pts in 2026-11 (4 x 3 pts) -> 0.5 CL deducted + 3 pts carry-forward
        $this->postJson('/api/v1/governance/penalties', [
            'faculty_id' => $this->faculty->id,
            'penalty_rule_id' => $rule->id,
            'quantity' => 4,
            'entry_date' => '2026-11-15',
            'reason' => '4 paper correction errors in Test-2',
        ])->assertCreated();

        // Dispatch 2026-11 to CA
        $this->postJson('/api/v1/governance/penalties/send-to-ca', [
            'billing_month' => '2026-11',
            'dispatch_notices' => true,
            'custom_ah_note' => 'Verified by AH for Nov payroll',
        ])->assertOk()
            ->assertJsonPath('data.dispatched_count', 1)
            ->assertJsonPath('data.ca_users_notified', 1);

        $novLedger = FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('billing_month', '2026-11')
            ->firstOrFail();
        $this->assertSame(12, $novLedger->gross_points);
        $this->assertSame(0.5, (float) $novLedger->cl_deducted);
        $this->assertSame(3, $novLedger->closing_carry_forward_points);
        $this->assertSame('SENT_TO_CA', $novLedger->ca_status);

        // 5. Next month (2026-12): add 6 pts -> 3 (carry) + 6 = 9 pts -> 0.5 CL, 0 carry
        $this->postJson('/api/v1/governance/penalties', [
            'faculty_id' => $this->faculty->id,
            'penalty_rule_id' => $rule->id,
            'quantity' => 2,
            'entry_date' => '2026-12-05',
            'reason' => '2 errors in Dec paper',
        ])->assertCreated();
        $this->postJson('/api/v1/governance/penalties/monthly-generate', [
            'billing_month' => '2026-12',
            'dispatch_notices' => false,
        ])->assertOk();

        $decLedger = FacultyPenaltyMonthlyLedger::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('billing_month', '2026-12')
            ->firstOrFail();
        $this->assertSame(3, $decLedger->opening_carry_forward_points);
        $this->assertSame(6, $decLedger->month_fault_points);
        $this->assertSame(9, $decLedger->gross_points);
        $this->assertSame(0.5, (float) $decLedger->cl_deducted);
        $this->assertSame(0, $decLedger->closing_carry_forward_points);

        // 6. Reports overview + CSV include penalty_cl_ledger
        $this->getJson('/api/v1/reports/overview?scope=ALL&date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.tables.penalty_cl_ledger.rows.0.cl_deducted', 0.5)
            ->assertJsonPath('data.tables.penalty_cl_ledger.rows.0.closing_carry_forward_points', 3);

        $csv = $this->get('/api/v1/reports/export-csv?report_type=penalty_cl_ledger&date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('FT-A', $csv);
        $this->assertStringContainsString('Error/Correction in Question Paper', $csv);

        // 7. Teacher cannot approve CA statements or view CA summary PDF
        Sanctum::actingAs($this->teacherUser);
        $this->postJson("/api/v1/ca/ledgers/{$novLedger->id}/review", ['decision' => 'APPROVED'])
            ->assertForbidden();
        $this->get('/api/v1/ca/summary-pdf?billing_month=2026-11')
            ->assertForbidden();

        // Teacher downloads own CL Notice PDF
        $this->get('/api/v1/teacher/penalty-notice-pdf?month=2026-11')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // 8. CA reviews, downloads PDFs & CSV, returns query, then approves
        Sanctum::actingAs($this->caUser);
        $this->getJson('/api/v1/ca/ledgers?billing_month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.summary.sent_to_ca_count', 1)
            ->assertJsonPath('data.rows.0.entries.0.reason', '4 paper correction errors in Test-2');

        $this->get("/api/v1/ca/ledgers/{$novLedger->id}/notice-pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->get('/api/v1/ca/summary-pdf?billing_month=2026-11&include_reasons=1&include_carry=1')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->get('/api/v1/ca/export-csv?billing_month=2026-11')
            ->assertOk();

        $this->postJson("/api/v1/ca/ledgers/{$novLedger->id}/review", [
            'decision' => 'RETURNED',
            'remarks' => 'Please confirm Test-2 count',
        ])->assertOk()->assertJsonPath('data.ca_status', 'RETURNED');

        // CA Query notifies Academic Head (NOT the teacher) with faculty_id=null and target_url=/ca
        $this->assertTrue(
            NotificationLog::query()
                ->where('event_type', 'CA_CL_RETURNED')
                ->where('user_id', $this->adminHead->id)
                ->whereNull('faculty_id')
                ->exists()
        );
        $this->assertFalse(
            NotificationLog::query()
                ->where('event_type', 'CA_CL_RETURNED')
                ->where('user_id', $this->teacherUser->id)
                ->exists()
        );

        $this->postJson("/api/v1/ca/ledgers/{$novLedger->id}/review", [
            'decision' => 'APPROVED',
            'remarks' => 'Verified with AH, approved for payroll.',
        ])->assertOk()->assertJsonPath('data.ca_status', 'APPROVED');

        $this->assertTrue(
            NotificationLog::query()
                ->where('event_type', 'CA_CL_APPROVED')
                ->where('user_id', $this->teacherUser->id)
                ->where('faculty_id', $this->faculty->id)
                ->exists()
        );

        // 9. Scheduled Artisan command stays idempotent & preserves APPROVED status
        $this->artisan('penalties:dispatch-monthly-ca', ['--month' => '2026-11', '--force' => true])
            ->assertExitCode(0);
        $this->assertSame('APPROVED', $novLedger->fresh()->ca_status);

        // 10. Teacher sees CA APPROVED status in /teacher/penalties
        Sanctum::actingAs($this->teacherUser);
        $this->getJson('/api/v1/teacher/penalties?billing_month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.monthly_ledger.ca_status', 'APPROVED');

        // 11. Waive is locked once billing month is SENT_TO_CA or APPROVED, allowed on DRAFT/RETURNED
        Sanctum::actingAs($this->adminHead);
        $novEntry = \App\Models\FacultyPenaltyEntry::query()
            ->where('faculty_id', $this->faculty->id)
            ->where('billing_month', '2026-11')
            ->where('status', 'ACTIVE')
            ->firstOrFail();

        // While APPROVED -> locked in list & 422 on waive API
        $this->getJson('/api/v1/governance/penalties?billing_month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.entries.0.waive_locked', true);
        $this->postJson("/api/v1/governance/penalties/{$novEntry->id}/waive", [
            'reason' => 'Trying to waive after CA approved',
        ])->assertStatus(422);

        // If CA returns it -> waive is unlocked again
        Sanctum::actingAs($this->caUser);
        $this->postJson("/api/v1/ca/ledgers/{$novLedger->id}/review", [
            'decision' => 'RETURNED',
            'remarks' => 'Need correction on entry',
        ])->assertOk();

        Sanctum::actingAs($this->adminHead);
        $this->getJson('/api/v1/governance/penalties?billing_month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.entries.0.waive_locked', false);
        $this->postJson("/api/v1/governance/penalties/{$novEntry->id}/waive", [
            'reason' => 'Correction confirmed after CA return',
        ])->assertOk()->assertJsonPath('data.status', 'WAIVED');

        // Already waived entry cannot be waived again
        $this->postJson("/api/v1/governance/penalties/{$novEntry->id}/waive", [
            'reason' => 'Second waive attempt',
        ])->assertStatus(422);

        // 12. Wing-scoped user with ca_payroll_approval cannot review or download another wing's ledger PDF
        $otherWing = Campus::query()->create([
            'code' => 'PIRC',
            'name' => 'Piprali Road',
            'short_name' => 'PiRC',
            'sort_order' => 2,
        ]);
        $wingCaUser = User::query()->create([
            'name' => 'PIRC Scoped CA',
            'email' => 'ca.pirc@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $wingCaUser->role = UserRole::FLOOR_INCHARGE;
        $wingCaUser->campus_id = $otherWing->id;
        $wingCaUser->permissions = ['ca_payroll_approval'];
        $wingCaUser->is_active = true;
        $wingCaUser->save();

        Sanctum::actingAs($wingCaUser);
        $this->postJson("/api/v1/ca/ledgers/{$novLedger->id}/review", [
            'decision' => 'APPROVED',
            'remarks' => 'Cross-wing attempt',
        ])->assertStatus(403);
        $this->get("/api/v1/ca/ledgers/{$novLedger->id}/notice-pdf")
            ->assertStatus(403);

        // 13. Teacher cannot leak scheduler compliance rows or export scheduler CSV via reports API
        Sanctum::actingAs($this->teacherUser);
        $teacherReport = $this->getJson('/api/v1/reports/overview?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk();
        $this->assertSame([], $teacherReport->json('data.tables.scheduler_submissions.daily_rows'));
        $this->assertSame([], $teacherReport->json('data.tables.scheduler_submissions.wing_summary'));
        $this->get('/api/v1/reports/export-csv?report_type=scheduler_submissions&date_from=2026-11-01&date_to=2026-11-30')
            ->assertStatus(403);
    }
}
