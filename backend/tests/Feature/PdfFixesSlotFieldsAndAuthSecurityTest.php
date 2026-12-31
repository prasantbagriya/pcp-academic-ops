<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyDprTask;
use App\Models\NotificationLog;
use App\Models\OcsDivision;
use App\Models\OcsSlot;
use App\Models\OperationalPolicy;
use App\Models\Room;
use App\Models\TaskTypeOption;
use App\Models\User;
use App\Services\TeacherReportPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PdfFixesSlotFieldsAndAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private Building $building;

    private Room $room;

    private OcsDivision $division;

    private Batch $batch;

    private User $admin;

    private User $teacherUser;

    private Faculty $faculty;

    private Faculty $substituteFaculty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->campus = Campus::query()->create([
            'code' => 'PARC',
            'name' => 'PCP PaRC Campus',
            'short_name' => 'PaRC',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->building = Building::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'B5',
            'name' => 'Block 5',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->room = Room::query()->create([
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_no' => '305',
            'room_type' => 'CLASSROOM',
            'is_active' => true,
        ]);

        $this->division = OcsDivision::query()->create([
            'campus_id' => $this->campus->id,
            'code' => 'PARC_NEET',
            'name' => 'PaRC NEET',
            'stream' => 'NEET',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->batch = Batch::query()->create([
            'campus_id' => $this->campus->id,
            'ocs_division_id' => $this->division->id,
            'code' => 'ALPHA',
            'name' => 'N-Alpha EM',
            'short_class_label' => '12th NEET',
            'coordinator_name' => 'Mr. R. Sharma',
            'coordinator_phone' => '9829011223',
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

        $this->teacherUser = new User([
            'name' => 'Dr. RSZ',
            'email' => 'rsz@pcp.edu',
            'password' => Hash::make('Teacher@123'),
        ]);
        $this->teacherUser->role = UserRole::TEACHER;
        $this->teacherUser->campus_id = $this->campus->id;
        $this->teacherUser->is_active = true;
        $this->teacherUser->save();

        $this->faculty = Faculty::query()->create([
            'user_id' => $this->teacherUser->id,
            'faculty_code' => 'RSZ',
            'emp_code' => '9322',
            'name' => 'Dr. RSZ',
            'subject' => 'Zoology',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'is_active' => true,
        ]);

        $this->substituteFaculty = Faculty::query()->create([
            'faculty_code' => 'MKPC',
            'emp_code' => '9323',
            'name' => 'Prof. MKPC',
            'subject' => 'Physics',
            'home_campus_id' => $this->campus->id,
            'visibility_mode' => 'WING_SCOPED',
            'min_daily_duty_minutes' => 480,
            'is_active' => true,
        ]);
    }

    public function test_task_type_scopes_match_ocs_and_dpr_boundaries(): void
    {
        TaskTypeOption::flushCache();
        TaskTypeOption::ensureDefaults();

        $this->assertSame('OCS', TaskTypeOption::query()->where('code', 'OFFLINE_CLASS')->value('scope'));
        $this->assertSame('ALL', TaskTypeOption::query()->where('code', 'OTHER_DUTY')->value('scope'));
        $this->assertSame('ALL', TaskTypeOption::query()->where('code', 'DOUBT_CLEARING')->value('scope'));
        $this->assertSame('ALL', TaskTypeOption::query()->where('code', 'SMDP')->value('scope'));

        $ocsCodes = TaskTypeOption::activeCodes('OCS');
        $dprCodes = TaskTypeOption::activeCodes('DPR');

        $this->assertContains('OFFLINE_CLASS', $ocsCodes);
        $this->assertContains('DOUBT_CLEARING', $ocsCodes);
        $this->assertContains('OTHER_DUTY', $ocsCodes);
        $this->assertContains('SMDP', $ocsCodes);
        $this->assertNotContains('OFFLINE_CLASS', $dprCodes);
        $this->assertContains('DOUBT_CLEARING', $dprCodes);
        $this->assertContains('OTHER_DUTY', $dprCodes);
    }

    public function test_teacher_report_and_daily_card_show_pure_class_minutes_and_overhaul_fields(): void
    {
        $date = '2026-12-15';
        $tasksSpec = [
            ['08:00:00', '09:20:00', 80, 'OFFLINE_CLASS', 'Zoology', 'Cell Biology L-1'],
            ['13:00:00', '13:40:00', 40, 'LUNCH_BREAK', null, null],
            ['15:00:00', '16:00:00', 60, 'OFFLINE_CLASS', 'Zoology', 'Genetics L-2'],
            ['16:00:00', '17:30:00', 90, 'DOUBT_CLEARING', 'Botany', null],
            ['17:35:00', '18:00:00', 25, 'OTHER_DUTY', 'Zoology', null],
            ['18:10:00', '19:05:00', 55, 'SMDP', 'Zoology', null],
        ];
        // Reportable sum: 80 + 60 + 90 + 25 + 55 = 310m = 5.17h (gaps 5m + 10m must NOT leak into teacher PDF)
        // Continuous stretch: 15:00–17:30 + 5m gap + 17:35–18:00 = 180m; wait let's check 15:00–19:05 has 10m gap at 18:00–18:10 so only > 180m triggers when gap < 10m.
        // Add a 19:05–19:30 slot (no gap) -> 18:10–19:30 is 80m; let's check continuous stretch explicitly below.

        foreach ($tasksSpec as [$start, $end, $dur, $type, $subj, $topic]) {
            FacultyDprTask::query()->create([
                'schedule_date' => $date,
                'faculty_id' => $this->faculty->id,
                'substitute_faculty_id' => $type === 'DOUBT_CLEARING' ? $this->substituteFaculty->id : null,
                'campus_id' => $this->campus->id,
                'credit_campus_id' => $this->campus->id,
                'building_id' => $this->building->id,
                'room_id' => $type === 'LUNCH_BREAK' ? null : $this->room->id,
                'batch_id' => $type === 'LUNCH_BREAK' ? null : $this->batch->id,
                'batch_display' => $type === 'LUNCH_BREAK' ? 'Lunch Break' : $this->batch->name,
                'short_class_label' => $type === 'LUNCH_BREAK' ? 'LUNCH' : '12th NEET',
                'subject' => $subj,
                'topic_name' => $topic,
                'task_type' => $type,
                'is_self_study' => $type === 'OTHER_DUTY',
                'start_time' => $start,
                'end_time' => $end,
                'duration_minutes' => $dur,
                'status' => 'DRAFT',
                'last_published_changed_at' => $type === 'SMDP' ? now() : null,
                'source' => 'OCS_GRID',
            ]);
        }

        $service = app(TeacherReportPdfService::class);
        $adminData = $service->buildReportData($this->faculty, $date, null, null, false, 'timetable_daily');
        $teacherData = $service->buildReportData($this->faculty, $date, null, null, true, 'timetable_daily');

        $this->assertSame(310, $adminData['daily_summary']['effective_duty_minutes']);
        $this->assertSame(5.17, $adminData['daily_summary']['effective_duty_hours']);
        // Unpublished DRAFT tasks must NOT leak into teacher self-view daily_summary.
        $this->assertNull($teacherData['daily_summary']);
        $this->assertSame(310, $adminData['daily_pattern']['pure_class_minutes']);
        $this->assertFalse($adminData['show_emp_in_pdf']);
        $this->assertStringContainsString('Class 2', $adminData['daily_pattern']['period_breakdown']);
        $this->assertStringContainsString('DC 1', $adminData['daily_pattern']['period_breakdown']);
        $this->assertStringContainsString('Other 2', $adminData['daily_pattern']['period_breakdown']);
        $this->assertNotEmpty($adminData['abbreviation_legend']);

        $timeline = collect($adminData['daily_timeline_items']);
        $freeRows = $timeline->where('kind', 'FREE')->values();
        $this->assertGreaterThanOrEqual(2, $freeRows->count());
        $this->assertSame('09:20', $freeRows[0]['start_time']);
        $this->assertSame('13:00', $freeRows[0]['end_time']);
        $this->assertSame('13:40', $freeRows[1]['start_time']);
        $this->assertSame('15:00', $freeRows[1]['end_time']);

        // Repeated subject Zoology should be hidden; different subject Botany should be shown
        $zooRow = $timeline->first(fn ($i) => ($i['topic_name'] ?? null) === 'Cell Biology L-1');
        $botRow = $timeline->first(fn ($i) => ($i['subject'] ?? null) === 'Botany');
        $smdpRow = $timeline->first(fn ($i) => ($i['task_type'] ?? null) === 'SMDP');
        $this->assertFalse($zooRow['show_subject']);
        $this->assertSame('Unpublished', $zooRow['schedule_status']);
        $this->assertSame('Mr. R. Sharma', $zooRow['coordinator_name']);
        $this->assertSame('9829011223', $zooRow['coordinator_phone']);
        $this->assertTrue($botRow['show_subject']);
        $this->assertSame('MKPC', $botRow['substitute_faculty_code']);
        $this->assertTrue($smdpRow['is_changed_after_publish']);

        // Render PDF binary for both daily & full layouts cleanly
        $dailyPdf = $service->renderPdfBinary($this->faculty, $date, null, null, false, 'timetable_daily');
        $fullPdf = $service->renderPdfBinary($this->faculty, $date, null, null, false, 'full');
        $this->assertStringStartsWith('%PDF-', $dailyPdf);
        $this->assertStringStartsWith('%PDF-', $fullPdf);

        // Also assert HTML output omits internal wording and shows new labels
        $html = view('pdf.teacher_timetable_rect', $adminData)->render();
        $this->assertStringNotContainsString('Wing Lunch:', $html);
        $this->assertStringNotContainsString('Rectangular Timetable Card', $html);
        $this->assertStringNotContainsString('Scheduled Lunch Window', $html);
        $this->assertStringNotContainsString('EMP: 9322', $html);
        $this->assertStringContainsString('OCS Periods', $html);
        $this->assertStringContainsString('Faculty Daily Timetable', $html);
        $this->assertStringContainsString('Free', $html);
        $this->assertStringContainsString('Legend:', $html);
    }

    public function test_slot_fields_sync_require_room_guard_and_edit_timestamp(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 16, 7, 0, 0, 'Asia/Kolkata'));
        try {
        Sanctum::actingAs($this->admin, ['*']);
        $date = '2026-12-16';

        // Create roomless OFFLINE_CLASS -> publish must refuse with 422
        $roomlessRes = $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => null,
            'batch_id' => $this->batch->id,
            'faculty_id' => $this->faculty->id,
            'substitute_faculty_id' => $this->substituteFaculty->id,
            'subject' => 'Zoology',
            'topic_name' => 'Biomolecules L-2',
            'task_type' => 'OFFLINE_CLASS',
            'is_self_study' => false,
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertStatus(201);

        $slotId = (int) $roomlessRes->json('data.slot.id');
        $slot = OcsSlot::query()->findOrFail($slotId);
        $dprTask = FacultyDprTask::query()->where('ocs_slot_id', $slotId)->firstOrFail();

        $this->assertSame('Biomolecules L-2', $slot->topic_name);
        $this->assertSame($this->substituteFaculty->id, $slot->substitute_faculty_id);
        $this->assertSame('Biomolecules L-2', $dprTask->topic_name);
        $this->assertSame($this->substituteFaculty->id, $dprTask->substitute_faculty_id);

        // Roomless LUNCH_BREAK is allowed even with require_room_to_publish = true
        $this->postJson('/api/v1/ocs/slots', [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => null,
            'faculty_id' => $this->faculty->id,
            'task_type' => 'LUNCH_BREAK',
            'start_time' => '13:00',
            'end_time' => '13:40',
        ])->assertStatus(201);

        OperationalPolicy::current()->update(['require_room_to_publish' => true]);

        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'dispatch_mode' => 'IMMEDIATE',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['room_id']);

        // Assign room and publish cleanly
        $this->putJson("/api/v1/ocs/slots/{$slotId}", [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_id' => $this->batch->id,
            'faculty_id' => $this->faculty->id,
            'substitute_faculty_id' => $this->substituteFaculty->id,
            'subject' => 'Zoology',
            'topic_name' => 'Biomolecules L-2',
            'task_type' => 'OFFLINE_CLASS',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertOk();

        $this->postJson('/api/v1/ocs/publish', [
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'dispatch_mode' => 'IMMEDIATE',
        ])->assertOk();

        // Editing an already-published slot must record last_published_changed_at
        $this->putJson("/api/v1/ocs/slots/{$slotId}", [
            'ocs_division_id' => $this->division->id,
            'schedule_date' => $date,
            'campus_id' => $this->campus->id,
            'building_id' => $this->building->id,
            'room_id' => $this->room->id,
            'batch_id' => $this->batch->id,
            'faculty_id' => $this->faculty->id,
            'subject' => 'Zoology',
            'topic_name' => 'Biomolecules L-3',
            'task_type' => 'OFFLINE_CLASS',
            'is_self_study' => true,
            'start_time' => '09:15',
            'end_time' => '10:15',
        ])->assertOk();

        $slot->refresh();
        $dprTask->refresh();
        $this->assertNotNull($slot->last_published_changed_at);
        $this->assertNotNull($dprTask->last_published_changed_at);
        $this->assertTrue((bool) $dprTask->is_self_study);
        $this->assertSame('Biomolecules L-3', $dprTask->topic_name);

        // Consolidated Master Report PDF without faculty_id returns valid PDF cleanly
        $masterPdf = $this->get("/api/v1/reports/master-pdf?scope=ALL&date_from={$date}&date_to={$date}");
        $masterPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $masterPdf->getContent());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_account_lockout_after_five_failed_attempts_and_owner_notification(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => 'rsz@pcp.edu',
                'password' => 'WrongPassword',
            ])->assertStatus(401);
        }

        // 5th failure locks account for 15 minutes and alerts Super Admin
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'rsz@pcp.edu',
            'password' => 'WrongPassword',
        ])->assertStatus(423)
            ->assertJsonPath('code', 'ACCOUNT_LOCKED');

        $this->assertTrue(
            NotificationLog::query()
                ->where('event_type', 'SECURITY_ACCOUNT_LOCKOUT')
                ->where('user_id', $this->admin->id)
                ->exists()
        );

        // Even correct password is blocked while locked
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'rsz@pcp.edu',
            'password' => 'Teacher@123',
        ])->assertStatus(423);

        // After 16 minutes lockout expires and login succeeds
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'rsz@pcp.edu',
            'password' => 'Teacher@123',
        ])->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user']]);
    }

    public function test_email_otp_login_two_factor_and_force_password_change(): void
    {
        // 1. Passwordless Email OTP login
        $sendRes = $this->postJson('/api/v1/auth/login-otp/send', [
            'identifier' => 'rsz@pcp.edu',
        ])->assertOk();
        $otp = (string) $sendRes->json('data.debug_otp');
        $this->assertSame(6, strlen($otp));

        $this->postJson('/api/v1/auth/login-otp/verify', [
            'identifier' => 'rsz@pcp.edu',
            'otp' => $otp,
        ])->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user']]);

        // 2. Super Admin 2FA OTP challenge
        $this->admin->forceFill(['two_factor_otp_enabled' => true])->save();
        $login2fa = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'admin@pcp.edu',
            'password' => 'Secret@123',
        ])->assertOk()
            ->assertJsonPath('data.requires_2fa', true);

        $challengeToken = (string) $login2fa->json('data.challenge_token');
        $twoFaOtp = (string) $login2fa->json('data.debug_otp');
        $this->assertNull($login2fa->json('data.token'));

        $this->postJson('/api/v1/auth/login/verify-otp', [
            'challenge_token' => $challengeToken,
            'otp' => $twoFaOtp,
        ])->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user']]);

        // 3. Force password change on first login
        $this->teacherUser->forceFill(['must_change_password' => true])->save();
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'rsz@pcp.edu',
            'password' => 'Teacher@123',
        ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);

        $token = (string) $loginRes->json('data.token');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'WrongOld',
                'password' => 'NewStrongPass@999',
                'password_confirmation' => 'NewStrongPass@999',
            ])->assertStatus(422);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Teacher@123',
                'password' => 'NewStrongPass@999',
                'password_confirmation' => 'NewStrongPass@999',
            ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', false);

        $this->assertFalse((bool) $this->teacherUser->fresh()->must_change_password);
    }
}
