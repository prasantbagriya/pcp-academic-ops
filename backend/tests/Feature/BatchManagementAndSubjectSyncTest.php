<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use App\Support\RoomFloorResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class BatchManagementAndSubjectSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private Campus $pirc;

    private OcsDivision $parcNeet;

    private OcsDivision $pircJee;

    private Building $b5;

    private Room $room305;

    private Faculty $bioFac;

    private Faculty $phyFac;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();
        $this->parcNeet = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $this->pircJee = OcsDivision::query()->where('code', 'PIRC_JEE')->firstOrFail();
        $this->b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();

        $fl = RoomFloorResolver::resolve('B5', 'B5-305');
        $this->room305 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => 'B5-305',
            'room_type' => 'CLASSROOM',
            'floor_number' => $fl['floor_number'],
            'floor_label' => $fl['floor_label'],
        ]);

        $bioUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz.batch@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $bioUser->role = UserRole::TEACHER;
        $bioUser->campus_id = $this->parc->id;
        $bioUser->save();

        $this->bioFac = Faculty::query()->create([
            'user_id' => $bioUser->id,
            'emp_code' => '9322',
            'faculty_code' => 'RSZ',
            'name' => 'Rajendra Sewada',
            'subject' => 'Biology',
            'home_campus_id' => $this->parc->id,
        ]);

        $phyUser = new User([
            'name' => 'Saindha Ram',
            'email' => 'srp.batch@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $phyUser->role = UserRole::TEACHER;
        $phyUser->campus_id = $this->parc->id;
        $phyUser->save();

        $this->phyFac = Faculty::query()->create([
            'user_id' => $phyUser->id,
            'emp_code' => '8979',
            'faculty_code' => 'SRP',
            'name' => 'Saindha Ram',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    public function test_admin_can_create_manage_batches_with_division_placement_and_sync_slot_subject_on_teacher_change(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 8, 12, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        // Mismatched Campus vs Division fails cleanly
        $this->postJson('/api/v1/ocs/batches', [
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->pircJee->id,
            'name' => 'Invalid Cross Batch',
            'short_class_label' => 'XI-JEE',
        ])->assertStatus(422);

        // Create batch under PaRC NEET
        $batchRes = $this->postJson('/api/v1/ocs/batches', [
            'campus_id' => $this->parc->id,
            'ocs_division_id' => $this->parcNeet->id,
            'name' => 'N-Exponents Alpha (HM)',
            'short_class_label' => 'XIII-NEET HM',
        ])->assertCreated();
        $batchId = (int) $batchRes->json('data.batch.id');

        // Unused batch can be created & deleted directly
        $tempBatchRes = $this->postJson('/api/v1/ocs/batches', [
            'ocs_division_id' => $this->parcNeet->id,
            'name' => 'Temporary Batch',
            'short_class_label' => '11th NEET',
        ])->assertCreated();
        $tempBatchId = (int) $tempBatchRes->json('data.batch.id');
        $this->deleteJson(
            "/api/v1/ocs/batches/{$tempBatchId}",
            $this->issueActionOtp('DELETE', 'BATCH', $tempBatchId, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', false);

        // Create slot referencing batch_id and RSZ without manually typing subject -> gets Biology + batch labels
        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->room305->id,
            'batch_id' => $batchId,
            'faculty_id' => $this->bioFac->id,
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        $slotId = (int) $slotRes->json('data.slot.id');
        $this->assertSame('Biology', $slotRes->json('data.slot.subject'));
        $this->assertSame('N-Exponents Alpha (HM)', $slotRes->json('data.slot.batch_display'));
        $this->assertSame('XIII-NEET HM', $slotRes->json('data.slot.short_class_label'));

        // Switch teacher to SRP (Physics) even if stale subject 'Biology' remained -> auto switches to Physics!
        $updateRes = $this->putJson("/api/v1/ocs/slots/{$slotId}", [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->room305->id,
            'batch_id' => $batchId,
            'faculty_id' => $this->phyFac->id,
            'subject' => 'Biology',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertOk();

        $this->assertSame('Physics', $updateRes->json('data.slot.subject'));
        $this->assertDatabaseHas('faculty_dpr_tasks', [
            'ocs_slot_id' => $slotId,
            'faculty_id' => $this->phyFac->id,
            'subject' => 'Physics',
        ]);

        // Text Editor faculty swap from SRP -> RSZ keeps old Physics cell -> auto-switches to Biology!
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-09',
            'raw_text' => "08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | N-Exponents Alpha (HM) | XIII-NEET HM | Physics | PARC | #{$slotId}",
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'MERGE_LINES',
        ])->assertOk();

        $this->assertDatabaseHas('ocs_slots', [
            'id' => $slotId,
            'faculty_id' => $this->bioFac->id,
            'subject' => 'Biology',
        ]);

        // Renaming Batch updates linked OCS slot display label cleanly
        $this->putJson("/api/v1/ocs/batches/{$batchId}", [
            'name' => 'N-Exponents Alpha (Renamed)',
            'short_class_label' => 'XIII-NEET-R',
        ])->assertOk();

        $this->assertDatabaseHas('ocs_slots', [
            'id' => $slotId,
            'batch_id' => $batchId,
            'batch_display' => 'N-Exponents Alpha (Renamed)',
            'short_class_label' => 'XIII-NEET-R',
        ]);

        // Used batch archives safely instead of breaking foreign keys
        $this->deleteJson(
            "/api/v1/ocs/batches/{$batchId}",
            $this->issueActionOtp('DELETE', 'BATCH', $batchId, $this->admin),
        )
            ->assertOk()
            ->assertJsonPath('archived', true);
        $this->assertFalse((bool) Batch::query()->findOrFail($batchId)->is_active);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_teacher_cannot_access_batch_management_endpoints(): void
    {
        $teacher = User::query()->findOrFail($this->bioFac->user_id);
        Sanctum::actingAs($teacher, [UserRole::TEACHER->value]);

        $this->getJson('/api/v1/ocs/batches')->assertStatus(403);
        $this->postJson('/api/v1/ocs/batches', [
            'ocs_division_id' => $this->parcNeet->id,
            'name' => 'Blocked',
            'short_class_label' => '11th',
        ])->assertStatus(403);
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
}
