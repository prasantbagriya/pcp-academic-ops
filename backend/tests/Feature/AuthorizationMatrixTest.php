<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\CustomPushBroadcast;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyLeave;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\FloorInchargeWarning;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\PunctualityObjection;
use App\Models\QuestionPaperTask;
use App\Models\Room;
use App\Models\RoomBreakSlot;
use App\Models\TeacherNotice;
use App\Models\TeacherPunctualityFlag;
use App\Models\User;
use App\Models\WingTimeSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Exhaustive cross-campus, cross-building, cross-teacher, and PLATFORM_OWNER isolation matrix.
 */
final class AuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;

    private Campus $campusB;

    private Building $buildingA;

    private Building $buildingB;

    private Room $roomB;

    private OcsDivision $divisionB;

    private Batch $batchB;

    private User $superAdmin;

    private User $wingAdminA;

    private User $buildingInchargeA;

    private User $floorInchargeA;

    private User $floorInchargeB;

    private User $schedulerB;

    private User $teacherUserA;

    private User $teacherUserB;

    private User $owner;

    private Faculty $facultyA;

    private Faculty $facultyB;

    private OcsSlot $slotB;

    private FacultyDprTask $dprTaskB;

    private DspPlan $dspPlanB;

    private FacultyLeave $leaveB;

    private TeacherNotice $noticeB;

    private PunctualityObjection $objectionB;

    private QuestionPaperTask $qpTaskB;

    private FacultyPenaltyMonthlyLedger $ledgerB;

    private FloorInchargeWarning $warningB;

    private CustomPushBroadcast $broadcastB;

    private AcademicCalendarDay $calendarDayB;

    private WingTimeSlot $wingTimeSlotB;

    private RoomBreakSlot $roomBreakB;

    private TeacherPunctualityFlag $punctualityFlagB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campusA = Campus::query()->create(['code' => 'MATXA', 'name' => 'Matrix Wing A', 'short_name' => 'MA', 'sort_order' => 1]);
        $this->campusB = Campus::query()->create(['code' => 'MATXB', 'name' => 'Matrix Wing B', 'short_name' => 'MB', 'sort_order' => 2]);

        $this->buildingA = Building::query()->create(['campus_id' => $this->campusA->id, 'code' => 'MBA', 'name' => 'Block A', 'is_active' => true, 'sort_order' => 1]);
        $this->buildingB = Building::query()->create(['campus_id' => $this->campusB->id, 'code' => 'MBB', 'name' => 'Block B', 'is_active' => true, 'sort_order' => 1]);

        $this->roomB = Room::query()->create(['campus_id' => $this->campusB->id, 'building_id' => $this->buildingB->id, 'room_no' => 'B-201', 'floor_number' => 2, 'capacity' => 60, 'is_active' => true]);
        $this->divisionB = OcsDivision::query()->create(['campus_id' => $this->campusB->id, 'code' => 'MDIVB', 'name' => 'Div B', 'stream' => 'NEET', 'is_active' => true, 'sort_order' => 1]);
        $this->batchB = Batch::query()->create(['campus_id' => $this->campusB->id, 'ocs_division_id' => $this->divisionB->id, 'code' => 'MBATB', 'name' => 'Batch B1', 'short_class_label' => 'B1', 'is_active' => true]);

        $this->superAdmin = $this->makeUser('sa@matx.test', UserRole::ADMIN_HEAD, $this->campusA->id, true, [
            'ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'resolutions_approval',
            'notices_dispatch', 'user_access_management', 'profile_directory', 'ca_payroll_approval', 'audit_alerts',
        ]);
        $this->owner = $this->makeUser('owner@matx.test', UserRole::PLATFORM_OWNER, null, false, ['support_owner_panel']);
        $this->wingAdminA = $this->makeUser('wadmina@matx.test', UserRole::ACADEMIC_HEAD, $this->campusA->id, false, [
            'ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'resolutions_approval',
            'notices_dispatch', 'user_access_management', 'profile_directory', 'ca_payroll_approval', 'audit_alerts',
        ]);
        $this->buildingInchargeA = $this->makeUser('bia@matx.test', UserRole::BUILDING_INCHARGE, $this->campusA->id, false, ['building_incharge']);
        $this->buildingInchargeA->assigned_building_id = $this->buildingA->id;
        $this->buildingInchargeA->save();
        $this->buildingInchargeA->assignedBuildings()->sync([$this->buildingA->id]);

        $this->floorInchargeA = $this->makeUser('fia@matx.test', UserRole::FLOOR_INCHARGE, $this->campusA->id, false, ['floor_manager']);
        $this->floorInchargeA->assigned_building_id = $this->buildingA->id;
        $this->floorInchargeA->save();
        $this->floorInchargeA->assignedBuildings()->sync([$this->buildingA->id]);

        $this->floorInchargeB = $this->makeUser('fib@matx.test', UserRole::FLOOR_INCHARGE, $this->campusB->id, false, ['floor_manager']);
        $this->floorInchargeB->assigned_building_id = $this->buildingB->id;
        $this->floorInchargeB->save();
        $this->floorInchargeB->assignedBuildings()->sync([$this->buildingB->id]);

        $this->schedulerB = $this->makeUser('schedb@matx.test', UserRole::SCHEDULER, $this->campusB->id, false, ['ocs_scheduler']);
        $this->teacherUserA = $this->makeUser('ta@matx.test', UserRole::TEACHER, $this->campusA->id, false, ['teacher_portal', 'reports_self', 'resolutions_self', 'notices_self']);
        $this->teacherUserB = $this->makeUser('tb@matx.test', UserRole::TEACHER, $this->campusB->id, false, ['teacher_portal', 'reports_self', 'resolutions_self', 'notices_self']);

        $this->facultyA = Faculty::query()->create([
            'user_id' => $this->teacherUserA->id, 'faculty_code' => 'MTA', 'emp_code' => '8101',
            'name' => 'Teacher A', 'subject' => 'Physics', 'home_campus_id' => $this->campusA->id,
            'visibility_mode' => 'WING_SCOPED', 'is_active' => true,
        ]);
        $this->facultyB = Faculty::query()->create([
            'user_id' => $this->teacherUserB->id, 'faculty_code' => 'MTB', 'emp_code' => '8102',
            'name' => 'Teacher B', 'subject' => 'Chemistry', 'home_campus_id' => $this->campusB->id,
            'visibility_mode' => 'WING_SCOPED', 'is_active' => true,
        ]);

        $this->slotB = OcsSlot::query()->create([
            'ocs_division_id' => $this->divisionB->id, 'schedule_date' => '2026-12-28', 'weekday' => 1,
            'campus_id' => $this->campusB->id, 'building_id' => $this->buildingB->id, 'room_id' => $this->roomB->id,
            'batch_id' => $this->batchB->id, 'batch_display' => 'Batch B1', 'faculty_id' => $this->facultyB->id,
            'subject' => 'Chemistry', 'task_type' => 'OFFLINE_CLASS', 'execution_campus_id' => $this->campusB->id,
            'start_time' => '09:00:00', 'end_time' => '10:30:00', 'duration_minutes' => 90, 'day_rule' => 'DAILY', 'status' => 'DRAFT',
        ]);
        $this->dprTaskB = FacultyDprTask::query()->create([
            'ocs_slot_id' => $this->slotB->id, 'schedule_date' => '2026-12-28', 'faculty_id' => $this->facultyB->id,
            'campus_id' => $this->campusB->id, 'credit_campus_id' => $this->campusB->id, 'building_id' => $this->buildingB->id,
            'room_id' => $this->roomB->id, 'batch_id' => $this->batchB->id, 'batch_display' => 'Batch B1',
            'subject' => 'Chemistry', 'task_type' => 'OFFLINE_CLASS', 'start_time' => '09:00:00', 'end_time' => '10:30:00',
            'duration_minutes' => 90, 'day_rule' => 'DAILY', 'status' => 'DRAFT', 'source' => 'OCS_GRID',
        ]);
        $this->dspPlanB = DspPlan::query()->create([
            'campus_id' => $this->campusB->id, 'batch_id' => $this->batchB->id, 'batch_display' => 'Batch B1',
            'subject' => 'Chemistry', 'title' => 'Wing B Plan', 'start_date' => '2026-12-01',
            'owner_faculty_id' => $this->facultyB->id, 'total_lectures' => 10, 'status' => 'PENDING_APPROVAL',
            'uploaded_by_user_id' => $this->superAdmin->id,
        ]);
        $this->leaveB = FacultyLeave::query()->create([
            'faculty_id' => $this->facultyB->id, 'user_id' => $this->teacherUserB->id,
            'leave_date' => '2026-12-29', 'leave_type' => 'CL', 'scope_type' => 'FULL_DAY',
            'status' => 'PENDING', 'requested_by_user_id' => $this->teacherUserB->id,
        ]);
        $this->noticeB = TeacherNotice::query()->create([
            'faculty_id' => $this->facultyB->id, 'campus_id' => $this->campusB->id,
            'issued_by_user_id' => $this->superAdmin->id, 'notice_date' => '2026-12-24',
            'week_start_date' => '2026-12-21', 'reference_no' => 'PCP/B/001',
            'category' => 'LATE_ENTRY', 'severity' => 'WARNING', 'title' => 'Wing B Notice',
            'message' => 'Test notice in Wing B.', 'reply_status' => 'PENDING',
        ]);
        $this->objectionB = PunctualityObjection::query()->create([
            'dpr_task_id' => $this->dprTaskB->id, 'faculty_id' => $this->facultyB->id,
            'task_date' => '2026-12-28', 'week_start_date' => '2026-12-28',
            'resolution_type' => 'TIMING_CORRECTION', 'reason_text' => 'Wing B timing dispute',
            'status' => 'PENDING_AH', 'auto_accept_deadline' => now()->addDays(2),
        ]);
        $this->qpTaskB = QuestionPaperTask::query()->create([
            'campus_id' => $this->campusB->id, 'faculty_id' => $this->facultyB->id,
            'assigned_by_user_id' => $this->superAdmin->id, 'title' => 'Wing B Paper',
            'exam_type' => 'MINOR', 'batch_label' => 'Batch B1', 'subject' => 'Chemistry',
            'due_at' => now()->addDays(2), 'status' => 'ASSIGNED',
        ]);
        $this->ledgerB = FacultyPenaltyMonthlyLedger::query()->create([
            'faculty_id' => $this->facultyB->id, 'billing_month' => '2026-12',
            'opening_carry_forward_points' => 0, 'month_fault_points' => 9, 'gross_points' => 9,
            'points_per_half_cl' => 9, 'half_cl_units' => 1, 'cl_deducted' => 0.5,
            'closing_carry_forward_points' => 0, 'cc_accounts' => true, 'ca_status' => 'SENT_TO_CA',
            'generated_by_user_id' => $this->superAdmin->id,
        ]);
        $this->warningB = FloorInchargeWarning::query()->create([
            'floor_user_id' => $this->floorInchargeB->id, 'issued_by_user_id' => $this->superAdmin->id,
            'building_id' => $this->buildingB->id, 'warning_date' => '2026-12-24',
            'week_start_date' => '2026-12-21', 'category' => 'MANUAL', 'reason' => 'Wing B warning',
            'status' => 'OPEN',
        ]);
        $this->broadcastB = CustomPushBroadcast::query()->create([
            'created_by_user_id' => $this->superAdmin->id, 'campus_id' => $this->campusB->id,
            'title' => 'Wing B Broadcast', 'body' => 'Scheduled notice', 'category' => 'GENERAL',
            'target_mode' => 'WING', 'dispatch_mode' => 'SCHEDULED',
            'scheduled_for' => now()->addDay(), 'status' => 'SCHEDULED',
        ]);
        $this->calendarDayB = AcademicCalendarDay::query()->create([
            'calendar_date' => '2026-12-30', 'campus_id' => $this->campusB->id,
            'day_type' => 'HOLIDAY', 'title' => 'Wing B Holiday', 'applies_to' => 'ALL',
            'lock_schedule' => true, 'is_active' => true, 'created_by_user_id' => $this->superAdmin->id,
        ]);
        $this->wingTimeSlotB = WingTimeSlot::query()->create([
            'campus_id' => $this->campusB->id, 'label' => 'Slot 1',
            'start_time' => '08:00', 'end_time' => '09:30', 'sort_order' => 1, 'is_active' => true,
        ]);
        $this->roomBreakB = RoomBreakSlot::query()->create([
            'campus_id' => $this->campusB->id, 'building_id' => $this->buildingB->id,
            'room_id' => $this->roomB->id, 'break_kind' => 'SHORT_BREAK', 'label' => 'Break',
            'start_time' => '10:30', 'end_time' => '10:45', 'duration_minutes' => 15,
            'is_active' => true, 'created_by_user_id' => $this->superAdmin->id,
        ]);
        $this->punctualityFlagB = TeacherPunctualityFlag::query()->create([
            'faculty_id' => $this->facultyB->id, 'flag_scope' => 'SINGLE_DAY', 'trigger_mode' => 'MANUAL',
            'flag_date' => '2026-12-24', 'week_start_date' => '2026-12-21', 'late_days_count' => 1,
            'late_minutes_total' => 12, 'trigger_reason' => 'Wing B late flag', 'status' => 'OPEN',
            'flagged_by_user_id' => $this->superAdmin->id,
        ]);
    }

    private function makeUser(string $email, UserRole $role, ?int $campusId, bool $super, array $perms): User
    {
        $u = new User([
            'name' => $email,
            'email' => $email,
            'phone' => '9'.random_int(100000000, 999999999),
            'password' => Hash::make('StrongPass@123'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->visibility_mode = $super ? 'GLOBAL' : 'WING_SCOPED';
        $u->is_super_admin = $super;
        $u->is_active = true;
        $u->permissions = $perms;
        $u->save();

        return $u;
    }

    public function test_teacher_a_cannot_access_teacher_b_or_admin_endpoints(): void
    {
        Sanctum::actingAs($this->teacherUserA);

        $this->getJson("/api/v1/profiles/faculty/{$this->facultyB->id}")->assertForbidden();
        $this->getJson("/api/v1/profiles/user/{$this->teacherUserB->id}")->assertForbidden();
        $this->getJson("/api/v1/faculty/{$this->facultyB->id}/dpr")->assertForbidden();
        $this->getJson("/api/v1/notices/{$this->noticeB->id}/pdf")->assertForbidden();
        $this->getJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/notice-pdf")->assertForbidden();
        $this->postJson("/api/v1/teacher/notices/{$this->noticeB->id}/acknowledge")->assertForbidden();
        $this->postJson("/api/v1/teacher/notices/{$this->noticeB->id}/reply", ['reply_text' => 'Spoofed reply'])->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$this->qpTaskB->id}/submit", ['submission_note' => 'Spoofed'])->assertForbidden();
        $this->getJson("/api/v1/question-papers?faculty_id={$this->facultyB->id}")->assertForbidden();

        // Admin-only routes
        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson('/api/v1/ocs/matrix')->assertForbidden();
        $this->getJson('/api/v1/ca/ledgers')->assertForbidden();
        $this->getJson('/api/v1/broadcasts')->assertForbidden();
        $this->getJson('/api/v1/analytics/daily')->assertForbidden();
        $this->getJson('/api/v1/reports/master-pdf')->assertForbidden();
        $this->getJson('/api/v1/governance/penalties')->assertForbidden();
    }

    public function test_wing_admin_a_is_blocked_from_all_wing_b_reads_writes_deletes_and_exports(): void
    {
        Sanctum::actingAs($this->wingAdminA);

        $slotPayload = [
            'ocs_division_id' => $this->divisionB->id,
            'schedule_date' => '2026-12-28',
            'campus_id' => $this->campusB->id,
            'building_id' => $this->buildingB->id,
            'room_id' => $this->roomB->id,
            'batch_display' => 'Batch B1',
            'faculty_id' => $this->facultyB->id,
            'subject' => 'Chemistry',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '11:00',
            'end_time' => '12:30',
        ];

        // OCS Matrix & Exports
        $this->getJson("/api/v1/ocs/matrix?campus_id={$this->campusB->id}&date=2026-12-28")->assertForbidden();
        $this->getJson("/api/v1/ocs/master-pdf?campus_id={$this->campusB->id}&date=2026-12-28")->assertForbidden();
        $this->getJson("/api/v1/ocs/export-excel?campus_id={$this->campusB->id}&date=2026-12-28")->assertForbidden();
        $this->postJson('/api/v1/ocs/slots/check-clash', $slotPayload)->assertForbidden();
        $this->putJson("/api/v1/ocs/slots/{$this->slotB->id}", $slotPayload)->assertForbidden();
        $this->deleteJson("/api/v1/ocs/slots/{$this->slotB->id}")->assertForbidden();
        $this->postJson("/api/v1/ocs/slots/{$this->slotB->id}/assign-substitute", ['substitute_faculty_id' => null])->assertForbidden();
        $this->postJson('/api/v1/ocs/publish', ['schedule_date' => '2026-12-28', 'campus_id' => $this->campusB->id])->assertForbidden();

        // Infrastructure, Batches, Time Slots, Room Breaks
        $this->putJson("/api/v1/ocs/divisions/{$this->divisionB->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->putJson("/api/v1/ocs/buildings/{$this->buildingB->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->putJson("/api/v1/ocs/rooms/{$this->roomB->id}", ['capacity' => 99])->assertForbidden();
        $this->putJson("/api/v1/ocs/batches/{$this->batchB->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->putJson("/api/v1/ocs/wing-time-slots/{$this->wingTimeSlotB->id}", ['label' => 'Hijacked'])->assertForbidden();
        $this->putJson("/api/v1/ocs/room-breaks/{$this->roomBreakB->id}", ['label' => 'Hijacked'])->assertForbidden();
        $this->deleteJson("/api/v1/ocs/room-breaks/{$this->roomBreakB->id}")->assertForbidden();

        // DPR, Notices, Resolutions, Question Papers, Punctuality Flags
        $this->getJson("/api/v1/faculty/{$this->facultyB->id}/dpr")->assertForbidden();
        $this->getJson("/api/v1/faculty/{$this->facultyB->id}/report-pdf")->assertForbidden();
        $this->deleteJson("/api/v1/dpr-tasks/{$this->dprTaskB->id}")->assertForbidden();
        $this->getJson("/api/v1/notices/{$this->noticeB->id}/pdf")->assertForbidden();
        $this->postJson("/api/v1/admin/notices/{$this->noticeB->id}/review-reply", ['decision' => 'ACCEPTED'])->assertForbidden();
        $this->postJson("/api/v1/admin/resolutions/{$this->objectionB->id}/resolve", ['decision' => 'APPROVE', 'ah_resolution_note' => 'Cross-wing attempt'])->assertForbidden();
        $this->putJson("/api/v1/question-papers/{$this->qpTaskB->id}", ['title' => 'Hijacked'])->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$this->qpTaskB->id}/verify")->assertForbidden();
        $this->postJson("/api/v1/question-papers/{$this->qpTaskB->id}/cancel")->assertForbidden();
        $this->postJson("/api/v1/admin/punctuality-flags/{$this->punctualityFlagB->id}/resolve", ['resolution_note' => 'Nope'])->assertForbidden();

        // Governance: DSP, Calendar, Leaves, Coverage
        $this->putJson("/api/v1/governance/dsp/{$this->dspPlanB->id}/approve")->assertForbidden();
        $this->putJson("/api/v1/governance/dsp/{$this->dspPlanB->id}/archive")->assertForbidden();
        $this->postJson("/api/v1/governance/dsp/{$this->dspPlanB->id}/recompute")->assertForbidden();
        $this->putJson("/api/v1/governance/calendar-days/{$this->calendarDayB->id}", ['title' => 'Hijacked'])->assertForbidden();
        $this->deleteJson("/api/v1/governance/calendar-days/{$this->calendarDayB->id}")->assertForbidden();
        $this->putJson("/api/v1/governance/leaves/{$this->leaveB->id}/status", ['status' => 'APPROVED'])->assertForbidden();
        $this->postJson('/api/v1/governance/staff-coverage', [
            'coverage_date' => '2026-12-28', 'role_type' => 'OCS_SCHEDULER', 'campus_id' => $this->campusB->id,
            'original_user_id' => $this->schedulerB->id, 'replacement_user_id' => $this->wingAdminA->id,
        ])->assertForbidden();
        $this->postJson('/api/v1/governance/floor-coverage', [
            'coverage_date' => '2026-12-28', 'building_id' => $this->buildingB->id, 'floor_label' => '1F',
            'original_floor_user_id' => $this->floorInchargeB->id, 'replacement_floor_user_id' => $this->floorInchargeA->id,
        ])->assertForbidden();

        // CA, Reports, Analytics, Live Classes, Broadcasts, Users, Profiles
        $this->getJson("/api/v1/ca/ledgers?campus_id={$this->campusB->id}")->assertForbidden();
        $this->postJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/review", ['decision' => 'APPROVED'])->assertForbidden();
        $this->getJson("/api/v1/ca/ledgers/{$this->ledgerB->id}/notice-pdf")->assertForbidden();
        $this->getJson("/api/v1/reports/overview?campus_id={$this->campusB->id}")->assertForbidden();
        $this->getJson("/api/v1/reports/export-csv?campus_id={$this->campusB->id}")->assertForbidden();
        $this->getJson("/api/v1/reports/master-pdf?campus_id={$this->campusB->id}")->assertForbidden();
        $this->getJson("/api/v1/analytics/daily?campus_id={$this->campusB->id}")->assertForbidden();
        $this->getJson("/api/v1/exports/daily-excel?campus_id={$this->campusB->id}")->assertForbidden();
        $this->getJson("/api/v1/ocs/live-classes?campus_id={$this->campusB->id}")->assertForbidden();
        $this->postJson("/api/v1/broadcasts/{$this->broadcastB->id}/send-now")->assertForbidden();
        $this->postJson("/api/v1/broadcasts/{$this->broadcastB->id}/cancel")->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$this->schedulerB->id}", ['name' => 'Tampered'])->assertForbidden();
        $this->putJson("/api/v1/profiles/user/{$this->schedulerB->id}", ['designation' => 'Tampered'])->assertForbidden();
        $this->putJson("/api/v1/profiles/faculty/{$this->facultyB->id}", ['designation' => 'Tampered'])->assertForbidden();
    }

    public function test_building_floor_and_platform_owner_boundaries_are_enforced(): void
    {
        // Building Incharge A cannot access Building B queue, issue warnings in Building B, or read teacher reports
        Sanctum::actingAs($this->buildingInchargeA);
        $this->getJson("/api/v1/floor/queue?building_id={$this->buildingB->id}")->assertForbidden();
        $this->postJson('/api/v1/floor/warnings', [
            'floor_user_id' => $this->floorInchargeB->id,
            'building_id' => $this->buildingB->id,
            'category' => 'MANUAL',
            'reason' => 'Cross-building spoofed warning',
        ])->assertForbidden();
        $this->getJson('/api/v1/reports/overview')->assertForbidden();

        // Floor Incharge A cannot acknowledge Floor Incharge B's warning or read teacher reports
        Sanctum::actingAs($this->floorInchargeA);
        $this->postJson("/api/v1/floor/warnings/{$this->warningB->id}/acknowledge")->assertForbidden();
        $this->getJson('/api/v1/reports/overview')->assertForbidden();

        // Mutual isolation: Wing Admin A cannot touch Support Owner or Support Desk admin
        Sanctum::actingAs($this->wingAdminA);
        $this->getJson("/api/v1/profiles/user/{$this->owner->id}")->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$this->owner->id}", ['name' => 'Tampered'])->assertForbidden();
        $this->getJson('/api/v1/support-desk/admin/tickets')->assertForbidden();

        // Support Owner cannot touch institute routes
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson("/api/v1/profiles/user/{$this->schedulerB->id}")->assertForbidden();
        $this->getJson('/api/v1/ocs/matrix')->assertForbidden();
        $this->getJson('/api/v1/reports/overview')->assertForbidden();
        $this->getJson('/api/v1/my-leaves')->assertForbidden();
    }
}
