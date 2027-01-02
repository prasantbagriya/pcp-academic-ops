<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use App\DomainMail\Models\MailAttachment;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailSyncLog;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email as SymfonyEmail;
use Symfony\Component\Mime\Part\DataPart;

final class MailSyncAndSendService
{
    public function __construct(
        private readonly MimeMessageParser $parser,
    ) {}

    /**
     * Incrementally sync a SHARED mailbox from cPanel IMAP into MariaDB (`mail_threads` / `mail_messages` / `mail_attachments`).
     * Uses Message-ID deduplication so re-running never creates duplicate emails.
     *
     * @return array{fetched: int, skipped: int, errors: list<string>}
     */
    public function syncSharedMailbox(StaffMailbox $mailbox, ?User $actor = null): array
    {
        if ($mailbox->suspended_login) {
            return [
                'fetched' => 0,
                'skipped' => 0,
                'errors' => ['Login access for this mailbox is suspended. Click Resume in Email Accounts (/mail-admin) before syncing.'],
            ];
        }
        if (! $mailbox->hasInAppCredentials()) {
            return [
                'fetched' => 0,
                'skipped' => 0,
                'errors' => ['IMAP credentials not connected yet for this shared mailbox.'],
            ];
        }

        $lock = \Illuminate\Support\Facades\Cache::lock("domain_mail_sync_{$mailbox->id}", 120);
        if (! $lock->get()) {
            return [
                'fetched' => 0,
                'skipped' => 0,
                'errors' => ['A sync is already running for this mailbox. Please try again in a moment.'],
            ];
        }

        try {
            return $this->runSharedMailboxSync($mailbox, $actor);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{fetched: int, skipped: int, errors: list<string>}
     */
    private function runSharedMailboxSync(StaffMailbox $mailbox, ?User $actor = null): array
    {
        $password = (string) $mailbox->encrypted_imap_password;
        $imap = $this->connectImap($mailbox->email_address, $password);

        $fetched = 0;
        $skipped = 0;
        $errors = [];
        $batchLimit = max(10, min(100, (int) config('services.mail_ops.sync_batch_limit', 40)));

        try {
            $inboxInfo = $imap->selectFolder('INBOX', true);
            $uids = $imap->searchUids('ALL');
            if ($uids !== []) {
                $recentUids = array_slice($uids, -$batchLimit);
                $recentUidKeys = array_map(static fn (int $uid): string => "INBOX:{$uid}", $recentUids);
                $existingUids = MailMessage::query()
                    ->where('mailbox_id', $mailbox->id)
                    ->whereIn('remote_uid', $recentUidKeys)
                    ->pluck('remote_uid')
                    ->map(static fn ($v): string => (string) $v)
                    ->all();
                $existingSet = array_flip($existingUids);

                $toFetch = array_values(array_filter(
                    $recentUids,
                    static fn (int $uid): bool => ! isset($existingSet["INBOX:{$uid}"]),
                ));

                foreach ($toFetch as $uid) {
                    try {
                        $full = $imap->fetchFullMessage($uid);
                        if ($full === null || $full['raw'] === '') {
                            $skipped++;

                            continue;
                        }
                        $saved = $this->ingestParsedMessage(
                            mailbox: $mailbox,
                            remoteFolder: 'INBOX',
                            remoteUid: "INBOX:{$uid}",
                            rawMime: $full['raw'],
                            isSeen: in_array('\\Seen', $full['flags'], true),
                            direction: 'IN',
                        );
                        if ($saved) {
                            $fetched++;
                        } else {
                            $skipped++;
                        }
                    } catch (\Throwable $e) {
                        $errors[] = "UID {$uid}: ".mb_substr(SafeMailErrorResponder::redact($e->getMessage()), 0, 140);
                    }
                }
            }

            $mailbox->last_inbox_synced_at = now('Asia/Kolkata');
            $mailbox->last_sync_error = $errors !== [] ? mb_substr(implode(' | ', array_slice($errors, 0, 2)), 0, 480) : null;
            $mailbox->save();

            MailSyncLog::query()->create([
                'mailbox_id' => $mailbox->id,
                'action' => 'SYNC_SHARED_INBOX',
                'status' => $errors !== [] ? 'WARN' : 'OK',
                'items_processed' => $fetched,
                'error_message' => $errors !== [] ? mb_substr(implode(' | ', array_slice($errors, 0, 3)), 0, 580) : null,
                'meta_json' => [
                    'exists' => $inboxInfo['exists'],
                    'fetched' => $fetched,
                    'skipped' => $skipped,
                ],
                'triggered_by_user_id' => $actor?->id,
            ]);

            if ($fetched > 0) {
                $this->notifySharedMailboxMembers($mailbox, $fetched);
            }
        } catch (\Throwable $e) {
            $redactedErr = SafeMailErrorResponder::redact($e->getMessage());
            $mailbox->last_sync_error = mb_substr($redactedErr, 0, 480);
            $mailbox->save();

            MailSyncLog::query()->create([
                'mailbox_id' => $mailbox->id,
                'action' => 'SYNC_SHARED_INBOX',
                'status' => 'ERROR',
                'items_processed' => $fetched,
                'error_message' => mb_substr($redactedErr, 0, 580),
                'triggered_by_user_id' => $actor?->id,
            ]);

            throw $e;
        } finally {
            $imap->disconnect();
        }

        return [
            'fetched' => $fetched,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Ingest a raw RFC 2822 message into a shared mailbox's threads/messages/attachments.
     * Public so automated tests and future inbound webhook drivers can reuse it directly.
     */
    public function ingestParsedMessage(
        StaffMailbox $mailbox,
        string $remoteFolder,
        ?string $remoteUid,
        string $rawMime,
        bool $isSeen = false,
        string $direction = 'IN',
    ): bool {
        $parsed = $this->parser->parse($rawMime);
        $msgIdHeader = $parsed['message_id'];

        if ($msgIdHeader !== null) {
            $exists = MailMessage::query()
                ->where('mailbox_id', $mailbox->id)
                ->where('message_id_header', $msgIdHeader)
                ->exists();
            if ($exists) {
                return false;
            }
        }

        $thread = $this->resolveOrCreateThread($mailbox, $remoteFolder, $parsed, $direction);
        $sanitized = EmailHtmlSanitizer::sanitize($parsed['body_html'] !== '' ? $parsed['body_html'] : $parsed['body_text']);
        $snippet = mb_substr(preg_replace('/\s+/', ' ', $parsed['body_text']) ?? '', 0, 260);

        $msg = MailMessage::query()->create([
            'thread_id' => $thread->id,
            'mailbox_id' => $mailbox->id,
            'remote_uid' => $remoteUid,
            'direction' => $direction,
            'message_id_header' => $msgIdHeader,
            'in_reply_to' => $parsed['in_reply_to'],
            'references_header' => $parsed['references'],
            'from_email' => $parsed['from_email'],
            'from_name' => $parsed['from_name'],
            'to_json' => $parsed['to'],
            'cc_json' => $parsed['cc'],
            'subject' => $parsed['subject'],
            'body_text' => $parsed['body_text'],
            'body_html_sanitized' => $sanitized['html'],
            'has_remote_images' => $sanitized['has_remote_images'],
            'delivery_status' => $direction === 'OUT' ? 'SENT' : 'RECEIVED',
            'delivery_provider' => 'IMAP_SYNC',
            'is_read' => $isSeen || $direction === 'OUT',
            'sent_at' => $parsed['sent_at'],
        ]);

        $maxBytes = max(1, (int) config('services.mail_ops.max_attachment_mb', 15)) * 1048576;
        $scanner = app(AttachmentMalwareScannerService::class);
        foreach ($parsed['attachments'] as $att) {
            if ($att['size'] <= 0 || $att['size'] > $maxBytes) {
                continue;
            }
            $scanDir = storage_path('app/private');
            if (! is_dir($scanDir)) {
                @mkdir($scanDir, 0700, true);
            }
            $tmpPath = tempnam($scanDir, 'pcp_mail_av_');
            if ($tmpPath === false) {
                Log::warning('domain_mail_inbound_scan_temp_failed', ['mailbox_id' => $mailbox->id]);
                continue;
            }
            $blocked = false;
            try {
                @chmod($tmpPath, 0600);
                file_put_contents($tmpPath, $att['content']);
                $safetyErr = $scanner->validateAttachmentSafety($tmpPath, (string) $att['name'], (string) $att['mime']);
                if ($safetyErr !== null) {
                    Log::warning('domain_mail_inbound_attachment_blocked_content', [
                        'mailbox_id' => $mailbox->id,
                        'reason' => $safetyErr,
                    ]);
                    $blocked = true;
                } elseif ($scanner->isEnabled()) {
                    $scan = $scanner->scanFile($tmpPath);
                    if (! $scan['clean']) {
                        Log::warning('domain_mail_inbound_attachment_blocked', [
                            'mailbox_id' => $mailbox->id,
                            'status' => $scan['status'],
                            'reason' => $scan['reason'],
                        ]);
                        $blocked = true;
                    }
                }
            } finally {
                @unlink($tmpPath);
            }
            if ($blocked) {
                continue;
            }
            $ext = strtolower(pathinfo($att['name'], PATHINFO_EXTENSION));
            $safeExt = preg_match('/^[a-z0-9]{1,10}$/', $ext) === 1 ? ".{$ext}" : '.bin';
            $relPath = 'mail-attachments/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(28).$safeExt;
            Storage::disk('local')->put($relPath, $att['content']);

            MailAttachment::query()->create([
                'message_id' => $msg->id,
                'mailbox_id' => $mailbox->id,
                'original_name' => mb_substr($att['name'], 0, 210),
                'mime_type' => $att['mime'],
                'size_bytes' => $att['size'],
                'storage_path' => $relPath,
                'sha256_hash' => hash('sha256', $att['content']),
            ]);
        }

        // Update thread rollups
        $thread->message_count = MailMessage::query()->where('thread_id', $thread->id)->count();
        $thread->unread_count = MailMessage::query()->where('thread_id', $thread->id)->where('direction', 'IN')->where('is_read', false)->count();
        if ($snippet !== '') {
            $thread->snippet = $snippet;
        }
        if ($thread->last_message_at === null || $parsed['sent_at']->gte($thread->last_message_at)) {
            $thread->last_message_at = $parsed['sent_at'];
        }
        if ($direction === 'IN' && in_array($thread->status, ['RESOLVED', 'ARCHIVED'], true)) {
            $thread->status = 'OPEN';
            $thread->folder = 'INBOX';
        }
        $thread->last_synced_at = now('Asia/Kolkata');
        $thread->save();

        return true;
    }

    /**
     * Send an email/reply strictly via the mailbox's own domain SMTP (no Brevo fallback).
     *
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<UploadedFile>  $uploads
     * @return array{success: bool, provider: string, message_id: string, message: string, attachments_meta: list<array{name: string, mime: string, content: string, size: int}>}
     */
    public function sendOutbound(
        StaffMailbox $mailbox,
        array $to,
        string $subject,
        string $bodyText,
        array $cc = [],
        array $bcc = [],
        array $uploads = [],
        ?string $inReplyTo = null,
        ?string $references = null,
    ): array {
        $domain = $mailbox->domain ?: 'coachingsinsikar.com';
        $messageId = Str::uuid()->toString().'@'.$domain;

        $finalBody = trim($bodyText);
        if (trim((string) $mailbox->signature_text) !== '' && ! str_contains($finalBody, trim((string) $mailbox->signature_text))) {
            $finalBody .= "\n\n--\n".trim((string) $mailbox->signature_text);
        }

        $attachmentsMeta = [];
        $maxBytes = max(1, (int) config('services.mail_ops.max_attachment_mb', 15)) * 1048576;
        foreach ($uploads as $file) {
            if (! $file->isValid()) {
                continue;
            }
            $bytes = (string) file_get_contents($file->getRealPath());
            if ($bytes === '' || strlen($bytes) > $maxBytes) {
                continue;
            }
            $attachmentsMeta[] = [
                'name' => mb_substr(basename($file->getClientOriginalName() ?: 'attachment'), 0, 180),
                'mime' => $file->getMimeType() ?: 'application/octet-stream',
                'content' => $bytes,
                'size' => strlen($bytes),
            ];
        }

        if ($mailbox->suspended_login) {
            return [
                'success' => false,
                'provider' => 'blocked_suspended',
                'message_id' => $messageId,
                'message' => 'Login access for this mailbox is suspended. Click Resume in Email Accounts (/mail-admin) before sending.',
                'attachments_meta' => $attachmentsMeta,
            ];
        }

        if ($mailbox->suspended_outgoing) {
            return [
                'success' => false,
                'provider' => 'blocked_outgoing',
                'message_id' => $messageId,
                'message' => 'Outgoing email is currently suspended/held for this mailbox in Email Accounts (/mail-admin).',
                'attachments_meta' => $attachmentsMeta,
            ];
        }

        if (app()->environment('testing')) {
            return [
                'success' => true,
                'provider' => 'test_sandbox',
                'message_id' => $messageId,
                'message' => 'Email queued in test mode.',
                'attachments_meta' => $attachmentsMeta,
            ];
        }

        if (! $mailbox->hasInAppCredentials()) {
            return [
                'success' => false,
                'provider' => 'unconfigured_smtp',
                'message_id' => $messageId,
                'message' => 'Domain SMTP credentials are not connected for this mailbox. Enter the mailbox password in /mail or update it via Reset in /mail-admin.',
                'attachments_meta' => $attachmentsMeta,
            ];
        }

        $htmlBody = EmailHtmlSanitizer::plainTextToHtml($finalBody);
        $rawMime = $this->buildSymfonyEmail(
            fromEmail: $mailbox->email_address,
            fromName: $mailbox->display_name,
            to: $to,
            cc: $cc,
            bcc: $bcc,
            subject: $subject,
            textBody: $finalBody,
            htmlBody: $htmlBody,
            messageId: $messageId,
            inReplyTo: $inReplyTo,
            references: $references,
            attachmentsMeta: $attachmentsMeta,
        );

        try {
            $host = trim((string) config('services.mail_ops.smtp.host', 'mail.coachingsinsikar.com'));
            $port = (int) config('services.mail_ops.smtp.port', 465);
            $tls = strtolower((string) config('services.mail_ops.smtp.encryption', 'ssl')) === 'ssl';

            $transport = new EsmtpTransport($host, $port, $tls);
            $transport->setUsername($mailbox->email_address);
            $transport->setPassword((string) $mailbox->encrypted_imap_password);

            $mailer = new Mailer($transport);
            $mailer->send($rawMime);

            // Append sent copy to IMAP Sent folder (best effort)
            $this->appendSentCopyBestEffort($mailbox, $rawMime->toString());

            return [
                'success' => true,
                'provider' => 'domain_smtp',
                'message_id' => $messageId,
                'message' => 'Email sent via domain SMTP.',
                'attachments_meta' => $attachmentsMeta,
            ];
        } catch (\Throwable $e) {
            Log::warning("Domain SMTP send failed for {$mailbox->email_address}", [
                'exception' => $e::class,
                'detail' => mb_substr(SafeMailErrorResponder::redact($e->getMessage()), 0, 400),
            ]);

            return [
                'success' => false,
                'provider' => 'domain_smtp_failed',
                'message_id' => $messageId,
                'message' => 'Domain SMTP delivery failed. Verify SMTP credentials or try again later.',
                'attachments_meta' => $attachmentsMeta,
            ];
        }
    }

    public function connectImap(string $email, string $password): ImapSocketClient
    {
        $client = new ImapSocketClient;
        $client->connect(
            host: trim((string) config('services.mail_ops.imap.host', 'mail.coachingsinsikar.com')),
            port: (int) config('services.mail_ops.imap.port', 993),
            username: $email,
            password: $password,
            encryption: (string) config('services.mail_ops.imap.encryption', 'ssl'),
            verifySsl: filter_var(config('services.mail_ops.imap.verify_ssl', true), FILTER_VALIDATE_BOOL),
            timeout: (int) config('services.mail_ops.imap.timeout', 15),
        );

        return $client;
    }

    /**
     * Validate IMAP credentials by performing a fast login/logout handshake.
     */
    public function verifyImapCredentials(string $email, string $password): void
    {
        if (app()->environment('testing')) {
            if ($password === 'wrong-password') {
                throw new RuntimeException('IMAP authentication failed.');
            }

            return;
        }

        $imap = $this->connectImap($email, $password);
        $imap->disconnect();
    }

    /**
     * List personal mailbox folders live via IMAP (no DB duplication).
     *
     * @return list<array{name: string, label: string}>
     */
    public function listLiveFolders(StaffMailbox $mailbox): array
    {
        $this->assertInAppConnected($mailbox);
        $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
        try {
            return array_map(
                static fn (array $f): array => ['name' => $f['name'], 'label' => $f['label']],
                $imap->listFolders(),
            );
        } finally {
            $imap->disconnect();
        }
    }

    /**
     * Fetch paginated live message headers for a personal mailbox folder.
     *
     * @return array{folder: string, total: int, page: int, per_page: int, items: list<array<string, mixed>>}
     */
    public function listLiveMessages(
        StaffMailbox $mailbox,
        string $folder = 'INBOX',
        int $page = 1,
        int $perPage = 25,
        string $search = '',
    ): array {
        $this->assertInAppConnected($mailbox);
        $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
        try {
            $imap->selectFolder($folder, true);
            $criteria = 'ALL';
            $cleanSearch = mb_substr(trim(preg_replace('/["\\\\\r\n\x00-\x1f\x7f]+/', ' ', $search) ?? ''), 0, 200);
            if ($cleanSearch !== '') {
                $criteria = 'TEXT "'.$cleanSearch.'"';
            }
            $allUids = $imap->searchUids($criteria);
            rsort($allUids); // newest first

            $total = count($allUids);
            $safePerPage = max(5, min(50, $perPage));
            $safePage = max(1, $page);
            $slice = array_slice($allUids, ($safePage - 1) * $safePerPage, $safePerPage);

            $rawHeaders = $imap->fetchHeaders($slice);
            $items = [];
            foreach ($rawHeaders as $row) {
                $parsed = $this->parser->parse($row['header_raw']."\r\n\r\n");
                $items[] = [
                    'uid' => $row['uid'],
                    'folder' => $folder,
                    'subject' => $parsed['subject'],
                    'from_email' => $parsed['from_email'],
                    'from_name' => $parsed['from_name'],
                    'to' => $parsed['to'],
                    'message_id' => $parsed['message_id'],
                    'in_reply_to' => $parsed['in_reply_to'],
                    'is_read' => in_array('\\Seen', $row['flags'], true),
                    'is_starred' => in_array('\\Flagged', $row['flags'], true),
                    'size_bytes' => $row['size'],
                    'sent_at' => $parsed['sent_at']->toIso8601String(),
                ];
            }

            usort($items, static fn (array $a, array $b): int => strcmp((string) $b['sent_at'], (string) $a['sent_at']));

            return [
                'folder' => $folder,
                'total' => $total,
                'page' => $safePage,
                'per_page' => $safePerPage,
                'items' => $items,
            ];
        } finally {
            $imap->disconnect();
        }
    }

    /**
     * Fetch a single live message from IMAP (marks `\Seen` on server).
     *
     * @return array<string, mixed>
     */
    public function readLiveMessage(StaffMailbox $mailbox, string $folder, int $uid, bool $markSeen = true): array
    {
        $this->assertInAppConnected($mailbox);
        $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
        try {
            $imap->selectFolder($folder, ! $markSeen);
            $full = $imap->fetchFullMessage($uid);
            if ($full === null) {
                throw new RuntimeException('Message not found on mail server.');
            }
            if ($markSeen && ! in_array('\\Seen', $full['flags'], true)) {
                $imap->setFlag($uid, '\\Seen', true);
            }

            $parsed = $this->parser->parse($full['raw']);
            $sanitized = EmailHtmlSanitizer::sanitize($parsed['body_html'] !== '' ? $parsed['body_html'] : $parsed['body_text']);

            return [
                'uid' => $uid,
                'folder' => $folder,
                'subject' => $parsed['subject'],
                'from_email' => $parsed['from_email'],
                'from_name' => $parsed['from_name'],
                'to' => $parsed['to'],
                'cc' => $parsed['cc'],
                'message_id' => $parsed['message_id'],
                'in_reply_to' => $parsed['in_reply_to'],
                'references' => $parsed['references'],
                'body_text' => $parsed['body_text'],
                'body_html_sanitized' => $sanitized['html'],
                'has_remote_images' => $sanitized['has_remote_images'],
                'is_read' => true,
                'is_starred' => in_array('\\Flagged', $full['flags'], true),
                'sent_at' => $parsed['sent_at']->toIso8601String(),
                'attachments' => array_map(static fn (array $a, int $idx): array => [
                    'index' => $idx,
                    'original_name' => $a['name'],
                    'mime_type' => $a['mime'],
                    'size_bytes' => $a['size'],
                ], $parsed['attachments'], array_keys($parsed['attachments'])),
            ];
        } finally {
            $imap->disconnect();
        }
    }

    /**
     * Fetch raw attachment bytes from a live personal IMAP message.
     *
     * @return array{name: string, mime: string, content: string}
     */
    public function downloadLiveAttachment(StaffMailbox $mailbox, string $folder, int $uid, int $index): array
    {
        $this->assertInAppConnected($mailbox);
        $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
        try {
            $imap->selectFolder($folder, true);
            $full = $imap->fetchFullMessage($uid);
            if ($full === null) {
                throw new RuntimeException('Message not found.');
            }
            $parsed = $this->parser->parse($full['raw']);
            if (! isset($parsed['attachments'][$index])) {
                throw new RuntimeException('Attachment not found.');
            }

            return $parsed['attachments'][$index];
        } finally {
            $imap->disconnect();
        }
    }

    public function performLiveAction(StaffMailbox $mailbox, string $folder, int $uid, string $action): bool
    {
        $this->assertInAppConnected($mailbox);
        $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
        try {
            $imap->selectFolder($folder, false);

            return match (strtoupper(trim($action))) {
                'MARK_READ' => $imap->setFlag($uid, '\\Seen', true),
                'MARK_UNREAD' => $imap->setFlag($uid, '\\Seen', false),
                'STAR' => $imap->setFlag($uid, '\\Flagged', true),
                'UNSTAR' => $imap->setFlag($uid, '\\Flagged', false),
                'ARCHIVE' => $this->moveToSpecial($imap, $uid, 'archive'),
                'TRASH' => $this->moveToSpecial($imap, $uid, 'trash'),
                'INBOX' => $imap->moveMessage($uid, 'INBOX'),
                default => false,
            };
        } finally {
            $imap->disconnect();
        }
    }

    private function moveToSpecial(ImapSocketClient $imap, int $uid, string $logical): bool
    {
        $target = $imap->resolveSpecialFolder($logical);
        if ($target === null) {
            return false;
        }

        return $imap->moveMessage($uid, $target);
    }

    private function appendSentCopyBestEffort(StaffMailbox $mailbox, string $rawRfc822): void
    {
        if (! $mailbox->hasInAppCredentials()) {
            return;
        }
        try {
            $imap = $this->connectImap($mailbox->email_address, (string) $mailbox->encrypted_imap_password);
            try {
                $sentFolder = $imap->resolveSpecialFolder('sent');
                if ($sentFolder !== null) {
                    $imap->appendMessage($sentFolder, $rawRfc822, ['\\Seen']);
                }
            } finally {
                $imap->disconnect();
            }
        } catch (\Throwable $e) {
            Log::info('Sent folder append skipped for '.$mailbox->email_address.': '.SafeMailErrorResponder::redact($e->getMessage()));
        }
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function resolveOrCreateThread(
        StaffMailbox $mailbox,
        string $remoteFolder,
        array $parsed,
        string $direction,
    ): MailThread {
        // 1. Match by In-Reply-To / References
        $candidateIds = [];
        if (! empty($parsed['in_reply_to'])) {
            $candidateIds[] = (string) $parsed['in_reply_to'];
        }
        if (! empty($parsed['references'])) {
            preg_match_all('/<([^>]+)>/', (string) $parsed['references'], $matches);
            foreach ($matches[1] ?? [] as $refId) {
                $candidateIds[] = trim($refId);
            }
        }

        if ($candidateIds !== []) {
            $parentMsg = MailMessage::query()
                ->where('mailbox_id', $mailbox->id)
                ->whereIn('message_id_header', array_values(array_unique($candidateIds)))
                ->first(['thread_id']);
            if ($parentMsg !== null) {
                $found = MailThread::query()->find($parentMsg->thread_id);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        // 2. Match by normalized subject + counterparty email within same mailbox
        $normSubject = MimeMessageParser::normalizeSubject((string) $parsed['subject']);
        $counterpartyEmail = $direction === 'OUT'
            ? ($parsed['to'][0]['email'] ?? null)
            : ($parsed['from_email'] ?? null);
        $counterpartyName = $direction === 'OUT'
            ? ($parsed['to'][0]['name'] ?? null)
            : ($parsed['from_name'] ?? null);

        if ($normSubject !== '(no subject)' && $counterpartyEmail !== null) {
            $bySubj = MailThread::query()
                ->where('mailbox_id', $mailbox->id)
                ->where('normalized_subject', $normSubject)
                ->where('counterparty_email', $counterpartyEmail)
                ->orderByDesc('last_message_at')
                ->first();
            if ($bySubj !== null) {
                return $bySubj;
            }
        }

        // 3. Create new thread
        return MailThread::query()->create([
            'mailbox_id' => $mailbox->id,
            'remote_folder' => $remoteFolder,
            'subject' => mb_substr((string) $parsed['subject'], 0, 300),
            'normalized_subject' => $normSubject,
            'counterparty_email' => $counterpartyEmail,
            'counterparty_name' => $counterpartyName,
            'snippet' => mb_substr(preg_replace('/\s+/', ' ', (string) $parsed['body_text']) ?? '', 0, 260),
            'status' => 'OPEN',
            'folder' => $direction === 'OUT' ? 'SENT' : 'INBOX',
            'priority' => 'NORMAL',
            'labels_json' => [],
            'unread_count' => 0,
            'message_count' => 0,
            'is_starred' => false,
            'last_message_at' => $parsed['sent_at'],
            'last_synced_at' => now('Asia/Kolkata'),
        ]);
    }

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<array{name: string, mime: string, content: string, size: int}>  $attachmentsMeta
     */
    private function buildSymfonyEmail(
        string $fromEmail,
        string $fromName,
        array $to,
        array $cc,
        array $bcc,
        string $subject,
        string $textBody,
        string $htmlBody,
        string $messageId,
        ?string $inReplyTo,
        ?string $references,
        array $attachmentsMeta,
    ): SymfonyEmail {
        $email = (new SymfonyEmail)
            ->from(new Address($fromEmail, $fromName ?: $fromEmail))
            ->subject($subject)
            ->text($textBody)
            ->html($htmlBody);

        foreach ($to as $addr) {
            $email->addTo($addr);
        }
        foreach ($cc as $addr) {
            $email->addCc($addr);
        }
        foreach ($bcc as $addr) {
            $email->addBcc($addr);
        }

        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', $messageId);
        if ($inReplyTo !== null && trim($inReplyTo) !== '') {
            $cleanInReply = trim($inReplyTo, '<> ');
            if (str_contains($cleanInReply, '@')) {
                $headers->addIdHeader('In-Reply-To', $cleanInReply);
            } else {
                $headers->addTextHeader('In-Reply-To', "<{$cleanInReply}>");
            }
            $refsRaw = $references !== null && trim($references) !== ''
                ? trim($references)
                : $cleanInReply;
            preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}|[^<>\s]+@[^<>\s]+/', $refsRaw, $m);
            $refIds = array_values(array_unique(array_filter($m[0] ?? [])));
            if ($refIds !== []) {
                $headers->addIdHeader('References', $refIds);
            }
        }

        foreach ($attachmentsMeta as $att) {
            $email->addPart(new DataPart($att['content'], $att['name'], $att['mime']));
        }

        return $email;
    }

    private function notifySharedMailboxMembers(StaffMailbox $mailbox, int $fetchedCount): void
    {
        try {
            $memberIds = $mailbox->members()->where('can_view', true)->pluck('user_id')->all();
            foreach ($memberIds as $uid) {
                NotificationLog::query()->create([
                    'user_id' => (int) $uid,
                    'channel' => 'WEB_PUSH',
                    'event_type' => 'DOMAIN_MAIL_RECEIVED',
                    'schedule_date' => now('Asia/Kolkata')->toDateString(),
                    'recipient' => $mailbox->email_address,
                    'title' => "{$mailbox->display_name}: {$fetchedCount} new email".($fetchedCount > 1 ? 's' : ''),
                    'body' => "New message arrived in {$mailbox->email_address}. Open Domain Inbox to review & reply.",
                    'payload' => [
                        'mailbox_id' => $mailbox->id,
                        'email_address' => $mailbox->email_address,
                        'count' => $fetchedCount,
                        'url' => '/mail',
                    ],
                    'status' => 'LOGGED',
                    'sent_at' => now('Asia/Kolkata'),
                ]);
            }
        } catch (\Throwable $e) {
            Log::info("Shared mailbox member alert skipped: {$e->getMessage()}");
        }
    }

    private function assertInAppConnected(StaffMailbox $mailbox): void
    {
        if ($mailbox->suspended_login) {
            throw new RuntimeException('Login access for this mailbox is currently suspended. Click Resume in Email Accounts (/mail-admin) first.');
        }
        if (! $mailbox->hasInAppCredentials()) {
            throw new RuntimeException('In-app IMAP inbox is not connected yet. Enter the mailbox password once or open Webmail via 1-click SSO.');
        }
    }
}
