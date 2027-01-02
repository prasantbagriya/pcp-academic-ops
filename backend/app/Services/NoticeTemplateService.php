<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\NoticeTemplate;
use App\Models\PenaltyRule;
use App\Models\StaffNotice;
use App\Models\TeacherNotice;
use App\Models\User;
use App\Support\NoticeHtmlSanitizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

final class NoticeTemplateService
{
    /**
     * Idempotently ensure the 9 official PCP Academic Head notice templates exist
     * and stay linked to their matching Fault Point Rules without overwriting admin edits.
     */
    public function ensureSystemTemplates(): void
    {
        PenaltyRule::ensureDefaults();
        $rulesByCode = Schema::hasTable('penalty_rules')
            ? PenaltyRule::query()->pluck('id', 'code')
            : collect();
        $hasFaultCols = Schema::hasColumn('notice_templates', 'penalty_rule_id');
        $hasTargetRoleCol = Schema::hasColumn('notice_templates', 'target_role');

        foreach ($this->systemPresets() as $preset) {
            $faultCode = (string) ($preset['_fault_rule_code'] ?? '');
            $defaultQty = max(1, (int) ($preset['_default_fault_quantity'] ?? 1));
            $targetRole = strtoupper((string) ($preset['target_role'] ?? 'TEACHER'));
            unset($preset['_fault_rule_code'], $preset['_default_fault_quantity']);
            if (! $hasTargetRoleCol) {
                unset($preset['target_role']);
            } else {
                $preset['target_role'] = $targetRole;
            }

            $ruleId = ($targetRole === 'TEACHER' && $faultCode !== '' && $rulesByCode->has($faultCode))
                ? (int) $rulesByCode->get($faultCode)
                : null;

            if ($hasFaultCols) {
                $preset['penalty_rule_id'] = $ruleId;
                $preset['apply_fault_points'] = $ruleId !== null;
                $preset['default_fault_quantity'] = $defaultQty;
            }

            $existing = NoticeTemplate::query()->where('slug', $preset['slug'])->first();
            if ($existing === null) {
                NoticeTemplate::query()->create($preset);
                continue;
            }

            // Keep unmodified system presets synced with latest wording refinements while preserving manual edits
            if ($existing->is_system && $existing->created_at?->equalTo($existing->updated_at)) {
                $updates = [
                    'reference_prefix' => $preset['reference_prefix'],
                    'body_html' => $preset['body_html'],
                    'structured_table_json' => $preset['structured_table_json'],
                    'default_contact_line' => $preset['default_contact_line'],
                ];
                if ($hasTargetRoleCol) {
                    $updates['target_role'] = $targetRole;
                }
                if ($hasFaultCols && $targetRole === 'TEACHER' && $existing->penalty_rule_id === null && $ruleId !== null) {
                    $updates['penalty_rule_id'] = $ruleId;
                    $updates['apply_fault_points'] = true;
                    $updates['default_fault_quantity'] = $defaultQty;
                }
                $existing->forceFill($updates)->saveQuietly();
            } else {
                $updates = [];
                if ($hasTargetRoleCol && empty($existing->target_role)) {
                    $updates['target_role'] = $targetRole;
                }
                if ($existing->is_system && $existing->default_contact_line === 'www.pcpsikar.com · pcpsikar@gmail.com · 9610-44-7938') {
                    $updates['default_contact_line'] = $preset['default_contact_line'];
                }
                if ($hasFaultCols && $targetRole === 'TEACHER' && $existing->is_system && $existing->penalty_rule_id === null && $ruleId !== null) {
                    $updates['penalty_rule_id'] = $ruleId;
                    $updates['apply_fault_points'] = true;
                    $updates['default_fault_quantity'] = $defaultQty;
                }
                if ($updates !== []) {
                    $existing->forceFill($updates)->saveQuietly();
                }
            }
        }
    }

