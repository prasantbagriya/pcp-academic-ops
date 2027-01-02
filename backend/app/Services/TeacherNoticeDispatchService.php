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

final class TeacherNoticeDispatchService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly BrevoEmailService $brevoEmailService,
        private readonly DualNotificationService $notificationService,
        private readonly NoticeTemplateService $templateService,
        private readonly PenaltyLedgerService $penaltyLedgerService,
    ) {}

    /**
     * Persist a TeacherNotice, build its formatted A4 Formal Notice PDF,
     * optionally attach the Daily Report PDF, and dispatch Email & Push channels.
     *
     * @param  array<int, array{field: string, old: string, new: string}>  $changes
     * @param  array<string, mixed>|null  $structuredTable
     * @param  array<string, mixed>  $contextOverrides
     */
    public function issueNotice(
        Faculty $faculty,
        User $issuer,
        string $noticeDate,
        string $category,
        string $severity,
        string $title,
        string $message,
        ?int $relatedObjectionId = null,
        array $changes = [],
        ?int $templateId = null,
        ?string $referenceNo = null,
        ?string $customTypeLabel = null,
        ?string $salutation = null,
        ?string $bodyHtml = null,
        ?array $structuredTable = null,
        ?string $actionRequired = null,
        ?string $replyDueDate = null,
        ?string $ccLine = null,
        ?string $signatoryLine = null,
        ?string $signatoryDesignation = null,
        ?string $contactLine = null,
        bool $sendEmail = true,
        bool $sendPush = true,
        bool $includeDailyReportPdf = false,
        array $contextOverrides = [],
        ?int $campusId = null,
        ?string $ahContactName = null,
        ?string $ahContactPhone = null,
        ?int $penaltyRuleId = null,
        ?bool $applyFaultPoints = null,
        ?int $faultQuantity = null,
        ?int $faultPointsOverride = null,
        ?string $customFaultName = null,
    ): TeacherNotice {
        $faculty->loadMissing(['user.pushSubscriptions', 'homeCampus']);
        $window = $this->windowService->windowForDate($noticeDate);

        $hydrated = $this->hydrateUnsavedNotice(
            faculty: $faculty,
            issuer: $issuer,
            noticeDate: $noticeDate,
            weekStartDate: $window['week_start'],
            category: $category,
            severity: $severity,
            title: $title,
            message: $message,
            relatedObjectionId: $relatedObjectionId,
            templateId: $templateId,
            referenceNo: $referenceNo,
            customTypeLabel: $customTypeLabel,
            salutation: $salutation,
            bodyHtml: $bodyHtml,
            structuredTable: $structuredTable,
            actionRequired: $actionRequired,
            replyDueDate: $replyDueDate,
            ccLine: $ccLine,
            signatoryLine: $signatoryLine,
            signatoryDesignation: $signatoryDesignation,
            contactLine: $contactLine,
            includeDailyReportPdf: $includeDailyReportPdf || $category === 'RESOLUTION_UPDATE',
            contextOverrides: $contextOverrides,
            campusId: $campusId,
            ahContactName: $ahContactName,
            ahContactPhone: $ahContactPhone,
            penaltyRuleId: $penaltyRuleId,
            applyFaultPoints: $applyFaultPoints,
            faultQuantity: $faultQuantity,
            faultPointsOverride: $faultPointsOverride,
            customFaultName: $customFaultName,
        );

        $hydrated->email_status = $sendEmail ? 'PENDING' : 'SKIPPED';
        $hydrated->push_status = $sendPush ? 'QUEUED' : 'SKIPPED';
        $hydrated->reply_status = 'NONE';
        $hydrated->save();

        $linkedFault = $this->penaltyLedgerService->createFromNotice($hydrated, $issuer);

        $notice = $hydrated->fresh(['campus.academicHeadUser', 'issuer', 'ahReviewer', 'faculty.homeCampus', 'template', 'penaltyRule', 'penaltyEntries']);

        $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($notice->reference_no ?? $notice->id)) ?: (string) $notice->id;
        $noticePdfFilename = "PCP_Notice_{$faculty->faculty_code}_{$safeRef}.pdf";
        $noticePdfBinary = $this->pdfService->renderFormalNoticePdfBinary($notice);

        $extraAttachments = [];
        if ($notice->include_daily_report_pdf) {
            $extraAttachments[] = [
                'name' => "PCP_Report_{$faculty->faculty_code}_{$noticeDate}.pdf",
                'binary' => $this->pdfService->renderPdfBinary($faculty, $noticeDate),
            ];
        }

        $emailResult = ['success' => false, 'message' => 'Skipped by issuer'];
        if ($sendEmail) {
            $emailResult = $this->brevoEmailService->sendTeacherNoticeEmail(
                user: $faculty->user,
                faculty: $faculty,
                notice: $notice,
                pdfBinary: $noticePdfBinary,
                pdfFilename: $noticePdfFilename,
                issuerName: $notice->signatory_line ?: $issuer->name,
                extraAttachments: $extraAttachments,
            );
        }

        $pushStatus = 'SKIPPED';
        if ($sendPush) {
            $categoryLabel = $notice->displayCategoryLabel();
            $defaultChanges = [
                ['field' => 'Notice Type', 'old' => '—', 'new' => "{$categoryLabel} ({$severity})"],
                ['field' => 'Ref / Date', 'old' => '—', 'new' => ($notice->reference_no ? "{$notice->reference_no} · " : '').$noticeDate],
                ['field' => 'Formal Notice PDF', 'old' => '—', 'new' => $noticePdfFilename.' (Attached)'],
            ];
            if ((int) ($notice->fault_total_points ?? 0) > 0) {
                $faultState = $linkedFault?->status === 'ACTIVE' ? 'Active in Fault Ledger' : 'Pending Notice / AH Approval';
                $defaultChanges[] = [
                    'field' => 'Linked Fault Point',
                    'old' => '—',
                    'new' => "{$notice->fault_rule_name} (+{$notice->fault_total_points} pt · {$faultState})",
                ];
            }
            $noticeChanges = $changes !== [] ? $changes : $defaultChanges;

            $notifyResult = $this->notificationService->notifyChange(
                faculty: $faculty,
                targetUser: $faculty->user,
                scheduleDate: $noticeDate,
                eventType: 'TEACHER_NOTICE',
                eventLabel: $category === 'COMPLAINT' ? 'Teacher Complaint' : $categoryLabel,
                title: $notice->title,
                reason: $notice->message,
                changes: $noticeChanges,
                actor: $issuer,
                targetUrl: '/notices',
            );
            $pushStatus = ($notifyResult['web_push_logged'] ?? 0) > 0 ? 'SENT' : 'SKIPPED';
        }

        $notice->update([
            'email_status' => $sendEmail ? ($emailResult['success'] ? 'SENT' : 'FAILED') : 'SKIPPED',
            'email_error' => $sendEmail && ! $emailResult['success'] ? $emailResult['message'] : null,
            'push_status' => $pushStatus,
        ]);

        return $notice->fresh(['campus.academicHeadUser', 'issuer', 'ahReviewer', 'faculty.homeCampus', 'template', 'penaltyRule', 'penaltyEntries']);
    }

    /**
     * Hydrate an in-memory TeacherNotice (resolved tokens + sanitized HTML + reference no)
     * so live PDF previews match saved notices identically.
     *
     * @param  array<string, mixed>|null  $structuredTable
     * @param  array<string, mixed>  $contextOverrides
     */
    public function hydrateUnsavedNotice(
        Faculty $faculty,
        User $issuer,
        string $noticeDate,
        string $weekStartDate,
        string $category,
        string $severity,
        string $title,
        string $message,
        ?int $relatedObjectionId = null,
        ?int $templateId = null,
        ?string $referenceNo = null,
        ?string $customTypeLabel = null,
        ?string $salutation = null,
        ?string $bodyHtml = null,
        ?array $structuredTable = null,
        ?string $actionRequired = null,
        ?string $replyDueDate = null,
        ?string $ccLine = null,
        ?string $signatoryLine = null,
        ?string $signatoryDesignation = null,
        ?string $contactLine = null,
        bool $includeDailyReportPdf = false,
        array $contextOverrides = [],
        ?int $campusId = null,
        ?string $ahContactName = null,
        ?string $ahContactPhone = null,
        ?int $penaltyRuleId = null,
        ?bool $applyFaultPoints = null,
        ?int $faultQuantity = null,
        ?int $faultPointsOverride = null,
        ?string $customFaultName = null,
    ): TeacherNotice {
        $resolvedCampus = $campusId !== null
            ? Campus::query()->with('academicHeadUser')->find($campusId)
            : (($issuer->wingRestrictedCampusIds() !== null && count($issuer->wingRestrictedCampusIds()) === 1)
                ? Campus::query()->with('academicHeadUser')->find($issuer->wingRestrictedCampusIds()[0])
                : ($faculty->homeCampus ?? $issuer->campus));
        $wingProfile = $resolvedCampus?->effectiveNoticeProfile();

        $tokens = $this->templateService->buildTokenContext($faculty, $issuer, $noticeDate, [
            ...$contextOverrides,
            'signatory_designation' => $signatoryDesignation,
        ], $resolvedCampus);

        $resolvedTitle = mb_substr(trim($this->templateService->resolveTextTokens($title, $tokens, false)), 0, 200);
        $resolvedSalutation = $salutation !== null && trim($salutation) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($salutation, $tokens, false)), 0, 160)
            : "Dear {$faculty->name},";

        $sanitizedInputHtml = $bodyHtml !== null && trim($bodyHtml) !== ''
            ? NoticeHtmlSanitizer::sanitize($bodyHtml)
            : NoticeHtmlSanitizer::plainTextToHtml($message);
        $resolvedBodyHtml = NoticeHtmlSanitizer::sanitize(
            $this->templateService->resolveTextTokens($sanitizedInputHtml, $tokens, true)
        );
        $resolvedPlainMessage = trim($message) !== '' && ($bodyHtml === null || trim($bodyHtml) === '')
            ? trim($this->templateService->resolveTextTokens($message, $tokens, false))
            : NoticeHtmlSanitizer::toPlainText($resolvedBodyHtml);

        if ($resolvedPlainMessage === '') {
            $resolvedPlainMessage = $resolvedTitle;
        }

        $sanitizedTable = NoticeHtmlSanitizer::sanitizeStructuredTable($structuredTable);
        $resolvedTable = $this->templateService->resolveTableTokens($sanitizedTable, $tokens);

        $resolvedAction = $actionRequired !== null && trim($actionRequired) !== ''
            ? trim($this->templateService->resolveTextTokens($actionRequired, $tokens, false))
            : null;
        $resolvedCc = $ccLine !== null && trim($ccLine) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($ccLine, $tokens, false)), 0, 200)
            : null;
        $resolvedSignatory = $signatoryLine !== null && trim($signatoryLine) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($signatoryLine, $tokens, false)), 0, 160)
            : ($wingProfile['academic_head_name'] ?? $issuer->name);
        $resolvedDesignation = $signatoryDesignation !== null && trim($signatoryDesignation) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($signatoryDesignation, $tokens, false)), 0, 160)
            : ($tokens['{{issuer_designation}}'] ?? 'Academic Head');
        $defaultWingContact = ($wingProfile['wing_website'] ?? 'www.pcpsikar.com')
            .' · '.($wingProfile['wing_contact_email'] ?? 'pcpsikar@gmail.com');
        $resolvedContact = $contactLine !== null && trim($contactLine) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($contactLine, $tokens, false)), 0, 220)
            : $defaultWingContact;
        $resolvedAhName = $ahContactName !== null && trim($ahContactName) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($ahContactName, $tokens, false)), 0, 120)
            : ($wingProfile['academic_head_name'] ?? $issuer->name);
        $resolvedAhPhone = $ahContactPhone !== null && trim($ahContactPhone) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($ahContactPhone, $tokens, false)), 0, 32)
            : ($wingProfile['academic_head_phone'] ?? null);
        $resolvedReplyDue = $replyDueDate !== null && trim($replyDueDate) !== ''
            ? trim($replyDueDate)
            : ($category !== 'RESOLUTION_UPDATE'
                ? (Carbon::canBeCreatedFromFormat($noticeDate, 'Y-m-d')
                    ? Carbon::createFromFormat('Y-m-d', $noticeDate, 'Asia/Kolkata')->addDays(2)->toDateString()
                    : now('Asia/Kolkata')->addDays(2)->toDateString())
                : null);

        $tpl = $templateId !== null
            ? NoticeTemplate::query()->with('penaltyRule')->find($templateId)
            : null;

        $templatePrefix = 'No./AHO/';
        if ($tpl !== null && trim((string) $tpl->reference_prefix) !== '') {
            $templatePrefix = trim((string) $tpl->reference_prefix);
        }
        // Notice Reference No. is strictly system-generated from saved DB sequence (tamper-proof; ignores client input).
        $resolvedRef = $this->templateService->generateReferenceNo(
            $templatePrefix,
            $noticeDate,
            $resolvedCampus?->id,
            $resolvedCampus?->code,
            $faculty->id,
        );

        $shouldApplyFault = $applyFaultPoints
            ?? ($penaltyRuleId !== null
                || trim((string) $customFaultName) !== ''
                || ($tpl !== null && $tpl->apply_fault_points && $tpl->penalty_rule_id !== null));

        $resolvedFaultRuleId = null;
        $resolvedFaultCode = null;
        $resolvedFaultName = null;
        $resolvedFaultUnitPts = 0;
        $resolvedFaultQty = 1;
        $resolvedFaultTotalPts = 0;

        if ($shouldApplyFault) {
            $resolvedRule = null;
            if ($penaltyRuleId !== null) {
                $resolvedRule = PenaltyRule::query()->find($penaltyRuleId);
            } elseif (trim((string) $customFaultName) === '' && $tpl !== null && $tpl->penalty_rule_id !== null) {
                $resolvedRule = $tpl->penaltyRule ?? PenaltyRule::query()->find($tpl->penalty_rule_id);
            }

            if ($resolvedRule !== null || trim((string) $customFaultName) !== '') {
                $resolvedFaultQty = max(1, min(100, (int) ($faultQuantity ?? $tpl?->default_fault_quantity ?? 1)));
                if (
                    $resolvedRule !== null
                    && PenaltyRule::isPaperCorrectionTierCode($resolvedRule->code)
                    && $faultPointsOverride === null
                ) {
                    $tierRule = PenaltyRule::resolvePaperCorrectionTier($resolvedFaultQty) ?? $resolvedRule;
                    $resolvedFaultRuleId = $tierRule->id;
                    $resolvedFaultCode = $tierRule->code;
                    $resolvedFaultName = $tierRule->name;
                    $resolvedFaultUnitPts = max(1, (int) $tierRule->default_points);
                    $resolvedFaultTotalPts = $resolvedFaultUnitPts;
                } else {
                    $resolvedFaultRuleId = $resolvedRule?->id;
                    $resolvedFaultCode = $resolvedRule?->code ?: 'CUSTOM_NOTICE_FAULT';
                    $resolvedFaultName = $resolvedRule?->name ?: mb_substr(trim((string) $customFaultName), 0, 120);
                    $resolvedFaultUnitPts = $faultPointsOverride !== null
                        ? max(1, min(50, $faultPointsOverride))
                        : max(1, (int) ($resolvedRule?->default_points ?? 2));
                    $resolvedFaultTotalPts = (
                        $resolvedRule !== null && PenaltyRule::isPaperCorrectionTierCode($resolvedRule->code)
                    )
                        ? $resolvedFaultUnitPts
                        : ($resolvedFaultUnitPts * $resolvedFaultQty);
                }
            }
        }

        $notice = new TeacherNotice([
            'faculty_id' => $faculty->id,
            'campus_id' => $resolvedCampus?->id,
            'issued_by_user_id' => $issuer->id,
            'related_objection_id' => $relatedObjectionId,
            'template_id' => $templateId,
            'penalty_rule_id' => $resolvedFaultRuleId,
            'fault_rule_code' => $resolvedFaultCode,
            'fault_rule_name' => $resolvedFaultName,
            'fault_points_per_unit' => $resolvedFaultUnitPts,
            'fault_quantity' => $resolvedFaultQty,
            'fault_total_points' => $resolvedFaultTotalPts,
            'notice_date' => $noticeDate,
            'week_start_date' => $weekStartDate,
            'reference_no' => $resolvedRef,
            'category' => $category,
            'custom_type_label' => $customTypeLabel !== null && trim($customTypeLabel) !== ''
                ? mb_substr(trim($customTypeLabel), 0, 80)
                : null,
            'severity' => $severity,
            'title' => $resolvedTitle,
            'salutation' => $resolvedSalutation,
            'message' => mb_substr($resolvedPlainMessage, 0, 8000),
            'body_html' => $resolvedBodyHtml,
            'structured_table_json' => $resolvedTable,
            'action_required' => $resolvedAction,
            'reply_due_date' => $resolvedReplyDue,
            'cc_line' => $resolvedCc,
            'signatory_line' => $resolvedSignatory,
            'signatory_designation' => $resolvedDesignation,
            'contact_line' => $resolvedContact,
            'ah_contact_name' => $resolvedAhName ?: null,
            'ah_contact_phone' => $resolvedAhPhone ?: null,
            'include_daily_report_pdf' => $includeDailyReportPdf,
            'reply_status' => 'NONE',
        ]);
        $notice->setRelation('faculty', $faculty);
        $notice->setRelation('issuer', $issuer);
        if ($resolvedCampus !== null) {
            $notice->setRelation('campus', $resolvedCampus);
        }

        return $notice;
    }
}
