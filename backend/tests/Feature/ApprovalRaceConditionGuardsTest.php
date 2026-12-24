<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyPenaltyEntry;
use App\Models\NotificationLog;
use App\Models\PenaltyRule;
use App\Models\TeacherNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ApprovalRaceConditionGuardsTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private User $superAdmin;

    private User $wingAdminA;

    private Faculty $facultyA;

    private Faculty $facultyB;

    private PenaltyRule $rule;

    protected function setUp(): void
    {
        parent::setUp();

        PenaltyRule::ensureDefaults();
        $this->rule = PenaltyRule::query()->where('code', 'PAPER_CORRECTION')->firstOrFail();

        $this->campusA = Campus::query()->create([
            'code' => 'WINGA',
            'name' => 'Wing A Campus',
            'short_name' => 'WA',
            'sort_order' => 1,
        ]);
        $this->campusB = Campus::query()->create([
            'code' => 'WINGB',
            'name' => 'Wing B Campus',
            'short_name' => 'WB',
            'sort_order' => 2,
        ]);

        $this->superAdmin = new User([
            'name' => 'Super Admin',
            'email' => 'super.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->superAdmin->role = UserRole::ADMIN_HEAD;
        $this->superAdmin->campus_id = $this->campusA->id;
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->is_active = true;
        $this->superAdmin->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts', 'user_access_management'];
        $this->superAdmin->save();

        $this->wingAdminA = new User([
            'name' => 'Wing Admin A',
            'email' => 'winga.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $this->wingAdminA->role = UserRole::ACADEMIC_HEAD;
        $this->wingAdminA->campus_id = $this->campusA->id;
        $this->wingAdminA->is_super_admin = false;
        $this->wingAdminA->is_active = true;
        $this->wingAdminA->permissions = ['ocs_scheduler', 'resolutions_approval', 'audit_alerts'];
        $this->wingAdminA->save();

        $teacherUserA = new User([
            'name' => 'Teacher A',
            'email' => 'teacher.a.race@pcp.local',
            'password' => Hash::make('StrongPass@123'),
        ]);
        $teacherUserA->role = UserRole::TEACHER;
        $teacherUserA->campus_id = $this->campusA->id;
        $teacherUserA->is_active = true;
        $teacherUserA->save();

        $this->facultyA = Faculty::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_code' => 'RFA1',
            'name' => 'Faculty Race A',
            'subject' => 'Physics',
            'home_campus_id' => $this->campusA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $this->facultyB = Faculty::query()->create([
            'faculty_code' => 'RFB1',
            'name' => 'Faculty Race B',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->campusB->id,
            'min_daily_duty_minutes' => 480,
        ]);
    }

    public function test_approve_dsp_is_idempotent_without_duplicate_notification_and_rejects_archived(): void
    {
        $pendingPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A1',
            'subject' => 'Physics',
            'title' => 'Pending DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 4,
            'total_planned_days' => 4,
            'status' => 'PENDING_APPROVAL',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
            'submitted_by_faculty_id' => $this->facultyA->id,
        ]);

        $archivedPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A2',
            'subject' => 'Physics',
            'title' => 'Archived DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 4,
            'total_planned_days' => 4,
            'status' => 'ARCHIVED',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
            'submitted_by_faculty_id' => $this->facultyA->id,
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->putJson("/api/v1/governance/dsp/{$pendingPlan->id}/approve", [
            'approval_note' => 'First approval',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $notifCountAfterFirst = NotificationLog::query()
            ->where('event_type', 'DSP_PLAN_APPROVED')
            ->where('faculty_id', $this->facultyA->id)
            ->count();
        $this->assertSame(1, $notifCountAfterFirst);

        // Second approval attempt is idempotent and does NOT emit a duplicate notification
        $this->putJson("/api/v1/governance/dsp/{$pendingPlan->id}/approve", [
            'approval_note' => 'Duplicate retry',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $this->assertSame(
            1,
            NotificationLog::query()
                ->where('event_type', 'DSP_PLAN_APPROVED')
                ->where('faculty_id', $this->facultyA->id)
                ->count(),
        );
        $this->assertSame('First approval', $pendingPlan->fresh()->approval_note);

        // Archived DSP plans cannot be re-activated via approve endpoint
        $this->putJson("/api/v1/governance/dsp/{$archivedPlan->id}/approve")
            ->assertStatus(422);
        $this->assertSame('ARCHIVED', $archivedPlan->fresh()->status);

        // Non-pending draft plans are also rejected with 422
        $draftPlan = DspPlan::query()->create([
            'campus_id' => $this->campusA->id,
            'batch_display' => 'RACE-A3',
            'subject' => 'Physics',
            'title' => 'Draft DSP',
            'start_date' => '2026-12-20',
            'total_lectures' => 2,
            'total_planned_days' => 2,
            'status' => 'DRAFT',
            'is_master_plan' => false,
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $this->putJson("/api/v1/governance/dsp/{$draftPlan->id}/approve")
            ->assertStatus(422);
        $this->assertSame('DRAFT', $draftPlan->fresh()->status);
    }

    public function test_penalty_approve_and_reject_cannot_double_transition_or_cross_reverse(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Case 1: Double approve + reject after approve
        $entryOne = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL');

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/approve", [
            'note' => 'Verified',
        ])->assertOk()->assertJsonPath('data.status', 'ACTIVE');

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/approve", [
            'note' => 'Duplicate retry',
        ])->assertStatus(422);

        $this->postJson("/api/v1/governance/penalties/{$entryOne->id}/reject", [
            'reason' => 'Attempted reversal after approval',
        ])->assertStatus(422);

        $this->assertSame('ACTIVE', $entryOne->fresh()->status);
        $this->assertSame(
            1,
            AuditTrail::query()
                ->where('entity_type', 'FacultyPenaltyEntry')
                ->where('entity_id', $entryOne->id)
                ->where('action', 'APPROVE_PENALTY_FAULT')
                ->count(),
        );
        $this->assertSame(
            1,
            NotificationLog::query()
                ->where('event_type', 'PENALTY_POINT_ADDED')
                ->where('faculty_id', $this->facultyA->id)
                ->count(),
        );

        // Case 2: Reject atomically updates linked notice, then approve is blocked
        $notice = TeacherNotice::query()->create([
            'faculty_id' => $this->facultyA->id,
            'campus_id' => $this->campusA->id,
            'issued_by_user_id' => $this->superAdmin->id,
            'notice_date' => '2026-12-20',
            'week_start_date' => '2026-12-14',
            'reference_no' => 'PCP/RACE/001',
            'category' => 'LATE_ENTRY',
            'severity' => 'WARNING',
            'title' => 'Race Test Notice',
            'message' => 'Linked notice for reject/approve guard.',
            'reply_status' => 'NONE',
        ]);
        $entryTwo = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL', $notice->id);

        $this->postJson("/api/v1/governance/penalties/{$entryTwo->id}/reject", [
            'reason' => 'Dismissed after verification',
        ])->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);

        $this->postJson("/api/v1/governance/penalties/{$entryTwo->id}/approve")
            ->assertStatus(422);

        $this->assertSame('REJECTED', $entryTwo->fresh()->status);
        $this->assertSame('NOTICE_REJECTED', $notice->fresh()->reply_status);
    }

    public function test_waive_penalty_enforces_active_state_single_transition_and_wing_scope(): void
    {
        $pendingEntry = $this->createPenaltyEntry($this->facultyA, 'PENDING_APPROVAL');
        $activeEntryA = $this->createPenaltyEntry($this->facultyA, 'ACTIVE');
        $activeEntryB = $this->createPenaltyEntry($this->facultyB, 'ACTIVE');

        // Wing A admin cannot waive Wing B entry
        Sanctum::actingAs($this->wingAdminA);
        $this->postJson("/api/v1/governance/penalties/{$activeEntryB->id}/waive", [
            'reason' => 'Cross-wing attempt',
        ])->assertForbidden();
        $this->assertSame('ACTIVE', $activeEntryB->fresh()->status);

        Sanctum::actingAs($this->superAdmin);

        // Cannot waive PENDING_APPROVAL entry
        $this->postJson("/api/v1/governance/penalties/{$pendingEntry->id}/waive", [
            'reason' => 'Not yet active',
        ])->assertStatus(422);
        $this->assertSame('PENDING_APPROVAL', $pendingEntry->fresh()->status);

        // First waive succeeds; second waive fails cleanly
        $this->postJson("/api/v1/governance/penalties/{$activeEntryA->id}/waive", [
            'reason' => 'Approved waiver',
        ])->assertOk()->assertJsonPath('data.status', 'WAIVED');

        $this->postJson("/api/v1/governance/penalties/{$activeEntryA->id}/waive", [
            'reason' => 'Duplicate waiver retry',
        ])->assertStatus(422);

        $this->assertSame('WAIVED', $activeEntryA->fresh()->status);
        $this->assertSame(
            1,
            AuditTrail::query()
                ->where('entity_type', 'FacultyPenaltyEntry')
                ->where('entity_id', $activeEntryA->id)
                ->where('action', 'WAIVE_PENALTY_FAULT')
                ->count(),
        );
    }

    private function createPenaltyEntry(
        Faculty $faculty,
        string $status,
        ?int $teacherNoticeId = null,
    ): FacultyPenaltyEntry {
        return FacultyPenaltyEntry::query()->create([
            'faculty_id' => $faculty->id,
            'campus_id' => $faculty->home_campus_id,
            'penalty_rule_id' => $this->rule->id,
            'teacher_notice_id' => $teacherNoticeId,
            'entry_date' => '2026-12-20',
            'billing_month' => '2026-12',
            'rule_code' => $this->rule->code,
            'rule_name' => $this->rule->name,
            'points' => 2,
            'quantity' => 1,
            'total_points' => 2,
            'source' => 'MANUAL',
            'status' => $status,
            'reason' => 'Race condition guard test entry',
            'recorded_by_user_id' => $this->superAdmin->id,
        ]);
    }
}
