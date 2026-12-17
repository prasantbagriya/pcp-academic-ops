<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class TeacherDailyEodReportTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Faculty $facA;

    private Faculty $facB;

    private User $userA;

    /** @var list<FacultyDprTask> */
    private array $tasksA = [];

    private FacultyDprTask $taskB;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();

        $this->userA = new User(['name' => 'Faculty Alpha', 'email' => 'alpha@pcp.edu', 'password' => 'Pcp@2026']);
        $this->userA->role = UserRole::TEACHER;
        $this->userA->campus_id = $this->parc->id;
        $this->userA->save();

        $userB = new User(['name' => 'Faculty Beta', 'email' => 'beta@pcp.edu', 'password' => 'Pcp@2026']);
        $userB->role = UserRole::TEACHER;
        $userB->campus_id = $this->parc->id;
        $userB->save();

        $this->facA = Faculty::query()->create([
            'user_id' => $this->userA->id,
            'emp_code' => '7001',
            'faculty_code' => 'ALPH',
            'name' => 'Faculty Alpha',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
        ]);

        $this->facB = Faculty::query()->create([
            'user_id' => $userB->id,
            'emp_code' => '7002',
            'faculty_code' => 'BETA',
            'name' => 'Faculty Beta',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->parc->id,
        ]);

        $slots = [
            [TaskType::OFFLINE_CLASS, '08:00:00', '09:30:00', 90, '12th NEET A1'],
            [TaskType::DOUBT_CLEARING, '10:00:00', '11:30:00', 90, 'Doubt Desk PARC'],
            [TaskType::SMDP, '12:00:00', '13:30:00', 90, 'SMDP Paper Check'],
            [TaskType::OTHER_DUTY, '14:30:00', '16:30:00', 120, 'Minor Test Prep'],
        ];

        foreach ($slots as [$type, $start, $end, $mins, $batch]) {
            $this->tasksA[] = FacultyDprTask::query()->create([
                'schedule_date' => '2026-12-08',
                'faculty_id' => $this->facA->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'batch_display' => $batch,
                'short_class_label' => $batch,
                'subject' => 'Physics',
                'task_type' => $type->value,
                'start_time' => $start,
                'end_time' => $end,
                'duration_minutes' => $mins,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);
        }

        $this->taskB = FacultyDprTask::query()->create([
            'schedule_date' => '2026-12-08',
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => '11th NEET B1',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:30:00',
            'duration_minutes' => 90,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_submits_full_day_eod_dpr_and_can_edit_until_midnight_only(): void
    {
        Sanctum::actingAs($this->userA, [UserRole::TEACHER->value]);

        // 7:30 PM IST same evening: teacher submits full day EOD report across all duty types
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 19, 30, 0, 'Asia/Kolkata'));

        $this->getJson('/api/v1/teacher/schedule?date=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.eod_window.can_edit_eod', true)
            ->assertJsonPath('data.eod_window.is_locked', false);

        $submitRes = $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'remarks_by_faculty' => 'Electrostatics lecture done cleanly; minor test proof pending.',
            'faculty_signature' => 'Faculty Alpha (ALPH)',
            'entries' => [
                [
                    'dpr_task_id' => $this->tasksA[0]->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Gauss Law & Electric Flux',
                    'lecture_no' => 'L-06',
                    'students_count' => 118,
                ],
                [
                    'dpr_task_id' => $this->tasksA[1]->id,
                    'eod_status' => 'IN_PROCESS',
                    'topic_name' => 'Capacitor numericals queue',
                    'students_count' => 24,
                    'remarks' => '6 students scheduled for morning follow-up',
                ],
                [
                    'dpr_task_id' => $this->tasksA[2]->id,
                    'eod_status' => 'PENDING',
                    'test_name' => 'Minor Test-07 Physics',
                    'remarks' => 'Proofreading 45 MCQs pending',
                ],
                [
                    'dpr_task_id' => $this->tasksA[3]->id,
                    'eod_status' => 'NOT_COMPLETED',
                    'remarks' => 'Rescheduled to tomorrow slot due to PTM briefing',
                ],
            ],
        ]);

        $submitRes->assertOk()
            ->assertJsonPath('data.daily_eod_report.is_auto_accepted', true)
            ->assertJsonPath('data.daily_eod_report.faculty_signature', 'Faculty Alpha (ALPH)')
            ->assertJsonPath('data.entries_count', 4);

        $this->assertDatabaseHas('eod_teaching_logs', [
            'dpr_task_id' => $this->tasksA[1]->id,
            'eod_status' => 'IN_PROCESS',
            'students_count' => 24,
            'is_auto_accepted' => 1,
        ]);

        // 11:59:59 PM IST same calendar date: still editable to fix mistakes
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 23, 59, 59, 'Asia/Kolkata'));

        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'remarks_by_faculty' => 'Updated before midnight: test proof completed too.',
            'faculty_signature' => 'ALPH Signed',
            'entries' => [
                [
                    'dpr_task_id' => $this->tasksA[2]->id,
                    'eod_status' => 'COMPLETED',
                    'test_name' => 'Minor Test-07 Physics',
                    'remarks' => 'All 45 MCQs verified',
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.daily_eod_report.remarks_by_faculty', 'Updated before midnight: test proof completed too.');

        $this->assertDatabaseHas('eod_teaching_logs', [
            'dpr_task_id' => $this->tasksA[2]->id,
            'eod_status' => 'COMPLETED',
            'test_name' => 'Minor Test-07 Physics',
        ]);

        // 12:00:00 AM IST next day: still allowed, marked LATE in reports & linked once to DPR_PENDING!
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 0, 0, 0, 'Asia/Kolkata'));

        $this->getJson('/api/v1/teacher/schedule?date=2026-12-08')
            ->assertOk()
            ->assertJsonPath('data.eod_window.can_edit_eod', true)
            ->assertJsonPath('data.eod_window.is_locked', false)
            ->assertJsonPath('data.eod_window.is_late_window', true);

        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'remarks_by_faculty' => 'Submitted after midnight',
            'entries' => [
                [
                    'dpr_task_id' => $this->tasksA[0]->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Late submission entry',
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.daily_eod_report.is_late_submission', true);

        $this->postJson("/api/v1/teacher/dpr-tasks/{$this->tasksA[0]->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Late single slot attempt',
        ])->assertOk()
            ->assertJsonPath('data.is_late_submission', true);

        // Idempotent: at most 1 PENDING_APPROVAL DPR_PENDING entry for that faculty + date
        $this->assertSame(
            1,
            \App\Models\FacultyPenaltyEntry::query()
                ->where('faculty_id', $this->tasksA[0]->faculty_id)
                ->whereDate('entry_date', '2026-12-08')
                ->where('rule_code', 'DPR_PENDING')
                ->where('status', 'PENDING_APPROVAL')
                ->count()
        );

        // Future date EOD remains blocked (422)
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-10',
            'entries' => [],
        ])->assertStatus(422);
    }

    public function test_teacher_cannot_submit_eod_report_for_another_teacher(): void
    {
        Sanctum::actingAs($this->userA, [UserRole::TEACHER->value]);
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 20, 0, 0, 'Asia/Kolkata'));

        $this->postJson('/api/v1/teacher/eod-report', [
            'faculty_id' => $this->facB->id,
            'schedule_date' => '2026-12-08',
            'entries' => [],
        ])->assertStatus(403);

        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2026-12-08',
            'entries' => [
                [
                    'dpr_task_id' => $this->taskB->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'Other teacher slot',
                ],
            ],
        ])->assertStatus(403);
    }
}
