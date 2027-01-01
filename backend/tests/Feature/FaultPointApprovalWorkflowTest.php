<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyPenaltyEntry;
use App\Models\MonitoringLog;
use App\Models\PenaltyRule;
use App\Models\User;
use App\Services\PenaltyLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FaultPointApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_dpr_submission_and_auto_late_require_ah_approval_before_teacher_ledger(): void
    {
        PenaltyRule::ensureDefaults();

        $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PARC', 'sort_order' => 1]);
        $wingB = Campus::query()->create(['code' => 'JEC', 'name' => 'JEC Wing', 'short_name' => 'JEC', 'sort_order' => 2]);

        $ah = User::query()->create(['name' => 'Academic Head', 'email' => 'ah.fp@example.com', 'password' => Hash::make('Pcp@2026')]);
        $ah->role = UserRole::ADMIN_HEAD;
        $ah->is_super_admin = true;
        $ah->is_active = true;
        $ah->save();

        $schedA = User::query()->create(['name' => 'Scheduler A', 'email' => 'sa.fp@example.com', 'password' => Hash::make('Pcp@2026')]);
        $schedA->role = UserRole::SCHEDULER;
        $schedA->campus_id = $wingA->id;
        $schedA->permissions = ['ocs_scheduler', 'faculty_dpr'];
        $schedA->is_active = true;
        $schedA->save();

        $teacherUserA = User::query()->create(['name' => 'Teacher A', 'email' => 'ta.fp@example.com', 'password' => Hash::make('Pcp@2026')]);
        $teacherUserA->role = UserRole::TEACHER;
        $teacherUserA->campus_id = $wingA->id;
        $teacherUserA->is_active = true;
        $teacherUserA->save();

        $facA = Faculty::query()->create([
            'user_id' => $teacherUserA->id,
            'faculty_code' => 'FA1',
            'name' => 'Faculty A',
            'subject' => 'Physics',
            'home_campus_id' => $wingA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $facB = Faculty::query()->create([
            'faculty_code' => 'FB1',
            'name' => 'Faculty B',
            'subject' => 'Chemistry',
            'home_campus_id' => $wingB->id,
            'min_daily_duty_minutes' => 480,
        ]);

        // 1. Scheduler fetches selectable catalog rules (official PDF 18-rule catalog)
        Sanctum::actingAs($schedA);
        $this->getJson('/api/v1/governance/penalty-rules/selectable')
            ->assertOk()
            ->assertJsonCount(18, 'data');

        // 2. Scheduler cannot submit for out-of-wing teacher
        $this->postJson('/api/v1/governance/penalties/submit-from-dpr', [
            'faculty_id' => $facB->id,
            'custom_rule_name' => 'Cross wing test',
            'points_override' => 3,
            'entry_date' => '2026-12-16',
        ])->assertForbidden();

        // 3. Scheduler submits custom discipline point from DPR -> PENDING_APPROVAL
        $subId = (int) $this->postJson('/api/v1/governance/penalties/submit-from-dpr', [
            'faculty_id' => $facA->id,
            'custom_rule_name' => 'Phone Usage During Class',
            'quantity' => 1,
            'points_override' => 4,
            'entry_date' => '2026-12-16',
            'reason' => 'Observed in Room 101',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'PENDING_APPROVAL')
            ->assertJsonPath('data.source', 'SCHEDULER_DPR')
            ->assertJsonPath('data.total_points', 4)
            ->json('data.id');

        // 4. Scheduler cannot self-approve
        $this->postJson("/api/v1/governance/penalties/{$subId}/approve")->assertForbidden();

        // 5. Auto-late entry created by system -> PENDING_APPROVAL (not ACTIVE yet!)
        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-16',
            'faculty_id' => $facA->id,
            'campus_id' => $wingA->id,
            'credit_campus_id' => $wingA->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $task->id,
            'logged_by_user_id' => $ah->id,
            'status' => 'HELD',
        ]);
        $autoEntry = app(PenaltyLedgerService::class)->syncAutoLatePenalty($task, $log, 12, $ah);
        $this->assertNotNull($autoEntry);
        $this->assertSame('PENDING_APPROVAL', $autoEntry->status);

        // 6. Teacher CANNOT see pending points & total is 0 before AH approval
        Sanctum::actingAs($teacherUserA);
        $this->getJson('/api/v1/teacher/penalties?billing_month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.month_fault_points', 0)
            ->assertJsonCount(0, 'data.entries');

        // 7. Submit a second DPR point to test rejection
        Sanctum::actingAs($schedA);
        $rejId = (int) $this->postJson('/api/v1/governance/penalties/submit-from-dpr', [
            'faculty_id' => $facA->id,
            'custom_rule_name' => 'Wrong Report',
            'points_override' => 2,
            'entry_date' => '2026-12-16',
        ])->assertCreated()->json('data.id');

        // 8. Academic Head sees 3 pending items, approves 2 (4 + 3 = 7 pts), rejects 1
        Sanctum::actingAs($ah);
        $this->getJson('/api/v1/governance/penalties?billing_month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.pending_count', 3);

        $this->postJson("/api/v1/governance/penalties/{$subId}/approve")->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->postJson("/api/v1/governance/penalties/{$autoEntry->id}/approve")->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->postJson("/api/v1/governance/penalties/{$rejId}/reject", ['reason' => 'Not verified'])->assertOk()->assertJsonPath('data.status', 'REJECTED');

        // 9. Teacher now sees ONLY the 2 approved entries totaling 8 pts (4 custom + 4 Tier B 11-30m auto-late; rejected entry hidden!)
        Sanctum::actingAs($teacherUserA);
        $this->getJson('/api/v1/teacher/penalties?billing_month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.month_fault_points', 8)
            ->assertJsonCount(2, 'data.entries');

        // 10. Zero hard deletes — all 3 entries remain in DB
        $this->assertSame(3, FacultyPenaltyEntry::query()->count());
    }

    public function test_custom_auto_late_minute_thresholds_are_dynamic_and_validated(): void
    {
        PenaltyRule::ensureDefaults();
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Kolkata'));
        try {

        $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PARC', 'sort_order' => 1]);
        $ah = User::query()->create(['name' => 'Academic Head', 'email' => 'ah.late@example.com', 'password' => Hash::make('Pcp@2026')]);
        $ah->role = UserRole::ADMIN_HEAD;
        $ah->is_super_admin = true;
        $ah->is_active = true;
        $ah->save();

        $facA = Faculty::query()->create([
            'faculty_code' => 'FL1',
            'name' => 'Faculty Late',
            'subject' => 'Maths',
            'home_campus_id' => $wingA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-16',
            'faculty_id' => $facA->id,
            'campus_id' => $wingA->id,
            'credit_campus_id' => $wingA->id,
            'batch_display' => 'JEE-A1',
            'subject' => 'Maths',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $task->id,
            'logged_by_user_id' => $ah->id,
            'status' => 'HELD',
        ]);

        $r5 = PenaltyRule::query()->where('code', 'LATE_5M')->firstOrFail();
        $r10 = PenaltyRule::query()->where('code', 'LATE_10M')->firstOrFail();
        $r20 = PenaltyRule::query()->where('code', 'LATE_20M')->firstOrFail();

        Sanctum::actingAs($ah);

        // Reject invalid range (max < min)
        $this->putJson("/api/v1/governance/penalty-rules/{$r5->id}", [
            'min_late_minutes' => 15,
            'max_late_minutes' => 10,
        ])->assertStatus(422);

        // Configure custom ranges: 7–14, 15–29, 30+
        $this->putJson("/api/v1/governance/penalty-rules/{$r5->id}", [
            'name' => 'Late Arrival (7–14 min)',
            'min_late_minutes' => 7,
            'max_late_minutes' => 14,
            'default_points' => 1,
        ])->assertOk()->assertJsonPath('data.min_late_minutes', 7)->assertJsonPath('data.max_late_minutes', 14);

        $this->putJson("/api/v1/governance/penalty-rules/{$r10->id}", [
            'name' => 'Late Arrival (15–29 min)',
            'min_late_minutes' => 15,
            'max_late_minutes' => 29,
            'default_points' => 4,
        ])->assertOk();

        $this->putJson("/api/v1/governance/penalty-rules/{$r20->id}", [
            'name' => 'Late Arrival (30+ min)',
            'min_late_minutes' => 30,
            'max_late_minutes' => null,
            'default_points' => 6,
        ])->assertOk()->assertJsonPath('data.max_late_minutes', null);

        // ensureDefaults must NOT overwrite customized ranges
        PenaltyRule::ensureDefaults();
        $this->assertSame(7, $r5->fresh()->min_late_minutes);
        $this->assertSame(14, $r5->fresh()->max_late_minutes);

        $svc = app(PenaltyLedgerService::class);
        // 5m is below custom 7m minimum -> no auto penalty
        $this->assertNull($svc->syncAutoLatePenalty($task, $log, 5, $ah));

        // 8m -> LATE_5M (1 pt)
        $e1 = $svc->syncAutoLatePenalty($task, $log, 8, $ah);
        $this->assertNotNull($e1);
        $this->assertSame('LATE_5M', $e1->rule_code);
        $this->assertSame(1, $e1->total_points);

        // 18m -> LATE_10M (4 pts)
        $e2 = $svc->syncAutoLatePenalty($task, $log, 18, $ah);
        $this->assertNotNull($e2);
        $this->assertSame('LATE_10M', $e2->rule_code);
        $this->assertSame(4, $e2->total_points);

        // 35m -> LATE_20M (6 pts)
        $e3 = $svc->syncAutoLatePenalty($task, $log, 35, $ah);
        $this->assertNotNull($e3);
        $this->assertSame('LATE_20M', $e3->rule_code);
        $this->assertSame(6, $e3->total_points);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_auto_late_and_active_fault_entries_generate_linked_notice_without_duplicate_points(): void
    {
        PenaltyRule::ensureDefaults();

        $wingA = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PARC', 'sort_order' => 1]);
        $ah = User::query()->create(['name' => 'Academic Head', 'email' => 'ah.autonotice@example.com', 'password' => Hash::make('Pcp@2026')]);
        $ah->role = UserRole::ADMIN_HEAD;
        $ah->is_super_admin = true;
        $ah->is_active = true;
        $ah->save();

        $teacherUser = User::query()->create(['name' => 'Teacher Auto', 'email' => 't.autonotice@example.com', 'password' => Hash::make('Pcp@2026')]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $wingA->id;
        $teacherUser->is_active = true;
        $teacherUser->save();

        $fac = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'FAU1',
            'name' => 'Faculty Auto Notice',
            'subject' => 'Physics',
            'home_campus_id' => $wingA->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $today = now('Asia/Kolkata')->toDateString();
        $month = substr($today, 0, 7);

        $task = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $wingA->id,
            'credit_campus_id' => $wingA->id,
            'batch_display' => 'NEET-S1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $log = MonitoringLog::query()->create([
            'dpr_task_id' => $task->id,
            'logged_by_user_id' => $ah->id,
            'status' => 'HELD',
        ]);

        $autoEntry = app(PenaltyLedgerService::class)->syncAutoLatePenalty($task, $log, 15, $ah);
        $this->assertNotNull($autoEntry);
        $this->assertSame('LATE_10M', $autoEntry->rule_code);
        $this->assertSame(4, $autoEntry->total_points);

        // 1. Approve + Send Notice creates ONE linked notice with ZERO duplicate penalty rows
        Sanctum::actingAs($ah);
        $res = $this->postJson("/api/v1/governance/penalties/{$autoEntry->id}/approve", [
            'issue_notice' => true,
            'send_email' => false,
            'send_push' => false,
        ])->assertOk();

        $noticeId = (int) $res->json('notice.id');
        $this->assertGreaterThan(0, $noticeId);
        $this->assertSame('No./AHO-PARC/1/', $res->json('notice.reference_no'));
        $this->assertSame(4, (int) $res->json('notice.fault_total_points'));
        $this->assertSame($noticeId, (int) $autoEntry->fresh()->teacher_notice_id);
        $this->assertSame(1, FacultyPenaltyEntry::query()->count());

        // Attempting to issue a second notice for the same entry returns 409 Conflict
        $this->postJson("/api/v1/governance/penalties/{$autoEntry->id}/issue-notice", [
            'send_email' => false,
            'send_push' => false,
        ])->assertStatus(409);

        // 2. Teacher objects to the Auto-Late notice & AH rejects it -> BOTH notice and Auto-Late point are rejected!
        Sanctum::actingAs($teacherUser);
        $this->postJson("/api/v1/teacher/notices/{$noticeId}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Biometric log shows arrival on time; floor clock was ahead.',
        ])->assertOk();

        Sanctum::actingAs($ah);
        $this->postJson("/api/v1/admin/notices/{$noticeId}/review-reply", [
            'decision' => 'REJECT_NOTICE',
            'ah_review_note' => 'Verified biometric timestamp; auto-late notice and points removed.',
        ])->assertOk();

        $this->assertSame('REJECTED', $autoEntry->fresh()->status);

        // 3. Policy toggle auto_notice_on_late_approval=true automatically issues a notice on plain approve
        $policy = \App\Models\OperationalPolicy::current();
        $policy->forceFill(['auto_notice_on_late_approval' => true])->save();

        $autoEntry2 = app(PenaltyLedgerService::class)->syncAutoLatePenalty($task, $log, 35, $ah);
        $this->assertNotNull($autoEntry2);
        $res2 = $this->postJson("/api/v1/governance/penalties/{$autoEntry2->id}/approve", [
            'send_email' => false,
            'send_push' => false,
        ])->assertOk();
        $this->assertNotNull($res2->json('notice.id'));
        $this->assertSame(2, FacultyPenaltyEntry::query()->count()); // autoEntry (REJECTED) + autoEntry2 (ACTIVE)

        Sanctum::actingAs($teacherUser);
        $this->getJson("/api/v1/teacher/penalties?month={$month}")
            ->assertOk()
            ->assertJsonPath('data.month_fault_points', 5);
    }
}
