<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RoomAndMultiFloorAccessTest extends TestCase
{
    use RefreshDatabase;

    private function seedTopology(): array
    {
        $pb = Campus::query()->create([
            'code' => 'PB',
            'name' => 'PCP Brainy Campus',
            'short_name' => 'PB',
            'sort_order' => 1,
        ]);
        $parc = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'Palwas Road Campus',
            'short_name' => 'PaRC',
            'sort_order' => 2,
        ]);

        $pbMain = Building::query()->create([
            'campus_id' => $pb->id,
            'code' => 'PB_MAIN',
            'name' => 'PCP Brainy Main Block',
            'stream' => 'NEET',
            'sort_order' => 1,
        ]);
        $pbCommon = Building::query()->create([
            'campus_id' => $pb->id,
            'code' => 'COMMON',
            'name' => 'PB Common Halls',
            'stream' => 'ALL',
            'sort_order' => 2,
        ]);
        $parcB4 = Building::query()->create([
            'campus_id' => $parc->id,
            'code' => 'B4',
            'name' => 'Block-04',
            'stream' => 'NEET',
            'sort_order' => 1,
        ]);

        $r1f = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbMain->id,
            'room_no' => 'PB-101',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);
        $r2f = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbMain->id,
            'room_no' => 'PB-201',
            'room_type' => 'CLASSROOM',
            'floor_number' => 2,
            'floor_label' => '2nd Floor',
            'is_active' => true,
        ]);
        $r3f = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbMain->id,
            'room_no' => 'PB-301',
            'room_type' => 'CLASSROOM',
            'floor_number' => 3,
            'floor_label' => '3rd Floor',
            'is_active' => true,
        ]);
        $doubt1 = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbCommon->id,
            'room_no' => 'PB- 5F',
            'room_type' => 'DOUBT_HALL',
            'floor_number' => 5,
            'floor_label' => '5th Floor',
            'is_active' => true,
        ]);
        $doubt2 = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbCommon->id,
            'room_no' => 'BRAINY',
            'room_type' => 'DOUBT_HALL',
            'floor_number' => 99,
            'floor_label' => 'Common Area',
            'is_active' => true,
        ]);
        $smtp = Room::query()->create([
            'campus_id' => $pb->id,
            'building_id' => $pbCommon->id,
            'room_no' => 'PB-17',
            'room_type' => 'SMTP',
            'floor_number' => 99,
            'floor_label' => 'Common Area',
            'is_active' => true,
        ]);
        $parcRoom = Room::query()->create([
            'campus_id' => $parc->id,
            'building_id' => $parcB4->id,
            'room_no' => 'B4-01',
            'room_type' => 'CLASSROOM',
            'floor_number' => 0,
            'floor_label' => 'Ground Floor',
            'is_active' => true,
        ]);

        $admin = new User([
            'name' => 'Super Admin',
            'email' => 'super@pcp.test',
            'password' => Hash::make('StrongPass123!'),
        ]);
        $admin->role = UserRole::ADMIN_HEAD;
        $admin->is_super_admin = true;
        $admin->is_active = true;
        $admin->save();

        $faculty = Faculty::query()->create([
            'faculty_code' => 'SKY',
            'name' => 'Mr. Sunil',
            'home_campus_id' => $pb->id,
            'monitoring_enabled' => true,
            'visibility_mode' => 'WING_SCOPED',
        ]);

        $today = now('Asia/Kolkata')->toDateString();
        $mkTask = fn (Campus $c, Building $b, Room $r, string $start, string $end, string $type = 'LECTURE') => FacultyDprTask::query()->create([
            'schedule_date' => $today,
            'faculty_id' => $faculty->id,
            'campus_id' => $c->id,
            'credit_campus_id' => $c->id,
            'building_id' => $b->id,
            'room_id' => $r->id,
            'task_type' => $type,
            'start_time' => $start,
            'end_time' => $end,
            'duration_minutes' => 60,
            'status' => ScheduleStatus::PUBLISHED,
            'source' => 'MANUAL_DPR',
        ]);

        $t1f = $mkTask($pb, $pbMain, $r1f, '08:00:00', '09:00:00');
        $t2f = $mkTask($pb, $pbMain, $r2f, '09:00:00', '10:00:00');
        $t3f = $mkTask($pb, $pbMain, $r3f, '10:00:00', '11:00:00');
        $tDoubt1 = $mkTask($pb, $pbCommon, $doubt1, '11:00:00', '12:00:00', 'DOUBT_CLEARING');
        $tSmtp = $mkTask($pb, $pbCommon, $smtp, '12:00:00', '13:00:00', 'SMTP');

        return compact(
            'pb',
            'parc',
            'pbMain',
            'pbCommon',
            'parcB4',
            'r1f',
            'r2f',
            'r3f',
            'doubt1',
            'doubt2',
            'smtp',
            'parcRoom',
            'admin',
            'today',
            't1f',
            't2f',
            't3f',
            'tDoubt1',
            'tSmtp',
        );
    }

    public function test_building_incharge_with_pb_main_and_doubt_hall_rooms_excludes_smtp_room(): void
    {
        $s = $this->seedTopology();
        Sanctum::actingAs($s['admin']);

        $create = $this->postJson('/api/v1/admin/users', [
            'name' => 'Hansraj Test',
            'email' => 'hansraj.test@pcp.test',
            'phone' => '9887188439',
            'password' => 'StrongPass123!',
            'role' => 'BUILDING_INCHARGE',
            'campus_id' => $s['pb']->id,
            'assigned_building_ids' => [$s['pbMain']->id],
            'assigned_room_ids' => [$s['doubt1']->id, $s['doubt2']->id],
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$s['pb']->id],
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.user.assigned_building_ids', [$s['pbMain']->id])
            ->assertJsonPath('data.user.assigned_room_ids', [$s['doubt1']->id, $s['doubt2']->id]);

        $bi = User::query()->findOrFail($create->json('data.user.id'));
        Sanctum::actingAs($bi);

        $queue = $this->getJson('/api/v1/floor/queue?date='.$s['today']);
        $queue->assertOk();

        $roomNos = collect($queue->json('data.rooms'))->pluck('room_no')->sort()->values()->all();
        $this->assertSame(['BRAINY', 'PB- 5F', 'PB-101', 'PB-201', 'PB-301'], $roomNos);

        $taskIds = collect($queue->json('data.tasks'))->pluck('id')->all();
        $this->assertContains($s['t1f']->id, $taskIds);
        $this->assertContains($s['tDoubt1']->id, $taskIds);
        $this->assertNotContains($s['tSmtp']->id, $taskIds);

        // Attempting to mark waiting on PB-17 (SMTP) in COMMON must be forbidden
        $this->postJson("/api/v1/floor/dpr-tasks/{$s['tSmtp']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();

        // Weekly report must exclude PB-17 SMTP task (3 PB_MAIN + 1 DOUBT_HALL = 4 tasks)
        $report = $this->getJson('/api/v1/floor/weekly-report?date='.$s['today']);
        $report->assertOk();
        $this->assertSame(4, $report->json('data.kpis.total_assigned_slots'));
    }

    public function test_floor_incharge_supports_multi_floor_assignment_and_enforces_scope(): void
    {
        $s = $this->seedTopology();
        Sanctum::actingAs($s['admin']);

        $create = $this->postJson('/api/v1/admin/users', [
            'name' => 'Multi Floor PTI',
            'email' => 'multifloor@pcp.test',
            'password' => 'StrongPass123!',
            'role' => 'FLOOR_INCHARGE',
            'campus_id' => $s['pb']->id,
            'assigned_building_id' => $s['pbMain']->id,
            'assigned_floors' => ['1st Floor', '2nd Floor'],
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$s['pb']->id],
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.user.assigned_floors', ['1st Floor', '2nd Floor'])
            ->assertJsonPath('data.user.assigned_floor', null);

        $fi = User::query()->findOrFail($create->json('data.user.id'));
        Sanctum::actingAs($fi);

        $queue = $this->getJson('/api/v1/floor/queue?date='.$s['today'].'&include_completed=1');
        $queue->assertOk();

        $roomNos = collect($queue->json('data.rooms'))->pluck('room_no')->sort()->values()->all();
        $this->assertSame(['PB-101', 'PB-201'], $roomNos);

        $this->postJson("/api/v1/floor/dpr-tasks/{$s['t3f']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();
    }

    public function test_room_only_assignment_restricts_access_strictly_to_selected_rooms(): void
    {
        $s = $this->seedTopology();
        Sanctum::actingAs($s['admin']);

        $create = $this->postJson('/api/v1/admin/users', [
            'name' => 'Doubt Only BI',
            'email' => 'doubtonly@pcp.test',
            'password' => 'StrongPass123!',
            'role' => 'BUILDING_INCHARGE',
            'campus_id' => $s['pb']->id,
            'assigned_building_ids' => [],
            'assigned_room_ids' => [$s['doubt1']->id],
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$s['pb']->id],
        ]);
        $create->assertCreated();

        $bi = User::query()->findOrFail($create->json('data.user.id'));
        Sanctum::actingAs($bi);

        $queue = $this->getJson('/api/v1/floor/queue?date='.$s['today']);
        $queue->assertOk();

        $roomNos = collect($queue->json('data.rooms'))->pluck('room_no')->all();
        $this->assertSame(['PB- 5F'], $roomNos);

        $taskIds = collect($queue->json('data.tasks'))->pluck('id')->all();
        $this->assertSame([$s['tDoubt1']->id], $taskIds);

        $this->postJson("/api/v1/floor/dpr-tasks/{$s['t1f']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();
        $this->postJson("/api/v1/floor/dpr-tasks/{$s['tSmtp']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();
    }

    public function test_wing_admin_cannot_assign_room_from_another_campus(): void
    {
        $s = $this->seedTopology();
        $wingAh = new User([
            'name' => 'PB Wing Head',
            'email' => 'pb.ah@pcp.test',
            'password' => Hash::make('StrongPass123!'),
        ]);
        $wingAh->role = UserRole::ACADEMIC_HEAD;
        $wingAh->campus_id = $s['pb']->id;
        $wingAh->visibility_mode = 'WING_SCOPED';
        $wingAh->visible_campus_ids = [$s['pb']->id];
        $wingAh->is_active = true;
        $wingAh->save();

        Sanctum::actingAs($wingAh);
        $this->postJson('/api/v1/admin/users', [
            'name' => 'Cross Wing Attempt',
            'email' => 'cross@pcp.test',
            'password' => 'StrongPass123!',
            'role' => 'FLOOR_INCHARGE',
            'campus_id' => $s['pb']->id,
            'assigned_room_ids' => [$s['parcRoom']->id],
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$s['pb']->id],
        ])->assertForbidden();
    }

    public function test_floor_incharge_has_full_parity_with_multi_building_multi_floor_and_doubt_hall_rooms(): void
    {
        $s = $this->seedTopology();
        Sanctum::actingAs($s['admin']);

        $create = $this->postJson('/api/v1/admin/users', [
            'name' => 'Full Parity FI',
            'email' => 'parity.fi@pcp.test',
            'password' => 'StrongPass123!',
            'role' => 'FLOOR_INCHARGE',
            'campus_id' => $s['pb']->id,
            'assigned_building_ids' => [$s['pbMain']->id, $s['parcB4']->id],
            'assigned_floors' => ['1st Floor', 'Ground Floor'],
            'assigned_room_ids' => [$s['doubt1']->id, $s['doubt2']->id],
            'visibility_mode' => 'WING_SCOPED',
            'visible_campus_ids' => [$s['pb']->id, $s['parc']->id],
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.user.assigned_floors', ['1st Floor', 'Ground Floor'])
            ->assertJsonPath('data.user.assigned_room_ids', [$s['doubt1']->id, $s['doubt2']->id]);
        $this->assertEqualsCanonicalizing(
            [$s['pbMain']->id, $s['parcB4']->id],
            $create->json('data.user.assigned_building_ids'),
        );

        $fi = User::query()->findOrFail($create->json('data.user.id'));
        Sanctum::actingAs($fi);

        $queue = $this->getJson('/api/v1/floor/queue?date='.$s['today'].'&include_completed=1');
        $queue->assertOk();

        // Must see B4-01 (Ground Floor in PARC B4), PB-101 (1st Floor in PB_MAIN), and 2 DOUBT_HALL rooms,
        // and must NOT see PB-201/PB-301 (unassigned floors) or PB-17 (SMTP).
        $roomNos = collect($queue->json('data.rooms'))->pluck('room_no')->sort()->values()->all();
        $this->assertSame(['B4-01', 'BRAINY', 'PB- 5F', 'PB-101'], $roomNos);
        $this->assertCount(3, $queue->json('data.stationed_scope.assigned_buildings'));

        $this->postJson("/api/v1/floor/dpr-tasks/{$s['t2f']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();
        $this->postJson("/api/v1/floor/dpr-tasks/{$s['tSmtp']->id}/mark-waiting", ['waiting' => true])
            ->assertForbidden();
    }
}
