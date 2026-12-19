<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\DspLecture;
use App\Models\DspLectureSession;
use App\Models\DspPlan;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DspClosedLoopTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private User $ah;

    private User $floor;

    private User $teacherUser;

    private Faculty $facPrimary;

    private Faculty $facSub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);

        $this->ah = User::query()->create(['name' => 'AH', 'email' => 'ah@pcp.edu', 'password' => 'Pcp@2026']);
        $this->ah->role = UserRole::ADMIN_HEAD;
        $this->ah->is_super_admin = true;
        $this->ah->save();

        $this->floor = User::query()->create(['name' => 'Floor', 'email' => 'floor@pcp.edu', 'password' => 'Pcp@2026']);
        $this->floor->role = UserRole::FLOOR_INCHARGE;
        $this->floor->campus_id = $this->parc->id;
        $this->floor->save();

        $this->teacherUser = User::query()->create(['name' => 'Teacher', 'email' => 't@pcp.edu', 'password' => 'Pcp@2026']);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->parc->id;
        $this->teacherUser->save();

        $this->facPrimary = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'faculty_code' => 'FP1',
            'name' => 'Primary Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);

        $this->facSub = Faculty::query()->create([
            'faculty_code' => 'FSUB',
            'name' => 'Sub Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'min_daily_duty_minutes' => 480,
        ]);
    }

    public function test_closed_loop_multi_session_holiday_shift_substitute_mismatch_and_weekly_report(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        // Schedule 2 real OFFLINE_CLASS tasks for NEET-A1 Physics on today (slot 1 & slot 2)
        $task1 = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $task2 = FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'duration_minutes' => 90,
            'status' => 'PUBLISHED',
        ]);

        // AH adds a holiday tomorrow + creates Master Plan with 2-session Topic 1
        Sanctum::actingAs($this->ah);
        $this->postJson('/api/v1/governance/calendar-days', [
            'calendar_date' => now('Asia/Kolkata')->addDay()->toDateString(),
            'campus_id' => $this->parc->id,
            'day_type' => 'HOLIDAY',
            'title' => 'Institute Holiday',
        ])->assertCreated();

        $planRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'title' => 'Mechanics Master Plan',
            'start_date' => $today,
            'owner_faculty_id' => $this->facPrimary->id,
            'default_minutes_per_lecture' => 80,
            'lectures' => [
                ['lecture_no' => 1, 'topic_name' => 'Kinematics', 'planned_sessions' => 2, 'planned_minutes' => 160],
                ['lecture_no' => 2, 'topic_name' => 'Laws of Motion', 'planned_sessions' => 1, 'planned_minutes' => 80],
            ],
        ])->assertCreated();

        $planId = (int) $planRes->json('data.id');
        $lec1 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 1)->firstOrFail();
        $lec2 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 2)->firstOrFail();
        // L2 skips tomorrow's holiday automatically!
        $this->assertNotSame(now('Asia/Kolkata')->addDay()->toDateString(), $lec2->planned_start_date?->toDateString());

        // Teacher cannot create Master Plans directly
        Sanctum::actingAs($this->teacherUser);
        $this->postJson('/api/v1/teacher/dsp-plans', ['title' => 'Illegal'])->assertForbidden();

        // Floor logs task1 HELD (80m) and task2 NAHI_HUA initially
        MonitoringLog::query()->create([
            'dpr_task_id' => $task1->id,
            'logged_by_user_id' => $this->floor->id,
            'credit_faculty_id' => $this->facPrimary->id,
            'status' => MonitoringStatus::HELD->value,
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:00:00',
            'actual_out_time' => '09:20:00',
            'credit_minutes' => 80,
        ]);
        MonitoringLog::query()->create([
            'dpr_task_id' => $task2->id,
            'logged_by_user_id' => $this->floor->id,
            'credit_faculty_id' => $this->facSub->id,
            'substitute_faculty_id' => $this->facSub->id,
            'status' => MonitoringStatus::NAHI_HUA->value,
            'hui_activity' => 'AS_SCHEDULED',
            'credit_minutes' => 0,
        ]);

        // Teacher submits structured EOD: L1 partial (50%) on task1 with ticked nested topic/subtopic paths
        $this->postJson("/api/v1/teacher/dpr-tasks/{$task1->id}/eod", [
            'eod_status' => 'IN_PROCESS',
            'topic_name' => 'Kinematics',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'PARTIAL',
            'progress_pct_delta' => 50,
            'delay_reason_code' => 'DOUBT_TIME',
            'remaining_subtopic' => 'Projectile motion',
            'covered_topic_paths' => ["L{$lec1->id}::Kinematics → 1D → Equations"],
        ])->assertOk();

        $lec1->refresh();
        $this->assertSame('IN_PROGRESS', $lec1->status);
        $this->assertSame(50, $lec1->completion_pct);
        $this->assertSame(80, $lec1->actual_minutes_spent);

        // Reloading /teacher/schedule returns saved eod_dsp_selection including covered_topic_paths
        $schedRes = $this->getJson('/api/v1/teacher/schedule?date='.$task1->schedule_date->toDateString())
            ->assertOk();
        $schedTask1 = collect($schedRes->json('data.tasks'))->firstWhere('id', $task1->id);
        $this->assertNotNull($schedTask1);
        $this->assertSame([$lec1->id], $schedTask1['eod_dsp_selection']['dsp_lecture_ids']);
        $this->assertSame('PARTIAL', $schedTask1['eod_dsp_selection']['session_outcome']);
        $this->assertSame(50, $schedTask1['eod_dsp_selection']['progress_pct_delta']);
        $this->assertSame('DOUBT_TIME', $schedTask1['eod_dsp_selection']['delay_reason_code']);
        $this->assertSame('Projectile motion', $schedTask1['eod_dsp_selection']['remaining_subtopic']);
        $this->assertSame(["L{$lec1->id}::Kinematics → 1D → Equations"], $schedTask1['eod_dsp_selection']['covered_topic_paths']);

        // DB stores clean human-readable topic paths without internal L{id}:: prefix
        $sess1 = DspLectureSession::query()
            ->where('dpr_task_id', $task1->id)
            ->where('dsp_lecture_id', $lec1->id)
            ->firstOrFail();
        $this->assertSame(['Kinematics → 1D → Equations'], $sess1->covered_topic_paths_json);

        // Teacher claims COMPLETED on task2 while DPR says NAHI_HUA -> DPR_MISMATCH flagged!
        $this->postJson("/api/v1/teacher/dpr-tasks/{$task2->id}/eod", [
            'eod_status' => 'COMPLETED',
            'topic_name' => 'Kinematics',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'COMPLETED',
            'progress_pct_delta' => 50,
        ])->assertOk();

        $sess2 = DspLectureSession::query()
            ->where('dpr_task_id', $task2->id)
            ->where('dsp_lecture_id', $lec1->id)
            ->firstOrFail();
        $this->assertTrue($sess2->mismatch_flag);
        $this->assertSame('DPR_MISMATCH', $sess2->timeline_match_status);

        // Floor corrects task2 to HELD by substitute (90m) -> mismatch clears & L1 completes!
        MonitoringLog::query()->where('dpr_task_id', $task2->id)->update([
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '10:00:00',
            'actual_out_time' => '11:30:00',
            'credit_minutes' => 90,
        ]);
        app(\App\Services\DspTrackingEngineService::class)->syncFromMonitoringLog($task2->fresh('monitoringLog'));

        $sess2->refresh();
        $lec1->refresh();
        $this->assertFalse($sess2->mismatch_flag);
        $this->assertTrue($sess2->is_substitute_session);
        $this->assertSame('COMPLETED', $lec1->status);
        $this->assertSame(100, $lec1->completion_pct);
        $this->assertSame(170, $lec1->actual_minutes_spent);

        // Teacher submits revision request -> AH approves -> L2 extends from 1 to 2 sessions!
        $crId = (int) $this->postJson('/api/v1/teacher/dsp-change-requests', [
            'dsp_plan_id' => $planId,
            'dsp_lecture_id' => $lec2->id,
            'request_type' => 'EXTENSION',
            'requested_extra_sessions' => 1,
            'reason' => 'Students need extra numerical practice',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->ah);
        $this->postJson("/api/v1/governance/dsp-change-requests/{$crId}/review", [
            'decision' => 'APPROVED',
            'review_note' => 'Approved 1 extra session',
        ])->assertOk();
        $this->assertSame(2, $lec2->fresh()->planned_sessions);

        // Reports tracking endpoint + CSV exports return complete weekly pace & topic drift
        $overviewRes = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('data.tables.dsp_tracking.summary.total_completed_lectures', 1)
            ->assertJsonPath('data.tables.dsp_tracking.summary.mismatch_count', 0);

        $currentWeekStart = now('Asia/Kolkata')->startOfWeek(\Carbon\Carbon::MONDAY)->toDateString();
        $currentWeekRow = collect($overviewRes->json('data.tables.dsp_tracking.weekly_pace'))
            ->firstWhere('week_start', $currentWeekStart);
        $this->assertNotNull($currentWeekRow);
        $this->assertSame(170, $currentWeekRow['actual_minutes']);

        $this->get("/api/v1/reports/export-csv?report_type=dsp_weekly_pace&date_from={$today}&date_to={$today}")
            ->assertOk();
        $this->get("/api/v1/reports/export-csv?report_type=dsp_topic_drift&date_from={$today}&date_to={$today}")
            ->assertOk();

        $this->assertSame('ACTIVE', DspPlan::query()->find($planId)?->status);
    }

    public function test_schedule_preview_reads_draft_ocs_slots_and_computes_start_end_duration(): void
    {
        $bld = \App\Models\Building::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'sort_order' => 1,
        ]);
        $div = \App\Models\OcsDivision::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PARC-N',
            'name' => 'PARC NEET',
            'sort_order' => 1,
        ]);
        $room = \App\Models\Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $bld->id,
            'room_no' => '101',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'room_type' => 'CLASSROOM',
        ]);

        // Draft OCS slot (not yet published to faculty_dpr_tasks) with duration_minutes = 0 -> computed from 09:00–10:30 = 90m!
        \App\Models\OcsSlot::query()->create([
            'ocs_division_id' => $div->id,
            'schedule_date' => '2026-12-16',
            'weekday' => 3,
            'campus_id' => $this->parc->id,
            'building_id' => $bld->id,
            'room_id' => $room->id,
            'batch_display' => 'NEET-PREVIEW',
            'faculty_id' => $this->facPrimary->id,
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 0,
            'status' => 'DRAFT',
        ]);

        Sanctum::actingAs($this->ah);
        $this->getJson('/api/v1/governance/dsp/schedule-preview?campus_id='.$this->parc->id.'&faculty_id='.$this->facPrimary->id.'&batch_display=NEET-PREVIEW&subject=Physics&start_date=2026-12-16')
            ->assertOk()
            ->assertJsonPath('data.source', 'OCS_SLOTS_WEEK')
            ->assertJsonPath('data.classes_in_week', 1)
            ->assertJsonPath('data.avg_minutes_per_class', 90)
            ->assertJsonPath('data.total_minutes_in_week', 90)
            ->assertJsonPath('data.sample_dates.0.time', '09:00–10:30')
            ->assertJsonPath('data.sample_dates.0.minutes', 90);
    }

    public function test_canonical_batch_and_subject_matching_keeps_batches_strictly_scoped(): void
    {
        $today = now('Asia/Kolkata')->toDateString();

        Sanctum::actingAs($this->ah);
        $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'owner_faculty_id' => $this->facPrimary->id,
            'batch_display' => 'J-Igniters Phase-Alpha (HM)',
            'subject' => 'Chemistry (Physical)',
            'title' => 'Atomic Structure Plan',
            'start_date' => $today,
            'lectures' => [
                [
                    'lecture_no' => 1,
                    'week_no' => 1,
                    'lecture_name' => 'Quantum Numbers',
                    'topic_name' => 'Quantum Numbers',
                    'topics' => [['topic' => 'Orbitals', 'subtopics' => ['s-orbital', 'p-orbital']]],
                    'topic_planned_days' => 1,
                    'planned_sessions' => 1,
                    'planned_minutes' => 80,
                ],
            ],
        ])->assertCreated();

        // Task 1: Slight hyphen/space variation + parent subject "Chemistry" -> MUST match DSP Plan
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'J - Igniters Phase-Alpha (HM)',
            'subject' => 'Chemistry',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
            'source' => 'MANUAL_DPR',
        ]);

        // Task 2: Different batch -> MUST stay strictly scoped (dsp_progress = null)
        FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'J- Adv. Spartan (EM)',
            'subject' => 'Chemistry (Physical)',
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '10:00:00',
            'end_time' => '11:20:00',
            'duration_minutes' => 80,
            'status' => 'DRAFT',
            'source' => 'OCS_GRID',
        ]);

        $this->getJson('/api/v1/meta/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.active_dsp_plans.0.batch_display', 'J-Igniters Phase-Alpha (HM)');

        Sanctum::actingAs($this->teacherUser);
        $this->getJson("/api/v1/teacher/schedule?date={$today}")
            ->assertOk()
            ->assertJsonPath('data.teacher_dsp_plans.0.batch_display', 'J-Igniters Phase-Alpha (HM)')
            ->assertJsonPath('data.tasks.0.dsp_progress.selectable_lectures.0.lecture_no', 1)
            ->assertJsonPath('data.tasks.1.dsp_progress', null);
    }

    public function test_teacher_my_plan_and_day2_partial_subtopic_tracking_preserve_covered_and_remaining(): void
    {
        $day1 = now('Asia/Kolkata')->subDay()->toDateString();
        $day2 = now('Asia/Kolkata')->toDateString();

        Sanctum::actingAs($this->ah);
        $planRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'title' => 'Current Electricity Plan',
            'start_date' => $day1,
            'owner_faculty_id' => $this->facPrimary->id,
            'lectures' => [
                [
                    'lecture_no' => 1,
                    'topic_name' => 'Current & Drift',
                    'subtopic' => 'Drift Velocity, Ohm Law',
                    'topics' => [
                        ['topic' => 'Current & Drift', 'subtopics' => ['Drift Velocity', 'Ohm Law']],
                    ],
                    'planned_sessions' => 2,
                    'planned_minutes' => 160,
                ],
            ],
        ])->assertCreated();

        $planId = (int) $planRes->json('data.id');
        $lec1 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 1)->firstOrFail();

        $taskDay1 = FacultyDprTask::query()->create([
            'schedule_date' => $day1,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $taskDay2 = FacultyDprTask::query()->create([
            'schedule_date' => $day2,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Day 1: Teacher marks Drift Velocity covered (50% Running) without choosing delay_reason_code
        Sanctum::actingAs($this->teacherUser);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$taskDay1->id}/eod", [
            'eod_status' => 'IN_PROCESS',
            'topic_name' => 'Drift Velocity',
            'lecture_no' => 'L1',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'PARTIAL',
            'progress_pct_delta' => 50,
            'remaining_subtopic' => 'Ohm Law',
            'covered_topic_paths' => ["L{$lec1->id}::Current & Drift → Drift Velocity"],
        ])->assertOk();

        // Day 2 /teacher/schedule exposes already_covered_paths & prev_completion_pct cleanly
        $day2Sched = $this->getJson("/api/v1/teacher/schedule?date={$day2}")->assertOk();
        $selLec = collect($day2Sched->json('data.tasks.0.dsp_progress.selectable_lectures'))->firstWhere('id', $lec1->id);
        $this->assertNotNull($selLec);
        $this->assertSame(50, $selLec['prev_completion_pct']);
        $this->assertSame(['Current & Drift → Drift Velocity'], $selLec['already_covered_paths']);
        $this->assertSame('Ohm Law', $selLec['remaining_subtopic']);

        // Open My Plan endpoint returns covered_topic_paths, remaining_subtopic, is_owner, and works for AH preview (?faculty_id=)
        $this->getJson('/api/v1/teacher/dsp-plans')
            ->assertOk()
            ->assertJsonPath('data.plans.0.is_owner', true)
            ->assertJsonPath('data.plans.0.lectures.0.completion_pct', 50)
            ->assertJsonPath('data.plans.0.lectures.0.remaining_subtopic', 'Ohm Law')
            ->assertJsonPath('data.plans.0.lectures.0.covered_topic_paths.0', 'Current & Drift → Drift Velocity');

        Sanctum::actingAs($this->ah);
        $this->getJson("/api/v1/teacher/dsp-plans?faculty_id={$this->facPrimary->id}")
            ->assertOk()
            ->assertJsonPath('data.plans.0.id', $planId);
    }

    public function test_hierarchical_nested_topic_progress_partial_rollup_and_multiday_completion(): void
    {
        $day1 = now('Asia/Kolkata')->subDay()->toDateString();
        $day2 = now('Asia/Kolkata')->toDateString();

        Sanctum::actingAs($this->ah);
        $planRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-TREE',
            'subject' => 'Physics',
            'title' => 'Mechanics Tree Plan',
            'start_date' => $day1,
            'owner_faculty_id' => $this->facPrimary->id,
            'lectures' => [
                [
                    'lecture_no' => 1,
                    'topic_name' => 'Mechanics',
                    'subtopic' => 'Graphs, Equations, Relative Motion',
                    'topics' => [
                        [
                            'topic' => 'Mechanics',
                            'children' => [
                                [
                                    'topic' => 'Kinematics 1D',
                                    'children' => [
                                        ['topic' => 'Graphs'],
                                        ['topic' => 'Equations'],
                                    ],
                                ],
                                ['topic' => 'Relative Motion'],
                            ],
                        ],
                    ],
                    'planned_sessions' => 2,
                    'planned_minutes' => 160,
                ],
            ],
        ])->assertCreated();

        $planId = (int) $planRes->json('data.id');
        $lec1 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 1)->firstOrFail();

        $taskDay1 = FacultyDprTask::query()->create([
            'schedule_date' => $day1,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-TREE',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $taskDay2 = FacultyDprTask::query()->create([
            'schedule_date' => $day2,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-TREE',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:30:00',
            'end_time' => '10:50:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);

        // Day 1: Teacher marks ONLY root topic "Mechanics" = 100%.
        // Independent tracking rule: child nodes MUST STAY at 0% (NO auto-cascading!).
        // 5 total nodes: [Mechanics=100, Kinematics 1D=0, Graphs=0, Equations=0, Relative Motion=0] => 20%.
        Sanctum::actingAs($this->teacherUser);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$taskDay1->id}/eod", [
            'eod_status' => 'IN_PROCESS',
            'topic_name' => 'Mechanics',
            'lecture_no' => 'L1',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'PARTIAL',
            'progress_pct_delta' => 20,
            'topic_progress' => [
                "L{$lec1->id}::Mechanics" => 100,
            ],
        ])->assertOk();

        $lec1->refresh();
        $this->assertSame('IN_PROGRESS', $lec1->status);
        $this->assertSame(20, $lec1->completion_pct);
        $this->assertSame(100, $lec1->topic_progress_json['Mechanics'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Kinematics 1D'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Kinematics 1D → Graphs'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Kinematics 1D → Equations'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Relative Motion'] ?? null);

        // Day 1 reload returns eod_dsp_selection.topic_progress; Day 2 locks ONLY Mechanics=100%
        $day1Reload = $this->getJson("/api/v1/teacher/schedule?date={$day1}")->assertOk();
        $this->assertSame(100, $day1Reload->json("data.tasks.0.eod_dsp_selection.topic_progress.L{$lec1->id}::Mechanics"));

        $day2Sched = $this->getJson("/api/v1/teacher/schedule?date={$day2}")->assertOk();
        $selLec = collect($day2Sched->json('data.tasks.0.dsp_progress.selectable_lectures'))->firstWhere('id', $lec1->id);
        $this->assertSame(20, $selLec['prev_completion_pct']);
        $this->assertSame(100, $selLec['prev_topic_progress']['Mechanics']);
        $this->assertSame(0, $selLec['prev_topic_progress']['Mechanics → Kinematics 1D']);

        // Day 2: Mark ONLY "Kinematics 1D" = 50% (partial!). Other children stay 0% => round(150/5) = 30%.
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => $day2,
            'entries' => [
                [
                    'dpr_task_id' => $taskDay2->id,
                    'eod_status' => 'IN_PROCESS',
                    'topic_name' => 'Kinematics 1D',
                    'lecture_no' => 'L1',
                    'dsp_lecture_ids' => [$lec1->id],
                    'session_outcome' => 'PARTIAL',
                    'progress_pct_delta' => 10,
                    'topic_progress' => [
                        "L{$lec1->id}::Mechanics → Kinematics 1D" => 50,
                    ],
                ],
            ],
        ])->assertOk();

        $lec1->refresh();
        $this->assertSame('IN_PROGRESS', $lec1->status);
        $this->assertSame(30, $lec1->completion_pct);
        $this->assertSame(100, $lec1->topic_progress_json['Mechanics'] ?? null);
        $this->assertSame(50, $lec1->topic_progress_json['Mechanics → Kinematics 1D'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Kinematics 1D → Graphs'] ?? null);
        $this->assertSame(0, $lec1->topic_progress_json['Mechanics → Relative Motion'] ?? null);

        // Day 2 update: finish remaining nodes => 100% Completed!
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => $day2,
            'entries' => [
                [
                    'dpr_task_id' => $taskDay2->id,
                    'eod_status' => 'COMPLETED',
                    'topic_name' => 'All Remaining Topics',
                    'lecture_no' => 'L1',
                    'dsp_lecture_ids' => [$lec1->id],
                    'session_outcome' => 'COMPLETED',
                    'progress_pct_delta' => 80,
                    'topic_progress' => [
                        "L{$lec1->id}::Mechanics → Kinematics 1D" => 100,
                        "L{$lec1->id}::Mechanics → Kinematics 1D → Graphs" => 100,
                        "L{$lec1->id}::Mechanics → Kinematics 1D → Equations" => 100,
                        "L{$lec1->id}::Mechanics → Relative Motion" => 100,
                    ],
                ],
            ],
        ])->assertOk();

        $lec1->refresh();
        $this->assertSame('COMPLETED', $lec1->status);
        $this->assertSame(100, $lec1->completion_pct);

        // Verify both Teacher My Plan and Governance Reports expose topic_progress
        $this->getJson('/api/v1/teacher/dsp-plans')
            ->assertOk()
            ->assertJsonPath('data.plans.0.lectures.0.topic_progress.Mechanics', 100);

        Sanctum::actingAs($this->ah);
        $report = $this->getJson("/api/v1/reports/overview?scope=ALL&campus_id={$this->parc->id}&date_from={$day2}&date_to={$day2}")->assertOk();
        $topicRow = collect($report->json('data.tables.dsp_tracking.topics'))->firstWhere('dsp_lecture_id', $lec1->id);
        $this->assertNotNull($topicRow);
        $this->assertSame(100, $topicRow['topic_progress']['Mechanics'] ?? null);
    }

    public function test_meta_and_dpr_resolve_home_campus_when_faculty_home_campus_id_is_null(): void
    {
        $fac = \App\Models\Faculty::query()->create([
            'emp_code' => '9988',
            'faculty_code' => 'TST',
            'name' => 'Test Assigned Faculty',
            'subject' => 'Physics',
            'home_campus_id' => null,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'monitoring_enabled' => true,
            'include_in_low_duty_audit' => true,
        ]);
        \App\Models\FacultyCampusAssignment::query()->create([
            'faculty_id' => $fac->id,
            'campus_id' => $this->parc->id,
            'division' => 'ALL',
            'is_primary' => true,
        ]);

        Sanctum::actingAs($this->ah);
        $metaRes = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $metaFac = collect($metaRes->json('data.faculty'))->firstWhere('id', $fac->id);
        $this->assertNotNull($metaFac);
        $this->assertSame('PARC', $metaFac['home_campus_code']);

        $this->getJson("/api/v1/faculty/{$fac->id}/dpr")
            ->assertOk()
            ->assertJsonPath('data.faculty.home_campus_code', 'PARC');
    }

    public function test_multiday_chronological_progress_dpr_time_overrun_no_double_count_and_auto_next_lecture(): void
    {
        $day1 = now('Asia/Kolkata')->subDays(3)->toDateString();
        $day2 = now('Asia/Kolkata')->subDays(2)->toDateString();
        $day3 = now('Asia/Kolkata')->subDay()->toDateString();
        $day4 = now('Asia/Kolkata')->toDateString();

        Sanctum::actingAs($this->ah);
        $planRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'batch_display' => 'NEET-MULTI',
            'subject' => 'Chemistry',
            'title' => 'Electrochemistry Multi-Day Plan',
            'start_date' => $day1,
            'owner_faculty_id' => $this->facPrimary->id,
            'lectures' => [
                [
                    'lecture_no' => 1,
                    'week_no' => 1,
                    'topic_name' => 'Galvanic Cells',
                    'planned_sessions' => 2,
                    'planned_minutes' => 160,
                ],
                [
                    'lecture_no' => 2,
                    'week_no' => 1,
                    'topic_name' => 'Nernst Equation',
                    'planned_sessions' => 1,
                    'planned_minutes' => 80,
                ],
            ],
        ])->assertCreated();

        $planId = (int) $planRes->json('data.id');
        $lec1 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 1)->firstOrFail();
        $lec2 = DspLecture::query()->where('dsp_plan_id', $planId)->where('lecture_no', 2)->firstOrFail();

        $makeTask = fn (string $d): FacultyDprTask => FacultyDprTask::query()->create([
            'schedule_date' => $d,
            'faculty_id' => $this->facPrimary->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'batch_display' => 'NEET-MULTI',
            'subject' => 'Chemistry',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00:00',
            'end_time' => '09:20:00',
            'duration_minutes' => 80,
            'status' => 'PUBLISHED',
        ]);
        $t1 = $makeTask($day1);
        $t2 = $makeTask($day2);
        $t3 = $makeTask($day3);

        // Floor DPR logs actual clock time on Day 1: 08:00 -> 09:25 (85 minutes)
        \App\Models\MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'status' => 'HELD',
            'hui_activity' => 'AS_SCHEDULED',
            'actual_in_time' => '08:00:00',
            'actual_out_time' => '09:25:00',
            'credit_minutes' => 85,
            'logged_by_user_id' => $this->ah->id,
        ]);

        // Day 1 EOD: auto-pulls 85m from Floor DPR clock, teacher finishes 30% of L1
        Sanctum::actingAs($this->teacherUser);
        $sched1 = $this->getJson("/api/v1/teacher/schedule?date={$day1}")->assertOk();
        $this->assertSame(85, $sched1->json('data.tasks.0.dsp_progress.dpr_actual_minutes'));
        $this->assertSame('FLOOR_DPR_CLOCK', $sched1->json('data.tasks.0.dsp_progress.dpr_time_source'));

        $this->postJson("/api/v1/teacher/dpr-tasks/{$t1->id}/eod", [
            'eod_status' => 'IN_PROCESS',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'PARTIAL',
            'progress_pct_delta' => 30,
        ])->assertOk();

        $this->assertSame(30, $lec1->fresh()->completion_pct);
        $this->assertSame(85, $lec1->fresh()->actual_minutes_spent);

        // Day 2: auto-targets L1 (still incomplete at 30%), shows prev_minutes_spent=85 and Day 1 history
        $sched2 = $this->getJson("/api/v1/teacher/schedule?date={$day2}")->assertOk();
        $this->assertSame($lec1->id, $sched2->json('data.tasks.0.dsp_progress.target_lecture_id'));
        $selLec2 = collect($sched2->json('data.tasks.0.dsp_progress.selectable_lectures'))->firstWhere('id', $lec1->id);
        $this->assertSame(30, $selLec2['prev_completion_pct']);
        $this->assertSame(85, $selLec2['prev_minutes_spent']);
        $this->assertCount(1, $selLec2['session_history']);

        // Day 2 takes 95m (extra time! total 85+95 = 180m > 160m planned) and adds +40% (total 70%)
        $this->postJson("/api/v1/teacher/dpr-tasks/{$t2->id}/eod", [
            'eod_status' => 'IN_PROCESS',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'PARTIAL',
            'actual_minutes' => 95,
            'progress_pct_delta' => 40,
        ])->assertOk();

        $this->assertSame(70, $lec1->fresh()->completion_pct);
        $this->assertSame(180, $lec1->fresh()->actual_minutes_spent);

        // Re-opening Day 2 MUST NOT double-count Day 2's 95m! prev_minutes_spent stays 85!
        $sched2Reload = $this->getJson("/api/v1/teacher/schedule?date={$day2}")->assertOk();
        $selLec2Reload = collect($sched2Reload->json('data.tasks.0.dsp_progress.selectable_lectures'))->firstWhere('id', $lec1->id);
        $this->assertSame(85, $selLec2Reload['prev_minutes_spent']);
        $this->assertSame(30, $selLec2Reload['prev_completion_pct']);
        $this->assertSame(20, $selLec2Reload['session_history'][1]['extra_minutes']);

        // Re-opening Day 1 MUST NOT pull Day 2 backward into Day 1's prev_completion_pct!
        $sched1Reload = $this->getJson("/api/v1/teacher/schedule?date={$day1}")->assertOk();
        $selLec1Reload = collect($sched1Reload->json('data.tasks.0.dsp_progress.selectable_lectures'))->firstWhere('id', $lec1->id);
        $this->assertSame(0, $selLec1Reload['prev_completion_pct']);
        $this->assertSame(0, $selLec1Reload['prev_minutes_spent']);

        // Day 3 finishes L1 (remaining +30% -> 100%)
        $this->postJson("/api/v1/teacher/dpr-tasks/{$t3->id}/eod", [
            'eod_status' => 'COMPLETED',
            'dsp_lecture_ids' => [$lec1->id],
            'session_outcome' => 'COMPLETED',
            'actual_minutes' => 40,
            'progress_pct_delta' => 30,
        ])->assertOk();

        $this->assertSame('COMPLETED', $lec1->fresh()->status);
        $this->assertSame(220, $lec1->fresh()->actual_minutes_spent);

        // Next slot automatically advances to L2!
        $t4 = $makeTask($day4);
        $sched4 = $this->getJson('/api/v1/teacher/schedule?date='.$t4->schedule_date->toDateString())->assertOk();
        $this->assertSame($lec2->id, $sched4->json('data.tasks.0.dsp_progress.target_lecture_id'));

        // Governance indexDsp & Teacher dsp-plans both return session_history cleanly
        Sanctum::actingAs($this->ah);
        $govRes = $this->getJson("/api/v1/governance/dsp?campus_id={$this->parc->id}")->assertOk();
        $govPlan = collect($govRes->json('data.plans'))->firstWhere('id', $planId);
        $this->assertCount(3, $govPlan['lectures'][0]['session_history']);
        $this->assertFalse($govPlan['all_lectures_completed']);

        // Completing L2 marks the whole plan completed & ready for next plan
        Sanctum::actingAs($this->teacherUser);
        $this->postJson("/api/v1/teacher/dpr-tasks/{$t4->id}/eod", [
            'eod_status' => 'COMPLETED',
            'dsp_lecture_ids' => [$lec2->id],
            'session_outcome' => 'COMPLETED',
            'actual_minutes' => 80,
            'progress_pct_delta' => 100,
        ])->assertOk();

        Sanctum::actingAs($this->ah);
        $govRes2 = $this->getJson("/api/v1/governance/dsp?campus_id={$this->parc->id}")->assertOk();
        $govPlan2 = collect($govRes2->json('data.plans'))->firstWhere('id', $planId);
        $this->assertTrue($govPlan2['all_lectures_completed']);
    }

    public function test_teacher_scoped_plan_filters_and_dpr_permission_access(): void
    {
        $dprOnlyUser = User::query()->create(['name' => 'DPR Operator', 'email' => 'dpr@pcp.edu', 'password' => 'Pcp@2026']);
        $dprOnlyUser->role = UserRole::SCHEDULER;
        $dprOnlyUser->campus_id = $this->parc->id;
        $dprOnlyUser->permissions = ['faculty_dpr'];
        $dprOnlyUser->save();

        // faculty_dpr user can create a DSP plan directly from DPR
        Sanctum::actingAs($dprOnlyUser);
        $p1 = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'owner_faculty_id' => $this->facPrimary->id,
            'batch_display' => 'NEET-T1',
            'subject' => 'Physics',
            'title' => 'Primary Plan',
            'start_date' => '2026-12-15',
            'lectures' => [
                ['lecture_no' => 1, 'week_no' => 1, 'lecture_name' => 'Kinematics', 'planned_sessions' => 1, 'planned_minutes' => 80],
            ],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->ah);
        $p2 = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $this->parc->id,
            'owner_faculty_id' => $this->facSub->id,
            'batch_display' => 'NEET-T2',
            'subject' => 'Chemistry',
            'title' => 'Other Teacher Plan',
            'start_date' => '2026-12-15',
            'lectures' => [
                ['lecture_no' => 1, 'week_no' => 1, 'lecture_name' => 'Atomic Structure', 'planned_sessions' => 1, 'planned_minutes' => 80],
            ],
        ])->assertCreated()->json('data.id');

        // owner_faculty_id filter returns strictly that teacher's plan
        $filtered = $this->getJson("/api/v1/governance/dsp?owner_faculty_id={$this->facPrimary->id}")
            ->assertOk()
            ->json('data.plans');
        $this->assertCount(1, $filtered);
        $this->assertSame($p1, $filtered[0]['id']);

        // only_owned=1 on /teacher/dsp-plans returns strictly the target teacher's own plans + faculty meta
        $teacherScoped = $this->getJson("/api/v1/teacher/dsp-plans?faculty_id={$this->facSub->id}&only_owned=1")
            ->assertOk();
        $this->assertSame($this->facSub->faculty_code, $teacherScoped->json('data.faculty.faculty_code'));
        $this->assertSame([$p2], collect($teacherScoped->json('data.plans'))->pluck('id')->all());

        // Teacher visiting /my-plan (no foreign faculty_id access) sees strictly their own plan when only_owned=1
        Sanctum::actingAs($this->teacherUser);
        $own = $this->getJson('/api/v1/teacher/dsp-plans?only_owned=1')->assertOk();
        $this->assertSame([$p1], collect($own->json('data.plans'))->pluck('id')->all());
    }
}
