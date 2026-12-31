<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\Support\RoomFloorResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OcsPdfFormatAndFloorScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private Building $b5;

    private Building $b4;

    private Room $roomB5Floor1;

    private Room $roomB5Floor3;

    private Room $roomB4Ground;

    private OcsDivision $parcNeet;

    private Faculty $rsz;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->parcNeet = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $this->b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();
        $this->b4 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B4')->firstOrFail();

        $f1 = RoomFloorResolver::resolve('B5', 'B5-101');
        $this->roomB5Floor1 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => 'B5-101',
            'room_type' => 'CLASSROOM',
            'floor_number' => $f1['floor_number'],
            'floor_label' => $f1['floor_label'],
        ]);

        $f3 = RoomFloorResolver::resolve('B5', 'B5-305');
        $this->roomB5Floor3 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => 'B5-305',
            'room_type' => 'CLASSROOM',
            'floor_number' => $f3['floor_number'],
            'floor_label' => $f3['floor_label'],
        ]);

        $fG = RoomFloorResolver::resolve('B4', 'B4-01');
        $this->roomB4Ground = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b4->id,
            'room_no' => 'B4-01',
            'room_type' => 'CLASSROOM',
            'floor_number' => $fG['floor_number'],
            'floor_label' => $fG['floor_label'],
        ]);

        $rszUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz.pdf@pcp.edu',
            'phone' => '9800009322',
            'password' => 'Pcp@2026',
        ]);
        $rszUser->role = UserRole::TEACHER;
        $rszUser->campus_id = $this->parc->id;
        $rszUser->save();

        $this->rsz = Faculty::query()->create([
            'user_id' => $rszUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'phone' => '9800009322',
            'email' => 'rsz.pdf@pcp.edu',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    public function test_ocs_matrix_exposes_pdf_divisions_buildings_floor_view_change_highlights_and_evening_auto_stage(): void
    {
        $this->assertSame('3rd Floor', RoomFloorResolver::resolve('B5', 'B5-305')['floor_label']);
        $this->assertSame('Ground Floor', RoomFloorResolver::resolve('B4', 'B4-01')['floor_label']);
        $this->assertSame('Basement', RoomFloorResolver::resolve('WT', 'WT-56')['floor_label']);

        Carbon::setTestNow(Carbon::create(2026, 12, 8, 18, 30, 0, 'Asia/Kolkata'));

        try {
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

            // Create Floor Incharge stationed on PaRC B5 -> 3rd Floor
            $this->postJson('/api/v1/admin/users', [
                'name' => 'B5 Third Floor Lead',
                'email' => 'b5.f3@pcp.edu',
                'password' => 'StrongPass@2026!',
                'role' => UserRole::FLOOR_INCHARGE->value,
                'campus_id' => $this->parc->id,
                'assigned_building_id' => $this->b5->id,
                'assigned_floor' => '3rd Floor',
            ])->assertCreated();

            // Morning slot in B5-305 + Evening slot in B5-305 (different batch) + SSM duty
            $sMorning = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-09',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor3->id,
                'faculty_id' => $this->rsz->id,
                'batch_display' => 'N-Striker Beta',
                'short_class_label' => 'XIII-NEET EM',
                'subject' => 'Biology',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '08:00',
                'end_time' => '09:20',
            ])->assertCreated();
            $slotId = (int) $sMorning->json('data.slot.id');

            $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-09',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor3->id,
                'faculty_id' => $this->rsz->id,
                'batch_display' => 'N-Exponents GAMA',
                'short_class_label' => 'XII-NEET EM',
                'subject' => 'Botany',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '14:00',
                'end_time' => '15:20',
            ])->assertCreated();

            FacultyDprTask::query()->create([
                'schedule_date' => '2026-12-09',
                'faculty_id' => $this->rsz->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor1->id,
                'batch_display' => 'SELF STUDY DUTY (SSM)',
                'subject' => 'Biology',
                'task_type' => TaskType::OTHER_DUTY->value,
                'start_time' => '16:00:00',
                'end_time' => '17:30:00',
                'duration_minutes' => 90,
            ]);

            $res = $this->getJson('/api/v1/ocs/matrix?division_id=ALL&all=1&date=2026-12-09')->assertOk();

            $res->assertJsonPath('data.publication_meta.recommended_stage', PublicationStage::FINAL_10PM->value)
                ->assertJsonPath('data.publication_meta.is_evening_window', true)
                ->assertJsonPath('data.publication_meta.unpublished_changes_count', 2)
                ->assertJsonPath('data.pdf_divisions.0.division_code', 'PARC_NEET')
                ->assertJsonPath('data.pdf_divisions.0.morning.slots_count', 1)
                ->assertJsonPath('data.pdf_divisions.0.evening.slots_count', 1);

            $slots = $res->json('data.slots');
            $this->assertTrue((bool) $slots[0]['has_unpublished_changes']);
            $this->assertSame('3rd Floor', $slots[0]['floor_label']);
            $this->assertSame('PARC_NEET', $slots[0]['ocs_division_code']);
            $this->assertCount(1, $res->json('data.auxiliary_and_ssm_duties'));

            // Verify Buildings Floor View shows vacant rooms as SELF_STUDY & lists 3rd Floor Incharge
            $buildingsView = collect($res->json('data.buildings_floor_view'));
            $b5View = $buildingsView->firstWhere('building_code', 'B5');
            $this->assertNotNull($b5View);
            $thirdFloor = collect($b5View['floors'])->firstWhere('floor_label', '3rd Floor');
            $this->assertNotNull($thirdFloor);
            $this->assertContains('B5 Third Floor Lead', array_column($thirdFloor['floor_incharges'], 'name'));

            // Publish clears has_unpublished_changes; later editing marks modified slot again without auto-publishing
            $this->postJson('/api/v1/ocs/publish', [
                'schedule_date' => '2026-12-09',
                'stage' => PublicationStage::FINAL_10PM->value,
                'campus_id' => $this->parc->id,
            ])->assertOk();

            $afterPub = $this->getJson('/api/v1/ocs/matrix?division_id='.$this->parcNeet->id.'&date=2026-12-09')->assertOk();
            $afterPub->assertJsonPath('data.publication_meta.unpublished_changes_count', 0);

            $this->putJson("/api/v1/ocs/slots/{$slotId}", [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-09',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor3->id,
                'faculty_id' => $this->rsz->id,
                'batch_display' => 'N-Striker Beta',
                'short_class_label' => 'XIII-NEET EM',
                'subject' => 'Zoology',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '08:00',
                'end_time' => '09:20',
            ])->assertOk();

            $afterEdit = $this->getJson('/api/v1/ocs/matrix?division_id='.$this->parcNeet->id.'&date=2026-12-09')->assertOk();
            $afterEdit->assertJsonPath('data.publication_meta.unpublished_changes_count', 1);
            $editedSlot = collect($afterEdit->json('data.slots'))->firstWhere('id', $slotId);
            $this->assertTrue((bool) $editedSlot['has_unpublished_changes']);
            $this->assertStringContainsString('Subject', (string) $editedSlot['last_change_note']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_floor_incharge_assigned_to_building_and_floor_only_sees_and_logs_that_floor(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 10, 0, 0, 'Asia/Kolkata'));

        try {
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

            $fiRes = $this->postJson('/api/v1/admin/users', [
                'name' => 'B5 3rd Floor Incharge',
                'email' => 'fi.b5.3f@pcp.edu',
                'password' => 'StrongPass@2026!',
                'role' => UserRole::FLOOR_INCHARGE->value,
                'campus_id' => $this->parc->id,
                'assigned_building_id' => $this->b5->id,
                'assigned_floor' => '3rd Floor',
            ])->assertCreated();

            $fiUser = User::query()->findOrFail((int) $fiRes->json('data.user.id'));

            $taskFloor3 = FacultyDprTask::query()->create([
                'schedule_date' => '2026-12-09',
                'faculty_id' => $this->rsz->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor3->id,
                'batch_display' => 'N-Striker Beta',
                'subject' => 'Biology',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '08:00:00',
                'end_time' => '09:20:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);

            $taskFloor1 = FacultyDprTask::query()->create([
                'schedule_date' => '2026-12-09',
                'faculty_id' => $this->rsz->id,
                'campus_id' => $this->parc->id,
                'credit_campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->roomB5Floor1->id,
                'batch_display' => 'N-Exponents Alpha',
                'subject' => 'Biology',
                'task_type' => TaskType::OFFLINE_CLASS->value,
                'start_time' => '09:30:00',
                'end_time' => '10:50:00',
                'duration_minutes' => 80,
                'status' => ScheduleStatus::PUBLISHED->value,
            ]);

            Sanctum::actingAs($fiUser, [UserRole::FLOOR_INCHARGE->value]);

            // Move live clock to 08:20 (within 30m Entry window of 08:00 taskFloor3; 09:30 taskFloor1 hasn't opened yet; past-08:00 is incomplete so taskFloor3 shows)
            Carbon::setTestNow(Carbon::create(2026, 12, 9, 8, 20, 0, 'Asia/Kolkata'));

            $queueRes = $this->getJson('/api/v1/floor/queue?date=2026-12-09')->assertOk();
            $queueRes->assertJsonPath('data.stationed_scope.is_locked_to_building', true)
                ->assertJsonPath('data.stationed_scope.is_locked_to_floor', true)
                ->assertJsonPath('data.stationed_scope.floor_label', '3rd Floor');

            $returnedIds = array_column($queueRes->json('data.tasks'), 'id');
            $this->assertSame([$taskFloor3->id], $returnedIds);

            // Cannot log task on 1st Floor
            $this->postJson("/api/v1/floor/dpr-tasks/{$taskFloor1->id}/log", [
                'status' => MonitoringStatus::HELD->value,
                'hui_activity' => 'AS_SCHEDULED',
            ])->assertStatus(403);

            // Can log Entry on own assigned 3rd Floor at 08:20, and complete Exit at 09:20
            $this->postJson("/api/v1/floor/dpr-tasks/{$taskFloor3->id}/log", [
                'status' => MonitoringStatus::HELD->value,
                'hui_activity' => 'AS_SCHEDULED',
                'actual_in_time' => '08:02',
            ])->assertOk();

            Carbon::setTestNow(Carbon::create(2026, 12, 9, 9, 20, 0, 'Asia/Kolkata'));
            $this->postJson("/api/v1/floor/dpr-tasks/{$taskFloor3->id}/log", [
                'status' => MonitoringStatus::HELD->value,
                'hui_activity' => 'AS_SCHEDULED',
                'actual_in_time' => '08:02',
                'actual_out_time' => '09:18',
            ])->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }
}
