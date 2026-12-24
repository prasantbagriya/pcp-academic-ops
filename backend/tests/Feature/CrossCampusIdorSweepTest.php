<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\CustomPushBroadcast;
use App\Models\DspChangeRequest;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyEntry;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\PenaltyRule;
use App\Models\QuestionPaperTask;
use App\Models\Room;
use App\Models\StaffCoverageOverride;
use App\Models\TaskTypeOption;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CrossCampusIdorSweepTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private User $wingAdminA;

    private User $teacherUserA;

    private User $userB;

    private Faculty $facultyA;

    private Faculty $facultyB;

    private Building $buildingB;

    private OcsSlot $slotB;

    private DspPlan $dspB;

    private DspChangeRequest $changeRequestB;

    private FacultyPenaltyEntry $penaltyB;

    private FacultyLeave $leaveB;

    private StaffCoverageOverride $overrideB;

    private CustomPushBroadcast $broadcastB;

    private TeacherNotice $noticeB;

    private QuestionPaperTask $paperB;

    private FacultyPenaltyMonthlyLedger $ledgerB;

    protected function setUp(): void
    {
        parent::setUp();

        PenaltyRule::ensureDefaults();
        TaskTypeOption::ensureDefaults();
        $rule = PenaltyRule::query()->firstOrFail();

        $this->campusA = Campus::query()->create(['code' => 'SWPA', 'name' => 'Sweep Wing A', 'short_name' => 'SA', 'sort_order' => 1]);
        $this->campusB = Campus::query()->create(['code' => 'SWPB', 'name' => 'Sweep Wing B', 'short_name' => 'SB', 'sort_order' => 2]);

        $buildingA = Building::query()->create(['campus_id' => $this->campusA->id, 'code' => 'SBA', 'name' => 'Block A', 'total_floors' => 2, 'is_active' => true]);
        $buildingB = Building::query()->create(['campus_id' => $this->campusB->id, 'code' => 'SBB', 'name' => 'Block B', 'total_floors' => 2, 'is_active' => true]);
        $this->buildingB = $buildingB;
        $roomB = Room::query()->create(['campus_id' => $this->campusB->id, 'building_id' => $buildingB->id, 'room_no' => 'B-202', 'floor_number' => 2, 'floor_label' => '2nd Floor', 'capacity' => 50, 'is_active' => true]);
        $divB = OcsDivision::query()->create(['campus_id' => $this->campusB->id, 'code' => 'SWPDB', 'name' => 'Sweep Div B', 'stream' => 'JEE', 'sort_order' => 1]);

        $this->wingAdminA = $this->makeUser('winga@sweep.test', UserRole::ACADEMIC_HEAD, $this->campusA->id, [
            'ocs_scheduler',
            'faculty_dpr',
            'reports_all_faculty',
            'resolutions_approval',
            'notices_dispatch',
            'user_access_management',
            'profile_directory',
            'ca_payroll_approval',
            'building_incharge',
            'floor_manager',
            'audit_alerts',
        ]);
        $this->teacherUserA = $this->makeUser('teachera@sweep.test', UserRole::TEACHER, $this->campusA->id, [
            'teacher_portal',
            'reports_self',
            'notices_self',
            'resolutions_self',
        ]);
        $this->userB = $this->makeUser('userb@sweep.test', UserRole::TEACHER, $this->campusB->id, [
            'teacher_portal',
            'reports_self',
            'notices_self',
        ]);
        $schedB = $this->makeUser('schedb@sweep.test', UserRole::SCHEDULER, $this->campusB->id, ['ocs_scheduler']);
        $schedB2 = $this->makeUser('schedb2@sweep.test', UserRole::SCHEDULER, $this->campusB->id, ['ocs_scheduler']);

        $this->facultyA = Faculty::query()->create([
            'user_id' => $this->teacherUserA->id,
            'faculty_code' => 'SFA1',
            'name' => 'Sweep Faculty A',
            'subject' => 'Physics',
            'home_campus_id' => $this->campusA->id,
            'min_daily_duty_minutes' => 480,
        ]);
        $this->facultyB = Faculty::query()->create([
            'user_id' => $this->userB->id,
            'faculty_code' => 'SFB1',
            'name' => 'Sweep Faculty B',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campusB->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $this->slotB = OcsSlot::query()->create([
            'ocs_division_id' => $divB->id,
            'schedule_date' => '2026-12-28',
            'weekday' => 1,
            'campus_id' => $this->campusB->id,
            'building_id' => $buildingB->id,
            'room_id' => $roomB->id,
            'faculty_id' => $this->facultyB->id,
            'batch_display' => 'B-BATCH',
            'subject' => 'Chemistry',
            'task_type' => 'OFFLINE_CLASS',
            'execution_campus_id' => $this->campusB->id,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'day_rule' => 'DAILY',
            'status' => 'DRAFT',
        ]);

        $this->dspB = DspPlan::query()->create([
            'campus_id' => $this->campusB->id,
            'batch_display' => 'B-BATCH',
            'subject' => 'Chemistry',
            'title' => 'Wing B DSP',
            'start_date' => '2026-12-28',
            'total_lectures' => 3,
            'total_planned_days' => 3,
            'status' => 'PENDING_APPROVAL',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $schedB->id,
            'submitted_by_faculty_id' => $this->facultyB->id,
        ]);

        $this->changeRequestB = DspChangeRequest::query()->create([
            'dsp_plan_id' => $this->dspB->id,
            'requested_by_faculty_id' => $this->facultyB->id,
            'request_type' => 'DATE_SHIFT',
            'reason' => 'Wing B shift',
            'status' => 'PENDING',
        ]);

        $this->penaltyB = FacultyPenaltyEntry::query()->create([
            'faculty_id' => $this->facultyB->id,
            'campus_id' => $this->campusB->id,
            'penalty_rule_id' => $rule->id,
            'entry_date' => '2026-12-20',
            'billing_month' => '2026-12',
            'rule_code' => $rule->code,
            'rule_name' => $rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'MANUAL',
            'status' => 'PENDING_APPROVAL',
            'reason' => 'Wing B penalty',
            'recorded_by_user_id' => $schedB->id,
        ]);

        $this->leaveB = FacultyLeave::query()->create([
            'user_id' => $this->userB->id,
            'faculty_id' => $this->facultyB->id,
            'leave_date' => '2026-12-29',
            'leave_type' => 'CL',
            'status' => 'PENDING',
            'reason' => 'Personal',
        ]);

        $this->overrideB = StaffCoverageOverride::query()->create([
            'coverage_date' => '2026-12-28',
            'role_type' => 'OCS_SCHEDULER',
            'campus_id' => $this->campusB->id,
            'building_id' => $buildingB->id,
            'original_user_id' => $schedB->id,
            'replacement_user_id' => $schedB2->id,
            'is_active' => true,
            'assigned_by_user_id' => $schedB->id,
        ]);

        $this->broadcastB = CustomPushBroadcast::query()->create([
            'created_by_user_id' => $schedB->id,
            'campus_id' => $this->campusB->id,
            'title' => 'Wing B Broadcast',
            'body' => 'Private wing B notice.',
            'category' => 'GENERAL',
            'target_mode' => 'ALL_CAMPUS',
            'dispatch_mode' => 'SCHEDULED',
            'status' => 'SCHEDULED',
            'scheduled_for' => now()->addHours(2),
        ]);

        $this->noticeB = TeacherNotice::query()->create([
            'faculty_id' => $this->facultyB->id,
            'campus_id' => $this->campusB->id,
            'issued_by_user_id' => $schedB->id,
            'notice_date' => '2026-12-20',
            'week_start_date' => '2026-12-14',
            'reference_no' => 'PCP/SWPB/001',
            'category' => 'LATE_ENTRY',
            'severity' => 'WARNING',
            'title' => 'Wing B Notice',
            'message' => 'Wing B private notice.',
            'reply_status' => 'PENDING_REVIEW',
            'teacher_reply' => 'Explained.',
        ]);

        $this->paperB = QuestionPaperTask::query()->create([
            'campus_id' => $this->campusB->id,
            'faculty_id' => $this->facultyB->id,
            'assigned_by_user_id' => $schedB->id,
            'title' => 'Wing B Paper',
            'subject' => 'Chemistry',
            'batch_label' => 'B-BATCH',
            'due_at' => now()->addDays(5),
            'status' => 'SUBMITTED',
        ]);

        $this->ledgerB = FacultyPenaltyMonthlyLedger::query()->create([
            'billing_month' => '2026-12',
            'faculty_id' => $this->facultyB->id,
            'opening_carry_forward_points' => 0,
            'month_fault_points' => 5,
            'gross_points' => 5,
            'points_per_half_cl' => 5,
            'half_cl_units' => 1,
            'cl_deducted' => 0.5,
            'closing_carry_forward_points' => 0,
            'ca_status' => 'PENDING_CA_REVIEW',
            'generated_by_user_id' => $schedB->id,
        ]);

        $this->assertNotSame($buildingA->id, $buildingB->id);
    }

    public function test_wing_a_admin_cannot_read_modify_or_delete_wing_b_resources(): void
    {
        Sanctum::actingAs($this->wingAdminA);

        $this->putJson("/api/v1/ocs/slots/{$this->slotB->id}", [
            'campus_id' => $this->campusB->id,
            'building_id' => $this->buildingB->id,
            'schedule_date' => '2026-12-28',
            'start_time' => '11:00',
            'end_time' => '12:00',
            'task_type' => 'OFFLINE_CLASS',
        ])->assertStatus(403);
        $this->putJson("/api/v1/ocs/slots/{$this->slotB->id}", [
            'campus_id' => $this->campusA->id,
            'building_id' => $this->buildingB->id,
            'schedule_date' => '2026-12-28',
            'start_time' => '11:00',
            'end_time' => '12:00',
            'task_type' => 'OFFLINE_CLASS',
        ])->assertStatus(403);
        $this->postJson("/api/v1/ocs/slots/{$this->slotB->id}/assign-substitute", [
            'substitute_faculty_id' => $this->facultyA->id,
        ])->assertStatus(403);
        $this->deleteJson("/api/v1/ocs/slots/{$this->slotB->id}")->assertStatus(403);

        $this->putJson("/api/v1/governance/dsp/{$this->dspB->id}/approve")->assertStatus(403);
        $this->putJson("/api/v1/governance/dsp/{$this->dspB->id}/archive")->assertStatus(403);
        $this->postJson("/api/v1/governance/dsp-change-requests/{$this->changeRequestB->id}/review", [
            'decision' => 'REJECT',
        ])->assertStatus(403);

        $this->postJson("/api/v1/governance/penalties/{$this->penaltyB->id}/approve")->assertStatus(403);
        $this->postJson("/api/v1/governance/penalties/{$this->penaltyB->id}/reject", ['reason' => 'IDOR'])->assertStatus(403);
        $this->postJson("/api/v1/governance/penalties/{$this->penaltyB->id}/waive", ['reason' => 'IDOR'])->assertStatus(403);

        $this->putJson("/api/v1/governance/leaves/{$this->leaveB->id}/status", ['status' => 'APPROVED'])->assertStatus(403);
        $this->postJson("/api/v1/governance/staff-coverage/{$this->overrideB->id}/deactivate")->assertStatus(403);

        $this->postJson("/api/v1/broadcasts/{$this->broadcastB->id}/send-now")->assertStatus(403);
        $this->postJson("/api/v1/broadcasts/{$this->broadcastB->id}/cancel")->assertStatus(403);

        $this->postJson("/api/v1/admin/notices/{$this->noticeB->id}/review-reply", ['decision' => 'ACCEPTED'])->assertStatus(403);
        $this->getJson("/api/v1/notices/{$this->noticeB->id}/pdf")->assertStatus(403);
        $this->getJson("/api/v1/faculty/{$this->facultyB->id}/report-pdf")->assertStatus(403);

        $this->postJson("/api/v1/question-papers/{$this->paperB->id}/verify")->assertStatus(403);
        $this->postJson("/api/v1/question-papers/{$this->paperB->id}/cancel", ['reason' => 'IDOR'])->assertStatus(403);

        $this->postJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/review", ['status' => 'APPROVED'])->assertStatus(403);
        $this->getJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/notice-pdf")->assertStatus(403);

        $this->putJson("/api/v1/profiles/faculty/{$this->facultyB->id}", ['name' => 'Tampered'])->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$this->userB->id}", ['name' => 'Tampered'])->assertStatus(403);
        $this->postJson("/api/v1/admin/users/{$this->userB->id}/toggle-active")->assertStatus(403);
        $this->deleteJson("/api/v1/admin/users/{$this->userB->id}")->assertStatus(403);

        // Verify zero mutations occurred on Wing B records
        $this->assertSame('DRAFT', $this->slotB->fresh()->status->value);
        $this->assertSame('PENDING_APPROVAL', $this->dspB->fresh()->status);
        $this->assertSame('PENDING', $this->changeRequestB->fresh()->status);
        $this->assertSame('PENDING_APPROVAL', $this->penaltyB->fresh()->status);
        $this->assertSame('PENDING', $this->leaveB->fresh()->status);
        $this->assertTrue((bool) $this->overrideB->fresh()->is_active);
        $this->assertSame('SCHEDULED', $this->broadcastB->fresh()->status);
        $this->assertSame('PENDING_REVIEW', $this->noticeB->fresh()->reply_status);
        $this->assertSame('SUBMITTED', $this->paperB->fresh()->status);
        $this->assertSame('PENDING_CA_REVIEW', $this->ledgerB->fresh()->ca_status);
        $this->assertSame('Sweep Faculty B', $this->facultyB->fresh()->name);
        $this->assertTrue((bool) $this->userB->fresh()->is_active);
    }

    public function test_teacher_a_cannot_read_other_teachers_private_records_or_pdfs(): void
    {
        Sanctum::actingAs($this->teacherUserA);

        $this->getJson("/api/v1/faculty/{$this->facultyB->id}/dpr")->assertStatus(403);
        $this->getJson("/api/v1/notices/{$this->noticeB->id}/pdf")->assertStatus(403);
        $this->getJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/notice-pdf")->assertStatus(403);
        $this->getJson("/api/v1/profiles/faculty/{$this->facultyB->id}")->assertStatus(403);
        $this->getJson("/api/v1/profiles/user/{$this->userB->id}")->assertStatus(403);
    }

    /**
     * @param  list<string>  $perms
     */
    private function makeUser(string $email, UserRole $role, int $campusId, array $perms): User
    {
        $u = new User([
            'name' => $email,
            'email' => $email,
            'phone' => '9100000'.random_int(100, 999),
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->visibility_mode = 'WING_SCOPED';
        $u->is_super_admin = false;
        $u->is_active = true;
        $u->permissions = $perms;
        $u->save();

        return $u;
    }
}
