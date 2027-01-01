<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MonitoringStatus;
use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\MonitoringLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\Room;
use App\Models\SchedulePublication;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OcsTextSetAndCloneTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Campus $parc;

    private Building $b5;

    private Room $room305;

    private Room $room306;

    private OcsDivision $parcNeet;

    private Faculty $rsz;

    private Faculty $srp;

    protected function setUp(): void
    {
        parent::setUp();
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->admin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->parcNeet = OcsDivision::query()->where('code', 'PARC_NEET')->firstOrFail();
        $this->b5 = Building::query()->where('campus_id', $this->parc->id)->where('code', 'B5')->firstOrFail();

        $this->room305 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => 'B5-305',
            'room_type' => 'CLASSROOM',
        ]);
        $this->room306 = Room::query()->create([
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_no' => 'B5-306',
            'room_type' => 'CLASSROOM',
        ]);

        $rszUser = new User([
            'name' => 'Rajendra Sewada',
            'email' => 'rsz@pcp.edu',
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
            'email' => 'rsz@pcp.edu',
            'home_campus_id' => $this->parc->id,
        ]);

        $srpUser = new User([
            'name' => 'Saindha Ram',
            'email' => 'srp@pcp.edu',
            'phone' => '9800008979',
            'password' => 'Pcp@2026',
        ]);
        $srpUser->role = UserRole::TEACHER;
        $srpUser->campus_id = $this->parc->id;
        $srpUser->save();

        $this->srp = Faculty::query()->create([
            'user_id' => $srpUser->id,
            'emp_code' => '8979',
            'faculty_code' => 'SRP',
            'name' => 'Saindha Ram',
            'subject' => 'Physics',
            'phone' => '9800008979',
            'email' => 'srp@pcp.edu',
            'home_campus_id' => $this->parc->id,
        ]);
    }

    public function test_admin_can_export_copy_clone_edit_in_text_editor_and_publish(): void
    {
        $this->travelTo(\Carbon\Carbon::create(2026, 12, 9, 10, 0, 0, 'Asia/Kolkata'));
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        // 1. Seed initial slot on 2026-12-09
        $createRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->room305->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => 'N-Striker Beta',
            'short_class_label' => 'Target NEET',
            'subject' => 'Biology',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ]);
        $createRes->assertCreated();
        $sourceSlotId = (int) $createRes->json('data.slot.id');

        // 2. Export 2026-12-09 set as editable text
        $exportRes = $this->getJson('/api/v1/ocs/text-set?schedule_date=2026-12-09&division_id='.$this->parcNeet->id);
        $exportRes->assertOk()
            ->assertJsonPath('data.slots_count', 1);
        $exportedText = (string) $exportRes->json('data.text');
        $this->assertStringContainsString("08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | N-Striker Beta | Target NEET | Biology | PARC | #{$sourceSlotId}", $exportedText);

        // 3. Clone 2026-12-09 -> 2026-12-10 as DRAFT without mutating 2026-12-09
        $cloneRes = $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => '2026-12-09',
            'target_date' => '2026-12-10',
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'REPLACE_SCOPE',
        ]);
        $cloneRes->assertOk()
            ->assertJsonPath('data.created_count', 1);

        $clonedSlot = OcsSlot::query()->whereDate('schedule_date', '2026-12-10')->firstOrFail();
        $this->assertSame(ScheduleStatus::DRAFT, $clonedSlot->status);
        $this->assertSame('CLONED_SET', $clonedSlot->source);
        $this->assertDatabaseHas('faculty_dpr_tasks', [
            'ocs_slot_id' => $clonedSlot->id,
            'status' => ScheduleStatus::DRAFT->value,
        ]);

        // 4. Take copied text from 2026-12-09, edit lines (change teacher/batch + add new slot),
        // dry-run validate on 2026-12-10, then save & publish directly to TARGET_5PM!
        $editedText = implode("\n", [
            '# Edited in external text editor before applying to 2026-12-10',
            "08:00-09:20 | PARC_NEET | B5 | B5-305 | SRP | OFFLINE_CLASS | N-Striker Revised | Target NEET | Physics | PARC | #{$sourceSlotId}",
            '09:30-11:00 | PARC_NEET | B5 | B5-306 | RSZ | OFFLINE_CLASS | N-Exponents Alpha | 12th NEET | Biology | PARC',
        ]);

        $dryRes = $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-10',
            'raw_text' => $editedText,
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'REPLACE_SCOPE',
            'dry_run' => true,
        ]);
        $dryRes->assertOk()
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.to_create', 2)
            ->assertJsonPath('data.to_update', 0)
            ->assertJsonPath('data.to_remove', 1);

        // 5. Source date 2026-12-09 must still have original RSZ slot untouched
        $this->assertDatabaseHas('ocs_slots', [
            'id' => $sourceSlotId,
            'faculty_id' => $this->rsz->id,
            'subject' => 'Biology',
        ]);

        // 6. Apply changes and publish 2026-12-10 immediately
        $applyRes = $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-10',
            'raw_text' => $editedText,
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'REPLACE_SCOPE',
            'dry_run' => false,
            'publish_stage' => PublicationStage::TARGET_5PM->value,
        ]);
        $applyRes->assertOk()
            ->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.removed_count', 1)
            ->assertJsonPath('data.publication.stage', PublicationStage::TARGET_5PM->value)
            ->assertJsonPath('data.publication.slots_count', 2);

        // Source slot 2026-12-09 still untouched even though text had #sourceSlotId
        $this->assertDatabaseHas('ocs_slots', [
            'id' => $sourceSlotId,
            'faculty_id' => $this->rsz->id,
            'batch_display' => 'N-Striker Beta',
        ]);

        // 2026-12-10 slots published & synced to DPR
        $dec10Slots = OcsSlot::query()->whereDate('schedule_date', '2026-12-10')->orderBy('start_time')->get();
        $this->assertCount(2, $dec10Slots);
        $this->assertSame(ScheduleStatus::PUBLISHED, $dec10Slots[0]->status);
        $this->assertSame($this->srp->id, $dec10Slots[0]->faculty_id);
        $this->assertSame('N-Striker Revised', $dec10Slots[0]->batch_display);
        $this->assertSame($this->rsz->id, $dec10Slots[1]->faculty_id);
        $this->assertNotNull(SchedulePublication::query()->whereDate('schedule_date', '2026-12-10')->first());
    }

    public function test_text_set_validates_syntax_protects_logged_slots_and_updates_in_place(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 9, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

        $slotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcNeet->id,
            'schedule_date' => '2026-12-09',
            'campus_id' => $this->parc->id,
            'building_id' => $this->b5->id,
            'room_id' => $this->room305->id,
            'faculty_id' => $this->rsz->id,
            'batch_display' => 'Original Batch',
            'short_class_label' => '11th NEET',
            'subject' => 'Biology',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertCreated();

        $slotId = (int) $slotRes->json('data.slot.id');
        $dprTask = FacultyDprTask::query()->where('ocs_slot_id', $slotId)->firstOrFail();

        MonitoringLog::query()->create([
            'dpr_task_id' => $dprTask->id,
            'logged_by_user_id' => $this->admin->id,
            'status' => MonitoringStatus::HELD->value,
        ]);

        // Bad line returns 422
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-09',
            'raw_text' => '08:00-09:20 | PARC_NEET | B5 | UNKNOWN_ROOM | RSZ | OFFLINE_CLASS',
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'MERGE_LINES',
        ])->assertStatus(422);

        // Trying to wipe a logged slot with REPLACE_SCOPE without referencing #slotId returns 422
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-09',
            'raw_text' => '10:00-11:00 | PARC_NEET | B5 | B5-306 | SRP | OFFLINE_CLASS | Batch X | 12th NEET | Physics | PARC',
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'REPLACE_SCOPE',
        ])->assertStatus(422);

        // Referencing #slotId updates in place and keeps MonitoringLog intact!
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-09',
            'raw_text' => "08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | Updated Batch | 11th NEET | Zoology | PARC | #{$slotId}",
            'ocs_division_id' => $this->parcNeet->id,
            'mode' => 'REPLACE_SCOPE',
        ])->assertOk()
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.removed_count', 0);

        $this->assertDatabaseHas('ocs_slots', [
            'id' => $slotId,
            'batch_display' => 'Updated Batch',
            'subject' => 'Zoology',
        ]);
        $this->assertDatabaseHas('monitoring_logs', ['dpr_task_id' => $dprTask->id]);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_clone_set_and_apply_text_set_block_started_slots_even_with_force_override(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 9, 7, 0, 0, 'Asia/Kolkata'));
        try {
            Sanctum::actingAs($this->admin, [UserRole::ADMIN_HEAD->value]);

            $morning = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-09',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->room305->id,
                'faculty_id' => $this->rsz->id,
                'batch_display' => 'Morning Batch',
                'short_class_label' => '11th NEET',
                'subject' => 'Biology',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '08:00',
                'end_time' => '09:20',
            ])->assertCreated();
            $morningId = (int) $morning->json('data.slot.id');

            $afternoon = $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-09',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->room306->id,
                'faculty_id' => $this->srp->id,
                'batch_display' => 'Afternoon Batch',
                'subject' => 'Physics',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '14:00',
                'end_time' => '15:20',
            ])->assertCreated();
            $afternoonId = (int) $afternoon->json('data.slot.id');

            $this->postJson('/api/v1/ocs/slots', [
                'ocs_division_id' => $this->parcNeet->id,
                'schedule_date' => '2026-12-10',
                'campus_id' => $this->parc->id,
                'building_id' => $this->b5->id,
                'room_id' => $this->room305->id,
                'faculty_id' => $this->rsz->id,
                'batch_display' => 'Source Batch',
                'subject' => 'Biology',
                'task_type' => 'OFFLINE_CLASS',
                'start_time' => '08:00',
                'end_time' => '09:20',
            ])->assertCreated();

            // Advance clock past morning class start (10:00 IST)
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 9, 10, 0, 0, 'Asia/Kolkata'));

            // cloneSet REPLACE_SCOPE must reject replacing started morning slot even with force_replace_logged = true
            $this->postJson('/api/v1/ocs/clone-set', [
                'source_date' => '2026-12-10',
                'target_date' => '2026-12-09',
                'ocs_division_id' => $this->parcNeet->id,
                'mode' => 'REPLACE_SCOPE',
                'force_replace_logged' => true,
            ])->assertStatus(422);

            // applyTextSet REPLACE_SCOPE removing started morning slot must reject
            $this->postJson('/api/v1/ocs/apply-text-set', [
                'target_date' => '2026-12-09',
                'raw_text' => "14:00-15:20 | PARC_NEET | B5 | B5-306 | SRP | OFFLINE_CLASS | Afternoon Revised | 12th NEET | Physics | PARC | #{$afternoonId}",
                'ocs_division_id' => $this->parcNeet->id,
                'mode' => 'REPLACE_SCOPE',
                'force_replace_logged' => true,
            ])->assertStatus(422);

            // applyTextSet modifying started morning slot must reject
            $this->postJson('/api/v1/ocs/apply-text-set', [
                'target_date' => '2026-12-09',
                'raw_text' => implode("\n", [
                    "08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | Morning Altered | 11th NEET | Biology | PARC | #{$morningId}",
                    "14:00-15:20 | PARC_NEET | B5 | B5-306 | SRP | OFFLINE_CLASS | Afternoon Batch | 12th NEET | Physics | PARC | #{$afternoonId}",
                ]),
                'ocs_division_id' => $this->parcNeet->id,
                'mode' => 'REPLACE_SCOPE',
            ])->assertStatus(422);

            // Leaving started morning slot untouched while editing upcoming afternoon slot succeeds
            $this->postJson('/api/v1/ocs/apply-text-set', [
                'target_date' => '2026-12-09',
                'raw_text' => implode("\n", [
                    "08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | Morning Batch | 11th NEET | Biology | PARC | #{$morningId}",
                    "14:00-15:20 | PARC_NEET | B5 | B5-306 | SRP | OFFLINE_CLASS | Afternoon Updated | 12th NEET | Physics | PARC | #{$afternoonId}",
                ]),
                'ocs_division_id' => $this->parcNeet->id,
                'mode' => 'REPLACE_SCOPE',
            ])->assertOk()
                ->assertJsonPath('data.updated_count', 2)
                ->assertJsonPath('data.removed_count', 0);

            $this->assertDatabaseHas('ocs_slots', ['id' => $morningId, 'batch_display' => 'Morning Batch']);
            $this->assertDatabaseHas('ocs_slots', ['id' => $afternoonId, 'batch_display' => 'Afternoon Updated']);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_role_gates_allow_scheduler_draft_edit_and_restrict_publish_to_admin(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 9, 9, 0, 0, 'Asia/Kolkata'));
        try {
        $teacher = User::query()->findOrFail($this->rsz->user_id);
        Sanctum::actingAs($teacher, [UserRole::TEACHER->value]);
        $this->getJson('/api/v1/ocs/text-set?schedule_date=2026-12-09')->assertStatus(403);
        $this->postJson('/api/v1/ocs/clone-set', [
            'source_date' => '2026-12-09',
            'target_date' => '2026-12-10',
        ])->assertStatus(403);

        $scheduler = new User([
            'name' => 'Timetable Scheduler',
            'email' => 'sched.test@pcp.edu',
            'password' => 'Pcp@2026',
        ]);
        $scheduler->role = UserRole::SCHEDULER;
        $scheduler->campus_id = $this->parc->id;
        $scheduler->permissions = ['ocs_scheduler'];
        $scheduler->save();

        Sanctum::actingAs($scheduler, [UserRole::SCHEDULER->value]);

        // Scheduler CAN save draft via text editor
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-11',
            'raw_text' => '08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | N-Draft | 11th NEET | Biology | PARC',
            'mode' => 'MERGE_LINES',
        ])->assertOk()
            ->assertJsonPath('data.created_count', 1);

        // Non-admin scheduler CANNOT bypass Admin Head publish gate
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-11',
            'raw_text' => '08:00-09:20 | PARC_NEET | B5 | B5-305 | RSZ | OFFLINE_CLASS | N-Draft | 11th NEET | Biology | PARC',
            'mode' => 'MERGE_LINES',
            'publish_stage' => PublicationStage::TARGET_5PM->value,
        ])->assertStatus(403);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }
}
