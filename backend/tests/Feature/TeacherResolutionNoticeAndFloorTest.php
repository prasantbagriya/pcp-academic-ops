<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class TeacherResolutionNoticeAndFloorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacherUser;

    private User $otherTeacherUser;

    private User $floorUser;

    private Faculty $rsz;

    private Faculty $mkpc;

    private Campus $parc;

    private Building $b4;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 18, 30, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->admin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
        $this->floorUser = User::query()->where('email', 'floor.parc@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();
        $this->room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-09',
            'room_type' => 'CLASSROOM',
        ]);

        $this->teacherUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'phone' => '9800009322',
            'password' => 'Pcp@2026',
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'phone' => '9800009322',
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $this->parc->id,
        ]);

        $this->otherTeacherUser = new User([
            'name' => 'MKPC Teacher',
            'email' => 'mkpc@pcp.edu',
            'phone' => '9800008811',
            'password' => 'Pcp@2026',
        ]);
        $this->otherTeacherUser->role = UserRole::TEACHER;
        $this->otherTeacherUser->campus_id = $this->parc->id;
        $this->otherTeacherUser->save();

        $this->mkpc = Faculty::query()->create([
            'user_id' => $this->otherTeacherUser->id,
            'emp_code' => '8811',
            'faculty_code' => 'MKPC',
            'name' => 'MKPC Teacher',
            'subject' => 'Physics',
            'phone' => '9800008811',
            'email' => 'mkpc@pcp.edu',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_only_submits_resolution_within_monday_cutoff_and_admin_approves_with_pdf_notice(): void
    {
        Mail::fake();

        $currentTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Beta',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        $pastFinalizedTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-01', // Prior Mon-Sun week -> finalized after Mon 2026-12-07 23:59
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Beta',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Admin cannot submit a resolution on behalf of a teacher
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $currentTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Trying as admin should fail',
        ])->assertStatus(403);

        // Other teacher cannot submit resolution on RSZ's slot
        Sanctum::actingAs($this->otherTeacherUser, [UserRole::TEACHER->value]);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $currentTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Other teacher attempt',
        ])->assertStatus(403);

        // Teacher checks history -> past finalized week is locked, current week is open
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $histRes = $this->getJson('/api/v1/teacher/history')->assertOk();
        $dailyRows = collect($histRes->json('data.daily_history'))->keyBy('date');
        $this->assertFalse($dailyRows['2026-12-08']['is_finalized']);
        $this->assertTrue($dailyRows['2026-12-01']['is_finalized']);

        // Submitting on finalized week (prior Mon-Sun closed Mon Dec 7) must return 423 Locked
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $pastFinalizedTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Previous week timing error',
        ])->assertStatus(423);

        // Submitting on active week succeeds cleanly
        $resCreate = $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $currentTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Arrived at 08:05 after Principal meeting',
            'requested_status' => 'HELD',
            'requested_in_time' => '08:05',
            'requested_out_time' => '09:20',
        ]);
        $resCreate->assertCreated()->assertJsonPath('data.status', 'PENDING_AH');
        $objectionId = (int) $resCreate->json('data.id');

        // Admin reviews and approves resolution
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->getJson('/api/v1/admin/resolutions?status=PENDING_AH')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $resolveRes = $this->postJson("/api/v1/admin/resolutions/{$objectionId}/resolve", [
            'decision' => 'APPROVE',
            'adjusted_status' => 'HELD',
            'adjusted_in_time' => '08:05',
            'adjusted_out_time' => '09:20',
            'ah_resolution_note' => 'Verified on lobby CCTV camera',
        ]);
        $resolveRes->assertOk()
            ->assertJsonPath('data.objection.status', 'CCTV_VERIFIED_APPROVED');

        $log = MonitoringLog::query()->where('dpr_task_id', $currentTask->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(75, $log->credit_minutes);

        // Admin also issues direct Complaint/Notice & verifies Teacher PDF export
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->rsz->id,
            'notice_date' => '2026-12-08',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Dress Code & Punctuality Reminder',
            'message' => 'Ensure biometric reporting 10 minutes before lecture.',
        ])->assertCreated();

        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $noticesRes = $this->getJson('/api/v1/teacher/notices')->assertOk();
        $this->assertCount(2, $noticesRes->json('data'));
        $noticeId = (int) $noticesRes->json('data.0.id');

        $this->postJson("/api/v1/teacher/notices/{$noticeId}/acknowledge")->assertOk();

        $pdfRes = $this->get('/api/v1/teacher/report-pdf?date=2026-12-08');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());
    }

    public function test_conditional_locks_block_premature_resolutions_floor_logs_and_complaints(): void
    {
        // At 18:30 IST, an upcoming/ongoing 18:00-19:20 task has NOT finished yet
        $ongoingTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Evening',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '18:00:00',
            'end_time' => '19:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Upcoming later evening task 19:30-20:30 (not even started at 18:30)
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->mkpc->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '11th JEE Night',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '19:30:00',
            'end_time' => '20:30:00',
            'duration_minutes' => 60,
            'status' => 'PUBLISHED',
        ]);

        // 1. Teacher cannot raise resolution before scheduled end time completes
        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $schedRes = $this->getJson('/api/v1/teacher/schedule?date=2026-12-08')->assertOk();
        $this->assertFalse($schedRes->json('data.tasks.0.can_raise_resolution'));

        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $ongoingTask->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Premature resolution before class completes',
        ])->assertStatus(422);

        // 2. Floor In-charge cannot log monitoring before task starts
        $futureMkpcTask = FacultyDprTask::query()
            ->where('faculty_id', $this->mkpc->id)
            ->firstOrFail();

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$futureMkpcTask->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
        ])->assertStatus(422);

        // 3. Admin cannot issue complaint on a future date OR before MKPC's evening slot finishes
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->mkpc->id,
            'notice_date' => '2026-12-09',
            'category' => 'COMPLAINT',
            'severity' => 'WARNING',
            'title' => 'Future Date Complaint',
            'message' => 'Should be rejected for future date.',
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/notices', [
            'faculty_id' => $this->mkpc->id,
            'notice_date' => '2026-12-08',
            'category' => 'COMPLIANCE_WARNING',
            'severity' => 'WARNING',
            'title' => 'Premature Attendance Complaint',
            'message' => 'Class has not finished yet.',
        ])->assertStatus(422);
    }

    public function test_floor_incharge_room_window_filtering_and_direct_approval(): void
    {
        $task = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Alpha',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);

        $queueRes = $this->getJson("/api/v1/floor/queue?date=2026-12-08&building_id={$this->b4->id}&time_window=08:00-09:20&search=RSZ");
        $queueRes->assertOk()
            ->assertJsonPath('data.time_windows.0', '08:00-09:20')
            ->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.tasks.0.faculty_code', 'RSZ')
            ->assertJsonPath('data.tasks.0.room_no', 'B4-09');

        $logRes = $this->postJson("/api/v1/floor/dpr-tasks/{$task->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:02',
            'actual_out_time' => '09:20',
            'student_count' => 112,
        ]);
        $logRes->assertOk()
            ->assertJsonPath('approval_mode', 'DIRECT_APPLIED')
            ->assertJsonPath('requires_admin_approval', false)
            ->assertJsonPath('data.credit_minutes', 78);

        // Floor Manager marks another completed slot NAHI_HUA directly; Teacher disputes within the week;
        // Academic Head approves HELD -> MonitoringLog (status, credit_minutes, credit_faculty_id) & Attendance Report update cleanly.
        $disputedTask = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Beta',
            'short_class_label' => '12th NEET',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->postJson("/api/v1/floor/dpr-tasks/{$disputedTask->id}/log", [
            'status' => 'NAHI_HUA',
            'hui_activity' => 'SELF_STUDY',
            'remark' => 'Room looked empty at 10:02',
        ])->assertOk()
            ->assertJsonPath('approval_mode', 'DIRECT_APPLIED')
            ->assertJsonPath('data.credit_minutes', 0)
            ->assertJsonPath('data.credit_faculty_id', null);

        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $objRes = $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $disputedTask->id,
            'resolution_type' => 'STATUS_ERROR',
            'reason_text' => 'Class was shifted to adjacent hall and held 10:00-11:20',
            'requested_status' => 'HELD',
            'requested_in_time' => '10:00',
            'requested_out_time' => '11:20',
        ])->assertCreated();
        $disputedObjId = (int) $objRes->json('data.id');

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $this->postJson("/api/v1/admin/resolutions/{$disputedObjId}/resolve", [
            'decision' => 'APPROVE',
            'adjusted_status' => 'HELD',
            'adjusted_in_time' => '10:00',
            'adjusted_out_time' => '11:20',
            'ah_resolution_note' => 'Verified attendance sheet with HOD',
        ])->assertOk()
            ->assertJsonPath('data.objection.status', 'CCTV_VERIFIED_APPROVED');

        $updatedLog = MonitoringLog::query()->where('dpr_task_id', $disputedTask->id)->firstOrFail();
        $this->assertSame('HELD', $updatedLog->status->value);
        $this->assertSame(80, $updatedLog->credit_minutes);
        $this->assertSame($this->rsz->id, $updatedLog->credit_faculty_id);

        $reportRes = $this->getJson("/api/v1/reports/overview?scope=FACULTY&faculty_id={$this->rsz->id}&date_from=2026-12-08&date_to=2026-12-08")
            ->assertOk();
        $this->assertSame(2, $reportRes->json('data.headline_kpis.held_tasks'));
    }

    public function test_floor_incharge_10min_prestart_visibility_mandatory_exit_and_next_class_gate(): void
    {
        // Mock live time at 09:22 AM IST on 2026-12-08
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 9, 22, 0, 'Asia/Kolkata'));

        $taskA = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Morning',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Task B starts at 09:30 -> 8 mins away (WITHIN 10m pre-start window -> MUST SHOW)
        $taskB = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Mid',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Task C starts at 11:00 -> 98 mins away (BEYOND 10m window -> MUST STAY HIDDEN)
        $taskC = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => '12th NEET Noon',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '11:00:00',
            'end_time' => '12:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);

        // 1. Live queue shows ONLY Task A (ended pending submission) & Task B (<=10m prestart), hiding Task C
        $qRes = $this->getJson("/api/v1/floor/queue?date=2026-12-08&building_id={$this->b4->id}")
            ->assertOk()
            ->assertJsonPath('data.live_window_mode', 'STRICT_10M_PRESTART_AND_PENDING_EXITS');
        $visibleIds = array_column($qRes->json('data.tasks'), 'id');
        $this->assertContains($taskA->id, $visibleIds);
        $this->assertContains($taskB->id, $visibleIds);
        $this->assertNotContains($taskC->id, $visibleIds);

        // 2. At 09:22 (8m early for 09:30 Task B), logging > 3m before start must fail (422)
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskB->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:22',
        ])->assertStatus(422);

        // Trying to log HELD on ended Task A without Class Exit Out-Time must fail (422)
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskA->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:02',
        ])->assertStatus(422);

        // 3. Even inside 3m early window (09:27 for 09:30 Task B), logging Task B BEFORE Task A's Out-Time is submitted MUST be blocked (422)
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 9, 27, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskB->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:27',
        ])->assertStatus(422);

        // 4. Close Task A WITH Class Exit Out-Time (09:19) before Task B starts -> NOT overdue, AND unlocks 3m early entry for Task B!
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskA->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:02',
            'actual_out_time' => '09:19',
        ])->assertOk()
            ->assertJsonPath('exit_completed', true)
            ->assertJsonPath('data.credit_minutes', 77)
            ->assertJsonPath('data.missed_before_next_class', false);

        // Attempting > 3m early In-Time (09:20 for 09:30) fails (422)
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskB->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:20',
        ])->assertStatus(422);

        // 5. Log Entry 3 minutes early (09:27 for 09:30 Task B, after Task A exited!) -> SUCCEEDS cleanly with Exit Pending
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskB->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:27',
        ])->assertOk()
            ->assertJsonPath('exit_completed', false)
            ->assertJsonPath('data.credit_minutes', 0);

        // 6. Advance to 11:02 (Task C started while Task B Exit is STILL missing) -> logging Task C blocked until Task B Exit is submitted!
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 11, 2, 0, 'Asia/Kolkata'));
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskC->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '11:01',
        ])->assertStatus(422);

        // Complete Task B Exit -> credit updated cleanly (09:27–10:50 = 83m)
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskB->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '09:27',
            'actual_out_time' => '10:50',
        ])->assertOk()
            ->assertJsonPath('exit_completed', true)
            ->assertJsonPath('data.credit_minutes', 83);

        // Now logging Task C succeeds cleanly
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskC->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '11:01',
        ])->assertOk();
    }

    public function test_floor_weekly_accountability_report_redacts_teacher_identities_and_counts_objections_and_misses(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 18, 30, 0, 'Asia/Kolkata'));

        // Slot 1: Logged Held with Timing Objection filed by Teacher
        $slot1 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Morning',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Slot 2: Logged Entry ONLY (missing Exit Out-Time!) + Status Objection
        $slot2 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Noon',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Slot 3: Ended earlier & NOT SUBMITTED at all by Floor Incharge
        FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'NEET Afternoon',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '14:00:00',
            'end_time' => '15:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $slot1->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:05:00',
            'actual_out_time' => '09:20:00',
            'credit_faculty_id' => $this->rsz->id,
            'credit_minutes' => 75,
            'missed_before_next_class' => true,
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $slot2->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '10:02:00',
            'actual_out_time' => null,
            'credit_faculty_id' => null,
            'credit_minutes' => 0,
        ]);

        Sanctum::actingAs($this->teacherUser, [UserRole::TEACHER->value]);
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $slot1->id,
            'resolution_type' => 'TIMING_ERROR',
            'reason_text' => 'Arrived at 08:00 sharp, secret teacher note',
        ])->assertCreated();
        $this->postJson('/api/v1/teacher/resolutions', [
            'dpr_task_id' => $slot2->id,
            'resolution_type' => 'STATUS_ERROR',
            'reason_text' => 'Class held fully',
        ])->assertCreated();

        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $weeklyRes = $this->getJson('/api/v1/floor/weekly-report?date=2026-12-08')->assertOk();

        $weeklyRes
            ->assertJsonPath('data.viewer_mode', 'FLOOR_INCHARGE_ANONYMOUS')
            ->assertJsonPath('data.teacher_identities_redacted', true)
            ->assertJsonPath('data.kpis.total_assigned_slots', 3)
            ->assertJsonPath('data.kpis.completed_submissions_count', 1)
            ->assertJsonPath('data.kpis.not_submitted_count', 1)
            ->assertJsonPath('data.kpis.missing_exit_count', 1)
            ->assertJsonPath('data.kpis.resolutions_raised_count', 2)
            ->assertJsonPath('data.kpis.timing_objections_count', 1)
            ->assertJsonPath('data.kpis.status_objections_count', 1);
        $this->assertGreaterThanOrEqual(1, (int) $weeklyRes->json('data.kpis.missed_before_next_class_count'));

        // Strict Anonymity Guarantee: NO teacher names, faculty codes, or objection remarks leak to Floor Incharge
        $rawJson = $weeklyRes->getContent();
        $this->assertStringNotContainsString('RSZ', (string) $rawJson);
        $this->assertStringNotContainsString($this->rsz->name, (string) $rawJson);
        $this->assertStringNotContainsString('secret teacher note', (string) $rawJson);
    }

    public function test_admin_assigns_multiple_buildings_to_building_incharge_and_oversight_reports_work(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 18, 30, 0, 'Asia/Kolkata'));

        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', '!=', 'B4')->first();
        if (! $b5) {
            $b5 = Building::query()->create([
                'campus_id' => $this->parc->id,
                'code' => 'B5',
                'name' => 'Block 5 Extra',
                'stream' => 'NEET',
                'sort_order' => 2,
                'is_active' => true,
            ]);
        }
        $pircBld = Building::query()->where('campus_id', $pirc->id)->first();
        if (! $pircBld) {
            $pircBld = Building::query()->create([
                'campus_id' => $pirc->id,
                'code' => 'PB1',
                'name' => 'PIRC Block 1',
                'stream' => 'JEE',
                'sort_order' => 3,
                'is_active' => true,
            ]);
        }

        $roomB5 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_no' => 'B5-102',
            'room_type' => 'CLASSROOM',
        ]);
        $roomPirc = Room::query()->create([
            'campus_id' => $pirc->id,
            'building_id' => $pircBld->id,
            'room_no' => 'PB1-201',
            'room_type' => 'CLASSROOM',
        ]);

        // Admin Head creates a Building Incharge covering B4 (PARC) + PIRC Block (unlimited multi-campus/multi-building)
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Devendra Building Head',
            'email' => 'devendra.bi@pcp.edu',
            'phone' => '9800007788',
            'password' => 'Pcp@2026',
            'role' => 'BUILDING_INCHARGE',
            'campus_id' => $this->parc->id,
            'assigned_building_ids' => [$this->b4->id, $pircBld->id],
            'use_role_defaults' => true,
        ])->assertCreated();

        $biId = (int) $createRes->json('data.user.id');
        $this->assertSame('BUILDING_INCHARGE', $createRes->json('data.user.role'));
        $assignedIds = $createRes->json('data.user.assigned_building_ids');
        $this->assertEqualsCanonicalizing([$this->b4->id, $pircBld->id], $assignedIds);

        // Create slots across B4 (assigned), PIRC (assigned), and B5 (unassigned)
        $taskB4 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_id' => $this->room->id,
            'batch_display' => 'B4 Target Alpha',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $taskPirc = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->mkpc->id,
            'campus_id' => $pirc->id,
            'credit_campus_id' => $pirc->id,
            'building_id' => $pircBld->id,
            'room_id' => $roomPirc->id,
            'batch_display' => 'PIRC Alpha Batch',
            'subject' => 'Chemistry',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $taskUnassignedB5 = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->rsz->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_id' => $roomB5->id,
            'batch_display' => 'Unassigned B5 Secret Batch',
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '12:00:00',
            'end_time' => '13:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        MonitoringLog::query()->create([
            'dpr_task_id' => $taskB4->id,
            'logged_by_user_id' => $this->floorUser->id,
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:00:00',
            'actual_out_time' => '09:20:00',
            'credit_faculty_id' => $this->rsz->id,
            'credit_minutes' => 80,
        ]);

        $biUser = User::query()->findOrFail($biId);
        Sanctum::actingAs($biUser, [UserRole::BUILDING_INCHARGE->value]);

        // Building Incharge sees BOTH assigned buildings on /floor/queue, NEVER unassigned B5
        $queueRes = $this->getJson('/api/v1/floor/queue?date=2026-12-08')->assertOk();
        $queueBatchNames = collect($queueRes->json('data.tasks'))->pluck('batch_display')->all();
        $this->assertContains('B4 Target Alpha', $queueBatchNames);
        $this->assertContains('PIRC Alpha Batch', $queueBatchNames);
        $this->assertNotContains('Unassigned B5 Secret Batch', $queueBatchNames);

        $this->getJson("/api/v1/floor/queue?date=2026-12-08&building_id={$b5->id}")->assertStatus(403);
        $this->postJson("/api/v1/floor/dpr-tasks/{$taskUnassignedB5->id}/log", [
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '12:00',
            'actual_out_time' => '13:20',
        ])->assertStatus(403);

        // Building Incharge inspects Floor Incharges & Building Report in BOTH /floor/weekly-report & /reports/floor-building
        $oversightRes = $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.viewer_mode', 'BUILDING_INCHARGE_OVERSIGHT')
            ->assertJsonPath('data.teacher_identities_redacted', true)
            ->assertJsonPath('data.kpis.total_assigned_slots', 2)
            ->assertJsonPath('data.kpis.completed_submissions_count', 1)
            ->assertJsonPath('data.kpis.not_submitted_count', 1);

        $this->assertCount(2, (array) $oversightRes->json('data.assigned_buildings'));
        $floorCompIds = collect($oversightRes->json('data.floor_incharges_comparison'))->pluck('incharge.id')->all();
        $this->assertContains($this->floorUser->id, $floorCompIds);
        $this->assertNotEmpty($oversightRes->json('data.floor_logs_ledger'));
        $this->assertStringNotContainsString('Unassigned B5 Secret Batch', (string) $oversightRes->getContent());
        $this->assertStringNotContainsString($this->rsz->name, (string) $oversightRes->getContent());

        // Probing an unassigned building returns 403
        $this->getJson("/api/v1/reports/floor-building?building_id={$b5->id}")->assertStatus(403);

        // Blocked from Admin-only user management
        $this->getJson('/api/v1/admin/users')->assertStatus(403);

        // Admin Head sees Building Incharges & Floor Incharges summary inside /reports/floor-building
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $adminReport = $this->getJson('/api/v1/reports/floor-building?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.viewer_mode', 'ADMIN_ALL_FLOORS')
            ->assertJsonPath('data.kpis.total_assigned_slots', 3);

        $biIds = collect($adminReport->json('data.building_incharges_comparison'))->pluck('incharge.id')->all();
        $this->assertContains($biId, $biIds);
        $this->assertGreaterThanOrEqual(2, count((array) $adminReport->json('data.building_summary')));

        // Admin can dynamically expand the Building Incharge to cover a 3rd building (B5)
        $expandRes = $this->putJson("/api/v1/admin/users/{$biId}", [
            'name' => 'Devendra Building Head',
            'email' => 'devendra.bi@pcp.edu',
            'role' => 'BUILDING_INCHARGE',
            'campus_id' => $this->parc->id,
            'assigned_building_ids' => [$this->b4->id, $pircBld->id, $b5->id],
            'use_role_defaults' => true,
        ])->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->b4->id, $pircBld->id, $b5->id],
            $expandRes->json('data.user.assigned_building_ids')
        );

        // Master PDF is strictly restricted to institutional All-Faculty roles; Floor & Building Incharges receive 403
        Sanctum::actingAs($this->floorUser, [UserRole::FLOOR_INCHARGE->value]);
        $this->get('/api/v1/reports/master-pdf?date_from=2026-12-08&date_to=2026-12-08')
            ->assertStatus(403);

        Sanctum::actingAs($biUser, [UserRole::BUILDING_INCHARGE->value]);
        $this->get('/api/v1/reports/master-pdf?date_from=2026-12-08&date_to=2026-12-08')
            ->assertStatus(403);

        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);
        $masterPdfRes = $this->get('/api/v1/reports/master-pdf?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $masterPdfRes->getContent());
    }

    public function test_unauthenticated_api_request_without_json_accept_returns_401(): void
    {
        $this->get('/api/v1/teacher/schedule')
            ->assertStatus(401);
    }
}
