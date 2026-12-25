<?php

declare(strict_types=1);

use App\DomainMail\Controllers\MailAdminController;
use App\DomainMail\Controllers\MailInboxController;
use Illuminate\Support\Facades\Route;

// Domain Email Control Center & In-App Inbox (modular isolation matching SupportDesk pattern)
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
    // Super Admin / IT Mailbox Management
    Route::middleware('perm:mailbox_management')->prefix('mail-admin')->group(function (): void {
        Route::get('/overview', [MailAdminController::class, 'overview']);
        Route::get('/dns-health', [MailAdminController::class, 'dnsHealth']);
        Route::get('/users-lookup', [MailAdminController::class, 'usersLookup']);
        Route::get('/mailboxes', [MailAdminController::class, 'indexMailboxes']);
        Route::post('/sync', [MailAdminController::class, 'syncFromProvider']);
        Route::post('/mailboxes', [MailAdminController::class, 'storeMailbox']);
        Route::put('/mailboxes/{mailbox}', [MailAdminController::class, 'updateMailbox']);
        Route::post('/mailboxes/{mailbox}/reset-password', [MailAdminController::class, 'resetPassword']);
        Route::put('/mailboxes/{mailbox}/quota', [MailAdminController::class, 'updateQuota']);
        Route::post('/mailboxes/{mailbox}/suspension', [MailAdminController::class, 'setSuspension']);
        Route::post('/mailboxes/{mailbox}/webmail-sso', [MailAdminController::class, 'webmailSso']);
        Route::post('/mailboxes/{mailbox}/sync-inbox', [MailAdminController::class, 'syncMailboxInbox']);
        Route::post('/mailboxes/{mailbox}/test-email', [MailAdminController::class, 'sendTestEmail']);
        Route::get('/mailboxes/{mailbox}/members', [MailAdminController::class, 'listMembers']);
        Route::put('/mailboxes/{mailbox}/members', [MailAdminController::class, 'syncMembers']);
        Route::get('/forwarders', [MailAdminController::class, 'listForwarders']);
        Route::post('/forwarders', [MailAdminController::class, 'storeForwarder']);
        Route::delete('/forwarders', [MailAdminController::class, 'removeForwarder']);
        Route::get('/templates', [MailAdminController::class, 'listTemplates']);
        Route::post('/templates', [MailAdminController::class, 'storeTemplate']);
        Route::put('/templates/{template}', [MailAdminController::class, 'updateTemplate']);
        Route::get('/logs', [MailAdminController::class, 'logs']);
    });

    // Staff & Shared Team In-App Email Inbox
    Route::middleware('perm:mail_inbox')->prefix('mail')->group(function (): void {
        Route::get('/mailboxes', [MailInboxController::class, 'myMailboxes']);
        Route::get('/templates', [MailInboxController::class, 'templates']);
        Route::get('/team-members', [MailInboxController::class, 'teamMembers']);
        Route::post('/mailboxes/{mailbox}/connect-inapp', [MailInboxController::class, 'connectInApp'])->middleware('throttle:password-verify');
        Route::post('/mailboxes/{mailbox}/disconnect-inapp', [MailInboxController::class, 'disconnectInApp']);
        Route::post('/mailboxes/{mailbox}/webmail-sso', [MailInboxController::class, 'webmailSso']);
        Route::post('/mailboxes/{mailbox}/sync', [MailInboxController::class, 'syncShared']);
        Route::post('/compose', [MailInboxController::class, 'compose']);

        // Shared Department Mailboxes (MariaDB-backed threads, assignments, notes, tickets)
        Route::get('/threads', [MailInboxController::class, 'listThreads']);
        Route::get('/threads/{thread}', [MailInboxController::class, 'showThread']);
        Route::patch('/threads/{thread}', [MailInboxController::class, 'updateThread']);
        Route::post('/threads/{thread}/reply', [MailInboxController::class, 'replyThread']);
        Route::post('/threads/{thread}/convert-ticket', [MailInboxController::class, 'convertToTicket']);
        Route::get('/attachments/{attachment}/download', [MailInboxController::class, 'downloadAttachment']);

        // Personal Mailboxes (Live IMAP — zero duplication in MariaDB)
        Route::get('/live/{mailbox}/folders', [MailInboxController::class, 'liveFolders']);
        Route::get('/live/{mailbox}/messages', [MailInboxController::class, 'liveMessages']);
        Route::get('/live/{mailbox}/message', [MailInboxController::class, 'liveMessage']);
        Route::post('/live/{mailbox}/action', [MailInboxController::class, 'liveAction']);
        Route::get('/live/{mailbox}/attachment', [MailInboxController::class, 'liveAttachment']);
    });
});