    /**
     * Build merge tokens for a target faculty member, issuer, date, and optional issuing wing & DPR context.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, string>
     */
    public function buildTokenContext(
        Faculty $faculty,
        User $issuer,
        string $noticeDate,
        array $overrides = [],
        ?Campus $noticeCampus = null,
    ): array {
        $faculty->loadMissing(['homeCampus']);
        $parsedDate = Carbon::canBeCreatedFromFormat($noticeDate, 'Y-m-d')
            ? Carbon::createFromFormat('Y-m-d', $noticeDate, 'Asia/Kolkata')
            : now('Asia/Kolkata');

        $targetCampus = $noticeCampus ?? $faculty->homeCampus ?? $issuer->campus;
        $wingProfile = $targetCampus?->effectiveNoticeProfile();

        $campusCode = trim((string) ($targetCampus?->code ?? 'PCP'));
        $campusName = trim((string) ($targetCampus?->name ?? 'PCP Sikar'));
        $wingAddress = trim((string) ($wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)'));
        $wingEmail = trim((string) ($wingProfile['wing_contact_email'] ?? 'pcpsikar@gmail.com'));
        $wingWebsite = trim((string) ($wingProfile['wing_website'] ?? 'www.pcpsikar.com'));
        $ahName = trim((string) ($wingProfile['academic_head_name'] ?? 'Academic Head'));
        $ahPhone = trim((string) ($wingProfile['academic_head_phone'] ?? ''));

        $department = trim((string) ($faculty->department ?: $faculty->subject ?: 'Academic'));
        $issuerDesignation = trim((string) ($overrides['signatory_designation'] ?? ''));
        if ($issuerDesignation === '') {
            $issuerDesignation = $issuer->is_super_admin
                ? "Academic Head ({$campusCode}) Campus"
                : ($issuer->role?->label() ?? 'Academic Coordinator');
        }

        return [
            '{{faculty_name}}' => trim((string) $faculty->name),
            '{{faculty_code}}' => trim((string) $faculty->faculty_code),
            '{{emp_code}}' => trim((string) ($faculty->emp_code ?? '')),
            '{{department}}' => $department,
            '{{subject}}' => trim((string) ($overrides['subject'] ?? $faculty->subject ?? $department)),
            '{{campus_code}}' => $campusCode,
            '{{campus_name}}' => $campusName,
            '{{wing_address}}' => $wingAddress,
            '{{wing_email}}' => $wingEmail,
            '{{wing_website}}' => $wingWebsite,
            '{{ah_name}}' => $ahName,
            '{{ah_phone}}' => $ahPhone,
            '{{date}}' => $parsedDate->format('Y-m-d'),
            '{{notice_date_slash}}' => $parsedDate->format('d/m/Y'),
            '{{notice_date_dot}}' => $parsedDate->format('d.m.Y'),
            '{{issuer_name}}' => trim((string) $issuer->name),
            '{{issuer_designation}}' => $issuerDesignation,
            '{{batch_name}}' => trim((string) ($overrides['batch_name'] ?? 'Batch')),
            '{{slot_window}}' => trim((string) ($overrides['slot_window'] ?? '09:00 AM - 11:00 AM')),
            '{{start_time_12h}}' => trim((string) ($overrides['start_time_12h'] ?? '1:00 PM')),
            '{{end_time_12h}}' => trim((string) ($overrides['end_time_12h'] ?? '3:00 PM')),
            '{{late_minutes}}' => trim((string) ($overrides['late_minutes'] ?? '15')),
        ];
    }

    /**
     * @param  array<string, string>  $tokens
     */
    public function resolveTextTokens(string $text, array $tokens, bool $htmlEscape = false): string
    {
        if ($text === '' || ! str_contains($text, '{{')) {
            return $text;
        }

        $replacements = [];
        foreach ($tokens as $key => $val) {
            $replacements[$key] = $htmlEscape
                ? htmlspecialchars($val, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $val;
        }

        return strtr($text, $replacements);
    }

    /**
     * @param  array{columns: list<string>, rows: list<list<string>>}|null  $table
     * @param  array<string, string>  $tokens
     * @return array{columns: list<string>, rows: list<list<string>>}|null
     */
    public function resolveTableTokens(?array $table, array $tokens): ?array
    {
        if ($table === null) {
            return null;
        }

        $cols = array_map(fn (string $c): string => $this->resolveTextTokens($c, $tokens, false), $table['columns']);
        $rows = array_map(
            fn (array $row): array => array_map(
                fn (string $cell): string => $this->resolveTextTokens($cell, $tokens, false),
                $row,
            ),
            $table['rows'],
        );

        return NoticeHtmlSanitizer::sanitizeStructuredTable([
            'columns' => $cols,
            'rows' => $rows,
        ]);
    }

    /**
     * Compute the next per-teacher sequential Reference No. from active saved notices (1, 2, 3...).
     *
     * @return array{reference_no: string, existing_active_count: int, next_sequence: int, wing_active_count: int, campus_code: string}
     */
    public function previewReferenceMeta(
        string $prefix = 'No./AHO/',
        ?int $facultyId = null,
        ?int $campusId = null,
        ?string $campusCode = null,
    ): array {
        $resolvedCode = strtoupper(trim((string) $campusCode));
        if ($resolvedCode === '' && $campusId !== null) {
            $resolvedCode = strtoupper(trim((string) (Campus::query()->whereKey($campusId)->value('code') ?? '')));
        }

        $baseStem = rtrim(trim($prefix) !== '' ? trim($prefix) : 'No./AHO/', '/');
        if ($resolvedCode !== '' && ! str_ends_with(strtoupper($baseStem), "-{$resolvedCode}")) {
            $cleanPrefix = rtrim($baseStem, '.')."-{$resolvedCode}/";
        } else {
            $cleanPrefix = "{$baseStem}/";
        }

        $wingActiveCount = $campusId !== null
            ? TeacherNotice::query()->activeForProfileAndReports()->visibleInWing($campusId)->count()
            : TeacherNotice::query()->activeForProfileAndReports()->count();

        if ($facultyId !== null) {
            $teacherQuery = TeacherNotice::query()
                ->activeForProfileAndReports()
                ->where('faculty_id', $facultyId);
            if ($campusId !== null) {
                $teacherQuery->visibleInWing($campusId);
            }
            $existingActiveCount = $teacherQuery->count();
        } else {
            $existingActiveCount = $wingActiveCount;
        }

        $seq = $existingActiveCount + 1;
        $candidate = "{$cleanPrefix}{$seq}/";

        if ($facultyId !== null) {
            while (
                TeacherNotice::query()
                    ->activeForProfileAndReports()
                    ->where('faculty_id', $facultyId)
                    ->where('reference_no', $candidate)
                    ->exists()
            ) {
                $seq++;
                $candidate = "{$cleanPrefix}{$seq}/";
            }
        }

        return [
            'reference_no' => $candidate,
            'existing_active_count' => $existingActiveCount,
            'next_sequence' => $seq,
            'wing_active_count' => $wingActiveCount,
            'campus_code' => $resolvedCode !== '' ? $resolvedCode : 'PCP',
        ];
    }

    /**
     * Build merge tokens for a Floor Incharge, Building Incharge, or OCS Scheduler recipient.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, string>
     */
    public function buildTokenContextForStaff(
        User $recipient,
        User $issuer,
        string $noticeDate,
        array $overrides = [],
        ?Campus $noticeCampus = null,
        ?Building $building = null,
    ): array {
        $recipient->loadMissing(['campus', 'assignedBuilding', 'assignedBuildings']);
        $parsedDate = Carbon::canBeCreatedFromFormat($noticeDate, 'Y-m-d')
            ? Carbon::createFromFormat('Y-m-d', $noticeDate, 'Asia/Kolkata')
            : now('Asia/Kolkata');

        $targetBuilding = $building ?? $recipient->assignedBuilding ?? $recipient->assignedBuildings->first();
        $targetCampus = $noticeCampus ?? $targetBuilding?->campus ?? $recipient->campus ?? $issuer->campus;
        $wingProfile = $targetCampus?->effectiveNoticeProfile();

        $campusCode = trim((string) ($targetCampus?->code ?? 'PCP'));
        $campusName = trim((string) ($targetCampus?->name ?? 'PCP Sikar'));
        $wingAddress = trim((string) ($wingProfile['wing_address'] ?? 'Prince Eduhub, Sikar (Rajasthan)'));
        $wingEmail = trim((string) ($wingProfile['wing_contact_email'] ?? 'pcpsikar@gmail.com'));
        $wingWebsite = trim((string) ($wingProfile['wing_website'] ?? 'www.pcpsikar.com'));
        $ahName = trim((string) ($wingProfile['academic_head_name'] ?? 'Academic Head'));
        $ahPhone = trim((string) ($wingProfile['academic_head_phone'] ?? ''));

        $roleLabel = $recipient->role?->label() ?? 'Operational Staff';
        $buildingLabel = $targetBuilding
            ? trim(($targetBuilding->code ? "{$targetBuilding->code} — " : '').($targetBuilding->name ?? ''))
            : trim((string) ($overrides['building_name'] ?? $campusName));
        $floorLabel = trim((string) ($recipient->assigned_floor ?? $overrides['assigned_floor'] ?? 'All Assigned Floors'));

        $issuerDesignation = trim((string) ($overrides['signatory_designation'] ?? ''));
        if ($issuerDesignation === '') {
            $issuerDesignation = $issuer->is_super_admin
                ? "Academic Head ({$campusCode}) Campus"
                : ($issuer->role?->label() ?? 'Academic Coordinator');
        }

        $recipientName = trim((string) $recipient->name);

        return [
            '{{recipient_name}}' => $recipientName,
            '{{recipient_role}}' => $roleLabel,
            '{{building_name}}' => $buildingLabel !== '' ? $buildingLabel : $campusName,
            '{{assigned_floor}}' => $floorLabel !== '' ? $floorLabel : 'All Assigned Floors',
            '{{faculty_name}}' => $recipientName,
            '{{faculty_code}}' => strtoupper(str_replace('_', '-', (string) ($recipient->role?->value ?? 'STAFF'))),
            '{{emp_code}}' => '',
            '{{department}}' => $roleLabel,
            '{{subject}}' => trim((string) ($overrides['subject'] ?? $roleLabel)),
            '{{campus_code}}' => $campusCode,
            '{{campus_name}}' => $campusName,
            '{{wing_address}}' => $wingAddress,
            '{{wing_email}}' => $wingEmail,
            '{{wing_website}}' => $wingWebsite,
            '{{ah_name}}' => $ahName,
            '{{ah_phone}}' => $ahPhone,
            '{{date}}' => $parsedDate->format('Y-m-d'),
            '{{notice_date_slash}}' => $parsedDate->format('d/m/Y'),
            '{{notice_date_dot}}' => $parsedDate->format('d.m.Y'),
            '{{issuer_name}}' => trim((string) $issuer->name),
            '{{issuer_designation}}' => $issuerDesignation,
            '{{batch_name}}' => trim((string) ($overrides['batch_name'] ?? 'Batch')),
            '{{slot_window}}' => trim((string) ($overrides['slot_window'] ?? '09:00 AM - 11:00 AM')),
            '{{start_time_12h}}' => trim((string) ($overrides['start_time_12h'] ?? '09:00 AM')),
            '{{end_time_12h}}' => trim((string) ($overrides['end_time_12h'] ?? '11:00 AM')),
            '{{late_minutes}}' => trim((string) ($overrides['late_minutes'] ?? '30')),
        ];
    }

    /**
     * Compute next sequential tamper-proof Reference No. for a staff member's official notice.
     *
     * @return array{reference_no: string, existing_active_count: int, next_sequence: int, wing_active_count: int, campus_code: string}
     */
    public function previewReferenceMetaForStaff(
        string $prefix = 'No./AHO-FI/',
        ?int $recipientUserId = null,
        ?int $campusId = null,
        ?string $campusCode = null,
        ?string $targetRole = null,
    ): array {
        $resolvedCode = strtoupper(trim((string) $campusCode));
        if ($resolvedCode === '' && $campusId !== null) {
            $resolvedCode = strtoupper(trim((string) (Campus::query()->whereKey($campusId)->value('code') ?? '')));
        }

        $defaultPrefix = match (strtoupper((string) $targetRole)) {
            'BUILDING_INCHARGE' => 'No./AHO-BI/',
            'SCHEDULER' => 'No./AHO-OCS/',
            'QA_MANAGER' => 'No./AHO-QA/',
            default => 'No./AHO-FI/',
        };

        $baseStem = rtrim(trim($prefix) !== '' ? trim($prefix) : $defaultPrefix, '/');
        if ($resolvedCode !== '' && ! str_ends_with(strtoupper($baseStem), "-{$resolvedCode}")) {
            $cleanPrefix = rtrim($baseStem, '.')."-{$resolvedCode}/";
        } else {
            $cleanPrefix = "{$baseStem}/";
        }

        if (! Schema::hasTable('staff_notices')) {
            return [
                'reference_no' => "{$cleanPrefix}1/",
                'existing_active_count' => 0,
                'next_sequence' => 1,
                'wing_active_count' => 0,
                'campus_code' => $resolvedCode !== '' ? $resolvedCode : 'PCP',
            ];
        }

        $wingActiveCount = $campusId !== null
            ? StaffNotice::query()->activeForProfileAndReports()->visibleInWing($campusId)->count()
            : StaffNotice::query()->activeForProfileAndReports()->count();

        if ($recipientUserId !== null) {
            $userQuery = StaffNotice::query()
                ->activeForProfileAndReports()
                ->where('recipient_user_id', $recipientUserId);
            if ($campusId !== null) {
                $userQuery->visibleInWing($campusId);
            }
            $existingActiveCount = $userQuery->count();
        } else {
            $existingActiveCount = $wingActiveCount;
        }

        $seq = $existingActiveCount + 1;
        $candidate = "{$cleanPrefix}{$seq}/";

        if ($recipientUserId !== null) {
            while (
                StaffNotice::query()
                    ->activeForProfileAndReports()
                    ->where('recipient_user_id', $recipientUserId)
                    ->where('reference_no', $candidate)
                    ->exists()
            ) {
                $seq++;
                $candidate = "{$cleanPrefix}{$seq}/";
            }
        }

        return [
            'reference_no' => $candidate,
            'existing_active_count' => $existingActiveCount,
            'next_sequence' => $seq,
            'wing_active_count' => $wingActiveCount,
            'campus_code' => $resolvedCode !== '' ? $resolvedCode : 'PCP',
        ];
    }

    public function generateReferenceNoForStaff(
        string $prefix = 'No./AHO-FI/',
        ?int $campusId = null,
        ?string $campusCode = null,
        ?int $recipientUserId = null,
        ?string $targetRole = null,
    ): string {
        return $this->previewReferenceMetaForStaff($prefix, $recipientUserId, $campusId, $campusCode, $targetRole)['reference_no'];
    }

    public function generateReferenceNo(
        string $prefix = 'No./AHO/',
        ?string $noticeDate = null,
        ?int $campusId = null,
        ?string $campusCode = null,
        ?int $facultyId = null,
    ): string {
        return $this->previewReferenceMeta($prefix, $facultyId, $campusId, $campusCode)['reference_no'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function systemPresets(): array
    {
        $defaultCc = 'Academic Head / HOD';
        $defaultWebsite = '{{wing_website}} · {{wing_email}}';

        return [
            [
                'slug' => 'pcp-uniform-reminder',
                'name' => 'Reminder: Not Wearing Designated Uniform',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Uniform Policy',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'UNIFORM_MISSING',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Not wearing designated uniform',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    "<p>I hope this message finds you well. I'm writing to address a concern that has recently come to my attention regarding your arrival to work without wearing the designated uniform. It's important to emphasize that adherence to our uniform policy is essential for maintaining our Institution standards and ensuring consistency in our presentation to students and Parents.</p>",
                    "<p>I understand that there may be occasional circumstances that prevent you from arriving in uniform. However, it's crucial that you prioritize compliance with the uniform policy to avoid any negative impact on our operations and reputation.</p>",
                    "<p>Moving forward, I kindly request your cooperation in ensuring that you arrive at work properly attired in the designated uniform. If there are any challenges or concerns regarding the uniform policy, please don't hesitate to discuss with me.</p>",
                    '<p>Thank you for your attention to this matter, and I look forward to your continued dedication to upholding our company standards.</p>',
                    '<p>Thank you for your cooperation, and I look forward to receiving your report soon.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Please ensure arrival in proper designated uniform from your next duty session.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-id-card-reminder',
                'name' => 'Reminder: Wearing of ID Card',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'ID Card Policy',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'ID_CARD_MISSING',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Wearing of ID Card',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I hope this message finds you well. I am writing to address a matter that has come to my attention regarding your arrival to work today without wearing your ID card. Please be reminded that wearing the ID card at all times during working hours is mandatory as per our institutional policy.</p>',
                    '<p>The ID card is an important part of our professional identity, ensuring proper identification and fostering trust with students, parents, and visitors. Adherence to this policy helps maintain our institutional standards and security protocols.</p>',
                    '<p>I kindly request your cooperation in ensuring that you wear your ID card consistently during all working hours. If you are facing any issues regarding the ID card, please feel free to discuss them with me.</p>',
                    '<p>Thank you for your attention to this matter, and I trust in your continued dedication to upholding our institution’s standards.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Wearing official ID card during all campus hours is mandatory.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-question-paper-correction',
                'name' => 'Correction in Question Paper (With Test Table)',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Paper Correction',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'PAPER_CORRECTION',
                'reference_prefix' => 'No./CORR./',
                'default_subject' => 'Correction in question paper',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I hope this letter finds you well.</p>',
                    '<p>I am writing to bring to your attention that you have received following correction in recent test.</p>',
                    '<p>Therefore, I request you to take an extra precaution and be careful while preparing the question paper. Please let me know if there is anything I can do to support you in making the error-free test in future. I am always here to help.</p>',
                    '<p>Please contact HOD in case of any clarification. Thank you for your cooperation.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['S.No.', 'Subject', 'Class', 'Exam Date', 'Q.Number', 'In Answer key', 'Final Decision'],
                    'rows' => [
                        ['1.', '{{subject}}', '{{batch_name}}', '{{notice_date_slash}}', '120', '1', '2'],
                        ['2.', '{{subject}}', '{{batch_name}}', '{{notice_date_slash}}', '125', '2', '1'],
                    ],
                ],
                'default_action_note' => 'Please verify question paper and answer keys with your HOD prior to final submission.',
                'default_cc' => 'HOD · Test Cell · Academic Head',
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-late-allotted-dc',
                'name' => 'Reminder: Late in Allotted DC',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Late in DC',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'DC_LATE',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Late in Allotted DC',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I am writing to bring to your attention that you were late in your allotted Doubt counter on ({{campus_code}}) {{notice_date_dot}} ({{slot_window}}) by {{late_minutes}} minutes. As you are aware, it is important to maintain the schedule and ensure that Doubt counter are conducted as per the timetable.</p>',
                    '<p>While we understand that unforeseen circumstances may arise, it is expected that you inform the concerned authorities well in advance so that alternative arrangements can be made.</p>',
                    '<p>I request you to be more mindful of the schedule in the future. Please ensure that all DC are conducted as per the timetable to avoid any inconvenience to the students.</p>',
                    '<p>Thank you for your understanding and cooperation.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Report on time for all allotted Doubt Counter slots or inform Academic Head beforehand.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-pending-dpr',
                'name' => 'Reminder: Daily Progress Report (DPR)',
                'category' => 'NOTICE',
                'custom_type_label' => 'DPR Reminder',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'DPR_PENDING',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Daily Progress Report.',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I hope this letter finds you well. I just wanted to send a gentle reminder regarding the daily progress report (DPR) that you have yet to complete. I understand that as a teacher, you have a lot of responsibilities and a busy schedule, but it is important for us to have an up-to-date record of your progress and activities.</p>',
                    '<p>The daily progress report provides us with valuable insights and helps us keep track of our team’s performance. Your contribution is crucial for the success of our department, and I kindly request you to complete your report at your earliest convenience.</p>',
                    '<p>Please let me know if there is anything I can do to support you in completing the report. I am always here to help.</p>',
                    '<p>Thank you for your cooperation, and I look forward to receiving your report soon.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Complete your Evening EOD / DPR submission before the daily 11:59 PM cutoff.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-missed-morning-class',
                'name' => 'Reminder: Missed the Morning Class',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Missed Class',
                'severity' => 'URGENT',
                '_fault_rule_code' => 'CLASS_MISSED',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Missed the morning class',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I am writing to bring to your attention a concerning issue that has been brought to my attention. It has come to my attention that you were absent from the first morning class today for batch {{batch_name}}.</p>',
                    '<p>While I understand that unforeseen circumstances can arise, it is essential that you understand the importance of punctuality. Your late arrival to class has a negative impact on the learning environment as it disrupts the flow of the class and causes unnecessary interruptions. It also reflects poorly on the institution as a whole.</p>',
                    '<p>I kindly request that you take the necessary steps to ensure that you arrive on time for future classes. This includes leaving ample time for travel, being mindful of your schedule, and prioritizing your responsibilities as a faculty member.</p>',
                    '<p>Thank you for your understanding, and I look forward to a more punctual class in the future.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Submit reason / acknowledge notice and inform Wing Scheduler in advance for any emergency.',
                'default_cc' => 'Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-missed-allotted-dc',
                'name' => 'Reminder: Missed Allotted DC',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Missed DC',
                'severity' => 'URGENT',
                '_fault_rule_code' => 'DOUBT_COUNTER_MISS',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Missed Allotted DC',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I am writing to bring to your attention a concerning issue that has been brought to my attention. It has come to my attention that you were absent from your scheduled doubt counter session between {{start_time_12h}} and {{end_time_12h}}.</p>',
                    '<p>While I understand that unforeseen circumstances can arise, it is essential that you understand the importance of punctuality. Your late arrival to class has a negative impact on the learning environment as it disrupts the flow of the class and causes unnecessary interruptions. It also reflects poorly on the institution as a whole.</p>',
                    '<p>I kindly request that you take the necessary steps to ensure that you arrive on time for future classes. This includes leaving ample time for travel, being mindful of your schedule, and prioritizing your responsibilities as a faculty member.</p>',
                    '<p>Thank you for your understanding, and I look forward to a more punctual class in the future.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Acknowledge notice and ensure timely attendance in all allotted DC slots.',
                'default_cc' => 'Academic Head ({{campus_code}}) · Wing Floor Desk',
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-late-entry-class',
                'name' => 'Reminder: Late Entry in the Class',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Late Entry',
                'severity' => 'WARNING',
                '_fault_rule_code' => 'LATE_5M',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Late Entry in the Class.',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>I am writing to bring to your attention a concerning issue that has been brought to my attention. It has come to my notice that you were {{late_minutes}} Minutes Late in your {{batch_name}}.</p>',
                    '<p>While I understand that unforeseen circumstances can arise, it is essential that you understand the importance of punctuality. Your late arrival to class has a negative impact on the learning environment as it disrupts the flow of the class and causes unnecessary interruptions. It also reflects poorly on the institution as a whole.</p>',
                    '<p>I kindly request that you take the necessary steps to ensure that you arrive on time for future classes. This includes leaving ample time for travel, being mindful of your schedule, and prioritizing your responsibilities as a faculty member.</p>',
                    '<p>Thank you for your understanding, and I look forward to a more punctual class in the future.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Acknowledge notice and ensure classroom reporting 5 minutes before slot start.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'pcp-mobile-phone-dc',
                'name' => 'Reminder: Instruction Regarding Mobile Phone Usage at Doubt Counter',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'DC Discipline',
                'severity' => 'URGENT',
                '_fault_rule_code' => 'MOBILE_DC_USAGE',
                'reference_prefix' => 'No./AHO/',
                'default_subject' => 'Reminder: Instruction Regarding Mobile Phone Usage at Doubt Counter',
                'default_salutation' => 'Dear {{faculty_name}},',
                'body_html' => implode("\n", [
                    '<p>This is to inform you that the use of mobile Phones while attending the doubt counter is strictly prohibited. It has been observed that mobile Phone usage during this time is affecting the study environment and distracting students who come for academic assistance.</p>',
                    '<p>You are hereby instructed to refrain from using your mobile Phone during your duty hours at the doubt counter, except in cases of emergency. Your full attention is expected to ensure that students receive proper guidance without any disturbance.</p>',
                    '<p>Thank you for your cooperation in maintaining a focused academic atmosphere.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Mobile phone usage at Doubt Counter is strictly prohibited except emergencies.',
                'default_cc' => $defaultCc,
                'default_signatory' => '{{issuer_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],

            // ==================== FLOOR INCHARGE OFFICIAL NOTICE FORMATS (4) ====================
            [
                'target_role' => 'FLOOR_INCHARGE',
                'slug' => 'pcp-fi-missed-monitoring-window',
                'name' => 'Reminder: Missed Floor Monitoring Entry / Exit Window',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Floor Window Default',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-FI/',
                'default_subject' => 'Reminder: Missed floor monitoring entry / exit window',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>This is to bring to your attention that the scheduled classroom monitoring entry and/or exit log for <strong>{{building_name}} ({{assigned_floor}})</strong> on <strong>{{notice_date_slash}}</strong> during slot <strong>{{slot_window}}</strong> was not recorded within the prescribed submission window.</p>',
                    '<p>Timely floor logging is essential for accurate academic oversight, live classroom tracking, and reliable daily progress records. Repeated missed windows cause auto-applied defaults that affect building accountability reports.</p>',
                    '<p>You are instructed to ensure strict adherence to the monitoring window for every scheduled class and to immediately notify your Building Incharge in case of any genuine operational constraint or network issue.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Building / Floor', 'Slot Window', 'Miss Type', 'Recorded Delay'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{building_name}} ({{assigned_floor}})', '{{slot_window}}', 'MISSED_ENTRY / EXIT', '{{late_minutes}} min'],
                    ],
                ],
                'default_action_note' => 'Acknowledge this notice or submit a valid operational explanation within the reply timeline.',
                'default_cc' => 'Building Incharge · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'FLOOR_INCHARGE',
                'slug' => 'pcp-fi-unmarked-slot-escalation',
                'name' => 'Show Cause: Unmarked / Incomplete Class Monitoring Slots',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Incomplete Monitoring',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-FI/',
                'default_subject' => 'Show Cause Notice: Unmarked / incomplete floor monitoring slots',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>It has been observed from the Floor Accountability Report for <strong>{{building_name}} ({{assigned_floor}})</strong> on <strong>{{notice_date_slash}}</strong> that one or more assigned classroom slots remained unmarked or left incomplete without closing exit logs.</p>',
                    '<p>Leaving monitoring slots open disrupts faculty attendance accuracy, live operational dashboards, and daily institutional audits. As Floor / House Manager, complete entry-to-exit closure of every assigned slot is a core duty.</p>',
                    '<p>Please submit a clear written explanation detailing the reason for the unmarked/incomplete slot(s) and confirm corrective steps to prevent recurrence.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Building / Floor', 'Batch / Slot', 'Status Observed', 'Remarks'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{building_name}} ({{assigned_floor}})', '{{batch_name}} ({{slot_window}})', 'NOT SUBMITTED / EXIT PENDING', 'Pending explanation'],
                    ],
                ],
                'default_action_note' => 'Submit written explanation / objection by the reply deadline and close all pending floor slots daily.',
                'default_cc' => 'Building Incharge · Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'FLOOR_INCHARGE',
                'slug' => 'pcp-fi-punctuality-duty-presence',
                'name' => 'Reminder: On-Floor Presence & Discipline Duty Compliance',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Floor Duty Presence',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-FI/',
                'default_subject' => 'Reminder: On-floor presence and discipline duty compliance',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>During routine academic supervision of <strong>{{building_name}} ({{assigned_floor}})</strong> on <strong>{{notice_date_slash}}</strong>, it was noted that active floor presence and corridor/classroom transition supervision were not maintained as required during peak slot hours ({{slot_window}}).</p>',
                    '<p>Consistent on-floor presence is essential for smooth batch movement, timely class starts, student discipline, and immediate reporting of room or faculty issues.</p>',
                    '<p>You are advised to remain stationed on your assigned floor during duty hours and inform the Building Incharge beforehand whenever stepping away for an urgent requirement.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Ensure continuous floor presence during active class transitions and coordinate breaks with Building Incharge.',
                'default_cc' => 'Building Incharge · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'FLOOR_INCHARGE',
                'slug' => 'pcp-fi-data-accuracy-objection',
                'name' => 'Advisory: Accurate Floor Entry / Exit Recording (Repeat Objections)',
                'category' => 'NOTICE',
                'custom_type_label' => 'Monitoring Accuracy',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-FI/',
                'default_subject' => 'Advisory: Improving accuracy in floor entry / exit recording',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>A review of recent monitoring records for <strong>{{building_name}} ({{assigned_floor}})</strong> indicates repeated timing or status corrections raised through faculty resolution requests.</p>',
                    '<p>Please ensure that actual class entry time, exit time, waiting status, and room handover details are physically verified on the floor before submission rather than entered retrospectively or by approximation.</p>',
                    '<p>If any timetable room/floor mapping appears incorrect in your queue, report it promptly to the OCS Scheduler and Building Incharge so records remain accurate from the source.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Verify actual physical entry/exit timings before saving every floor monitoring log.',
                'default_cc' => 'Building Incharge · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],

            // ==================== BUILDING INCHARGE OFFICIAL NOTICE FORMATS (4) ====================
            [
                'target_role' => 'BUILDING_INCHARGE',
                'slug' => 'pcp-bi-uncovered-floor-leave',
                'name' => 'Urgent Notice: Uncovered Floor Leave Without Replacement',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Uncovered Floor Leave',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-BI/',
                'default_subject' => 'Urgent Notice: Floor left uncovered without mandatory replacement',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>It has been observed on <strong>{{notice_date_slash}}</strong> that a floor under your supervision in <strong>{{building_name}}</strong> remained without a mandatory replacement Floor Incharge despite approved leave coverage requirements.</p>',
                    '<p>As Building Incharge, ensuring uninterrupted floor supervision and assigning timely replacement coverage prior to shift commencement is mandatory to safeguard live classroom tracking and student discipline.</p>',
                    '<p>Please ensure immediate replacement allocation in the Floor Coverage panel and submit a brief explanation outlining why prior coverage was not arranged.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Building', 'Uncovered Floor', 'Replacement Assigned?', 'Action Needed'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{building_name}}', '{{assigned_floor}}', 'No', 'Assign coverage immediately'],
                    ],
                ],
                'default_action_note' => 'Assign replacement coverage immediately and provide reason before the reply deadline.',
                'default_cc' => 'Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'BUILDING_INCHARGE',
                'slug' => 'pcp-bi-delayed-oversight-review',
                'name' => 'Reminder: Building Oversight Review & Unresolved Floor Defaults',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Oversight Delay',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-BI/',
                'default_subject' => 'Reminder: Timely review of floor defaults and oversight alerts',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>A review of the Building Oversight dashboard for <strong>{{building_name}}</strong> as of <strong>{{notice_date_slash}}</strong> shows pending floor missed-window defaults and open alerts that have not yet been reviewed or followed up with the concerned Floor Managers.</p>',
                    '<p>Proactive daily supervision and timely corrective warnings by the Building Incharge are essential to prevent recurring gaps across floors.</p>',
                    '<p>You are requested to audit your building’s weekly accountability summary, issue documented follow-ups where required, and confirm corrective action with the Academic Head.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Complete oversight review of pending defaults and update status / warning follow-ups today.',
                'default_cc' => 'Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'BUILDING_INCHARGE',
                'slug' => 'pcp-bi-room-facility-readiness',
                'name' => 'Instruction: Classroom Readiness, Signage & Floor Discipline Audit',
                'category' => 'NOTICE',
                'custom_type_label' => 'Facility Readiness',
                'severity' => 'INFO',
                'reference_prefix' => 'No./AHO-BI/',
                'default_subject' => 'Instruction: Classroom readiness and floor discipline verification',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>Please conduct a structured readiness check across all assigned classrooms and corridors in <strong>{{building_name}}</strong> on <strong>{{notice_date_slash}}</strong> covering board/smart-panel readiness, seating capacity, room numbering signage, electricity/AC status, and cleanliness prior to morning batch arrival.</p>',
                    '<p>Any classroom facility defect or incorrect room-floor allocation observed during inspection should be escalated immediately so classes run without disruption.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Acknowledge receipt and share any pending facility / room-mapping defects with Academic Operations.',
                'default_cc' => 'Administration · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'BUILDING_INCHARGE',
                'slug' => 'pcp-bi-weekly-accountability-gap',
                'name' => 'Show Cause: Repeated Weekly Floor Compliance Gaps',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Compliance Gap',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-BI/',
                'default_subject' => 'Show Cause Notice: Repeated weekly compliance gaps in building supervision',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>Review of the consolidated weekly accountability report for <strong>{{building_name}}</strong> reflects a drop in overall monitoring compliance below acceptable institutional standards, accompanied by recurring unaddressed defaults across multiple slots.</p>',
                    '<p>Consistent supervision, floor-wise accountability tracking, and escalation of chronic issues are primary responsibilities of the Building Incharge role.</p>',
                    '<p>Please submit a concise action plan detailing root causes observed and the concrete supervision measures you will implement immediately.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Review Date', 'Building', 'Observed Gap', 'Target Standard', 'Corrective Plan Due'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{building_name}}', 'Repeated defaults / low closure %', '≥ 95% timely slot closure', '{{notice_date_slash}}'],
                    ],
                ],
                'default_action_note' => 'Submit written root-cause note and corrective supervision plan within the reply timeline.',
                'default_cc' => 'Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],

            // ==================== OCS SCHEDULER OFFICIAL NOTICE FORMATS (4) ====================
            [
                'target_role' => 'SCHEDULER',
                'slug' => 'pcp-ocs-late-publish-deadline',
                'name' => 'Reminder: Delayed OCS Timetable Publication',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Late OCS Publish',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-OCS/',
                'default_subject' => 'Reminder: Delayed publication of daily / weekly OCS timetable',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>This is to bring to your attention that the OCS timetable for <strong>{{campus_name}} ({{campus_code}})</strong> scheduled for <strong>{{notice_date_slash}}</strong> was not published within the prescribed cutoff time.</p>',
                    '<p>Delayed timetable publication prevents teachers, Floor Managers, and Building Incharges from preparing in advance, causes confusion during morning class starts, and disrupts live monitoring queues.</p>',
                    '<p>Please ensure all upcoming schedules are finalized, clash-checked, and published ahead of the deadline. Inform the Academic Head immediately whenever upstream input delays occur.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Wing', 'Target Date', 'Delay Observed', 'Impact Area'],
                    'rows' => [
                        ['{{campus_code}}', '{{notice_date_slash}}', '{{late_minutes}} min past cutoff', 'Teachers / Floor Monitoring Queue'],
                    ],
                ],
                'default_action_note' => 'Acknowledge this notice and confirm timely publication workflow for upcoming schedules.',
                'default_cc' => 'Academic Head ({{campus_code}}) · Principal',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'SCHEDULER',
                'slug' => 'pcp-ocs-schedule-clash-error',
                'name' => 'Notice: Faculty / Room / Batch Clash in Published Schedule',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'OCS Clash Error',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-OCS/',
                'default_subject' => 'Notice: Scheduling clash detected in published OCS timetable',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>An overlapping clash (faculty, room, or batch conflict) was detected in the published timetable for <strong>{{campus_name}} ({{campus_code}})</strong> on <strong>{{notice_date_slash}}</strong> affecting <strong>{{batch_name}}</strong> during slot <strong>{{slot_window}}</strong>.</p>',
                    '<p>Timetable clashes disrupt classes, waste student instructional time, and generate avoidable monitoring and resolution overhead across wings.</p>',
                    '<p>You are instructed to rectify the affected slot immediately, notify the concerned teachers and Floor Incharge, and run pre-publish conflict validation before finalizing future timetables.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Wing', 'Batch / Room', 'Slot Window', 'Clash Type'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{campus_code}}', '{{batch_name}}', '{{slot_window}}', 'Faculty / Room / Batch Overlap'],
                    ],
                ],
                'default_action_note' => 'Resolve clash immediately and submit explanation / corrective note within reply timeline.',
                'default_cc' => 'Academic Head ({{campus_code}}) · Building Incharge',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'SCHEDULER',
                'slug' => 'pcp-ocs-wrong-room-floor-mapping',
                'name' => 'Advisory: Unmapped Room / Floor Assignment Affecting Monitoring',
                'category' => 'NOTICE',
                'custom_type_label' => 'Room / Floor Mapping',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-OCS/',
                'default_subject' => 'Advisory: Correct room and floor mapping for accurate floor queues',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>It has been observed that one or more rooms scheduled for <strong>{{campus_name}} ({{campus_code}})</strong> on <strong>{{notice_date_slash}}</strong> carry an incorrect or unmapped floor assignment (e.g., Common Area instead of the actual physical floor), causing classes to disappear from the responsible Floor Incharge’s monitoring queue.</p>',
                    '<p>Please coordinate with the Building Incharge and verify every active room’s exact building and floor number inside Setup &rarr; Rooms &amp; Floors before publishing schedules.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Wing / Building', 'Room / Batch', 'Mapped Floor', 'Actual Floor Required'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{building_name}}', '{{batch_name}}', 'Common Area / Wrong Floor', 'Verify & Update'],
                    ],
                ],
                'default_action_note' => 'Audit unmapped rooms in Setup → Rooms & Floors and confirm completion with Academic Head.',
                'default_cc' => 'Building Incharge · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'SCHEDULER',
                'slug' => 'pcp-ocs-unapproved-adhoc-change',
                'name' => 'Show Cause: Last-Minute Timetable Change Without Proper Communication',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Uncommunicated Change',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-OCS/',
                'default_subject' => 'Show Cause: Last-minute timetable modification without prior communication',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>It has come to notice that a live timetable modification for <strong>{{campus_name}} ({{campus_code}})</strong> on <strong>{{notice_date_slash}}</strong> ({{batch_name}}, {{slot_window}}) was carried out at the last moment without prior approval or timely intimation to affected faculty and floor monitoring staff.</p>',
                    '<p>Uncommunicated changes lead to missed classes, false absence flags, and unnecessary confusion for students and supervisors.</p>',
                    '<p>Please explain the urgency behind the modification and ensure all future emergency adjustments are approved and pushed through official system updates immediately.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Submit written explanation / objection within the reply timeline and follow formal change protocol.',
                'default_cc' => 'Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],

            // ==================== Q & A MANAGER OFFICIAL NOTICE FORMATS (3) ====================
            [
                'target_role' => 'QA_MANAGER',
                'slug' => 'pcp-qa-delayed-paper-review',
                'name' => 'Reminder: Delayed Review / Final Approval of Question Papers',
                'category' => 'COMPLIANCE_WARNING',
                'custom_type_label' => 'Delayed Q & A Review',
                'severity' => 'WARNING',
                'reference_prefix' => 'No./AHO-QA/',
                'default_subject' => 'Reminder: Timely Q & A review and final approval of submitted question papers',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>This is to bring to your attention that one or more teacher-submitted question papers in the Q &amp; A approval queue for <strong>{{campus_name}} ({{campus_code}})</strong> as of <strong>{{notice_date_slash}}</strong> have remained pending review beyond the prescribed turnaround window.</p>',
                    '<p>Because submitted question papers are finalized strictly after Q &amp; A Manager approval, delays in review directly affect proofreading, printing schedules, and timely exam readiness.</p>',
                    '<p>Please clear all pending submissions immediately and ensure every submitted paper is either approved as final or returned with clear revision remarks.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Wing', 'Paper / Batch', 'Status Pending', 'Action Required'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{campus_code}}', '{{batch_name}}', 'PENDING Q & A APPROVAL', 'Approve or Return with Remarks'],
                    ],
                ],
                'default_action_note' => 'Clear pending Q & A approval queue today and acknowledge this reminder.',
                'default_cc' => 'Academic Head ({{campus_code}}) · Test Cell',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'QA_MANAGER',
                'slug' => 'pcp-qa-missed-error-audit',
                'name' => 'Notice: Post-Approval Errors Found in Finalized Question Paper',
                'category' => 'COMPLAINT',
                'custom_type_label' => 'Q & A Audit Lapse',
                'severity' => 'URGENT',
                'reference_prefix' => 'No./AHO-QA/',
                'default_subject' => 'Notice: Errors detected in finalized question paper after Q & A approval',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>It has come to the attention of Academic Operations on <strong>{{notice_date_slash}}</strong> that factual, typographical, or answer-key errors were identified in a circulated question paper (<strong>{{batch_name}}</strong>) that had already received final Q &amp; A Manager approval.</p>',
                    '<p>The Q &amp; A finalization gate exists specifically to eliminate avoidable errors before printing and student circulation. Thorough verification of every question, option, and key is mandatory before marking any paper as Approved &amp; Final.</p>',
                    '<p>Please submit a concise explanation and confirm strengthened checklist verification prior to future approvals.</p>',
                ]),
                'structured_table_json' => [
                    'columns' => ['Date', 'Subject / Batch', 'Error Summary', 'Impact', 'Preventive Action'],
                    'rows' => [
                        ['{{notice_date_slash}}', '{{batch_name}}', 'Answer key / factual error', 'Post-print correction required', 'Mandatory dual key check'],
                    ],
                ],
                'default_action_note' => 'Submit written explanation within the reply timeline and reinforce pre-approval verification checklist.',
                'default_cc' => 'Principal · Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
            [
                'target_role' => 'QA_MANAGER',
                'slug' => 'pcp-qa-pending-assignment-tracking',
                'name' => 'Advisory: Overdue Unsubmitted Papers Require Timely Escalation',
                'category' => 'NOTICE',
                'custom_type_label' => 'Overdue Tracking',
                'severity' => 'INFO',
                'reference_prefix' => 'No./AHO-QA/',
                'default_subject' => 'Advisory: Proactive tracking and escalation of overdue question paper tasks',
                'default_salutation' => 'Dear {{recipient_name}},',
                'body_html' => implode("\n", [
                    '<p>A review of the standalone Question Paper tracker for <strong>{{campus_name}} ({{campus_code}})</strong> on <strong>{{notice_date_slash}}</strong> shows overdue unsubmitted paper tasks awaiting follow-up and formal notice dispatch.</p>',
                    '<p>Please actively monitor upcoming deadlines in the Q &amp; A Paper Desk, coordinate with concerned teachers before cutoff, and escalate chronic delays with linked formal notices as needed.</p>',
                ]),
                'structured_table_json' => null,
                'default_action_note' => 'Follow up with teachers on all overdue tasks and keep Academic Head updated.',
                'default_cc' => 'Academic Head ({{campus_code}})',
                'default_signatory' => '{{ah_name}}',
                'default_designation' => 'Academic Head ({{campus_code}}) Campus',
                'default_contact_line' => $defaultWebsite,
                'is_system' => true,
                'is_active' => true,
            ],
        ];
    }
}
