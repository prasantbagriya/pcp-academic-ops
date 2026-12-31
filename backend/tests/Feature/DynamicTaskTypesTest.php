<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\OcsDivision;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DynamicTaskTypesTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $scheduler;

    private Campus $parc;

    private OcsDivision $parcDiv;

    private Building $parcBld;

    private Room $parcRoom;

    private Faculty $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kolkata'));

        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();

        $this->superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $this->parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $this->parcDiv = OcsDivision::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->parcBld = Building::query()->where('campus_id', $this->parc->id)->firstOrFail();
        $this->parcRoom = Room::query()->firstOrCreate(
            ['building_id' => $this->parcBld->id, 'room_no' => 'PARC-TT-101'],
            ['campus_id' => $this->parc->id, 'room_type' => 'CLASSROOM', 'floor_number' => 1, 'floor_label' => '1st Floor', 'is_active' => true],
        );

        $this->scheduler = new User([
            'name' => 'Task Type Test Scheduler',
            'email' => 'tt.scheduler@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $this->scheduler->role = UserRole::SCHEDULER;
        $this->scheduler->campus_id = $this->parc->id;
        $this->scheduler->is_active = true;
        $this->scheduler->permissions = ['ocs_scheduler', 'faculty_dpr', 'reports_all_faculty', 'audit_alerts'];
        $this->scheduler->save();

        $facUser = new User([
            'name' => 'Dynamic Task Teacher',
            'email' => 'dyn.teacher@pcp.edu',
            'password' => 'Secret#1234',
        ]);
        $facUser->role = UserRole::TEACHER;
        $facUser->campus_id = $this->parc->id;
        $facUser->is_active = true;
        $facUser->permissions = ['teacher_portal', 'reports_self'];
        $facUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $facUser->id,
            'faculty_code' => 'DYN1',
            'name' => 'Dynamic Task Teacher',
            'subject' => 'Physics',
            'home_campus_id' => $this->parc->id,
            'visibility_mode' => 'GLOBAL',
            'min_daily_duty_minutes' => 240,
            'monitoring_enabled' => true,
        ]);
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

    public function test_default_task_types_include_class_recording_smtp_ajc_tpf_and_only_super_admin_can_manage_them(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $boot = $this->getJson('/api/v1/meta/bootstrap')->assertStatus(200);
        $codes = collect($boot->json('data.task_types'))->pluck('code')->all();
        $namesByCode = collect($boot->json('data.task_types'))->pluck('name', 'code')->all();

        foreach (['OFFLINE_CLASS', 'VIDEO_RECORDING', 'SMTP', 'AJC', 'TPF', 'DOUBT_CLEARING', 'SMDP', 'LUNCH_BREAK'] as $expectedCode) {
            $this->assertContains($expectedCode, $codes);
        }
        $this->assertSame('Class', $namesByCode['OFFLINE_CLASS']);
        $this->assertSame('Recording', $namesByCode['VIDEO_RECORDING']);
        $this->assertSame('SMTP', $namesByCode['SMTP']);
        $this->assertSame('AJC', $namesByCode['AJC']);
        $this->assertSame('TPF', $namesByCode['TPF']);

        // Non-Super-Admin cannot create/edit/delete Task Types even with user_access_management edge grant
        $this->scheduler->permissions = ['ocs_scheduler', 'user_access_management'];
        $this->scheduler->save();

        Sanctum::actingAs($this->scheduler);
        $this->postJson('/api/v1/ocs/task-types', [
            'code' => 'NOPE_TASK',
            'name' => 'Unauthorized Type',
        ])->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);

        // Super Admin creates and then deletes an unused custom task type cleanly
        $createRes = $this->postJson('/api/v1/ocs/task-types', [
            'code' => 'MENTOR_SESSION',
            'name' => 'Mentorship Session',
            'description' => 'Student 1-on-1 mentoring review',
            'scope' => 'ALL',
            'counts_toward_duty_hours' => true,
            'occupies_room' => true,
            'is_batch_conflict_eligible' => false,
            'priority_rank' => 83,
            'sort_order' => 15,
        ])->assertStatus(201);

        $ttId = (int) $createRes->json('data.task_type.id');
        $this->assertSame('MENTOR_SESSION', $createRes->json('data.task_type.code'));

        // Core system task type cannot be deleted
        $coreClass = TaskTypeOption::query()->where('code', 'OFFLINE_CLASS')->firstOrFail();
        $this->deleteJson(
            "/api/v1/ocs/task-types/{$coreClass->id}",
            $this->issueActionOtp('DELETE', 'TASK_TYPE', $coreClass->id, $this->superAdmin),
        )->assertStatus(422);

        // Unused custom task type deletes cleanly
        $delRes = $this->deleteJson(
            "/api/v1/ocs/task-types/{$ttId}",
            $this->issueActionOtp('DELETE', 'TASK_TYPE', $ttId, $this->superAdmin),
        )->assertStatus(200);
        $this->assertFalse((bool) $delRes->json('archived'));
        $this->assertNull(TaskTypeOption::query()->find($ttId));
    }

    public function test_smtp_ajc_tpf_and_custom_task_types_work_across_ocs_dpr_analytics_reports_teacher_pdf_and_text_set(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->superAdmin);

        $customRes = $this->postJson('/api/v1/ocs/task-types', [
            'code' => 'MENTOR_HOUR',
            'name' => 'Mentorship Hour',
            'description' => 'Academic mentorship session',
            'scope' => 'ALL',
            'color' => '#CCFBF1',
            'counts_toward_duty_hours' => true,
            'occupies_room' => true,
            'is_batch_conflict_eligible' => false,
            'priority_rank' => 84,
            'sort_order' => 12,
        ])->assertStatus(201);
        $customId = (int) $customRes->json('data.task_type.id');
        $this->assertSame('#CCFBF1', $customRes->json('data.task_type.color'));

        // Reject non-hex color formats cleanly
        $this->putJson("/api/v1/ocs/task-types/{$customId}", [
            'color' => 'not-a-hex',
        ])->assertStatus(422);

        // 1. Schedule OCS Matrix slots using SMTP & AJC
        $smtpSlotRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->faculty->id,
            'subject' => 'Physics',
            'task_type' => 'SMTP',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(201);
        $smtpSlotId = (int) $smtpSlotRes->json('data.slot.id');

        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->faculty->id,
            'subject' => 'Physics',
            'task_type' => 'AJC',
            'start_time' => '09:30',
            'end_time' => '10:30',
        ])->assertStatus(201);

        // 2. Schedule DPR duty tasks using TPF and custom MENTOR_HOUR
        $this->postJson("/api/v1/faculty/{$this->faculty->id}/dpr-tasks", [
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'task_type' => 'TPF',
            'start_time' => '10:40',
            'end_time' => '11:40',
            'batch_display' => 'Test Paper Factory Duty',
        ])->assertStatus(201);

        $this->postJson("/api/v1/faculty/{$this->faculty->id}/dpr-tasks", [
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'task_type' => 'MENTOR_HOUR',
            'start_time' => '11:50',
            'end_time' => '12:50',
            'batch_display' => 'Batch A Mentoring',
        ])->assertStatus(201);

        // 3. OCS Matrix & DPR views return cleanly with labels
        $matrix = $this->getJson("/api/v1/ocs/matrix?date=2026-12-10&division_id={$this->parcDiv->id}")->assertStatus(200);
        $slotTypes = collect($matrix->json('data.slots'))->pluck('task_type')->all();
        $slotColorsByType = collect($matrix->json('data.slots'))->pluck('task_color', 'task_type')->all();
        $this->assertContains('SMTP', $slotTypes);
        $this->assertContains('AJC', $slotTypes);
        $this->assertSame('#DDF4FF', $slotColorsByType['SMTP']);
        $this->assertSame('#EFE4FF', $slotColorsByType['AJC']);

        $dpr = $this->getJson("/api/v1/faculty/{$this->faculty->id}/dpr?date=2026-12-10")->assertStatus(200);
        $dprLabels = collect($dpr->json('data.tasks'))->pluck('task_label', 'task_type')->all();
        $dprColors = collect($dpr->json('data.tasks'))->pluck('task_color', 'task_type')->all();
        $this->assertSame('SMTP', $dprLabels['SMTP']);
        $this->assertSame('AJC', $dprLabels['AJC']);
        $this->assertSame('TPF', $dprLabels['TPF']);
        $this->assertSame('Mentorship Hour', $dprLabels['MENTOR_HOUR']);
        $this->assertSame('#CCFBF1', $dprColors['MENTOR_HOUR']);

        // 4. Analytics daily tracks dynamic task_breakdown_hours keys cleanly
        $analytics = $this->getJson('/api/v1/analytics/daily?date=2026-12-10')->assertStatus(200);
        $breakdown = $analytics->json('data.task_breakdown_hours');
        $this->assertArrayHasKey('SMTP', $breakdown);
        $this->assertArrayHasKey('AJC', $breakdown);
        $this->assertArrayHasKey('TPF', $breakdown);
        $this->assertArrayHasKey('MENTOR_HOUR', $breakdown);
        $this->assertGreaterThan(0, $breakdown['SMTP']);
        $this->assertGreaterThan(0, $breakdown['MENTOR_HOUR']);

        // 5. Reports Overview (explicit include_drafts=1 preview for unpublished OCS slots) & Teacher Schedule + PDF render without enum failures
        $report = $this->getJson('/api/v1/reports/overview?preset=daily&date=2026-12-10&include_drafts=1')->assertStatus(200);
        $visTypes = collect($report->json('data.visual_series.task_type_breakdown'))->pluck('label', 'task_type')->all();
        $this->assertSame('Mentorship Hour', $visTypes['MENTOR_HOUR']);

        $this->get("/api/v1/teacher/report-pdf?faculty_id={$this->faculty->id}&date=2026-12-10&from=2026-12-10&to=2026-12-10")
            ->assertStatus(200);

        // 6. Schedule Text Set accepts SMTP and custom MENTOR_HOUR cleanly
        $textSetLine = "14:00-15:00 | {$this->parcDiv->code} | {$this->parcBld->code} | {$this->parcRoom->room_no} | {$this->faculty->faculty_code} | MENTOR_HOUR | Custom Group | Common | Physics | {$this->parc->code}";
        $this->postJson('/api/v1/ocs/apply-text-set', [
            'target_date' => '2026-12-10',
            'ocs_division_id' => $this->parcDiv->id,
            'mode' => 'MERGE_LINES',
            'raw_text' => $textSetLine,
        ])->assertStatus(200);

        // 7. Deleting a USED task type safely archives it (non-destructive!) and editing existing slots still succeeds
        $archRes = $this->deleteJson(
            "/api/v1/ocs/task-types/{$customId}",
            $this->issueActionOtp('DELETE', 'TASK_TYPE', $customId, $this->superAdmin),
        )->assertStatus(200);
        $this->assertTrue((bool) $archRes->json('archived'));
        $this->assertFalse((bool) TaskTypeOption::query()->findOrFail($customId)->is_active);

        // Editing an existing SMTP slot updates cleanly
        $this->putJson("/api/v1/ocs/slots/{$smtpSlotId}", [
            'ocs_division_id' => $this->parcDiv->id,
            'schedule_date' => '2026-12-10',
            'campus_id' => $this->parc->id,
            'building_id' => $this->parcBld->id,
            'room_id' => $this->parcRoom->id,
            'faculty_id' => $this->faculty->id,
            'subject' => 'Physics Updated',
            'task_type' => 'SMTP',
            'start_time' => '08:00',
            'end_time' => '09:20',
        ])->assertStatus(200);
        } finally {
            Carbon::setTestNow();
        }
    }
}
