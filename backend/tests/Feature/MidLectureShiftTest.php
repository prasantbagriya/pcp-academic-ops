<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\FacultyDprTaskSegment;
use App\Models\MonitoringLog;
use App\Models\Room;
use App\Models\SlotShiftEvent;
use App\Models\User;
use App\Services\DutyHoursCalculatorService;
use App\Services\EffectiveSegmentResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MidLectureShiftTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $b1;

    private Building $b2;

    private Room $r101;

    private Room $r102;

    private Room $r201;

    private User $admin;

    private User $wingAdminParc;

    private Faculty $facA;

    private Faculty $facB;

    private Faculty $facC;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 35, 0, 'Asia/Kolkata'));

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas', 'short_name' => 'PARC', 'sort_order' => 1]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali', 'short_name' => 'PIRC', 'sort_order' => 2]);
        $this->b1 = Building::query()->create(['campus_id' => $this->parc->id, 'code' => 'B1', 'name' => 'Block 1', 'sort_order' => 1]);
        $this->b2 = Building::query()->create(['campus_id' => $this->pirc->id, 'code' => 'B2', 'name' => 'Block 2', 'sort_order' => 1]);
        $this->r101 = Room::query()->create(['campus_id' => $this->parc->id, 'building_id' => $this->b1->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);
        $this->r102 = Room::query()->create(['campus_id' => $this->parc->id, 'building_id' => $this->b1->id, 'room_no' => '102', 'room_type' => 'CLASSROOM']);
        $this->r201 = Room::query()->create(['campus_id' => $this->pirc->id, 'building_id' => $this->b2->id, 'room_no' => '201', 'room_type' => 'CLASSROOM']);

        $this->admin = User::query()->create(['name' => 'Super Admin', 'email' => 'sa.shift@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->is_active = true;
        $this->admin->save();

        $this->wingAdminParc = User::query()->create(['name' => 'PARC Academic Head', 'email' => 'pa.shift@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $this->wingAdminParc->role = UserRole::ACADEMIC_HEAD;
        $this->wingAdminParc->campus_id = $this->parc->id;
        $this->wingAdminParc->permissions = ['ocs_scheduler', 'faculty_dpr'];
        $this->wingAdminParc->is_active = true;
        $this->wingAdminParc->save();

        $this->facA = Faculty::query()->create(['faculty_code' => 'FA', 'name' => 'Teacher A', 'subject' => 'Physics', 'home_campus_id' => $this->parc->id, 'visibility_mode' => 'GLOBAL', 'min_daily_duty_minutes' => 480]);
        $this->facB = Faculty::query()->create(['faculty_code' => 'FB', 'name' => 'Teacher B', 'subject' => 'Physics', 'home_campus_id' => $this->parc->id, 'visibility_mode' => 'GLOBAL', 'min_daily_duty_minutes' => 480]);
        $this->facC = Faculty::query()->create(['faculty_code' => 'FC', 'name' => 'Teacher C', 'subject' => 'Maths', 'home_campus_id' => $this->parc->id, 'visibility_mode' => 'GLOBAL', 'min_daily_duty_minutes' => 480]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeTask(Faculty $fac, Campus $campus, Building $bld, Room $room, string $start, string $end, string $batch, string $subject = 'Physics'): FacultyDprTask
    {
        $sMin = EffectiveSegmentResolver::toMinutes($start);
        $eMin = EffectiveSegmentResolver::toMinutes($end);

        return FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-01',
            'faculty_id' => $fac->id,
            'campus_id' => $campus->id,
            'credit_campus_id' => $campus->id,
            'building_id' => $bld->id,
            'room_id' => $room->id,
            'batch_display' => $batch,
            'subject' => $subject,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => $start.':00',
            'end_time' => $end.':00',
            'duration_minutes' => $eMin - $sMin,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
    }

    public function test_mid_lecture_shift_with_free_teacher_clips_actual_floor_clock_and_reverses(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');
        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '09:05:00',
            'actual_out_time' => '10:18:00',
            'credit_minutes' => 73,
        ]);

        Sanctum::actingAs($this->admin);

        // Preview exact split at 09:35
        $preview = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
        ])->assertOk()
            ->assertJsonPath('data.ready_to_execute', true)
            ->assertJsonCount(0, 'data.unresolved_overlaps');

        $impacts = collect($preview->json('data.teacher_impacts'))->keyBy('faculty_id');
        $this->assertSame(35, $impacts->get($this->facA->id)['after_scheduled_minutes']);
        $this->assertSame(45, $impacts->get($this->facB->id)['after_scheduled_minutes']);

        // Execute shift
        $exec = $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'EMERGENCY_LEAVE',
            'reason_note' => 'Urgent call',
            'outgoing_disposition' => 'EMERGENCY_EXIT',
            'create_leave_entry' => true,
        ])->assertCreated();

        $eventId = (int) $exec->json('data.event.id');
        $this->assertNotNull($exec->json('data.created_leave_id'));
        $this->assertSame(2, FacultyDprTaskSegment::query()->where('dpr_task_id', $t1->id)->where('is_active', true)->count());

        // Actual floor clock 09:05-10:18 clips A=30m, B=43m (sum=73m!)
        $freshT1 = $t1->fresh(['monitoringLog', 'activeSegments.assignedFaculty']);
        $this->assertSame(30, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshT1, $this->facA->id));
        $this->assertSame(43, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshT1, $this->facB->id));

        // DutyHoursCalculatorService includes BOTH A (35m) and B (45m)!
        $analytics = app(DutyHoursCalculatorService::class)->buildDailyAnalytics('2027-01-01');
        $audits = collect($analytics['faculty_audits'])->keyBy('faculty_id');
        $this->assertSame(35, $audits->get($this->facA->id)['pure_class_minutes']);
        $this->assertSame(45, $audits->get($this->facB->id)['pure_class_minutes']);

        // BOTH Teacher A and Teacher B see their own shifted minutes & can submit DPR without overwriting each other!
        $userA = User::query()->create(['name' => 'Teacher A', 'email' => 'ta.dpr@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $userA->role = UserRole::TEACHER;
        $userA->campus_id = $this->parc->id;
        $userA->permissions = ['teacher_portal', 'reports_self'];
        $userA->is_active = true;
        $userA->save();
        $this->facA->update(['user_id' => $userA->id]);

        $userB = User::query()->create(['name' => 'Teacher B', 'email' => 'tb.dpr@pcp.edu', 'password' => Hash::make('StrongPass@1234')]);
        $userB->role = UserRole::TEACHER;
        $userB->campus_id = $this->parc->id;
        $userB->permissions = ['teacher_portal', 'reports_self'];
        $userB->is_active = true;
        $userB->save();
        $this->facB->update(['user_id' => $userB->id]);

        Sanctum::actingAs($userA);
        $schedA = $this->getJson('/api/v1/teacher/schedule?date=2027-01-01')->assertOk();
        $this->assertSame(30, $schedA->json('data.tasks.0.monitoring_log.credit_minutes'));
        $this->assertSame(35, $schedA->json('data.summary.pure_class_minutes'));
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2027-01-01',
            'remarks_by_faculty' => 'Taught first half',
            'entries' => [
                ['dpr_task_id' => $t1->id, 'eod_status' => 'IN_PROCESS', 'topic_name' => 'Electrostatics Part 1'],
            ],
        ])->assertOk();

        Sanctum::actingAs($userB);
        $schedB = $this->getJson('/api/v1/teacher/schedule?date=2027-01-01')->assertOk();
        $this->assertSame(43, $schedB->json('data.tasks.0.monitoring_log.credit_minutes'));
        $this->assertSame(45, $schedB->json('data.summary.pure_class_minutes'));
        $this->postJson('/api/v1/teacher/eod-report', [
            'schedule_date' => '2027-01-01',
            'remarks_by_faculty' => 'Took over at 09:35',
            'entries' => [
                ['dpr_task_id' => $t1->id, 'eod_status' => 'COMPLETED', 'topic_name' => 'Electrostatics Part 2'],
            ],
        ])->assertOk();

        // Both separate segment EOD records exist without overwriting each other!
        $this->assertSame(2, \App\Models\SegmentEodSubmission::query()->where('dpr_task_id', $t1->id)->count());
        $this->assertDatabaseHas('segment_eod_submissions', ['dpr_task_id' => $t1->id, 'faculty_id' => $this->facA->id, 'topic_taught' => 'Electrostatics Part 1']);
        $this->assertDatabaseHas('segment_eod_submissions', ['dpr_task_id' => $t1->id, 'faculty_id' => $this->facB->id, 'topic_taught' => 'Electrostatics Part 2']);
        $this->assertDatabaseHas('eod_teaching_logs', ['dpr_task_id' => $t1->id, 'faculty_id' => $this->facA->id, 'topic_name' => 'Electrostatics Part 1']);

        // Reloading /teacher/schedule and /teacher/history shows each teacher their own saved segment EOD & exact minutes!
        $reloadB = $this->getJson('/api/v1/teacher/schedule?date=2027-01-01')->assertOk();
        $this->assertSame('Electrostatics Part 2', $reloadB->json('data.tasks.0.eod_teaching_log.topic_name'));
        $this->assertSame('COMPLETED', $reloadB->json('data.tasks.0.eod_teaching_log.eod_status'));
        $this->assertSame(45, $reloadB->json('data.summary.raw_scheduled_minutes'));
        $this->assertSame(1, $reloadB->json('data.summary.task_count'));
        $histB = $this->getJson('/api/v1/teacher/history')->assertOk();
        $dayB = collect($histB->json('data.daily_history'))->firstWhere('date', '2027-01-01');
        $this->assertNotNull($dayB);
        $this->assertSame(1, $dayB['eod_done_count']);
        $this->assertEquals(round(45 / 60, 2), $dayB['scheduled_hours']);
        $this->assertEquals(round(43 / 60, 2), $dayB['credited_hours']);

        Sanctum::actingAs($userA);
        $reloadA = $this->getJson('/api/v1/teacher/schedule?date=2027-01-01')->assertOk();
        $this->assertSame('Electrostatics Part 1', $reloadA->json('data.tasks.0.eod_teaching_log.topic_name'));
        $this->assertSame('IN_PROCESS', $reloadA->json('data.tasks.0.eod_teaching_log.eod_status'));
        $histA = $this->getJson('/api/v1/teacher/history')->assertOk();
        $dayA = collect($histA->json('data.daily_history'))->firstWhere('date', '2027-01-01');
        $this->assertNotNull($dayA);
        $this->assertSame(1, $dayA['eod_done_count']);
        $this->assertEquals(round(35 / 60, 2), $dayA['scheduled_hours']);
        $this->assertEquals(round(30 / 60, 2), $dayA['credited_hours']);

        Sanctum::actingAs($this->admin);
        // Reversal restores unshifted ownership while retaining immutable history
        $this->postJson("/api/v1/shifts/{$eventId}/reverse", ['reason' => 'Logged on wrong room'])
            ->assertOk()
            ->assertJsonPath('data.event.status', 'REVERSED');
        $this->assertFalse((bool) $t1->fresh()->has_mid_lecture_shift);
        $this->assertSame(2, SlotShiftEvent::query()->count());
        $this->assertSame(2, FacultyDprTaskSegment::query()->where('dpr_task_id', $t1->id)->where('is_active', false)->count());
    }

    public function test_overlapping_duty_requires_explicit_resolution_and_two_way_swap_clears_clashes(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');
        $t2 = $this->makeTask($this->facB, $this->parc, $this->b1, $this->r102, '09:30', '10:50', 'JEE-B2');

        Sanctum::actingAs($this->admin);

        // Execute WITHOUT resolving B's overlap MUST fail (422)
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'SWAP_REQUEST',
        ])->assertStatus(422);

        // 2-Way Swap with FULL_REMAINDER (default): A takes T2 09:35-10:50 (75m); B takes T1 09:35-10:20 (45m)
        $swapRes = $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'SWAP_REQUEST',
            'displacements' => [
                [
                    'dpr_task_id' => $t2->id,
                    'handoff_mode' => 'FULL_REMAINDER',
                    'resolution' => 'SWAP_WITH_OUTGOING',
                    'note' => 'Full remainder swap',
                ],
            ],
        ])->assertCreated();

        $impacts = collect($swapRes->json('data.preview.teacher_impacts'))->keyBy('faculty_id');
        // A: 35m (T1) + 75m (T2) = 110m
        $this->assertSame(110, $impacts->get($this->facA->id)['after_scheduled_minutes']);
        // B: 5m (T2 09:30-09:35) + 45m (T1 09:35-10:20) = 50m
        $this->assertSame(50, $impacts->get($this->facB->id)['after_scheduled_minutes']);
        // Zero faculty clashes on both tasks after atomic swap!
        $this->assertFalse((bool) $t1->fresh()->has_fac_clash);
        $this->assertFalse((bool) $t2->fresh()->has_fac_clash);
    }

    public function test_overlap_only_return_back_and_multi_shift_preserve_exact_partition(): void
    {
        $t1 = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'NEET-A1');
        $t2 = $this->makeTask($this->facB, $this->parc, $this->b1, $this->r102, '09:30', '10:50', 'JEE-B2');

        Sanctum::actingAs($this->admin);

        // OVERLAP_ONLY: Teacher C covers 09:35-10:20 (45m), B returns to T2 10:20-10:50 (30m)
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $t2->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ASSIGN_TEACHER',
                    'replacement_faculty_id' => $this->facC->id,
                ],
            ],
        ])->assertCreated();

        $t2Segs = FacultyDprTaskSegment::query()
            ->where('dpr_task_id', $t2->id)
            ->where('is_active', true)
            ->orderBy('segment_order')
            ->get();
        $this->assertCount(3, $t2Segs);
        $this->assertSame(80, (int) $t2Segs->sum('duration_minutes'));
        $this->assertSame($this->facB->id, (int) $t2Segs[0]->assigned_faculty_id);
        $this->assertSame($this->facC->id, (int) $t2Segs[1]->assigned_faculty_id);
        $this->assertSame($this->facB->id, (int) $t2Segs[2]->assigned_faculty_id);

        // Second shift on T1 at 10:00 (B -> C fails because C is busy 09:35-10:20 unless resolved)
        $second = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '10:00',
            'incoming_faculty_id' => $this->facC->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
        ])->assertOk();
        $this->assertFalse($second->json('data.ready_to_execute'));
        $this->assertCount(1, $second->json('data.unresolved_overlaps'));
    }

    public function test_wing_admin_cannot_shift_other_wing_and_cross_wing_overlap_is_redacted(): void
    {
        $tParc = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '09:00', '10:20', 'PARC-A1');
        $tPirc = $this->makeTask($this->facB, $this->pirc, $this->b2, $this->r201, '09:00', '10:20', 'PIRC-SECRET-BATCH');

        Sanctum::actingAs($this->wingAdminParc);

        // Blocked from shifting PIRC slot directly
        $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPirc->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facA->id,
        ])->assertStatus(403);

        // When previewing PARC shift into shared Teacher B who is busy in PIRC, PIRC details MUST be masked!
        $prev = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tParc->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
        ])->assertOk();

        $this->assertSame('OTHER_WING', $prev->json('data.unresolved_overlaps.0.campus_code'));
        $this->assertSame('Class in another wing', $prev->json('data.unresolved_overlaps.0.batch_display'));
        $this->assertNull($prev->json('data.unresolved_overlaps.0.room_no'));

        // Scheduler, Building Incharge, Floor Incharge & Teacher MUST all be 403 blocked from shifting!
        foreach ([
            [UserRole::SCHEDULER, ['ocs_scheduler', 'faculty_dpr']],
            [UserRole::BUILDING_INCHARGE, ['building_incharge', 'floor_manager']],
            [UserRole::FLOOR_INCHARGE, ['floor_manager']],
            [UserRole::TEACHER, ['teacher_portal']],
        ] as [$roleEnum, $perms]) {
            $blocked = User::query()->create([
                'name' => "Blocked {$roleEnum->value}",
                'email' => strtolower($roleEnum->value).'.shift@pcp.edu',
                'password' => Hash::make('StrongPass@1234'),
            ]);
            $blocked->role = $roleEnum;
            $blocked->campus_id = $this->parc->id;
            $blocked->permissions = $perms;
            $blocked->is_active = true;
            $blocked->save();

            Sanctum::actingAs($blocked);
            $this->postJson('/api/v1/shifts/preview', [
                'primary_dpr_task_id' => $tParc->id,
                'effective_time' => '09:35',
                'incoming_faculty_id' => $this->facB->id,
            ])->assertStatus(403);
            $this->postJson('/api/v1/shifts/execute', [
                'primary_dpr_task_id' => $tParc->id,
                'effective_time' => '09:35',
                'incoming_faculty_id' => $this->facB->id,
            ])->assertStatus(403);
        }
    }

    public function test_reports_slots_and_floor_rules_stay_intact_after_shift(): void
    {
        $slot = \App\Models\OcsSlot::query()->create([
            'schedule_date' => '2027-01-01',
            'weekday' => 5,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r101->id,
            'batch_display' => 'NEET-R1',
            'faculty_id' => $this->facA->id,
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '09:00:00',
            'end_time' => '10:20:00',
            'duration_minutes' => 80,
            'day_rule' => 'DAILY',
            'source' => 'OCS_GRID',
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        $t1 = app(\App\Services\OcsToDprSyncService::class)->syncSlot($slot);
        $this->assertNotNull($t1);

        // Preserve teacher_arrived_on_time wait-time credit protection rule:
        // Teacher A arrived on time, room opened late at 09:10, exited 10:20 -> total 80m.
        MonitoringLog::query()->create([
            'dpr_task_id' => $t1->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '09:10:00',
            'actual_out_time' => '10:20:00',
            'teacher_arrived_on_time' => true,
            'teacher_arrived_at' => '09:00:00',
            'credit_minutes' => 80,
        ]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $t1->id,
            'effective_time' => '09:35',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'outgoing_disposition' => 'RELEASED_FREE',
        ])->assertCreated();

        $freshTask = $t1->fresh(['monitoringLog', 'activeSegments.assignedFaculty']);
        $this->assertTrue($freshTask->hasHistoricalRecords());
        // Wait-time protected credit: A gets 09:00-09:35 = 35m (NOT 25m!), B gets 09:35-10:20 = 45m.
        $this->assertSame(35, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshTask, $this->facA->id));
        $this->assertSame(45, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshTask, $this->facB->id));

        // OcsToDprSyncService must NOT delete or overwrite shifted task owner/times.
        $slot->update(['faculty_id' => null]);
        $this->assertNotNull(app(\App\Services\OcsToDprSyncService::class)->syncSlotWithoutRecompute($slot->fresh()));
        $slot->update(['faculty_id' => $this->facC->id, 'start_time' => '11:00:00', 'end_time' => '12:00:00', 'duration_minutes' => 60]);
        $synced = app(\App\Services\OcsToDprSyncService::class)->syncSlotWithoutRecompute($slot->fresh());
        $this->assertSame($this->facA->id, (int) $synced->faculty_id);
        $this->assertSame('09:00:00', substr((string) $synced->start_time, 0, 8));
        $this->assertSame('10:20:00', substr((string) $synced->end_time, 0, 8));

        // Floor Monitoring keeps physical clock credit_minutes=80 AND exposes segment_credits (A=35, B=45).
        $floorCredits = EffectiveSegmentResolver::segmentCreditsForTask($freshTask);
        $byCode = collect($floorCredits)->keyBy('faculty_code');
        $this->assertSame(35, $byCode->get('FA')['credit_minutes']);
        $this->assertSame(45, $byCode->get('FB')['credit_minutes']);

        // Admin /faculty DPR includes shifted-in Teacher B cleanly.
        $dprB = $this->getJson("/api/v1/faculty/{$this->facB->id}/dpr?date=2027-01-01")->assertOk();
        $this->assertNotEmpty($dprB->json('data.covered_tasks'));

        // ReportBuilderService ALL summary attributes exact split minutes to BOTH A and B.
        $report = app(\App\Services\ReportBuilderService::class)->buildOverview($this->admin, [
            'scope' => 'ALL',
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-01',
            'include_drafts' => true,
        ]);
        $summaryByCode = collect($report['tables']['all_faculty_summary'])->keyBy('faculty_code');
        $this->assertEquals(round(35 / 60, 2), $summaryByCode->get('FA')['scheduled_hours']);
        $this->assertEquals(round(35 / 60, 2), $summaryByCode->get('FA')['credited_hours']);
        $this->assertEquals(round(45 / 60, 2), $summaryByCode->get('FB')['scheduled_hours']);
        $this->assertEquals(round(45 / 60, 2), $summaryByCode->get('FB')['credited_hours']);

        // TeacherReportPdfService includes shifted-in Teacher B with exact 45m scheduled & credited.
        $pdfDataB = app(\App\Services\TeacherReportPdfService::class)->buildReportData($this->facB, '2027-01-01');
        $this->assertEquals(round(45 / 60, 2), $pdfDataB['period_summary']['scheduled_hours']);
        $this->assertEquals(round(45 / 60, 2), $pdfDataB['period_summary']['credited_hours']);

        // Non-credited statuses (SELF_STUDY / CANCELLED) MUST yield 0m even when timestamps exist.
        $freshTask->monitoringLog->update(['status' => MonitoringStatus::CANCELLED->value]);
        $freshTask->load('monitoringLog');
        $this->assertSame(0, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshTask, $this->facA->id));
        $this->assertSame(0, EffectiveSegmentResolver::creditMinutesForFacultyTask($freshTask, $this->facB->id));
    }

    public function test_adjust_forward_creates_makeup_slot_shows_coteachers_and_reverses_safely(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 13, 35, 0, 'Asia/Kolkata'));
        // Primary class 13:30-15:00 shifted from A to B at 13:30.
        $tPrimary = $this->makeTask($this->facA, $this->parc, $this->b1, $this->r101, '13:30', '15:00', 'NEET-P1');
        // B already has shared Doubt Clearing 14:40-16:40 in R102 (20m overlap: 14:40-15:00).
        $tDcB = FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-01',
            'faculty_id' => $this->facB->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r102->id,
            'batch_display' => 'Offline Doubt Clearing',
            'subject' => 'Physics',
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '14:40:00',
            'end_time' => '16:40:00',
            'duration_minutes' => 120,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        // Co-teacher C is already covering the same R102 Doubt Clearing room.
        FacultyDprTask::query()->create([
            'schedule_date' => '2027-01-01',
            'faculty_id' => $this->facC->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b1->id,
            'room_id' => $this->r102->id,
            'batch_display' => 'Offline Doubt Clearing',
            'subject' => 'Maths',
            'task_type' => TaskType::DOUBT_CLEARING->value,
            'start_time' => '14:10:00',
            'end_time' => '17:00:00',
            'duration_minutes' => 170,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        Sanctum::actingAs($this->admin);
        $preview = $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $tDcB->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ADJUST_FORWARD',
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.ready_to_execute', true)
            ->assertJsonPath('data.unresolved_overlaps.0.co_teachers.0.faculty_code', 'FC')
            ->assertJsonPath('data.planned_extensions.0.start_time', '16:40')
            ->assertJsonPath('data.planned_extensions.0.end_time', '17:00')
            ->assertJsonPath('data.planned_extensions.0.duration_minutes', 20);

        // B gets 90m (primary) + 100m (DC remainder) + 20m (16:40-17:00 make-up) = 210m total!
        $impacts = collect($preview->json('data.teacher_impacts'))->keyBy('faculty_id');
        $this->assertSame(210, $impacts->get($this->facB->id)['after_scheduled_minutes']);

        $exec = $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
            'reason_code' => 'ADMIN_REASSIGNMENT',
            'displacements' => [
                [
                    'dpr_task_id' => $tDcB->id,
                    'handoff_mode' => 'OVERLAP_ONLY',
                    'resolution' => 'ADJUST_FORWARD',
                ],
            ],
        ])->assertCreated();

        $eventId = (int) $exec->json('data.event.id');
        $extTask = FacultyDprTask::query()->where('source', 'SHIFT_EXTENSION')->first();
        $this->assertNotNull($extTask);
        $this->assertSame('16:40:00', substr((string) $extTask->start_time, 0, 8));
        $this->assertSame('17:00:00', substr((string) $extTask->end_time, 0, 8));
        $this->assertSame($this->facB->id, (int) $extTask->faculty_id);
        $this->assertSame(20, (int) $extTask->duration_minutes);
        $this->assertFalse((bool) $tPrimary->fresh()->has_fac_clash);
        $this->assertFalse((bool) $tDcB->fresh()->has_fac_clash);
        $this->assertFalse((bool) $extTask->fresh()->has_fac_clash);

        // Shifted & forward make-up tasks must NEVER raise false late flags or auto-late penalties
        // when Floor Manager logs the shifted teacher's actual entry time (e.g. 15:00 on 14:40-16:40).
        $govSvc = app(\App\Services\PunctualityGovernanceService::class);
        $shiftedLog = MonitoringLog::query()->create([
            'dpr_task_id' => $tDcB->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '15:00:00',
            'actual_out_time' => '16:40:00',
            'credit_minutes' => 100,
        ]);
        $extLog = MonitoringLog::query()->create([
            'dpr_task_id' => $extTask->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '16:48:00',
            'actual_out_time' => '17:00:00',
            'credit_minutes' => 12,
        ]);
        $this->assertSame(0, $govSvc->computeGenuineLateMinutes($tDcB->fresh(), $shiftedLog));
        $this->assertSame(0, $govSvc->computeGenuineLateMinutes($extTask->fresh(), $extLog));

        // Reversal cancels (archives) the extension task without deleting it!
        $this->postJson("/api/v1/shifts/{$eventId}/reverse", ['reason' => 'Reverted arrangement'])
            ->assertOk();
        $this->assertSame(ScheduleStatus::CANCELLED, $extTask->fresh()->status);

        // Before the class starts (13:29 IST), shifting MUST be blocked (use Edit / Pre-Class Substitute).
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 13, 29, 0, 'Asia/Kolkata'));
        $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '13:30',
            'incoming_faculty_id' => $this->facB->id,
        ])->assertStatus(422);

        // Once the class has ended (15:00 IST), shifting MUST be blocked even for Super Admin.
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 15, 0, 0, 'Asia/Kolkata'));
        $this->postJson('/api/v1/shifts/preview', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '14:00',
            'incoming_faculty_id' => $this->facB->id,
        ])->assertStatus(422);
        $this->postJson('/api/v1/shifts/execute', [
            'primary_dpr_task_id' => $tPrimary->id,
            'effective_time' => '14:00',
            'incoming_faculty_id' => $this->facB->id,
        ])->assertStatus(422);
    }
}
