<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\AcademicCalendarDay;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\QuestionPaperTask;
use App\Models\Room;
use App\Models\TeacherNotice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MultiWingSchedulerAccessTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Campus $pb;

    private Campus $jpr;

    private User $superAdmin;

    /** @var array<int, array{division: OcsDivision, building: Building, room: Room, batch: Batch, faculty: Faculty, user: User, slot: OcsSlot, task: FacultyDprTask, paper: QuestionPaperTask, notice: TeacherNotice, calendar: AcademicCalendarDay}> */
    private array $wingData = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1, 'is_active' => true]);
        $this->pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2, 'is_active' => true]);
        $this->pb = Campus::query()->create(['code' => 'PB', 'name' => 'Panch Batti', 'short_name' => 'PB', 'sort_order' => 3, 'is_active' => true]);
        $this->jpr = Campus::query()->create(['code' => 'JPR', 'name' => 'Jaipur Road', 'short_name' => 'JPR', 'sort_order' => 4, 'is_active' => true]);

        $this->superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'sa.multiwing@pcp.local',
            'password' => 'Secret@123',
        ]);
        $this->superAdmin->forceFill([
            'role' => UserRole::ADMIN_HEAD,
            'is_super_admin' => true,
            'is_active' => true,
        ])->save();

        $today = Carbon::now('Asia/Kolkata')->toDateString();

        foreach ([$this->parc, $this->pirc, $this->pb, $this->jpr] as $idx => $campus) {
            $code = $campus->code;
            $div = OcsDivision::query()->create([
                'campus_id' => $campus->id,
                'code' => "DIV_{$code}",
                'name' => "NEET {$code}",
                'stream' => 'NEET',
                'sort_order' => $idx + 1,
                'is_active' => true,
            ]);
            $bld = Building::query()->create([
                'campus_id' => $campus->id,
                'code' => "BLD_{$code}",
                'name' => "Block {$code}",
                'stream' => 'ALL',
                'sort_order' => $idx + 1,
                'is_active' => true,
            ]);
            $room = Room::query()->create([
                'campus_id' => $campus->id,
                'building_id' => $bld->id,
                'room_no' => "10{$idx}",
                'room_type' => 'CLASSROOM',
                'is_active' => true,
            ]);
            $batch = Batch::query()->create([
                'campus_id' => $campus->id,
                'ocs_division_id' => $div->id,
                'code' => "B_{$code}",
                'name' => "Batch {$code}",
                'short_class_label' => 'XI',
                'is_active' => true,
            ]);
            $tUser = User::query()->create([
                'name' => "Teacher {$code}",
                'email' => strtolower("t.{$code}.mw@pcp.local"),
                'password' => 'Secret@123',
            ]);
            $tUser->forceFill([
                'role' => UserRole::TEACHER,
                'campus_id' => $campus->id,
                'visibility_mode' => 'WING_SCOPED',
                'visible_campus_ids' => [$campus->id],
                'is_active' => true,
            ])->save();

            $fac = Faculty::query()->create([
                'user_id' => $tUser->id,
                'faculty_code' => "F{$code}",
                'name' => "Faculty {$code}",
                'subject' => 'Physics',
                'home_campus_id' => $campus->id,
                'visibility_mode' => 'WING_SCOPED',
            ]);

            $slot = OcsSlot::query()->create([
                'ocs_division_id' => $div->id,
                'campus_id' => $campus->id,
                'building_id' => $bld->id,
                'room_id' => $room->id,
                'batch_id' => $batch->id,
                'batch_display' => $batch->name,
                'faculty_id' => $fac->id,
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'schedule_date' => $today,
                'weekday' => Carbon::now('Asia/Kolkata')->dayOfWeekIso,
                'start_time' => '08:00:00',
                'end_time' => '09:20:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
                'slot_order' => 1,
            ]);

            $task = FacultyDprTask::query()->create([
                'faculty_id' => $fac->id,
                'campus_id' => $campus->id,
                'credit_campus_id' => $campus->id,
                'building_id' => $bld->id,
                'room_id' => $room->id,
                'batch_id' => $batch->id,
                'batch_display' => $batch->name,
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'schedule_date' => $today,
                'start_time' => '08:00:00',
                'end_time' => '09:20:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
                'source' => 'OCS_SYNC',
            ]);

            $paper = QuestionPaperTask::query()->create([
                'campus_id' => $campus->id,
                'faculty_id' => $fac->id,
                'assigned_by_user_id' => $this->superAdmin->id,
                'title' => "Paper {$code}",
                'exam_type' => 'Minor Test',
                'subject' => 'Physics',
                'due_at' => Carbon::now('Asia/Kolkata')->addDays(2),
                'status' => 'SUBMITTED_ON_TIME',
            ]);

            $notice = TeacherNotice::query()->create([
                'faculty_id' => $fac->id,
                'campus_id' => $campus->id,
                'issued_by_user_id' => $this->superAdmin->id,
                'notice_date' => $today,
                'week_start_date' => Carbon::now('Asia/Kolkata')->startOfWeek()->toDateString(),
                'category' => 'NOTICE',
                'severity' => 'WARNING',
                'reference_no' => "No./AHO/{$code}/001",
                'title' => "Notice {$code}",
                'message' => "Message {$code}",
            ]);

            $cal = AcademicCalendarDay::query()->create([
                'calendar_date' => Carbon::now('Asia/Kolkata')->addDays(5 + $idx)->toDateString(),
                'campus_id' => $campus->id,
                'day_type' => 'EVENT',
                'title' => "Event {$code}",
                'created_by_user_id' => $this->superAdmin->id,
            ]);

            $this->wingData[$campus->id] = [
                'division' => $div,
                'building' => $bld,
                'room' => $room,
                'batch' => $batch,
                'faculty' => $fac,
                'user' => $tUser,
                'slot' => $slot,
                'task' => $task,
                'paper' => $paper,
                'notice' => $notice,
                'calendar' => $cal,
            ];
        }
    }

    public function test_scheduler_created_with_all_campus_and_three_wings_gets_exact_three_wings(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $threeWingIds = [$this->parc->id, $this->pirc->id, $this->jpr->id];
        $createRes = $this->postJson('/api/v1/admin/users', [
            'name' => 'Multi Wing Scheduler',
            'email' => 'mw.sched@pcp.local',
            'phone' => '7300057624',
            'password' => 'Secret@123456',
            'role' => 'SCHEDULER',
            'campus_id' => null,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => $threeWingIds,
            'is_active' => true,
            'use_role_defaults' => true,
        ]);

        $createRes->assertStatus(201);
        $schedulerId = (int) $createRes->json('data.user.id');
        /** @var User $scheduler */
        $scheduler = User::query()->findOrFail($schedulerId);
        $scheduler->forceFill(['permissions' => array_values(array_unique(array_merge($scheduler->resolvedPermissions(), [
            'ocs_scheduler',
            'faculty_dpr',
            'reports_all_faculty',
            'notices_dispatch',
            'qa_paper_manager',
            'audit_alerts',
        ])))])->save();

        $this->assertSame($threeWingIds, $scheduler->wingRestrictedCampusIds());
        $this->assertTrue($scheduler->hasWingAccess($this->parc->id));
        $this->assertTrue($scheduler->hasWingAccess($this->pirc->id));
        $this->assertTrue($scheduler->hasWingAccess($this->jpr->id));
        $this->assertFalse($scheduler->hasWingAccess($this->pb->id));

        // Authenticate as the 3-wing scheduler
        Sanctum::actingAs($scheduler->fresh());
        $today = Carbon::now('Asia/Kolkata')->toDateString();

        // 1. /auth/me exposes multi-wing scope & clears single-wing lock
        $meRes = $this->getJson('/api/v1/auth/me')->assertOk();
        $this->assertNull($meRes->json('data.user.wing_restricted_campus_id'));
        $this->assertSame($threeWingIds, $meRes->json('data.user.wing_restricted_campus_ids'));
        $this->assertSame($threeWingIds, $meRes->json('data.user.visible_campus_ids'));
        $this->assertSame('WING_SCOPED', $meRes->json('data.user.visibility_mode'));

        // 2. /meta/bootstrap returns exactly 3 assigned wings, excluding PB
        $metaRes = $this->getJson('/api/v1/meta/bootstrap')->assertOk();
        $metaCampusIds = collect($metaRes->json('data.campuses'))->pluck('id')->all();
        sort($metaCampusIds);
        $expectedSorted = $threeWingIds;
        sort($expectedSorted);
        $this->assertSame($expectedSorted, $metaCampusIds);
        $this->assertNotContains($this->pb->id, $metaCampusIds);

        // 3. /ocs/matrix allows all 3 wings + combined, strictly blocks PB (403)
        foreach ($threeWingIds as $cid) {
            $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id=ALL&campus_id={$cid}")
                ->assertOk()
                ->assertJsonPath('data.slots.0.campus_id', $cid);
        }
        $allMatrix = $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id=ALL")->assertOk();
        $matrixCampusIds = collect($allMatrix->json('data.slots'))->pluck('campus_id')->unique()->sort()->values()->all();
        $this->assertSame($expectedSorted, $matrixCampusIds);
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id=ALL&campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 4. /ocs/live-classes allows all 3 wings + combined, blocks PB
        $liveAll = $this->getJson("/api/v1/ocs/live-classes?date={$today}")->assertOk();
        $liveWingIds = collect($liveAll->json('data.wings'))->pluck('campus_id')->sort()->values()->all();
        $this->assertSame($expectedSorted, $liveWingIds);
        $this->assertNull($liveAll->json('data.wing_restricted_campus_id'));
        $this->assertSame($threeWingIds, $liveAll->json('data.wing_restricted_campus_ids'));
        $this->getJson("/api/v1/ocs/live-classes?date={$today}&campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 5. /faculty/{id}/dpr allows faculty in all 3 wings, blocks PB faculty
        foreach ($threeWingIds as $cid) {
            $fac = $this->wingData[$cid]['faculty'];
            $this->getJson("/api/v1/faculty/{$fac->id}/dpr?date={$today}")->assertOk();
        }
        $this->getJson("/api/v1/faculty/{$this->wingData[$this->pb->id]['faculty']->id}/dpr?date={$today}")
            ->assertStatus(403);

        // 6. /reports/overview returns 3 wings only & blocks PB
        $repAll = $this->getJson("/api/v1/reports/overview?date_from={$today}&date_to={$today}")->assertOk();
        $repCampusIds = collect($repAll->json('data.campuses'))->pluck('id')->sort()->values()->all();
        $this->assertSame($expectedSorted, $repCampusIds);
        $this->getJson("/api/v1/reports/overview?date_from={$today}&date_to={$today}&campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 7. /question-papers returns 3 wings only & blocks PB
        $qpAll = $this->getJson('/api/v1/question-papers')->assertOk();
        $qpCampusIds = collect($qpAll->json('data.tasks'))->pluck('campus_id')->sort()->values()->all();
        $this->assertSame($expectedSorted, $qpCampusIds);
        $this->getJson("/api/v1/question-papers?campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 8. /admin/notices returns 3 wings only
        $noticesAll = $this->getJson('/api/v1/admin/notices')->assertOk();
        $noticeCampusIds = collect($noticesAll->json('data'))->pluck('campus_id')->sort()->values()->all();
        $this->assertSame($expectedSorted, $noticeCampusIds);

        // 9. /analytics/daily allows all 3 wings & blocks PB
        foreach ($threeWingIds as $cid) {
            $this->getJson("/api/v1/analytics/daily?date={$today}&campus_id={$cid}")->assertOk();
        }
        $this->getJson("/api/v1/analytics/daily?date={$today}&campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 10. /governance/calendar-days allows all 3 wings + returns 3 wings only, blocks PB
        $calAll = $this->getJson('/api/v1/governance/calendar-days')->assertOk();
        $calCampusIds = collect($calAll->json('data'))->pluck('campus_id')->sort()->values()->all();
        $this->assertSame($expectedSorted, $calCampusIds);
        $this->getJson("/api/v1/governance/calendar-days?campus_id={$this->pb->id}")
            ->assertStatus(403);

        // 11. Updating visible_campus_ids to remove PARC refreshes stale campus_id automatically
        Sanctum::actingAs($this->superAdmin);
        $twoWingIds = [$this->pirc->id, $this->jpr->id];
        $this->putJson("/api/v1/admin/users/{$scheduler->id}", [
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => $twoWingIds,
        ])->assertOk();

        $updatedScheduler = $scheduler->fresh();
        $this->assertSame($this->pirc->id, (int) $updatedScheduler->campus_id);
        $this->assertSame($twoWingIds, $updatedScheduler->wingRestrictedCampusIds());

        Sanctum::actingAs($updatedScheduler);
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id=ALL&campus_id={$this->parc->id}")
            ->assertStatus(403);
        $this->getJson("/api/v1/ocs/matrix?date={$today}&division_id=ALL&campus_id={$this->jpr->id}")
            ->assertOk();
    }

    public function test_scoped_scheduler_linked_to_faculty_honors_user_visible_campus_ids(): void
    {
        $tUser = $this->wingData[$this->parc->id]['user'];
        $tUser->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id, $this->pirc->id, $this->jpr->id],
            'permissions' => ['ocs_scheduler', 'faculty_dpr'],
        ])->save();

        // Faculty row is scoped only to PARC, yet user's explicit visible_campus_ids has 3 wings.
        $fresh = $tUser->fresh();
        $this->assertSame([$this->parc->id, $this->pirc->id, $this->jpr->id], $fresh->wingRestrictedCampusIds());
        $this->assertFalse($fresh->hasWingAccess($this->pb->id));
    }

    public function test_global_scheduler_keeps_all_wings_and_empty_scoped_scheduler_fails_closed(): void
    {
        $globalSched = User::query()->create([
            'name' => 'Global Scheduler',
            'email' => 'global.sched.mw@pcp.local',
            'password' => 'Secret@123',
        ]);
        $globalSched->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => null,
            'visibility_mode' => 'GLOBAL',
            'visible_campus_ids' => [],
            'is_active' => true,
        ])->save();
        $this->assertNull($globalSched->wingRestrictedCampusIds());
        $this->assertTrue($globalSched->hasWingAccess($this->pb->id));

        $emptyScoped = User::query()->create([
            'name' => 'Empty Scoped Scheduler',
            'email' => 'empty.sched.mw@pcp.local',
            'password' => 'Secret@123',
        ]);
        $emptyScoped->forceFill([
            'role' => UserRole::SCHEDULER,
            'campus_id' => null,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [],
            'is_active' => true,
        ])->save();
        $this->assertSame([-1], $emptyScoped->wingRestrictedCampusIds());
        $this->assertFalse($emptyScoped->hasWingAccess($this->parc->id));
    }

    public function test_multi_wing_academic_head_and_qa_manager_respect_assigned_wings(): void
    {
        $ah = User::query()->create([
            'name' => 'Multi Wing AH',
            'email' => 'mw.ah@pcp.local',
            'password' => 'Secret@123',
        ]);
        $ah->forceFill([
            'role' => UserRole::ACADEMIC_HEAD,
            'campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->parc->id, $this->pb->id],
            'is_active' => true,
        ])->save();

        $qa = User::query()->create([
            'name' => 'Multi Wing QA',
            'email' => 'mw.qa@pcp.local',
            'password' => 'Secret@123',
        ]);
        $qa->forceFill([
            'role' => UserRole::QA_MANAGER,
            'campus_id' => null,
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$this->pirc->id, $this->jpr->id],
            'is_active' => true,
        ])->save();

        // Multi-wing QA can approve PIRC and JPR papers, blocked on PARC
        Sanctum::actingAs($qa);
        $this->postJson("/api/v1/question-papers/{$this->wingData[$this->pirc->id]['paper']->id}/approve")
            ->assertOk();
        $this->postJson("/api/v1/question-papers/{$this->wingData[$this->jpr->id]['paper']->id}/approve")
            ->assertOk();
        $this->postJson("/api/v1/question-papers/{$this->wingData[$this->parc->id]['paper']->id}/approve")
            ->assertStatus(403);

        // Multi-wing AH sees notices from PARC and PB only, not PIRC or JPR
        Sanctum::actingAs($ah);
        $res = $this->getJson('/api/v1/admin/notices')->assertOk();
        $ids = collect($res->json('data'))->pluck('campus_id')->sort()->values()->all();
        $this->assertSame([$this->parc->id, $this->pb->id], $ids);
    }
}
