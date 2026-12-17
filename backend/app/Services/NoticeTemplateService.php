<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Campus;
use App\Models\Faculty;
use App\Models\NoticeTemplate;
use App\Models\PenaltyRule;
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

        foreach ($this->systemPresets() as $preset) {
            $faultCode = (string) ($preset['_fault_rule_code'] ?? '');
            $defaultQty = max(1, (int) ($preset['_default_fault_quantity'] ?? 1));
            unset($preset['_fault_rule_code'], $preset['_default_fault_quantity']);

            $ruleId = $faultCode !== '' && $rulesByCode->has($faultCode)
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
                if ($hasFaultCols && $existing->penalty_rule_id === null && $ruleId !== null) {
                    $updates['penalty_rule_id'] = $ruleId;
                    $updates['apply_fault_points'] = true;
                    $updates['default_fault_quantity'] = $defaultQty;
                }
                $existing->forceFill($updates)->saveQuietly();
            } else {
                $updates = [];
                if ($existing->is_system && $existing->default_contact_line === 'www.pcpsikar.com · pcpsikar@gmail.com · 9610-44-7938') {
                    $updates['default_contact_line'] = $preset['default_contact_line'];
                }
                if ($hasFaultCols && $existing->is_system && $existing->penalty_rule_id === null && $ruleId !== null) {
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
        ];
    }
}
