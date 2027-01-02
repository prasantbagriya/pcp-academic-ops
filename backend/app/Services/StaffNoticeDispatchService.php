<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Building;
use App\Models\Campus;
use App\Models\NoticeTemplate;
use App\Models\StaffNotice;
use App\Models\User;
use App\Support\NoticeHtmlSanitizer;
use Carbon\Carbon;

final class StaffNoticeDispatchService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly BrevoEmailService $brevoEmailService,
        private readonly DualNotificationService $notificationService,
        private readonly NoticeTemplateService $templateService,
    ) {}

    /**
     * Persist a StaffNotice for a Floor Incharge, Building Incharge, or OCS Scheduler,
     * generate its A4 Formal Notice PDF, and optionally send Email & Push/In-App alert.
     *
     * @param  array<string, mixed>|null  $structuredTable
     * @param  array<string, mixed>  $contextOverrides
     */
    public function issueNotice(
        User $recipient,
        User $issuer,
        string $noticeDate,
        string $category,
        string $severity,
        string $title,
        string $message,
        ?int $templateId = null,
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
        array $contextOverrides = [],
        ?int $campusId = null,
        ?int $buildingId = null,
        ?string $ahContactName = null,
        ?string $ahContactPhone = null,
    ): StaffNotice {
        $recipient->loadMissing(['pushSubscriptions', 'campus', 'assignedBuilding', 'assignedBuildings']);
        $window = $this->windowService->windowForDate($noticeDate);

        $hydrated = $this->hydrateUnsavedNotice(
            recipient: $recipient,
            issuer: $issuer,
            noticeDate: $noticeDate,
            weekStartDate: $window['week_start'],
            category: $category,
            severity: $severity,
            title: $title,
            message: $message,
            templateId: $templateId,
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
            contextOverrides: $contextOverrides,
            campusId: $campusId,
            buildingId: $buildingId,
            ahContactName: $ahContactName,
            ahContactPhone: $ahContactPhone,
        );

        $hydrated->email_status = $sendEmail ? 'PENDING' : 'SKIPPED';
        $hydrated->push_status = $sendPush ? 'QUEUED' : 'SKIPPED';
        $hydrated->reply_status = 'NONE';
        $hydrated->save();

        $notice = $hydrated->fresh([
            'campus.academicHeadUser',
            'building.campus.academicHeadUser',
            'recipient.campus',
            'recipient.assignedBuilding',
            'recipient.assignedBuildings',
            'issuer',
            'ahReviewer',
            'template',
        ]);

        $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($notice->reference_no ?? $notice->id)) ?: (string) $notice->id;
        $roleCode = preg_replace('/[^A-Za-z0-9]/', '', (string) $notice->recipient_role) ?: 'STAFF';
        $noticePdfFilename = "PCP_Staff_Notice_{$roleCode}_{$recipient->id}_{$safeRef}.pdf";
        $noticePdfBinary = $this->pdfService->renderStaffNoticePdfBinary($notice);

        $emailResult = ['success' => false, 'message' => 'Skipped by issuer'];
        if ($sendEmail) {
            $emailResult = $this->brevoEmailService->sendStaffNoticeEmail(
                recipient: $recipient,
                notice: $notice,
                pdfBinary: $noticePdfBinary,
                pdfFilename: $noticePdfFilename,
                issuerName: $notice->signatory_line ?: $issuer->name,
            );
        }

        $pushStatus = 'SKIPPED';
        if ($sendPush) {
            $categoryLabel = $notice->displayCategoryLabel();
            $notifyResult = $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $recipient,
                scheduleDate: $noticeDate,
                eventType: 'STAFF_OFFICIAL_NOTICE',
                eventLabel: $categoryLabel,
                title: $notice->title,
                reason: $notice->message,
                changes: [
                    ['field' => 'Notice Type', 'old' => '—', 'new' => "{$categoryLabel} ({$severity})"],
                    ['field' => 'Role', 'old' => '—', 'new' => $notice->roleLabel()],
                    ['field' => 'Ref / Date', 'old' => '—', 'new' => ($notice->reference_no ? "{$notice->reference_no} · " : '').$noticeDate],
                ],
                actor: $issuer,
                targetUrl: '/profile?section=notices',
            );
            $pushStatus = ($notifyResult['web_push_logged'] ?? 0) > 0 ? 'SENT' : 'IN_APP_READY';
        }

        $notice->update([
            'email_status' => $sendEmail ? ($emailResult['success'] ? 'SENT' : 'FAILED') : 'SKIPPED',
            'email_error' => $sendEmail && ! $emailResult['success'] ? $emailResult['message'] : null,
            'push_status' => $pushStatus,
        ]);

        return $notice->fresh([
            'campus.academicHeadUser',
            'building.campus.academicHeadUser',
            'recipient.campus',
            'recipient.assignedBuilding',
            'recipient.assignedBuildings',
            'issuer',
            'ahReviewer',
            'template',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $structuredTable
     * @param  array<string, mixed>  $contextOverrides
     */
    public function hydrateUnsavedNotice(
        User $recipient,
        User $issuer,
        string $noticeDate,
        string $weekStartDate,
        string $category,
        string $severity,
        string $title,
        string $message,
        ?int $templateId = null,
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
        array $contextOverrides = [],
        ?int $campusId = null,
        ?int $buildingId = null,
        ?string $ahContactName = null,
        ?string $ahContactPhone = null,
    ): StaffNotice {
        $recipient->loadMissing(['campus', 'assignedBuilding.campus', 'assignedBuildings.campus']);
        $resolvedBuilding = $buildingId !== null
            ? Building::query()->with('campus')->find($buildingId)
            : ($recipient->assignedBuilding ?? $recipient->assignedBuildings->first());

        $resolvedCampus = $campusId !== null
            ? Campus::query()->with('academicHeadUser')->find($campusId)
            : (($issuer->wingRestrictedCampusIds() !== null && count($issuer->wingRestrictedCampusIds()) === 1)
                ? Campus::query()->with('academicHeadUser')->find($issuer->wingRestrictedCampusIds()[0])
                : ($resolvedBuilding?->campus ?? $recipient->campus ?? $issuer->campus));
        $wingProfile = $resolvedCampus?->effectiveNoticeProfile();

        $recipientRole = strtoupper((string) ($recipient->role?->value ?? 'FLOOR_INCHARGE'));
        $tokens = $this->templateService->buildTokenContextForStaff(
            recipient: $recipient,
            issuer: $issuer,
            noticeDate: $noticeDate,
            overrides: [
                ...$contextOverrides,
                'signatory_designation' => $signatoryDesignation,
            ],
            noticeCampus: $resolvedCampus,
            building: $resolvedBuilding,
        );

        $resolvedTitle = mb_substr(trim($this->templateService->resolveTextTokens($title, $tokens, false)), 0, 200);
        $resolvedSalutation = $salutation !== null && trim($salutation) !== ''
            ? mb_substr(trim($this->templateService->resolveTextTokens($salutation, $tokens, false)), 0, 160)
            : "Dear {$recipient->name},";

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
            : (Carbon::canBeCreatedFromFormat($noticeDate, 'Y-m-d')
                ? Carbon::createFromFormat('Y-m-d', $noticeDate, 'Asia/Kolkata')->addDays(2)->toDateString()
                : now('Asia/Kolkata')->addDays(2)->toDateString());

        $tpl = $templateId !== null ? NoticeTemplate::query()->find($templateId) : null;
        $defaultPrefix = match ($recipientRole) {
            'BUILDING_INCHARGE' => 'No./AHO-BI/',
            'SCHEDULER' => 'No./AHO-OCS/',
            default => 'No./AHO-FI/',
        };
        $templatePrefix = ($tpl !== null && trim((string) $tpl->reference_prefix) !== '')
            ? trim((string) $tpl->reference_prefix)
            : $defaultPrefix;

        $resolvedRef = $this->templateService->generateReferenceNoForStaff(
            prefix: $templatePrefix,
            campusId: $resolvedCampus?->id,
            campusCode: $resolvedCampus?->code,
            recipientUserId: $recipient->id,
            targetRole: $recipientRole,
        );

        $notice = new StaffNotice([
            'recipient_user_id' => $recipient->id,
            'recipient_role' => $recipientRole,
            'campus_id' => $resolvedCampus?->id,
            'building_id' => $resolvedBuilding?->id,
            'issued_by_user_id' => $issuer->id,
            'template_id' => $templateId,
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
            'reply_status' => 'NONE',
        ]);
        $notice->setRelation('recipient', $recipient);
        $notice->setRelation('issuer', $issuer);
        if ($resolvedCampus !== null) {
            $notice->setRelation('campus', $resolvedCampus);
        }
        if ($resolvedBuilding !== null) {
            $notice->setRelation('building', $resolvedBuilding);
        }

        return $notice;
    }
}
