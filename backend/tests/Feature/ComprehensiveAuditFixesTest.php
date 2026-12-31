<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\OperationalPolicySnapshot;
use App\Models\QuestionPaperTask;
use App\Models\Room;
use App\Models\RoomBreakSlot;
use App\Models\StaffNotice;
use App\Models\User;
use App\Models\WingTimeSlot;
use App\Services\SchedulePublicationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ComprehensiveAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Campus $wingA;

    private Campus $wingB;

    private Building $bldA;

    private Room $roomA1;

    private Room $roomA2;

    private User $superAdmin;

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
            'code' => 'PB',
            'name' => 'Main Hall',
            'is_active' => true,
        ]);
        $this->roomA1 = Room::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_no' => 'DH-1',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'room_type' => 'DOUBT_HALL',
            'is_active' => true,
        ]);
        $this->roomA2 = Room::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_no' => '201',
            'floor_number' => 2,
            'floor_label' => '2nd Floor',
            'room_type' => 'CLASSROOM',
            'is_active' => true,
        ]);
        $this->superAdmin = $this->makeUser('Super Admin', 'sa.audit@pcp.edu', UserRole::ADMIN_HEAD, null, true);
    }

    private function makeUser(string $name, string $email, UserRole $role, ?int $campusId, bool $isSuperAdmin = false, string $visibilityMode = 'WING_SCOPED'): User
    {
        $u = new User([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('StrongPass@1234'),
        ]);
        $u->role = $role;
        $u->campus_id = $campusId;
        $u->is_super_admin = $isSuperAdmin;
        $u->visibility_mode = $visibilityMode;
        $u->is_active = true;
        $u->save();

        return $u;
    }

    public function test_live_classes_respects_room_only_floor_incharge_scope(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $fac = Faculty::query()->create([
            'faculty_code' => 'FAUD1',
            'name' => 'Faculty One',
            'subject' => 'Physics',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA1->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'DH-BATCH',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'OTHER-BATCH',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        $fi = $this->makeUser('Room Only FI', 'fi.dh@pcp.edu', UserRole::FLOOR_INCHARGE, $this->wingA->id);
        $fi->assignedRooms()->sync([$this->roomA1->id]);

        Sanctum::actingAs($fi);
        $res = $this->getJson("/api/v1/ocs/live-classes?date={$today}&time=09:30")->assertOk();
        $batches = collect($res->json('data.live_slots'))->pluck('batch_display')->all();
        $this->assertSame(['DH-BATCH'], $batches);
        $freeRoomNos = collect($res->json('data.free_rooms'))->pluck('room_no')->all();
        $this->assertNotContains('201', $freeRoomNos);
    }

    public function test_role_downgrade_revokes_tokens_and_clears_stale_incharge_scopes(): void
    {
        $fi = $this->makeUser('Switch FI', 'switch.fi@pcp.edu', UserRole::FLOOR_INCHARGE, $this->wingA->id);
        $fi->assigned_building_id = $this->bldA->id;
        $fi->assigned_floor = '1st Floor';
        $fi->assigned_floors = ['1st Floor'];
        $fi->save();
        $fi->assignedBuildings()->sync([$this->bldA->id]);
        $fi->assignedRooms()->sync([$this->roomA1->id]);
        $fi->createToken('existing-device');
        $this->assertSame(1, $fi->tokens()->count());

        Sanctum::actingAs($this->superAdmin);
        $this->putJson("/api/v1/admin/users/{$fi->id}", [
            'role' => UserRole::TEACHER->value,
            'campus_id' => $this->wingA->id,
        ])->assertOk();

        $fi->refresh();
        $this->assertSame(0, $fi->tokens()->count());
        $this->assertNull($fi->assigned_building_id);
        $this->assertNull($fi->assigned_floor);
        $this->assertSame([], $fi->assignedBuildingIds());
        $this->assertSame([], $fi->assignedRoomIds());
    }

    public function test_global_scheduler_is_not_locked_to_single_campus(): void
    {
        $sched = $this->makeUser('Global Scheduler', 'global.sched@pcp.edu', UserRole::SCHEDULER, $this->wingA->id, false, 'GLOBAL');

        $this->assertNull($sched->wingRestrictedCampusId());
    }

    public function test_wing_time_slot_rejects_past_effective_from(): void
    {
        $yesterday = now('Asia/Kolkata')->subDay()->toDateString();
        $slot = WingTimeSlot::query()->create([
            'campus_id' => $this->wingA->id,
            'start_time' => '08:00',
            'end_time' => '09:20',
            'label' => 'Slot 1',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/ocs/wing-time-slots', [
            'campus_id' => $this->wingA->id,
            'start_time' => '10:00',
            'end_time' => '11:20',
            'effective_from' => $yesterday,
        ])->assertStatus(422);

        $this->postJson("/api/v1/ocs/wing-time-slots/{$slot->id}/replace", [
            'new_start_time' => '08:15',
            'new_end_time' => '09:35',
            'effective_from' => $yesterday,
        ])->assertStatus(422);
    }

    public function test_today_snapshot_propagates_to_unrelated_future_snapshot(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $future = now('Asia/Kolkata')->addDays(7)->toDateString();

        $policy = OperationalPolicy::current();
        $baseRule = $policy->captureRuleSnapshot();
        $baseRule['floor_submission_window_minutes'] = 120;
        $baseRule['lunch_break_enabled'] = false;
        OperationalPolicy::recordSnapshot($today, $baseRule, [], $this->superAdmin->id, 'baseline');

        $futureRule = $baseRule;
        $futureRule['lunch_break_enabled'] = true;
        OperationalPolicy::recordSnapshot($future, $futureRule, [], $this->superAdmin->id, 'future lunch on');

        $updatedToday = $baseRule;
        $updatedToday['floor_submission_window_minutes'] = 180;
        OperationalPolicy::recordSnapshot($today, $updatedToday, [], $this->superAdmin->id, 'today floor window');

        $futureSnap = OperationalPolicySnapshot::query()->whereDate('effective_from', $future)->firstOrFail();
        $this->assertSame(180, $futureSnap->policy_json['floor_submission_window_minutes']);
        $this->assertTrue((bool) $futureSnap->policy_json['lunch_break_enabled']);
    }

    public function test_past_room_break_locked_and_deactivated_wing_slot_hidden(): void
    {
        $yesterday = now('Asia/Kolkata')->subDay()->toDateString();
        $today = now('Asia/Kolkata')->toDateString();

        $pastBreak = RoomBreakSlot::query()->create([
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA1->id,
            'schedule_date' => $yesterday,
            'break_kind' => 'CLASS_BREAK',
            'label' => 'Past Break',
            'start_time' => '10:20',
            'end_time' => '10:30',
            'duration_minutes' => 10,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->roomA1->id,
            'schedule_date' => $yesterday,
            'break_kind' => 'CLASS_BREAK',
            'start_time' => '10:20',
            'end_time' => '10:30',
        ])->assertStatus(422);

        $this->putJson("/api/v1/ocs/room-breaks/{$pastBreak->id}", [
            'start_time' => '10:25',
            'end_time' => '10:35',
        ])->assertStatus(422);

        $this->deleteJson("/api/v1/ocs/room-breaks/{$pastBreak->id}")->assertStatus(422);

        $div = OcsDivision::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'PARC-DIV',
            'name' => 'PARC Division',
            'is_active' => true,
        ]);
        WingTimeSlot::query()->create([
            'campus_id' => $this->wingA->id,
            'start_time' => '07:15',
            'end_time' => '08:15',
            'label' => 'Deactivated Dated',
            'effective_from' => $yesterday,
            'is_active' => false,
        ]);

        $matrix = $this->getJson("/api/v1/ocs/matrix?division_id={$div->id}&date={$today}")->assertOk();
        $labels = collect($matrix->json('data.wing_time_slots'))->pluck('label')->all();
        $this->assertNotContains('Deactivated Dated', $labels);
    }

    public function test_auto_publish_skips_full_day_locked_holiday(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 18, 0, 0, 'Asia/Kolkata'));
        $tomorrow = '2026-12-30';

        OperationalPolicy::current()->update([
            'auto_publish_enabled' => true,
            'daily_publish_time' => '17:00',
        ]);
        $div = OcsDivision::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'PARC-HOL',
            'name' => 'PARC Hol',
            'is_active' => true,
        ]);
        $fac = Faculty::query()->create([
            'faculty_code' => 'FHOL1',
            'name' => 'Holiday Fac',
            'subject' => 'Chem',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        OcsSlot::query()->create([
            'ocs_division_id' => $div->id,
            'schedule_date' => $tomorrow,
            'weekday' => 'WED',
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'faculty_id' => $fac->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'B1',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
        ]);
        AcademicCalendarDay::query()->create([
            'calendar_date' => $tomorrow,
            'campus_id' => $this->wingA->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Locked Test Holiday',
            'applies_to' => 'ALL',
            'lock_schedule' => true,
            'is_active' => true,
        ]);

        $res = app(SchedulePublicationService::class)->dispatchDueSchedules();
        $this->assertSame(0, $res['auto_published_wings']);
        Carbon::setTestNow();
    }

    public function test_verified_qp_rejects_resubmit_and_withdrawn_staff_notice_rejects_ack(): void
    {
        $teacherUser = $this->makeUser('QP Teacher', 'qp.t@pcp.edu', UserRole::TEACHER, $this->wingA->id);
        $fac = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'faculty_code' => 'QPT1',
            'name' => 'QP Teacher',
            'subject' => 'Bio',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        $qp = QuestionPaperTask::query()->create([
            'campus_id' => $this->wingA->id,
            'faculty_id' => $fac->id,
            'assigned_by_user_id' => $this->superAdmin->id,
            'title' => 'Verified Paper',
            'batch_display' => 'NEET-1',
            'subject' => 'Bio',
            'due_at' => now('Asia/Kolkata')->addDay(),
            'status' => 'VERIFIED',
            'submitted_at' => now('Asia/Kolkata'),
        ]);

        Sanctum::actingAs($teacherUser);
        $this->postJson("/api/v1/question-papers/{$qp->id}/submit", [
            'submission_note' => 'Try again',
        ])->assertStatus(422);

        $metaRes = $this->getJson('/api/v1/meta/policies')->assertOk();
        $this->assertArrayNotHasKey('scheduled_changes', $metaRes->json('data'));
        $this->assertArrayNotHasKey('updated_by', $metaRes->json('data'));
        $this->assertArrayNotHasKey('staff_cl_deduction_enabled', $metaRes->json('data'));

        $fi = $this->makeUser('Notice FI', 'notice.fi@pcp.edu', UserRole::FLOOR_INCHARGE, $this->wingA->id);
        $notice = StaffNotice::query()->create([
            'campus_id' => $this->wingA->id,
            'recipient_user_id' => $fi->id,
            'recipient_role' => UserRole::FLOOR_INCHARGE->value,
            'issued_by_user_id' => $this->superAdmin->id,
            'reference_no' => 'No./AHO-FI/1/',
            'notice_date' => now('Asia/Kolkata')->toDateString(),
            'week_start_date' => now('Asia/Kolkata')->startOfWeek()->toDateString(),
            'category' => 'NOTICE',
            'severity' => 'WARNING',
            'title' => 'Withdrawn Notice',
            'message' => 'Body content',
            'reply_status' => 'NOTICE_REJECTED',
        ]);

        Sanctum::actingAs($fi);
        $this->postJson("/api/v1/staff/notices/{$notice->id}/acknowledge")->assertStatus(422);
    }

    public function test_vapid_private_key_encrypts_at_rest_and_reads_legacy_plaintext(): void
    {
        $policy = OperationalPolicy::current();
        $plain = "-----BEGIN PRIVATE KEY-----\nTESTKEY123\n-----END PRIVATE KEY-----";
        $policy->forceFill(['web_push_vapid_private_key' => $plain])->save();

        $rawDb = (string) DB::table('operational_policies')->where('id', $policy->id)->value('web_push_vapid_private_key');
        $this->assertNotSame($plain, $rawDb);
        $this->assertSame($plain, OperationalPolicy::current()->fresh()->web_push_vapid_private_key);

        // Legacy plaintext row read gracefully without DecryptException
        DB::table('operational_policies')->where('id', $policy->id)->update(['web_push_vapid_private_key' => $plain]);
        $this->assertSame($plain, OperationalPolicy::current()->fresh()->web_push_vapid_private_key);
    }

    public function test_domain_mail_store_mailbox_enforces_min_12_password(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/mail-admin/mailboxes', [
            'local_part' => 'testshort',
            'domain' => 'coachingsinsikar.com',
            'mailbox_type' => 'PERSONAL',
            'password' => 'Short@12',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    public function test_staff_notice_fault_link_auto_waives_on_reject_and_ca_staff_flow(): void
    {
        $fi = $this->makeUser('Floor Linked', 'fi.link@pcp.edu', UserRole::FLOOR_INCHARGE, $this->wingA->id);
        $ca = $this->makeUser('CA User', 'ca.link@pcp.edu', UserRole::CA_ACCOUNTS, null);
        $today = now('Asia/Kolkata')->toDateString();
        $month = now('Asia/Kolkata')->format('Y-m');

        $rule = \App\Models\StaffPenaltyRule::query()->create([
            'code' => 'TEST_FI_LATE',
            'name' => 'Test FI Late Entry',
            'target_role' => 'FLOOR_INCHARGE',
            'default_points' => 2,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        // 1. Issue Staff Notice with linked Staff Fault Rule
        Sanctum::actingAs($this->superAdmin);
        $issueRes = $this->postJson('/api/v1/admin/staff-notices', [
            'recipient_user_id' => $fi->id,
            'campus_id' => $this->wingA->id,
            'notice_date' => $today,
            'category' => 'NOTICE',
            'severity' => 'WARNING',
            'title' => 'Missed Room Exit',
            'message' => 'Please explain missed room exit.',
            'apply_fault_points' => true,
            'staff_penalty_rule_id' => $rule->id,
            'fault_quantity' => 2,
            'send_email' => false,
            'send_push' => false,
        ])->assertCreated();

        $noticeId = (int) $issueRes->json('data.id');
        $this->assertDatabaseHas('staff_penalty_entries', [
            'staff_notice_id' => $noticeId,
            'recipient_user_id' => $fi->id,
            'total_points' => 4,
            'status' => 'ACTIVE',
        ]);

        // 2. Super Admin sends Staff Monthly Statements to CA (CL deduction default OFF => 0 CL)
        $this->postJson('/api/v1/ca/staff-ledgers/send-to-ca', [
            'billing_month' => $month,
        ])->assertOk()->assertJsonPath('sent_count', 1);

        Sanctum::actingAs($ca);
        $caIdx = $this->getJson("/api/v1/ca/staff-ledgers?billing_month={$month}")->assertOk();
        $caIdx->assertJsonPath('data.staff_cl_deduction_enabled', false);
        $ledgerId = (int) $caIdx->json('data.rows.0.id');
        $this->assertSame(4, (int) $caIdx->json('data.rows.0.gross_points'));
        $this->assertSame(0.0, (float) $caIdx->json('data.rows.0.cl_deducted'));

        $this->postJson("/api/v1/ca/staff-ledgers/{$ledgerId}/review", [
            'decision' => 'RETURNED',
            'remarks' => 'Verify notice objection first',
        ])->assertOk();

        // 3. FI raises objection, SA rejects notice => linked StaffPenaltyEntry auto-waived!
        Sanctum::actingAs($fi);
        $this->postJson("/api/v1/staff/notices/{$noticeId}/reply", [
            'action' => 'OBJECTION',
            'reply_text' => 'Room exit was logged on backup sheet.',
        ])->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/admin/staff-notices/{$noticeId}/review-reply", [
            'decision' => 'NOTICE_REJECTED',
            'review_note' => 'Verified with CCTV log.',
        ])->assertOk();

        $this->assertDatabaseHas('staff_penalty_entries', [
            'staff_notice_id' => $noticeId,
            'status' => 'WAIVED',
        ]);
    }

    public function test_report_builder_defaults_to_published_only_with_scheduler_draft_opt_in(): void
    {
        $today = now('Asia/Kolkata')->toDateString();
        $fac = Faculty::query()->create([
            'faculty_code' => 'FRPT1',
            'name' => 'Report Faculty',
            'subject' => 'Maths',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'PUB-B',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'DRAFT-B',
            'start_time' => '11:00:00',
            'end_time' => '12:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
        ]);

        Sanctum::actingAs($this->superAdmin);
        $defaultRes = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$today}&date_to={$today}")->assertOk();
        $this->assertSame(1, (int) $defaultRes->json('data.headline_kpis.total_tasks'));

        $previewRes = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$today}&date_to={$today}&include_drafts=1")->assertOk();
        $this->assertSame(2, (int) $previewRes->json('data.headline_kpis.total_tasks'));
    }

    public function test_wing_admin_cannot_view_super_admin_or_support_owner_via_faculty_profile_endpoint(): void
    {
        $saFaculty = Faculty::query()->create([
            'user_id' => $this->superAdmin->id,
            'faculty_code' => 'FSA01',
            'name' => 'Super Admin Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        $owner = $this->makeUser('Support Owner', 'owner.audit@pcp.edu', UserRole::PLATFORM_OWNER, null, false, 'GLOBAL');
        $ownerFaculty = Faculty::query()->create([
            'user_id' => $owner->id,
            'faculty_code' => 'FOWN1',
            'name' => 'Owner Faculty',
            'subject' => 'Ops',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        $wingAdmin = $this->makeUser('Wing Admin', 'wa.profile@pcp.edu', UserRole::ACADEMIC_HEAD, $this->wingA->id);
        $wingAdmin->permissions = ['profile_directory'];
        $wingAdmin->save();

        Sanctum::actingAs($wingAdmin);
        $this->getJson("/api/v1/profiles/faculty/{$saFaculty->id}")->assertForbidden();
        $this->getJson("/api/v1/profiles/faculty/{$ownerFaculty->id}")->assertForbidden();

        // Super Admin can still view own linked faculty profile.
        Sanctum::actingAs($this->superAdmin);
        $this->getJson("/api/v1/profiles/faculty/{$saFaculty->id}")->assertOk();
    }

    public function test_question_paper_verify_records_audit_trail_once(): void
    {
        $fac = Faculty::query()->create([
            'faculty_code' => 'FQPV1',
            'name' => 'QP Verify Faculty',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        $task = QuestionPaperTask::query()->create([
            'campus_id' => $this->wingA->id,
            'faculty_id' => $fac->id,
            'assigned_by_user_id' => $this->superAdmin->id,
            'title' => 'Audit Verify Test Paper',
            'exam_type' => 'Minor Test',
            'due_at' => Carbon::now('Asia/Kolkata')->addDay()->setTimezone(config('app.timezone')),
            'submitted_at' => Carbon::now('Asia/Kolkata')->setTimezone(config('app.timezone')),
            'status' => 'SUBMITTED_ON_TIME',
        ]);

        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/question-papers/{$task->id}/verify")->assertOk();
        $this->postJson("/api/v1/question-papers/{$task->id}/verify")->assertOk();

        $this->assertSame(1, DB::table('audit_trails')
            ->where('entity_type', 'QuestionPaperTask')
            ->where('entity_id', $task->id)
            ->where('action', 'QUESTION_PAPER_VERIFIED')
            ->count());
    }

    public function test_hourly_otp_quota_enforces_limit_atomically(): void
    {
        $controller = app(\App\Http\Controllers\Api\AuthController::class);
        $method = new \ReflectionMethod($controller, 'consumeHourlyOtpQuota');
        $key = 'test_atomic_otp_quota_'.uniqid('', true);

        $this->assertTrue($method->invoke($controller, $key, 2));
        $this->assertTrue($method->invoke($controller, $key, 2));
        $this->assertFalse($method->invoke($controller, $key, 2));
    }

    public function test_manual_dpr_task_inline_update_and_wing_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 7, 30, 0, 'Asia/Kolkata'));
        try {
        $today = now('Asia/Kolkata')->toDateString();
        $fac = Faculty::query()->create([
            'faculty_code' => 'FDPRUPD',
            'name' => 'Inline Edit Faculty',
            'subject' => 'Physics',
            'home_campus_id' => $this->wingA->id,
            'visibility_mode' => 'WING_SCOPED',
        ]);
        $task = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'credit_campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'task_type' => 'OFFLINE_CLASS',
            'batch_display' => 'ORIG-BATCH',
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
            'source' => 'MANUAL_DPR',
        ]);

        // Cross-wing admin blocked (403)
        $wingBAdmin = $this->makeUser('Wing B Admin', 'wb.dpr@pcp.edu', UserRole::ACADEMIC_HEAD, $this->wingB->id);
        $wingBAdmin->permissions = ['faculty_dpr'];
        $wingBAdmin->save();
        Sanctum::actingAs($wingBAdmin);
        $this->putJson("/api/v1/dpr-tasks/{$task->id}", [
            'schedule_date' => $today,
            'campus_id' => $this->wingB->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:20',
        ])->assertForbidden();

        // Super Admin can edit inline and ignore self during clash preview
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/ocs/slots/check-clash', [
            'schedule_date' => $today,
            'faculty_id' => $fac->id,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'start_time' => '09:00',
            'end_time' => '10:20',
            'task_type' => 'OFFLINE_CLASS',
            'ignore_dpr_task_id' => $task->id,
        ])->assertOk()->assertJsonPath('data.has_clash', false);

        $this->putJson("/api/v1/dpr-tasks/{$task->id}", [
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'batch_display' => 'UPDATED-BATCH',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:30',
            'end_time' => '10:50',
        ])->assertOk();

        $task->refresh();
        $this->assertSame('UPDATED-BATCH', $task->batch_display);
        $this->assertSame('09:30:00', substr((string) $task->start_time, 0, 8));
        $this->assertSame(1, DB::table('audit_trails')
            ->where('entity_type', 'FacultyDprTask')
            ->where('entity_id', $task->id)
            ->where('action', 'UPDATE_MANUAL_DPR_TASK')
            ->count());

        // OCS-synced task rejected with 422
        $div = OcsDivision::query()->create([
            'campus_id' => $this->wingA->id,
            'code' => 'DIVUPD',
            'name' => 'Div Upd',
            'stream' => 'NEET',
            'is_active' => true,
        ]);
        $slot = OcsSlot::query()->create([
            'ocs_division_id' => $div->id,
            'schedule_date' => $today,
            'weekday' => strtoupper(Carbon::parse($today)->format('D')),
            'campus_id' => $this->wingA->id,
            'building_id' => $this->bldA->id,
            'room_id' => $this->roomA2->id,
            'faculty_id' => $fac->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '12:00:00',
            'end_time' => '13:20:00',
            'duration_minutes' => 80,
            'status' => ScheduleStatus::DRAFT->value,
        ]);
        $task->update(['ocs_slot_id' => $slot->id]);
        $this->putJson("/api/v1/dpr-tasks/{$task->id}", [
            'schedule_date' => $today,
            'campus_id' => $this->wingA->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '12:00',
            'end_time' => '13:20',
        ])->assertStatus(422);
        } finally {
            Carbon::setTestNow();
        }
    }
}
