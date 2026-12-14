<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\PublicationStage;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\Services\DutyHoursCalculatorService;
use App\Services\LegacyDprExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OcsClashAndSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
        $this->admin = User::query()->where('email', 'rkr@pcp.edu')->firstOrFail();
    }

    public function test_ocs_slot_syncs_to_dpr_and_blocks_cross_campus_rsz_clash(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        $parcB4 = Building::query()->where('campus_id', $parc->id)->where('code', 'B4')->firstOrFail();
        $pircEzh = Building::query()->where('campus_id', $pirc->id)->where('code', 'EZH')->firstOrFail();

        $parcRoom = Room::query()->create([
            'campus_id' => $parc->id,
            'building_id' => $parcB4->id,
            'room_no' => 'B4-10',
            'room_type' => 'CLASSROOM',
        ]);
        $pircRoom = Room::query()->create([
            'campus_id' => $pirc->id,
            'building_id' => $pircEzh->id,
            'room_no' => 'EZ-12',
            'room_type' => 'CLASSROOM',
        ]);

        $teacherUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
            'phone' => '9800009322',
            'password' => 'Pcp@2026',
        ]);
        $teacherUser->role = UserRole::TEACHER;
        $teacherUser->campus_id = $parc->id;
        $teacherUser->save();

        $rsz = Faculty::query()->create([
            'user_id' => $teacherUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'phone' => '9800009322',
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $parc->id,
        ]);

        $parcDiv = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $pircDiv = OcsDivision::query()->where('code', 'PIRC_NEET')->firstOrFail();

        $res1 = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $parc->id,
            'building_id' => $parcB4->id,
            'room_id' => $parcRoom->id,
            'batch_display' => 'N-Igniters Alpha',
            'short_class_label' => '11th NEET',
            'faculty_id' => $rsz->id,
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:30',
            'end_time' => '11:30',
        ]);

        $res1->assertCreated();
        $this->assertDatabaseHas('faculty_dpr_tasks', [
            'faculty_id' => $rsz->id,
            'campus_id' => $parc->id,
            'credit_campus_id' => $parc->id,
            'short_class_label' => '11th NEET',
        ]);

        // Default WING_SCOPED faculty from PARC cannot be scheduled in PIRC until explicitly shared
        $unsharedAttempt = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $pircDiv->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $pirc->id,
            'building_id' => $pircEzh->id,
            'room_id' => $pircRoom->id,
            'batch_display' => 'N-Exponents Beta',
            'short_class_label' => '12th NEET',
            'faculty_id' => $rsz->id,
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);
        $unsharedAttempt->assertStatus(422);

        // Once Academy Head / Primary Branch explicitly shares RSZ to PIRC, overlap still triggers 409 clash
        \App\Models\FacultyCampusAssignment::query()->updateOrCreate(
            ['faculty_id' => $rsz->id, 'campus_id' => $parc->id, 'division' => 'ALL'],
            ['is_primary' => true],
        );
        \App\Models\FacultyCampusAssignment::query()->updateOrCreate(
            ['faculty_id' => $rsz->id, 'campus_id' => $pirc->id, 'division' => 'ALL'],
            ['is_primary' => false],
        );

        // Now try overlapping PiRC slot for the exact same human RSZ (9322)
        $resClash = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $pircDiv->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $pirc->id,
            'building_id' => $pircEzh->id,
            'room_id' => $pircRoom->id,
            'batch_display' => 'N-Exponents Beta',
            'short_class_label' => '12th NEET',
            'faculty_id' => $rsz->id,
            'subject' => 'Biology',
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $resClash->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.has_clash', true)
            ->assertJsonPath('data.faculty_clashes.0.cross_campus', true)
            ->assertJsonPath('data.faculty_clashes.0.campus_code', 'PARC');

        // Publishing sends BOTH Web Push & WhatsApp alerts to RSZ
        $pubRes = $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => '2026-12-09',
            'stage' => PublicationStage::TARGET_5PM->value,
        ]);

        $pubRes->assertOk();
        $this->assertDatabaseHas('notification_logs', [
            'faculty_id' => $rsz->id,
            'channel' => NotificationChannel::WEB_PUSH->value,
            'event_type' => 'SCHEDULE_UPDATED',
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'faculty_id' => $rsz->id,
            'channel' => NotificationChannel::WHATSAPP->value,
            'event_type' => 'SCHEDULE_UPDATED',
        ]);
    }

    public function test_jpr_campus1_and_campus2_same_room_number_do_not_false_collide(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $jpr = Campus::query()->where('code', 'JPR')->firstOrFail();
        $c1 = Building::query()->where('campus_id', $jpr->id)->where('code', 'C1')->firstOrFail();
        $c2 = Building::query()->where('campus_id', $jpr->id)->where('code', 'C2')->firstOrFail();

        $rC1 = Room::query()->create(['campus_id' => $jpr->id, 'building_id' => $c1->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);
        $rC2 = Room::query()->create(['campus_id' => $jpr->id, 'building_id' => $c2->id, 'room_no' => '101', 'room_type' => 'CLASSROOM']);

        $fac1 = Faculty::query()->create(['emp_code' => '7001', 'faculty_code' => 'T1', 'name' => 'Teacher One', 'home_campus_id' => $jpr->id]);
        $fac2 = Faculty::query()->create(['emp_code' => '7002', 'faculty_code' => 'T2', 'name' => 'Teacher Two', 'home_campus_id' => $jpr->id]);

        $divJee = OcsDivision::query()->where('code', 'JPR_JEE')->firstOrFail();
        $divNeet = OcsDivision::query()->where('code', 'JPR_NEET')->firstOrFail();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $divJee->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $jpr->id,
            'building_id' => $c1->id,
            'room_id' => $rC1->id,
            'faculty_id' => $fac1->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:30',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $divNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $jpr->id,
            'building_id' => $c2->id,
            'room_id' => $rC2->id,
            'faculty_id' => $fac2->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:30',
        ])->assertCreated();
    }

    public function test_video_recording_credits_execution_campus(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $studioB = Building::query()->where('campus_id', $parc->id)->where('code', 'STUDIO')->firstOrFail();
        $studio1 = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $studioB->id, 'room_no' => 'STUDIO-1', 'room_type' => 'STUDIO']);

        $mkpc = Faculty::query()->create([
            'emp_code' => '8101',
            'faculty_code' => 'MKPC',
            'name' => 'Manoj Saini',
            'home_campus_id' => $pirc->id,
        ]);

        $parcDiv = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();

        // Unshared wing-scoped MKPC (PIRC) cannot be scheduled in PARC studio until explicitly shared
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $parc->id,
            'building_id' => $studioB->id,
            'room_id' => $studio1->id,
            'faculty_id' => $mkpc->id,
            'task_type' => TaskType::VIDEO_RECORDING->value,
            'execution_campus_id' => $parc->id,
            'start_time' => '09:00',
            'end_time' => '12:00',
        ])->assertStatus(422);

        // Share MKPC to PARC and verify studio recording credits execution campus PARC
        \App\Models\FacultyCampusAssignment::query()->updateOrCreate(
            ['faculty_id' => $mkpc->id, 'campus_id' => $pirc->id, 'division' => 'ALL'],
            ['is_primary' => true],
        );
        \App\Models\FacultyCampusAssignment::query()->updateOrCreate(
            ['faculty_id' => $mkpc->id, 'campus_id' => $parc->id, 'division' => 'ALL'],
            ['is_primary' => false],
        );

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $parc->id,
            'building_id' => $studioB->id,
            'room_id' => $studio1->id,
            'faculty_id' => $mkpc->id,
            'task_type' => TaskType::VIDEO_RECORDING->value,
            'execution_campus_id' => $parc->id,
            'start_time' => '09:00',
            'end_time' => '12:00',
        ])->assertCreated();

        $analytics = app(DutyHoursCalculatorService::class)->buildDailyAnalytics('2026-12-10');
        $parcSummary = collect($analytics['campus_summary'])->firstWhere('campus_code', 'PARC');
        $pircSummary = collect($analytics['campus_summary'])->firstWhere('campus_code', 'PIRC');

        $this->assertSame(1, $parcSummary['video_recordings']);
        $this->assertEquals(3.0, $parcSummary['credit_hours']);
        $this->assertSame(0, $pircSummary['video_recordings']);
    }

    public function test_ocs_matrix_supports_all_divisions_and_campus_filter(): void
    {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $jpr = Campus::query()->where('code', 'JPR')->firstOrFail();
        $b4 = Building::query()->where('campus_id', $parc->id)->where('code', 'B4')->firstOrFail();
        $c1 = Building::query()->where('campus_id', $jpr->id)->where('code', 'C1')->firstOrFail();

        $rParc = Room::query()->create(['campus_id' => $parc->id, 'building_id' => $b4->id, 'room_no' => 'B4-101', 'room_type' => 'CLASSROOM']);
        $rJpr = Room::query()->create(['campus_id' => $jpr->id, 'building_id' => $c1->id, 'room_no' => 'C1-201', 'room_type' => 'CLASSROOM']);

        $divParc = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $divJpr = OcsDivision::query()->where('code', 'JPR_JEE')->firstOrFail();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $divParc->id,
            'schedule_date' => '2026-12-11',
            'campus_id' => $parc->id,
            'building_id' => $b4->id,
            'room_id' => $rParc->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:30',
        ])->assertCreated();

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $divJpr->id,
            'schedule_date' => '2026-12-11',
            'campus_id' => $jpr->id,
            'building_id' => $c1->id,
            'room_id' => $rJpr->id,
            'task_type' => TaskType::OFFLINE_CLASS->value,
            'start_time' => '08:00',
            'end_time' => '09:30',
        ])->assertCreated();

        $allRes = $this->getJson('/api/v1/ocs/matrix?division_id=ALL&all=1&date=2026-12-11');
        $allRes->assertOk()
            ->assertJsonPath('data.division', null);
        $this->assertCount(2, $allRes->json('data.slots'));

        $parcOnlyRes = $this->getJson("/api/v1/ocs/matrix?division_id=ALL&all=1&campus_id={$parc->id}&date=2026-12-11");
        $parcOnlyRes->assertOk();
        $this->assertCount(1, $parcOnlyRes->json('data.slots'));
        $this->assertSame('PARC', $parcOnlyRes->json('data.slots.0.campus_code'));
    }
}
