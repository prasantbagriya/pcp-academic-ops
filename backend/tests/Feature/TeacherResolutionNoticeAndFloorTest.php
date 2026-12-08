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
    }

    public function test_unauthenticated_api_request_without_json_accept_returns_401(): void
    {
        $this->get('/api/v1/teacher/schedule')
            ->assertStatus(401);
    }
}
