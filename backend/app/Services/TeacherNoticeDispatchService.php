<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Faculty;
use App\Models\TeacherNotice;
use App\Models\User;

final class TeacherNoticeDispatchService
{
    public function __construct(
        private readonly ResolutionWindowService $windowService,
        private readonly TeacherReportPdfService $pdfService,
        private readonly BrevoEmailService $brevoEmailService,
        private readonly DualNotificationService $notificationService,
    ) {}

    /**
     * Persist a TeacherNotice, dispatch a Push notification with reason/diff,
     * generate the Teacher's daily/weekly/complaints PDF report, and email it via Brevo.
     *
     * @param  array<int, array{field: string, old: string, new: string}>  $changes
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
    ): TeacherNotice {
        $faculty->loadMissing(['user.pushSubscriptions']);
        $window = $this->windowService->windowForDate($noticeDate);

        $notice = TeacherNotice::query()->create([
            'faculty_id' => $faculty->id,
            'issued_by_user_id' => $issuer->id,
            'related_objection_id' => $relatedObjectionId,
            'notice_date' => $noticeDate,
            'week_start_date' => $window['week_start'],
            'category' => $category,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'email_status' => 'PENDING',
            'push_status' => 'QUEUED',
        ]);

        $pdfFilename = "PCP_Report_{$faculty->faculty_code}_{$noticeDate}.pdf";
        $pdfBinary = $this->pdfService->renderPdfBinary($faculty, $noticeDate);

        $emailResult = $this->brevoEmailService->sendTeacherNoticeEmail(
            user: $faculty->user,
            faculty: $faculty,
            notice: $notice,
            pdfBinary: $pdfBinary,
            pdfFilename: $pdfFilename,
            issuerName: $issuer->name,
        );

        $noticeChanges = $changes !== [] ? $changes : [
            ['field' => 'Notice Category', 'old' => '—', 'new' => "{$category} ({$severity})"],
            ['field' => 'Report Date', 'old' => '—', 'new' => $noticeDate],
            ['field' => 'PDF Report', 'old' => '—', 'new' => $pdfFilename.' (Attached)'],
        ];

        $notifyResult = $this->notificationService->notifyChange(
            faculty: $faculty,
            targetUser: $faculty->user,
            scheduleDate: $noticeDate,
            eventType: 'TEACHER_NOTICE',
            eventLabel: $category === 'COMPLAINT' ? 'Teacher Complaint' : 'Teacher Notice',
            title: $title,
            reason: $message,
            changes: $noticeChanges,
            actor: $issuer,
            targetUrl: '/notices',
        );

        $notice->update([
            'email_status' => $emailResult['success'] ? 'SENT' : 'FAILED',
            'email_error' => $emailResult['success'] ? null : $emailResult['message'],
            'push_status' => ($notifyResult['web_push_logged'] ?? 0) > 0 ? 'SENT' : 'SKIPPED',
        ]);

        return $notice->fresh(['issuer', 'faculty']);
    }
}
