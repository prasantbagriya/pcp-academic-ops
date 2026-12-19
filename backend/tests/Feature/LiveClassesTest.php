<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class LiveClassesTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_classes_filters_by_wing_time_and_enforces_rbac(): void
    {
        $parc = Campus::query()->create(['code' => 'PARC', 'name' => 'Palwas Road', 'short_name' => 'PaRC', 'sort_order' => 1]);
        $pirc = Campus::query()->create(['code' => 'PIRC', 'name' => 'Piprali Road', 'short_name' => 'PiRC', 'sort_order' => 2]);

        $b4 = Building::query()->create(['campus_id' => $parc->id, 'code' => 'B4', 'name' => 'Block 4', 'sort_order' => 1]);
        $wt = Building::query()->create(['campus_id' => $pirc->id, 'code' => 'WT', 'name' => 'Wisdom Tower', 'sort_order' => 1]);

        $rLive = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $b4->id, 'room_no' => 'B4-01', 'room_type' => 'CLASSROOM']);
        $rFree = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $b4->id, 'room_no' => 'B4-02', 'room_type' => 'CLASSROOM']);
        $rUpc = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $b4->id, 'room_no' => 'B4-03', 'room_type' => 'CLASSROOM']);
        $rPirc = Room::query()->create(['campus_id' => $pirc->id, 'building_id' => $wt->id, 'room_no' => 'WT-41', 'room_type' => 'CLASSROOM']);

        $f1 = Faculty::query()->create(['faculty_code' => 'F1', 'name' => 'Teacher One', 'subject' => 'Physics', 'home_campus_id' => $parc->id, 'min_daily_duty_minutes' => 480]);
        $f2 = Faculty::query()->create(['faculty_code' => 'F2', 'name' => 'Teacher Two', 'subject' => 'Chemistry', 'home_campus_id' => $pirc->id, 'min_daily_duty_minutes' => 480]);

        $date = '2026-12-19';
        // Running at 10:00
        FacultyDprTask::query()->create([
            'faculty_id' => $f1->id,
            'campus_id' => $parc->id,
            'credit_campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $rLive->id,
            'schedule_date' => $date,
            'start_time' => '09:30:00',
            'end_time' => '11:00:00',
            'duration_minutes' => 90,
            'batch_display' => 'NEET-A1',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        // Upcoming at 10:00 (starts in 20m)
        FacultyDprTask::query()->create([
            'faculty_id' => $f1->id,
            'campus_id' => $parc->id,
            'credit_campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $rUpc->id,
            'schedule_date' => $date,
            'start_time' => '10:20:00',
            'end_time' => '11:40:00',
            'duration_minutes' => 80,
            'batch_display' => 'JEE-B2',
            'subject' => 'Physics',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        // Lunch break during 10:00 must be excluded
        FacultyDprTask::query()->create([
            'faculty_id' => $f1->id,
            'campus_id' => $parc->id,
            'credit_campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $rFree->id,
            'schedule_date' => $date,
            'start_time' => '09:45:00',
            'end_time' => '10:15:00',
            'duration_minutes' => 30,
            'batch_display' => 'LUNCH',
            'task_type' => 'LUNCH_BREAK',
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);
        // Running at PIRC wing
        FacultyDprTask::query()->create([
            'faculty_id' => $f2->id,
            'campus_id' => $pirc->id,
            'credit_campus_id' => $pirc->id,
            'building_id' => $wt->id,
            'room_id' => $rPirc->id,
            'schedule_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_minutes' => 90,
            'batch_display' => 'FOUND-X',
            'subject' => 'Chemistry',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'status' => ScheduleStatus::PUBLISHED->value,
        ]);

        // Unauthenticated blocked
        $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00")->assertUnauthorized();

        // Teacher blocked
        $teacher = User::query()->create(['name' => 'T1', 'email' => 't1@pcp.edu', 'password' => 'Pcp@2026']);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $parc->id;
        $teacher->save();
        Sanctum::actingAs($teacher);
        $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00")->assertForbidden();

        // Super Admin sees both wings + exact running/upcoming/free counts
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'ah@pcp.edu', 'password' => 'Pcp@2026']);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->is_super_admin = true;
        $admin->save();
        Sanctum::actingAs($admin);

        $allRes = $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00")->assertOk();
        $this->assertSame(2, $allRes->json('data.summary.live_classes_count'));
        $this->assertSame(1, $allRes->json('data.summary.upcoming_classes_count'));
        $this->assertSame(2, $allRes->json('data.summary.free_rooms_count'));
        $this->assertCount(2, $allRes->json('data.wings'));

        // Wing-filtered query shows strictly PARC
        $parcRes = $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00&campus_id={$parc->id}")->assertOk();
        $this->assertSame(1, $parcRes->json('data.summary.live_classes_count'));
        $this->assertSame('NEET-A1', $parcRes->json('data.live_slots.0.batch_display'));
        $this->assertSame('B4-01', $parcRes->json('data.live_slots.0.room_no'));
        $this->assertSame(60, $parcRes->json('data.live_slots.0.remaining_minutes'));

        // Wing-restricted scheduler cannot peek into PIRC
        $sched = User::query()->create(['name' => 'Sched', 'email' => 'sc@pcp.edu', 'password' => 'Pcp@2026']);
        $sched->role = UserRole::SCHEDULER;
        $sched->campus_id = $parc->id;
        $sched->save();
        Sanctum::actingAs($sched);
        $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00&campus_id={$pirc->id}")->assertForbidden();
        $schedOk = $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00")->assertOk();
        $this->assertCount(1, $schedOk->json('data.wings'));
        $this->assertSame('PARC', $schedOk->json('data.wings.0.campus_code'));

        // Floor Incharge restricted to Ground Floor sees B4-01 (live) and B4-02 (free), NOT B4-03 (1st Floor)
        $flr = User::query()->create(['name' => 'Floor', 'email' => 'flr@pcp.edu', 'password' => 'Pcp@2026']);
        $flr->role = UserRole::FLOOR_INCHARGE;
        $flr->campus_id = $parc->id;
        $flr->assigned_building_id = $b4->id;
        $flr->assigned_floor = 'Ground Floor';
        $flr->save();
        Sanctum::actingAs($flr);
        $flrRes = $this->getJson("/api/v1/ocs/live-classes?date={$date}&time=10:00")->assertOk();
        $this->assertSame(1, $flrRes->json('data.summary.live_classes_count'));
        $this->assertSame(0, $flrRes->json('data.summary.upcoming_classes_count'));
        $this->assertSame(['B4-02'], collect($flrRes->json('data.free_rooms'))->pluck('room_no')->all());
    }
}
