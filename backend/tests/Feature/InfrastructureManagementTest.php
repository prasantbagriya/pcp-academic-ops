<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

final class InfrastructureManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private OcsDivision $parcJee;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->parcJee = OcsDivision::query()->where('code', 'PARC_JEE')->firstOrFail();
    }

    /**
     * @return array{otp_challenge_id: string, action_otp: string}
     */
    private function issueActionOtp(string $actionType, string $entityType, int $entityId, ?User $actor = null): array
    {
        config([
            'services.firebase.web_api_key' => '',
            'services.firebase.project_id' => '',
        ]);

        if ($actor && strlen(preg_replace('/\D+/', '', (string) $actor->phone)) < 10) {
            $actor->phone = '9829011223';
            $actor->save();
        }

        $res = $this->postJson('/api/v1/admin/action-otp/challenge', [
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ])->assertOk();

        return [
            'otp_challenge_id' => (string) $res->json('data.challenge_id'),
            'action_otp' => (string) $res->json('data.debug_otp'),
        ];
    }

    public function test_admin_can_crud_buildings_and_rooms_with_explicit_floors(): void
    {
        Sanctum::actingAs($this->admin);

        // Create Building
        $createBld = $this->postJson('/api/v1/ocs/buildings', [
            'campus_id' => $this->parc->id,
            'code' => 'B9',
            'name' => 'Test Annex B9',
            'stream' => 'JEE',
            'sort_order' => 88,
        ]);
        $createBld->assertStatus(201);
        $bldId = (int) $createBld->json('data.building.id');

        // Update Building
        $this->putJson("/api/v1/ocs/buildings/{$bldId}", [
            'name' => 'Academic Block B9',
            'stream' => 'MIXED',
        ])->assertOk()
            ->assertJsonPath('data.building.name', 'Academic Block B9')
            ->assertJsonPath('data.building.stream', 'MIXED');

        // Create Room with explicit floor assignment
        $createRoom = $this->postJson('/api/v1/ocs/rooms', [
            'campus_id' => $this->parc->id,
            'building_id' => $bldId,
            'room_no' => 'B9-402',
            'room_type' => 'CLASSROOM',
            'floor_label' => '4th Floor',
            'capacity' => 110,
        ]);
        $createRoom->assertStatus(201)
            ->assertJsonPath('data.room.floor_label', '4th Floor')
            ->assertJsonPath('data.room.floor_number', 4);
        $roomId = (int) $createRoom->json('data.room.id');

        // Deleting Building while room exists archives cleanly instead of cascade-deleting the room
        $this->deleteJson(
            "/api/v1/ocs/buildings/{$bldId}",
            $this->issueActionOtp('DELETE', 'BUILDING', $bldId, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', true);
        $this->assertFalse((bool) Building::query()->findOrFail($bldId)->is_active);
        $this->assertDatabaseHas('rooms', ['id' => $roomId]);

        // Reactivate building for rest of flow
        $this->putJson("/api/v1/ocs/buildings/{$bldId}", ['is_active' => true])->assertOk();

        // Filter rooms by floor_label
        $this->getJson("/api/v1/ocs/rooms?building_id={$bldId}&floor_label=".urlencode('4th Floor'))
            ->assertOk()
            ->assertJsonCount(1, 'data.rooms')
            ->assertJsonPath('data.rooms.0.room_no', 'B9-402');

        // Update room to Ground Floor
        $this->putJson("/api/v1/ocs/rooms/{$roomId}", [
            'floor_label' => 'Ground Floor',
            'capacity' => 125,
        ])->assertOk()
            ->assertJsonPath('data.room.floor_label', 'Ground Floor')
            ->assertJsonPath('data.room.floor_number', 0);

        // Delete empty room, then delete empty building
        $this->deleteJson(
            "/api/v1/ocs/rooms/{$roomId}",
            $this->issueActionOtp('DELETE', 'ROOM', $roomId, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', false);

        $this->deleteJson(
            "/api/v1/ocs/buildings/{$bldId}",
            $this->issueActionOtp('DELETE', 'BUILDING', $bldId, $this->admin),
        )
            ->assertOk();
    }

    public function test_deleting_used_room_archives_instead_of_dropping(): void
    {
        Sanctum::actingAs($this->admin);

        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_no' => 'B5-ARCHIVE-TEST',
            'room_type' => 'CLASSROOM',
            'floor_number' => 2,
            'floor_label' => '2nd Floor',
            'is_active' => true,
        ]);

        OcsSlot::query()->create([
            'schedule_date' => '2026-12-08',
            'weekday' => 'Tue',
            'ocs_division_id' => $this->parcJee->id,
            'campus_id' => $this->parc->id,
            'execution_campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_id' => $room->id,
            'batch_display' => 'J-Igniters Phase-Alpha (EM)',
            'short_class_label' => '11th JEE',
            'subject' => 'Physics',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
            'duration_minutes' => 80,
            'status' => 'DRAFT',
        ]);

        $this->deleteJson(
            "/api/v1/ocs/rooms/{$room->id}",
            $this->issueActionOtp('DELETE', 'ROOM', $room->id, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', true);

        $this->assertFalse((bool) $room->fresh()->is_active);
    }

    public function test_teacher_cannot_manage_infrastructure_and_notifications_include_pub_status(): void
    {
        $teacher = new User([
            'name' => 'Teacher Guard',
            'email' => 'guard.infra@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $teacher->role = UserRole::TEACHER;
        $teacher->campus_id = $this->parc->id;
        $teacher->save();

        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/ocs/campuses')->assertStatus(403);
        $this->getJson('/api/v1/ocs/divisions')->assertStatus(403);
        $this->getJson('/api/v1/ocs/buildings')->assertStatus(403);
        $this->postJson('/api/v1/ocs/rooms', [])->assertStatus(403);
        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.publication_status', null);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/notifications?date=2026-12-08')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => [
                    'notification_logs',
                    'publications',
                    'publication_status' => [
                        'recommended_stage',
                        'auto_stage_reason',
                        'is_evening_window',
                        'unpublished_changes_count',
                    ],
                ],
            ]);
    }

    public function test_jee_batch_short_label_inference_and_migration_repair(): void
    {
        $importer = app(LegacyDprExcelImporter::class);
        $ref = new ReflectionMethod($importer, 'inferShortClassLabel');
        $ref->setAccessible(true);

        $this->assertSame('11th JEE', $ref->invoke($importer, 'J-Igniters Phase-Alpha (EM)', 'PARC', 'JEE'));
        $this->assertSame('12th JEE', $ref->invoke($importer, 'J-Ventures Beta (EM)', 'PARC', 'JEE'));
        $this->assertSame('11th NEET', $ref->invoke($importer, 'N-Igniters Phase-Alpha (EM)', 'PARC', 'NEET'));

        $brokenBatch = Batch::query()->create([
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->parcJee->id,
            'code' => 'J_IGN_REPAIR_TEST',
            'name' => 'J-Igniters Phase-Test (EM)',
            'short_class_label' => '11th NEET',
            'is_active' => true,
        ]);

        $migration = require database_path('migrations/2026_12_09_100001_fix_jee_batch_short_labels.php');
        $migration->up();

        $this->assertSame('11th JEE', $brokenBatch->fresh()->short_class_label);
    }

    public function test_admin_can_crud_campuses_and_ocs_divisions_with_guards(): void
    {
        Sanctum::actingAs($this->admin);

        // Create Campus / Wing
        $campusRes = $this->postJson('/api/v1/ocs/campuses', [
            'code' => 'KOTA',
            'name' => 'Kota Test Wing',
            'short_name' => 'Kota',
            'sort_order' => 15,
        ]);
        $campusRes->assertStatus(201)
            ->assertJsonPath('data.campus.code', 'KOTA')
            ->assertJsonPath('data.campus.short_name', 'Kota');
        $campusId = (int) $campusRes->json('data.campus.id');

        // Create OCS Division under new Campus
        $divRes = $this->postJson('/api/v1/ocs/divisions', [
            'campus_id' => $campusId,
            'code' => 'KOTA_FDN',
            'name' => 'Kota — Foundation Wing',
            'stream' => 'PRE_FDN',
            'sort_order' => 12,
        ]);
        $divRes->assertStatus(201)
            ->assertJsonPath('data.division.code', 'KOTA_FDN')
            ->assertJsonPath('data.division.stream', 'PRE_FDN');
        $divId = (int) $divRes->json('data.division.id');

        // Deleting Campus while Division belongs to it archives Campus cleanly without dropping Division
        $this->deleteJson(
            "/api/v1/ocs/campuses/{$campusId}",
            $this->issueActionOtp('DELETE', 'CAMPUS', $campusId, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', true);
        $this->assertFalse((bool) Campus::query()->findOrFail($campusId)->is_active);
        $this->assertDatabaseHas('ocs_divisions', ['id' => $divId]);

        $this->putJson("/api/v1/ocs/campuses/{$campusId}", ['is_active' => true])->assertOk();

        // Update OCS Division
        $this->putJson("/api/v1/ocs/divisions/{$divId}", [
            'name' => 'Kota — Pre-Foundation Sheet',
            'stream' => 'ALL',
        ])->assertOk()
            ->assertJsonPath('data.division.name', 'Kota — Pre-Foundation Sheet')
            ->assertJsonPath('data.division.stream', 'ALL');

        // Verify Campus & Division show in setup listings & bootstrap
        $this->getJson('/api/v1/ocs/campuses?search=kota')
            ->assertOk()
            ->assertJsonCount(1, 'data.campuses')
            ->assertJsonPath('data.campuses.0.divisions_count', 1);

        $this->getJson("/api/v1/ocs/divisions?campus_id={$campusId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.divisions');

        // Deactivating division & campus hides them from bootstrap active list while keeping in setup index
        $this->putJson(
            "/api/v1/ocs/divisions/{$divId}",
            ['is_active' => false] + $this->issueActionOtp('DEACTIVATE', 'DIVISION', $divId, $this->admin),
        )->assertOk()
            ->assertJsonPath('data.division.is_active', false);

        $divBootCodes = collect($this->getJson('/api/v1/meta/bootstrap')->json('data.ocs_divisions'))
            ->pluck('code')
            ->all();
        $this->assertNotContains('KOTA_FDN', $divBootCodes);

        $this->putJson(
            "/api/v1/ocs/campuses/{$campusId}",
            ['is_active' => false] + $this->issueActionOtp('DEACTIVATE', 'CAMPUS', $campusId, $this->admin),
        )->assertOk()
            ->assertJsonPath('data.campus.is_active', false);

        $bootCodes = collect($this->getJson('/api/v1/meta/bootstrap')->json('data.campuses'))
            ->pluck('code')
            ->all();
        $this->assertNotContains('KOTA', $bootCodes);

        // Clean delete: delete empty division first, then empty campus
        $this->deleteJson(
            "/api/v1/ocs/divisions/{$divId}",
            $this->issueActionOtp('DELETE', 'DIVISION', $divId, $this->admin),
        )->assertOk()->assertJsonPath('archived', false);
        $this->deleteJson(
            "/api/v1/ocs/campuses/{$campusId}",
            $this->issueActionOtp('DELETE', 'CAMPUS', $campusId, $this->admin),
        )->assertOk()->assertJsonPath('archived', false);
    }

    public function test_deleting_slot_with_historical_monitoring_or_eod_logs_is_blocked(): void
    {
        Sanctum::actingAs($this->admin);

        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_no' => 'B5-HIST-LOCK',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);

        $fac = Faculty::query()->create([
            'faculty_code' => 'HIST99',
            'name' => 'History Guard Teacher',
            'subject' => 'Chemistry',
            'home_campus_id' => $this->parc->id,
        ]);

        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcJee->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_id' => $room->id,
            'faculty_id' => $fac->id,
            'batch_display' => 'J-Igniters Phase-Alpha (EM)',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        $slotId = (int) $slotRes->json('data.slot.id');
        $taskId = (int) $slotRes->json('data.dpr_task.id');

        MonitoringLog::query()->create([
            'dpr_task_id' => $taskId,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
            'actual_in_time' => '08:00:00',
        ]);

        // Deleting OCS slot or DPR task must be blocked so historical monitoring record is preserved
        $this->deleteJson("/api/v1/ocs/slots/{$slotId}")->assertStatus(422);
        $this->deleteJson("/api/v1/dpr-tasks/{$taskId}")->assertStatus(422);

        $this->assertDatabaseHas('ocs_slots', ['id' => $slotId]);
        $this->assertDatabaseHas('monitoring_logs', ['dpr_task_id' => $taskId]);
    }

    public function test_only_super_admin_with_user_access_management_can_manage_setup_and_compact_matrix_skips_pdf(): void
    {
        $scheduler = User::query()->create([
            'name' => 'Line Scheduler Only',
            'email' => 'line.sched@pcp.edu',
            'password' => bcrypt('Sched@2026'),
        ]);
        $scheduler->role = UserRole::SCHEDULER;
        $scheduler->is_active = true;
        $scheduler->is_super_admin = false;
        $scheduler->campus_id = $this->parc->id;
        $scheduler->save();

        Sanctum::actingAs($scheduler, [UserRole::SCHEDULER->value]);

        // Scheduler cannot access setup CRUD / master creation endpoints or users management
        $this->getJson('/api/v1/ocs/setup-lookups')->assertStatus(403);
        $this->getJson('/api/v1/ocs/campuses')->assertStatus(403);
        $this->postJson('/api/v1/ocs/campuses', ['code' => 'NOPE', 'name' => 'Blocked'])->assertStatus(403);
        $this->getJson('/api/v1/ocs/divisions')->assertStatus(403);
        $this->getJson('/api/v1/ocs/buildings')->assertStatus(403);
        $this->getJson('/api/v1/ocs/rooms')->assertStatus(403);
        $this->getJson('/api/v1/ocs/batches')->assertStatus(403);
        $this->getJson('/api/v1/admin/users')->assertStatus(403);

        // Scheduler CAN read OCS matrix, and ?mode=compact omits heavy pdf_divisions payload
        Sanctum::actingAs($this->admin);
        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $room = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_no' => 'B5-COMPACT-1',
            'room_type' => 'CLASSROOM',
            'floor_number' => 1,
            'floor_label' => '1st Floor',
            'is_active' => true,
        ]);
        $fac = Faculty::query()->create([
            'faculty_code' => 'CMP01',
            'name' => 'Compact Matrix Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
        ]);
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcJee->id,
            'schedule_date' => '2026-12-08',
            'campus_id' => $this->parc->id,
            'building_id' => $b5->id,
            'room_id' => $room->id,
            'faculty_id' => $fac->id,
            'batch_display' => 'J-Compact Batch',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        Sanctum::actingAs($scheduler, [UserRole::SCHEDULER->value]);
        $compactRes = $this->getJson("/api/v1/ocs/matrix?division_id={$this->parcJee->id}&date=2026-12-08&mode=compact")
            ->assertOk();
        $this->assertSame([], $compactRes->json('data.pdf_divisions'));
        $this->assertNotEmpty($compactRes->json('data.slots'));

        $pdfRes = $this->getJson("/api/v1/ocs/matrix?division_id={$this->parcJee->id}&date=2026-12-08&mode=pdf")
            ->assertOk();
        $this->assertNotEmpty($pdfRes->json('data.pdf_divisions'));
    }

    public function test_setup_and_users_endpoints_return_pagination_meta_when_requested(): void
    {
        Sanctum::actingAs($this->admin);

        $b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        foreach (['P-101', 'P-102', 'P-103'] as $idx => $roomNo) {
            Room::query()->create([
                'campus_id' => $this->parc->id,
                'building_id' => $b5->id,
                'room_no' => $roomNo,
                'room_type' => 'CLASSROOM',
                'floor_number' => 1,
                'floor_label' => '1st Floor',
                'is_active' => true,
            ]);
            Batch::query()->create([
                'campus_id' => $this->parc->id,
                'ocs_division_id' => $this->parcJee->id,
                'code' => "PAG-B-{$idx}",
                'name' => "Paginated Batch {$idx}",
                'short_class_label' => '11th JEE',
                'is_active' => true,
            ]);
        }

        $rPage1 = $this->getJson('/api/v1/ocs/rooms?page=1&per_page=2')->assertOk();
        $rPage2 = $this->getJson('/api/v1/ocs/rooms?page=2&per_page=2')->assertOk();
        $this->assertCount(2, $rPage1->json('data.rooms'));
        $this->assertSame(1, $rPage1->json('data.meta.current_page'));
        $this->assertTrue($rPage1->json('data.meta.total') >= 3);
        $this->assertNotEquals(
            array_column($rPage1->json('data.rooms'), 'id'),
            array_column($rPage2->json('data.rooms'), 'id'),
        );

        $bPage1 = $this->getJson('/api/v1/ocs/batches?page=1&per_page=2')->assertOk();
        $this->assertCount(2, $bPage1->json('data.batches'));
        $this->assertSame(2, $bPage1->json('data.meta.per_page'));

        $uPage1 = $this->getJson('/api/v1/admin/users?page=1&per_page=2&lookups=0')->assertOk();
        $this->assertLessThanOrEqual(2, count($uPage1->json('data.users')));
        $this->assertArrayNotHasKey('campuses', $uPage1->json('data'));
        $this->assertSame(1, $uPage1->json('data.meta.current_page'));
    }
}
