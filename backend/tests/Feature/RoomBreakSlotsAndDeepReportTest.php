<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\ClashDetectionService;
use App\Services\CrossWingBreakAnalysisService;
use App\Services\RoomBreakSlotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RoomBreakSlotsAndDeepReportTest extends TestCase
{
    use RefreshDatabase;

    private Campus $parc;

    private Campus $pirc;

    private Building $b5;

    private Building $bPirc;

    private Room $r305;

    private Room $r306;

    private Room $rPirc;

    private OcsDivision $divParc;

    private User $admin;

    private User $parcScheduler;

    private Faculty $fac;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Kolkata'));

        $this->parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PaRC Wing',
            'short_name' => 'PaRC',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->pirc = Campus::query()->create([
            'code' => 'PIRC',
            'name' => 'PiRC Wing',
            'short_name' => 'PiRC',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->b5 = Building::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'B5',
            'name' => 'Block 5',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->bPirc = Building::query()->create([
            'campus_id' => $this->pirc->id,
            'code' => 'B1',
            'name' => 'Block 1',
            'stream' => 'JEE',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->r305 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => '305',
            'room_type' => 'CLASSROOM',
            'floor_number' => 3,
            'floor_label' => '3rd Floor',
            'is_active' => true,
        ]);

        $this->r306 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => '306',
            'room_type' => 'CLASSROOM',
            'floor_number' => 3,
            'floor_label' => '3rd Floor',
            'is_active' => true,
        ]);

        $this->rPirc = Room::query()->create([
            'campus_id' => $this->pirc->id,
            'building_id' => $this->bPirc->id,
            'room_no' => '101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $this->divParc = OcsDivision::query()->create([
            'campus_id' => $this->parc->id,
            'code' => 'PARC_NEET',
            'name' => 'PaRC NEET',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Batch::query()->create([
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->divParc->id,
            'code' => 'ALPHA',
            'name' => 'N-Alpha EM',
            'short_class_label' => '12th NEET',
            'is_active' => true,
        ]);

        $this->admin = new User([
            'name' => 'Super Admin',
            'email' => 'admin@pcp.edu',
            'password' => Hash::make('Secret@123'),
        ]);
        $this->admin->role = UserRole::ADMIN_HEAD;
        $this->admin->is_super_admin = true;
        $this->admin->is_active = true;
        $this->admin->save();

        $this->parcScheduler = new User([
            'name' => 'PaRC Scheduler',
            'email' => 'sched.parc@pcp.edu',
            'password' => Hash::make('Secret@123'),
        ]);
        $this->parcScheduler->role = UserRole::SCHEDULER;
        $this->parcScheduler->campus_id = $this->parc->id;
        $this->parcScheduler->visibility_mode = 'WING_SCOPED';
        $this->parcScheduler->is_active = true;
        $this->parcScheduler->save();

        $this->fac = Faculty::query()->create([
            'faculty_code' => 'RSZ',
            'emp_code' => '9322',
            'name' => 'Dr. RSZ',
            'subject' => 'Zoology',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_room_break_crud_wing_isolation_and_date_override_precedence(): void
    {
        $this->assertTrue(TaskTypeOption::query()->where('code', 'ROOM_BREAK')->exists());
        $this->assertFalse(TaskTypeOption::occupiesRoomFor('ROOM_BREAK'));

        Sanctum::actingAs($this->parcScheduler, ['*']);

        // Wing scheduler can bulk-create recurring breaks for own wing rooms
        $bulkRes = $this->postJson('/api/v1/ocs/room-breaks', [
            'room_ids' => [$this->r305->id, $this->r306->id],
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'NEET Lunch',
            'start_time' => '12:40',
            'end_time' => '13:20',
        ])->assertStatus(201);
        $this->assertCount(2, $bulkRes->json('data.room_breaks'));

        // Wing scheduler CANNOT configure breaks for PiRC rooms
        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->rPirc->id,
            'break_kind' => 'LUNCH_BREAK',
            'start_time' => '13:00',
            'end_time' => '13:40',
        ])->assertStatus(403);

        // Date-specific override replaces recurring default for same break_kind on that date
        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->r305->id,
            'schedule_date' => '2026-12-18',
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'Exam Day Lunch',
            'start_time' => '13:30',
            'end_time' => '14:10',
        ])->assertStatus(201);

        // Also add a recurring short class break on r305
        $shortRes = $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->r305->id,
            'break_kind' => 'SHORT_BREAK',
            'label' => 'Morning Tea Break',
            'start_time' => '10:20',
            'end_time' => '10:35',
        ])->assertStatus(201);

        $svc = app(RoomBreakSlotService::class);
        $dec17 = $svc->effectiveBreaksByRoomIds([$this->r305->id], '2026-12-17')[$this->r305->id];
        $dec18 = $svc->effectiveBreaksByRoomIds([$this->r305->id], '2026-12-18')[$this->r305->id];
        $this->assertCount(2, $dec17);
        $this->assertSame('12:40–13:20', collect($dec17)->firstWhere('break_kind', 'LUNCH_BREAK')['window']);
        $this->assertSame('13:30–14:10', collect($dec18)->firstWhere('break_kind', 'LUNCH_BREAK')['window']);

        // Delete one break cleanly
        $shortId = (int) $shortRes->json('data.room_break.id');
        $this->deleteJson("/api/v1/ocs/room-breaks/{$shortId}")->assertOk();
    }

    public function test_room_breaks_power_ocs_matrix_clash_warnings_lunch_resolution_and_deep_report(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $date = '2026-12-16';

        // Configure Room 305 custom lunch 12:30–13:10
        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->r305->id,
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'R305 Lunch',
            'start_time' => '12:30',
            'end_time' => '13:10',
        ])->assertStatus(201);

        // Class overlapping R305 break (12:00–13:00 overlaps 12:30–13:10 by 30m)
        FacultyDprTask::query()->create([
            'schedule_date' => $date,
            'faculty_id' => $this->fac->id,
            'campus_id' => $this->parc->id,
            'credit_campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->r305->id,
            'batch_display' => 'N-Alpha EM',
            'subject' => 'Zoology',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'duration_minutes' => 60,
            'status' => 'PUBLISHED',
            'source' => 'OCS_GRID',
        ]);

        // 1. Clash detection surfaces non-blocking room_break_warnings
        $clash = app(ClashDetectionService::class)->detectForCandidate(
            scheduleDate: $date,
            facultyId: null,
            campusId: $this->parc->id,
            buildingId: $this->b5->id,
            roomId: $this->r305->id,
            startTime: '12:15:00',
            endTime: '13:00:00',
            taskType: 'OFFLINE_CLASS',
        );
        $this->assertNotEmpty($clash['room_break_warnings']);
        $this->assertSame(30, $clash['room_break_warnings'][0]['overlap_minutes']);

        // 2. Teacher lunch resolution adopts Room 305's LUNCH_BREAK when teacher has no explicit lunch task
        $tasks = \App\Support\DateFilter::eq(FacultyDprTask::query(), 'schedule_date', $date)->get();
        $lunchInfo = app(CrossWingBreakAnalysisService::class)->resolveLunchWindow($tasks, \App\Models\OperationalPolicy::current());
        $this->assertSame('ROOM_BREAK_SLOT', $lunchInfo['source']);
        $this->assertSame(750, $lunchInfo['start']); // 12:30
        $this->assertSame(790, $lunchInfo['end']);   // 13:10

        // 3. OCS matrix attaches break_slots & room_break_slots (both Grid AND PDF Division View + Master PDF)
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $date,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->r305->id,
            'faculty_id' => $this->fac->id,
            'batch_display' => 'N-Alpha EM',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:20',
        ])->assertCreated();

        $matrix = $this->getJson("/api/v1/ocs/matrix?division_id={$this->divParc->id}&date={$date}")
            ->assertOk();
        $col305 = collect($matrix->json('data.columns'))->firstWhere('room_id', $this->r305->id);
        $this->assertSame('12:30–13:10', $col305['lunch_break_window']);
        $this->assertNotEmpty($matrix->json('data.room_break_slots'));
        $pdfCol305 = collect($matrix->json('data.pdf_divisions.0.morning.columns'))->firstWhere('room_id', $this->r305->id);
        $this->assertSame('12:30–13:10', $pdfCol305['lunch_break_window']);
        $this->assertNotEmpty($pdfCol305['break_slots']);
        $masterPdf = $this->get("/api/v1/ocs/master-pdf?division_id={$this->divParc->id}&date={$date}")->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $masterPdf->getContent());

        // 4. Reports overview includes enriched room_utilization + deep-down room_breaks_report
        $overview = $this->getJson("/api/v1/reports/overview?scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk();
        $rmRow = collect($overview->json('data.tables.room_utilization'))->firstWhere('room_no', '305');
        $this->assertSame(1, $rmRow['break_overlap_count']);
        $this->assertStringContainsString('12:30–13:10', (string) $rmRow['configured_breaks']);

        $deepReport = $overview->json('data.tables.room_breaks_report');
        $this->assertSame(1, $deepReport['summary']['rooms_with_breaks']);
        $this->assertSame(1, $deepReport['summary']['total_break_overlaps']);
        $deep305 = collect($deepReport['rooms'])->firstWhere('room_no', '305');
        $this->assertTrue(collect($deep305['sessions'])->firstWhere('time', '12:00–13:00')['break_overlap']);

        // 5. CSV export for room_breaks returns valid CSV containing room 305
        $csv = $this->get("/api/v1/reports/export-csv?report_type=room_breaks&scope=ALL&date_from={$date}&date_to={$date}")
            ->assertOk();
        $this->assertStringContainsString('305', $csv->streamedContent());
        $this->assertStringContainsString('12:30', $csv->streamedContent());
    }

    public function test_date_only_room_breaks_copy_with_clone_set_and_remain_independent_per_date(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $today = '2026-12-16';
        $tomorrow = '2026-12-17';

        // Seed a class slot + date-specific room lunch break on TODAY
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->divParc->id,
            'schedule_date' => $today,
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->r305->id,
            'faculty_id' => $this->fac->id,
            'batch_display' => 'N-Alpha EM',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:20',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/room-breaks', [
            'room_id' => $this->r305->id,
            'schedule_date' => $today,
            'break_kind' => 'LUNCH_BREAK',
            'label' => 'R305 Day Lunch',
            'start_time' => '13:00',
            'end_time' => '13:40',
        ])->assertCreated();

        // Copy TODAY -> TOMORROW via clone-set
        $clone = $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $today,
            'target_date' => $tomorrow,
            'division_id' => $this->divParc->id,
            'mode' => 'REPLACE_SCOPE',
        ])->assertOk()
            ->assertJsonPath('data.room_breaks_copied', 1);

        $svc = app(RoomBreakSlotService::class);
        $tmrBreaks = $svc->effectiveBreaksByRoomIds([$this->r305->id], $tomorrow)[$this->r305->id] ?? [];
        $this->assertCount(1, $tmrBreaks);
        $this->assertSame('13:00–13:40', $tmrBreaks[0]['window']);
        $this->assertSame($tomorrow, $tmrBreaks[0]['schedule_date']);

        // Edit TOMORROW's copied break to 14:00-14:40 -> TODAY MUST STAY 13:00-13:40!
        $tmrId = (int) $tmrBreaks[0]['id'];
        $this->putJson("/api/v1/ocs/room-breaks/{$tmrId}", [
            'start_time' => '14:00',
            'end_time' => '14:40',
        ])->assertOk();

        $todayAfter = $svc->effectiveBreaksByRoomIds([$this->r305->id], $today)[$this->r305->id] ?? [];
        $tmrAfter = $svc->effectiveBreaksByRoomIds([$this->r305->id], $tomorrow)[$this->r305->id] ?? [];
        $this->assertSame('13:00–13:40', $todayAfter[0]['window']);
        $this->assertSame('14:00–14:40', $tmrAfter[0]['window']);

        // APPEND_ONLY re-clone does not duplicate existing break
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => $today,
            'target_date' => $tomorrow,
            'division_id' => $this->divParc->id,
            'mode' => 'APPEND_ONLY',
        ])->assertOk();
        $tmrAppend = $svc->effectiveBreaksByRoomIds([$this->r305->id], $tomorrow)[$this->r305->id] ?? [];
        $this->assertCount(2, $tmrAppend); // 14:00-14:40 preserved + 13:00-13:40 distinct window added
    }
}
