<?php

declare(strict_types=1);

namespace App\DomainMail\Controllers;

use App\DomainMail\Models\MailAttachment;
use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailMessage;
use App\DomainMail\Models\MailTemplate;
use App\DomainMail\Models\MailThread;
use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Services\AttachmentMalwareScannerService;
use App\DomainMail\Services\EmailHtmlSanitizer;
use App\DomainMail\Services\MailboxProvisioningService;
use App\DomainMail\Services\MailSyncAndSendService;
use App\DomainMail\Services\MimeMessageParser;
use App\DomainMail\Services\SafeMailErrorResponder;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MailInboxController extends Controller
{
    public function __construct(
        private readonly MailboxProvisioningService $provisioning,
        private readonly MailSyncAndSendService $syncService,
        private readonly SupportDeskService $supportDesk,
        private readonly AttachmentMalwareScannerService $avScanner,
    ) {}

    public function myMailboxes(Request $request): JsonResponse
    {
        $user = $request->user();
        $isSuper = $user->isSuperAdmin();

        $mailboxes = StaffMailbox::query()
            ->where('is_active', true)
            ->where('status', '!=', 'ARCHIVED')
            ->with(['campus:id,code,name'])
            ->withCount([
                'threads as open_threads_count' => fn ($q) => $q->where('status', 'OPEN')->where('folder', 'INBOX'),
                'threads as unread_threads_count' => fn ($q) => $q->where('unread_count', '>', 0)->where('folder', 'INBOX'),
            ])
            ->orderByRaw("CASE mailbox_type WHEN 'PERSONAL' THEN 0 ELSE 1 END")
            ->orderBy('email_address')
            ->get();

        $memberMap = MailMailboxMember::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('mailbox_id');

        $accessible = [];
        foreach ($mailboxes as $mb) {
            $access = $this->resolveAccess($user, $mb, $memberMap->get($mb->id), $isSuper);
            if ($access === null || ! $access['can_view']) {
                continue;
            }
            $accessible[] = [
                'id' => $mb->id,
                'email_address' => $mb->email_address,
                'display_name' => $mb->display_name,
                'domain' => $mb->domain,
                'mailbox_type' => $mb->mailbox_type,
                'quota_mb' => $mb->quota_mb,
                'used_mb' => $mb->used_mb,
                'usage_pct' => $mb->usage_pct,
                'status' => $mb->status,
                'suspended_login' => (bool) $mb->suspended_login,
                'suspended_outgoing' => (bool) $mb->suspended_outgoing,
                'has_inapp_credentials' => $mb->hasInAppCredentials(),
                'signature_text' => $mb->signature_text,
                'campus_code' => $mb->campus?->code,
                'open_threads_count' => (int) ($mb->open_threads_count ?? 0),
                'unread_threads_count' => (int) ($mb->unread_threads_count ?? 0),
                'last_synced_at' => $mb->last_synced_at?->toIso8601String(),
                'last_inbox_synced_at' => $mb->last_inbox_synced_at?->toIso8601String(),
                'last_sync_error' => $mb->last_sync_error,
                'access' => $access,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'mailboxes' => $accessible,
                'webmail_url' => (string) config('services.mail_ops.cpanel.webmail_url', 'https://mail.coachingsinsikar.com:2096'),
                'imap_host' => (string) config('services.mail_ops.imap.host', 'mail.coachingsinsikar.com'),
                'smtp_host' => (string) config('services.mail_ops.smtp.host', 'mail.coachingsinsikar.com'),
            ],
        ]);
    }

    public function templates(Request $request): JsonResponse
    {
        $user = $request->user();
        $mailboxId = $request->filled('mailbox_id') ? (int) $request->query('mailbox_id') : null;

        if ($mailboxId !== null && $mailboxId > 0) {
            $mb = StaffMailbox::query()->find($mailboxId);
            if ($mb === null || ! $this->hasMailboxAccess($user, $mb, 'can_view')) {
                return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
            }
        }

        $templates = MailTemplate::query()
            ->where('is_active', true)
            ->where(function ($q) use ($mailboxId): void {
                $q->whereNull('mailbox_id');
                if ($mailboxId !== null && $mailboxId > 0) {
                    $q->orWhere('mailbox_id', $mailboxId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'mailbox_id', 'name', 'subject_prefix', 'body_text']);

        return response()->json(['success' => true, 'data' => ['templates' => $templates]]);
    }

    public function teamMembers(Request $request): JsonResponse
    {
        $mailboxId = (int) $request->query('mailbox_id', 0);
        $mb = StaffMailbox::query()->find($mailboxId);
        if ($mb === null || ! $this->hasMailboxAccess($request->user(), $mb, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }

        $memberIds = MailMailboxMember::query()
            ->where('mailbox_id', $mb->id)
            ->where('can_view', true)
            ->pluck('user_id')
            ->all();

        $users = User::query()
            ->where('is_active', true)
            ->where('role', '!=', 'PLATFORM_OWNER')
            ->where(function ($q) use ($memberIds, $mb): void {
                $q->where('is_super_admin', true);
                if ($mb->user_id !== null) {
                    $q->orWhere('id', (int) $mb->user_id);
                }
                if ($memberIds !== []) {
                    $q->orWhereIn('id', $memberIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role']);

        return response()->json(['success' => true, 'data' => ['members' => $users]]);
    }

    public function connectInApp(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_manage')) {
            return response()->json(['success' => false, 'message' => 'Only the mailbox owner or authorized manager can connect IMAP credentials.'], 403);
        }
        if ($mailbox->suspended_login) {
            return response()->json([
                'success' => false,
                'message' => 'Login access for this mailbox is currently suspended. Ask admin to click Resume in Email Accounts (/mail-admin) first.',
            ], 422);
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:1', 'max:200'],
        ]);

        try {
            $this->syncService->verifyImapCredentials($mailbox->email_address, $validated['password']);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not log in to mailbox IMAP with that password. Check your password and try again.',
            ], 422);
        }

        $mailbox->encrypted_imap_password = $validated['password'];
        $mailbox->imap_connected_at = now('Asia/Kolkata');
        $mailbox->last_sync_error = null;
        $mailbox->save();

        return response()->json([
            'success' => true,
            'message' => "In-app inbox connected for {$mailbox->email_address}.",
            'data' => ['has_inapp_credentials' => true],
        ]);
    }

    public function disconnectInApp(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_manage')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        $mailbox->encrypted_imap_password = null;
        $mailbox->imap_connected_at = null;
        $mailbox->save();

        return response()->json([
            'success' => true,
            'message' => 'Disconnected stored IMAP credentials for this mailbox.',
            'data' => ['has_inapp_credentials' => false],
        ]);
    }

    public function webmailSso(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($mailbox->suspended_login) {
            return response()->json(['success' => false, 'message' => 'Login access for this mailbox is currently suspended by admin.'], 403);
        }

        $res = $this->provisioning->provider()->createWebmailSessionUrl(
            $mailbox->email_address,
            $mailbox->domain,
            $request->ip(),
        );

        if (! $res['success'] || ! $res['url']) {
            return response()->json([
                'success' => false,
                'message' => $res['message'],
                'fallback_url' => (string) config('services.mail_ops.cpanel.webmail_url', 'https://mail.coachingsinsikar.com:2096'),
            ], 422);
        }

        return response()->json(['success' => true, 'data' => ['url' => $res['url']]]);
    }

    public function syncShared(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if (! $mailbox->isShared()) {
            return response()->json(['success' => false, 'message' => 'Personal mailboxes stream live via IMAP without DB sync.'], 422);
        }

        try {
            $res = $this->syncService->syncSharedMailbox($mailbox, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Synced {$res['fetched']} new message(s).",
                'data' => $res,
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'sync_shared',
                $mailbox->id,
                'Unable to sync shared mailbox right now. Please try again later.',
                422,
            );
        }
    }

    public function listThreads(Request $request): JsonResponse
    {
        $user = $request->user();
        $mailboxId = (int) $request->query('mailbox_id', 0);
        $mailbox = StaffMailbox::query()->find($mailboxId);

        if ($mailbox === null || ! $this->hasMailboxAccess($user, $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }

        $folder = strtoupper(trim((string) $request->query('folder', 'INBOX')));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $assigned = strtoupper(trim((string) $request->query('assigned', 'ALL')));
        $starred = $request->query('starred') === '1';
        $unreadOnly = $request->query('unread') === '1';
        $search = trim((string) $request->query('search', ''));

        $query = MailThread::query()
            ->where('mailbox_id', $mailbox->id)
            ->with(['assignee:id,name,email'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (in_array($folder, ['INBOX', 'SENT', 'ARCHIVED', 'TRASH'], true)) {
            $query->where('folder', $folder);
        }
        if (in_array($status, ['OPEN', 'PENDING', 'RESOLVED', 'ARCHIVED'], true)) {
            $query->where('status', $status);
        }
        if ($assigned === 'ME') {
            $query->where('assigned_to_user_id', $user->id);
        } elseif ($assigned === 'UNASSIGNED') {
            $query->whereNull('assigned_to_user_id');
        }
        if ($starred) {
            $query->where('is_starred', true);
        }
        if ($unreadOnly) {
            $query->where('unread_count', '>', 0);
        }
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($search));
            $like = "%{$escaped}%";
            $query->where(function ($q) use ($like): void {
                $q->whereRaw("LOWER(subject) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(counterparty_email, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(counterparty_name, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(snippet, '')) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        // Real SQL pagination (default ON: 25/page, max 100) avoids loading unbounded threads into memory.
        $total = (clone $query)->count();
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) $request->query('page', 1)));
        $offset = ($page - 1) * $perPage;

        $items = $query->offset($offset)->limit($perPage)->get()
            ->map(static fn (MailThread $t): array => [
                'id' => $t->id,
                'mailbox_id' => $t->mailbox_id,
                'subject' => $t->subject,
                'counterparty_email' => $t->counterparty_email,
                'counterparty_name' => $t->counterparty_name,
                'snippet' => $t->snippet,
                'status' => $t->status,
                'folder' => $t->folder,
                'priority' => $t->priority,
                'assigned_to_user_id' => $t->assigned_to_user_id,
                'assignee_name' => $t->assignee?->name,
                'labels' => $t->labels_json ?? [],
                'unread_count' => (int) $t->unread_count,
                'message_count' => (int) $t->message_count,
                'is_starred' => (bool) $t->is_starred,
                'linked_entity_type' => $t->linked_entity_type,
                'linked_entity_id' => $t->linked_entity_id,
                'last_message_at' => $t->last_message_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'threads' => $items,
                'meta' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => $perPage,
                    'total' => $total,
                    'paginated' => true,
                ],
            ],
        ]);
    }

    public function showThread(Request $request, MailThread $thread): JsonResponse
    {
        $mailbox = StaffMailbox::query()->find($thread->mailbox_id);
        $access = $mailbox !== null ? $this->mailboxAccessFor($request->user(), $mailbox) : null;
        if ($mailbox === null || $access === null || ! $access['can_view']) {
            return response()->json(['success' => false, 'message' => 'Unauthorized thread access.'], 403);
        }

        $canMarkRead = $access['can_reply'] || $access['can_manage'];
        if ($canMarkRead && $request->query('mark_read', '1') === '1' && $thread->unread_count > 0) {
            MailMessage::query()
                ->where('thread_id', $thread->id)
                ->where('direction', 'IN')
                ->where('is_read', false)
                ->update(['is_read' => true]);
            $thread->unread_count = 0;
            $thread->save();
        }

        $thread->load([
            'assignee:id,name,email',
            'messages.sentBy:id,name,email',
            'messages.attachments:id,message_id,mailbox_id,original_name,mime_type,size_bytes',
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'thread' => [
                    'id' => $thread->id,
                    'mailbox_id' => $thread->mailbox_id,
                    'subject' => $thread->subject,
                    'counterparty_email' => $thread->counterparty_email,
                    'counterparty_name' => $thread->counterparty_name,
                    'status' => $thread->status,
                    'folder' => $thread->folder,
                    'priority' => $thread->priority,
                    'assigned_to_user_id' => $thread->assigned_to_user_id,
                    'assignee_name' => $thread->assignee?->name,
                    'labels' => $thread->labels_json ?? [],
                    'unread_count' => (int) $thread->unread_count,
                    'message_count' => (int) $thread->message_count,
                    'is_starred' => (bool) $thread->is_starred,
                    'linked_entity_type' => $thread->linked_entity_type,
                    'linked_entity_id' => $thread->linked_entity_id,
                    'last_message_at' => $thread->last_message_at?->toIso8601String(),
                ],
                'messages' => $thread->messages->map(static fn (MailMessage $m): array => [
                    'id' => $m->id,
                    'direction' => $m->direction,
                    'from_email' => $m->from_email,
                    'from_name' => $m->from_name,
                    'to' => $m->to_json ?? [],
                    'cc' => $m->cc_json ?? [],
                    'subject' => $m->subject,
                    'body_text' => $m->body_text,
                    'body_html_sanitized' => $m->body_html_sanitized,
                    'has_remote_images' => (bool) $m->has_remote_images,
                    'sent_by_name' => $m->sentBy?->name,
                    'delivery_status' => $m->delivery_status,
                    'delivery_provider' => $m->delivery_provider,
                    'is_read' => (bool) $m->is_read,
                    'sent_at' => $m->sent_at?->toIso8601String(),
                    'attachments' => $m->attachments->map(static fn (MailAttachment $a): array => [
                        'id' => $a->id,
                        'original_name' => $a->original_name,
                        'mime_type' => $a->mime_type,
                        'size_bytes' => (int) $a->size_bytes,
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ]);
    }

    public function updateThread(Request $request, MailThread $thread): JsonResponse
    {
        $mailbox = StaffMailbox::query()->find($thread->mailbox_id);
        $access = $mailbox !== null ? $this->mailboxAccessFor($request->user(), $mailbox) : null;
        if ($mailbox === null || $access === null || ! $access['can_view']) {
            return response()->json(['success' => false, 'message' => 'Unauthorized thread access.'], 403);
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['OPEN', 'PENDING', 'RESOLVED', 'ARCHIVED'])],
            'folder' => ['sometimes', Rule::in(['INBOX', 'SENT', 'ARCHIVED', 'TRASH'])],
            'priority' => ['sometimes', Rule::in(['LOW', 'NORMAL', 'HIGH', 'URGENT'])],
            'assigned_to_user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(function ($q): void {
                    $q->where('is_active', true)
                        ->where('role', '!=', \App\Enums\UserRole::PLATFORM_OWNER->value);
                }),
            ],
            'labels' => ['sometimes', 'array', 'max:10'],
            'labels.*' => ['string', 'max:32'],
            'is_starred' => ['sometimes', 'boolean'],
        ]);

        $wantsFolderMove = isset($validated['folder'])
            || (isset($validated['status']) && $validated['status'] === 'ARCHIVED');
        if ($wantsFolderMove && ! $access['can_manage']) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: mailbox management permission is required to move, archive, or trash conversations.',
            ], 403);
        }

        $wantsTriageUpdate = isset($validated['status'])
            || isset($validated['priority'])
            || isset($validated['labels'])
            || array_key_exists('is_starred', $validated);
        if ($wantsTriageUpdate && ! $access['can_reply'] && ! $access['can_manage']) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: read-only mailbox members cannot modify conversation status or metadata.',
            ], 403);
        }

        if (array_key_exists('assigned_to_user_id', $validated)) {
            if (! $access['can_assign']) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to assign threads on this mailbox.'], 403);
            }
            $assigneeId = $validated['assigned_to_user_id'] !== null ? (int) $validated['assigned_to_user_id'] : null;
            if ($assigneeId !== null) {
                $targetUser = User::query()->find($assigneeId);
                $isAllowedAssignee = $targetUser !== null && (
                    $targetUser->isSuperAdmin()
                    || ($mailbox->user_id !== null && (int) $mailbox->user_id === $assigneeId)
                    || MailMailboxMember::query()
                        ->where('mailbox_id', $mailbox->id)
                        ->where('user_id', $assigneeId)
                        ->where('can_view', true)
                        ->exists()
                );
                if (! $isAllowedAssignee) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Conversations can only be assigned to active members of this mailbox.',
                    ], 422);
                }
            }
            $thread->assigned_to_user_id = $assigneeId;
        }
        if (isset($validated['status'])) {
            $thread->status = $validated['status'];
            if ($validated['status'] === 'ARCHIVED' && ! isset($validated['folder'])) {
                $thread->folder = 'ARCHIVED';
            }
        }
        if (isset($validated['folder'])) {
            $thread->folder = $validated['folder'];
        }
        if (isset($validated['priority'])) {
            $thread->priority = $validated['priority'];
        }
        if (isset($validated['labels'])) {
            $thread->labels_json = array_values(array_unique(array_filter(array_map(
                static fn (string $l): string => trim($l),
                $validated['labels'],
            ))));
        }
        if (isset($validated['is_starred'])) {
            $thread->is_starred = (bool) $validated['is_starred'];
        }
        $thread->save();

        $thread->load('assignee:id,name');

        return response()->json([
            'success' => true,
            'message' => 'Conversation updated.',
            'data' => [
                'thread' => [
                    'id' => $thread->id,
                    'status' => $thread->status,
                    'folder' => $thread->folder,
                    'priority' => $thread->priority,
                    'assigned_to_user_id' => $thread->assigned_to_user_id,
                    'assignee_name' => $thread->assignee?->name,
                    'labels' => $thread->labels_json ?? [],
                    'is_starred' => (bool) $thread->is_starred,
                ],
            ],
        ]);
    }

    public function replyThread(Request $request, MailThread $thread): JsonResponse
    {
        $user = $request->user();
        $mailbox = StaffMailbox::query()->find($thread->mailbox_id);
        if ($mailbox === null || ! $this->hasMailboxAccess($user, $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized thread access.'], 403);
        }

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['REPLY', 'INTERNAL_NOTE'])],
            'body_text' => ['required', 'string', 'min:1', 'max:20000'],
            'to' => ['nullable', 'string', 'max:500'],
            'cc' => ['nullable', 'string', 'max:500'],
            'subject' => ['nullable', 'string', 'max:300'],
            'mark_resolved' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => [
                'file',
                'max:15360',
                'extensions:pdf,doc,docx,xls,xlsx,csv,txt,rtf,ppt,pptx,png,jpg,jpeg,webp,gif,zip,mp3,wav,mp4',
            ],
        ]);

        if ($validated['mode'] === 'INTERNAL_NOTE') {
            if (! $this->hasMailboxAccess($user, $mailbox, 'can_reply')) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to add internal notes on this mailbox.'], 403);
            }
            $note = MailMessage::query()->create([
                'thread_id' => $thread->id,
                'mailbox_id' => $mailbox->id,
                'direction' => 'INTERNAL_NOTE',
                'from_email' => $user->email,
                'from_name' => $user->name,
                'subject' => $thread->subject,
                'body_text' => trim($validated['body_text']),
                'body_html_sanitized' => EmailHtmlSanitizer::plainTextToHtml(trim($validated['body_text'])),
                'has_remote_images' => false,
                'sent_by_user_id' => $user->id,
                'delivery_status' => 'INTERNAL',
                'delivery_provider' => 'INTERNAL',
                'is_read' => true,
                'sent_at' => now('Asia/Kolkata'),
            ]);
            $thread->message_count = MailMessage::query()->where('thread_id', $thread->id)->count();
            $thread->save();

            return response()->json([
                'success' => true,
                'message' => 'Internal staff note saved (not emailed externally).',
                'data' => ['message_id' => $note->id],
            ], 201);
        }

        if (! $this->hasMailboxAccess($user, $mailbox, 'can_reply')) {
            return response()->json(['success' => false, 'message' => 'You do not have reply permission on this mailbox.'], 403);
        }

        [$to, $badTo] = $this->parseEmailsStrict($validated['to'] ?? (string) $thread->counterparty_email);
        if ($badTo !== [] || $to === []) {
            return response()->json([
                'success' => false,
                'message' => $badTo !== [] ? 'Invalid recipient email address: '.implode(', ', $badTo) : 'Valid recipient email address is required.',
            ], 422);
        }
        [$cc, $badCc] = $this->parseEmailsStrict($validated['cc'] ?? '');
        if ($badCc !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid CC email address: '.implode(', ', $badCc),
            ], 422);
        }

        $lastExternal = MailMessage::query()
            ->where('thread_id', $thread->id)
            ->whereIn('direction', ['IN', 'OUT'])
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        $subject = trim((string) ($validated['subject'] ?? ''));
        if ($subject === '') {
            $subject = stripos($thread->subject, 're:') === 0 ? $thread->subject : 'Re: '.$thread->subject;
        }

        $inReplyTo = $lastExternal?->message_id_header;
        $references = trim((string) ($lastExternal?->references_header ?? '').($inReplyTo ? " <{$inReplyTo}>" : '')) ?: null;

        /** @var list<UploadedFile> $uploads */
        $uploads = array_values(array_filter((array) $request->file('attachments', [])));
        if ($rejectedMsg = $this->validateOutboundAttachmentContents($uploads)) {
            return response()->json(['success' => false, 'message' => $rejectedMsg], 422);
        }

        $sendRes = $this->syncService->sendOutbound(
            mailbox: $mailbox,
            to: $to,
            subject: $subject,
            bodyText: trim($validated['body_text']),
            cc: $cc,
            uploads: $uploads,
            inReplyTo: $inReplyTo,
            references: $references,
        );

        if (! $sendRes['success']) {
            return response()->json(['success' => false, 'message' => $sendRes['message']], 502);
        }

        $msg = MailMessage::query()->create([
            'thread_id' => $thread->id,
            'mailbox_id' => $mailbox->id,
            'direction' => 'OUT',
            'message_id_header' => $sendRes['message_id'],
            'in_reply_to' => $inReplyTo,
            'references_header' => $references,
            'from_email' => $mailbox->email_address,
            'from_name' => $mailbox->display_name,
            'to_json' => array_map(static fn (string $e): array => ['email' => $e, 'name' => null], $to),
            'cc_json' => array_map(static fn (string $e): array => ['email' => $e, 'name' => null], $cc),
            'subject' => $subject,
            'body_text' => trim($validated['body_text']),
            'body_html_sanitized' => EmailHtmlSanitizer::plainTextToHtml(trim($validated['body_text'])),
            'has_remote_images' => false,
            'sent_by_user_id' => $user->id,
            'delivery_status' => 'SENT',
            'delivery_provider' => $sendRes['provider'],
            'is_read' => true,
            'sent_at' => now('Asia/Kolkata'),
        ]);

        $this->persistOutboundAttachments($msg, $mailbox, $sendRes['attachments_meta']);

        $thread->message_count = MailMessage::query()->where('thread_id', $thread->id)->count();
        $thread->last_message_at = now('Asia/Kolkata');
        $thread->snippet = mb_substr(preg_replace('/\s+/', ' ', trim($validated['body_text'])) ?? '', 0, 260);
        if ((bool) ($validated['mark_resolved'] ?? false)) {
            $thread->status = 'RESOLVED';
        } elseif ($thread->status === 'OPEN') {
            $thread->status = 'PENDING';
        }
        $thread->save();

        return response()->json([
            'success' => true,
            'message' => $sendRes['message'],
            'data' => ['message_id' => $msg->id, 'provider' => $sendRes['provider']],
        ], 201);
    }

    public function compose(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'mailbox_id' => ['required', 'integer', 'exists:staff_mailboxes,id'],
            'to' => ['required', 'string', 'max:500'],
            'cc' => ['nullable', 'string', 'max:500'],
            'bcc' => ['nullable', 'string', 'max:500'],
            'subject' => ['required', 'string', 'min:1', 'max:300'],
            'body_text' => ['required', 'string', 'min:1', 'max:20000'],
            'in_reply_to' => ['nullable', 'string', 'max:255'],
            'references' => ['nullable', 'string', 'max:1500'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => [
                'file',
                'max:15360',
                'extensions:pdf,doc,docx,xls,xlsx,csv,txt,rtf,ppt,pptx,png,jpg,jpeg,webp,gif,zip,mp3,wav,mp4',
            ],
        ]);

        $mailbox = StaffMailbox::query()->findOrFail((int) $validated['mailbox_id']);
        if (! $this->hasMailboxAccess($user, $mailbox, 'can_reply')) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to send from this mailbox.'], 403);
        }

        [$to, $badTo] = $this->parseEmailsStrict($validated['to']);
        if ($badTo !== [] || $to === []) {
            return response()->json([
                'success' => false,
                'message' => $badTo !== [] ? 'Invalid recipient email address: '.implode(', ', $badTo) : 'Enter at least one valid recipient email address.',
            ], 422);
        }
        [$cc, $badCc] = $this->parseEmailsStrict($validated['cc'] ?? '');
        [$bcc, $badBcc] = $this->parseEmailsStrict($validated['bcc'] ?? '');
        if ($badCc !== [] || $badBcc !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid CC/BCC email address: '.implode(', ', array_merge($badCc, $badBcc)),
            ], 422);
        }

        /** @var list<UploadedFile> $uploads */
        $uploads = array_values(array_filter((array) $request->file('attachments', [])));
        if ($rejectedMsg = $this->validateOutboundAttachmentContents($uploads)) {
            return response()->json(['success' => false, 'message' => $rejectedMsg], 422);
        }

        $sendRes = $this->syncService->sendOutbound(
            mailbox: $mailbox,
            to: $to,
            subject: trim($validated['subject']),
            bodyText: trim($validated['body_text']),
            cc: $cc,
            bcc: $bcc,
            uploads: $uploads,
            inReplyTo: $validated['in_reply_to'] ?? null,
            references: $validated['references'] ?? null,
        );

        if (! $sendRes['success']) {
            return response()->json(['success' => false, 'message' => $sendRes['message']], 502);
        }

        $threadId = null;
        if ($mailbox->isShared()) {
            $thread = MailThread::query()->create([
                'mailbox_id' => $mailbox->id,
                'remote_folder' => 'Sent',
                'subject' => trim($validated['subject']),
                'normalized_subject' => MimeMessageParser::normalizeSubject(trim($validated['subject'])),
                'counterparty_email' => $to[0],
                'counterparty_name' => null,
                'snippet' => mb_substr(preg_replace('/\s+/', ' ', trim($validated['body_text'])) ?? '', 0, 260),
                'status' => 'PENDING',
                'folder' => 'SENT',
                'priority' => 'NORMAL',
                'assigned_to_user_id' => $user->id,
                'labels_json' => [],
                'unread_count' => 0,
                'message_count' => 1,
                'last_message_at' => now('Asia/Kolkata'),
            ]);
            $threadId = $thread->id;

            $msg = MailMessage::query()->create([
                'thread_id' => $thread->id,
                'mailbox_id' => $mailbox->id,
                'direction' => 'OUT',
                'message_id_header' => $sendRes['message_id'],
                'in_reply_to' => $validated['in_reply_to'] ?? null,
                'references_header' => $validated['references'] ?? null,
                'from_email' => $mailbox->email_address,
                'from_name' => $mailbox->display_name,
                'to_json' => array_map(static fn (string $e): array => ['email' => $e, 'name' => null], $to),
                'cc_json' => array_map(static fn (string $e): array => ['email' => $e, 'name' => null], $cc),
                'bcc_json' => array_map(static fn (string $e): array => ['email' => $e, 'name' => null], $bcc),
                'subject' => trim($validated['subject']),
                'body_text' => trim($validated['body_text']),
                'body_html_sanitized' => EmailHtmlSanitizer::plainTextToHtml(trim($validated['body_text'])),
                'has_remote_images' => false,
                'sent_by_user_id' => $user->id,
                'delivery_status' => 'SENT',
                'delivery_provider' => $sendRes['provider'],
                'is_read' => true,
                'sent_at' => now('Asia/Kolkata'),
            ]);

            $this->persistOutboundAttachments($msg, $mailbox, $sendRes['attachments_meta']);
        }

        return response()->json([
            'success' => true,
            'message' => $sendRes['message'],
            'data' => [
                'thread_id' => $threadId,
                'provider' => $sendRes['provider'],
            ],
        ], 201);
    }

    public function convertToTicket(Request $request, MailThread $thread): JsonResponse
    {
        $mailbox = StaffMailbox::query()->find($thread->mailbox_id);
        $access = $mailbox !== null ? $this->mailboxAccessFor($request->user(), $mailbox) : null;
        if ($mailbox === null || $access === null || (! $access['can_reply'] && ! $access['can_manage'])) {
            return response()->json(['success' => false, 'message' => 'Unauthorized: reply or manage permission is required to convert conversations to tickets.'], 403);
        }

        $firstMsg = MailMessage::query()
            ->where('thread_id', $thread->id)
            ->orderBy('sent_at')
            ->first();

        $ticket = $this->supportDesk->createTicket(
            $request,
            [
                'source_type' => 'EMAIL_ENQUIRY',
                'reporter_name' => $thread->counterparty_name ?: ($thread->counterparty_email ?: 'Email Sender'),
                'reporter_email' => $thread->counterparty_email,
                'error_title' => mb_substr($thread->subject, 0, 180),
                'user_message' => mb_substr((string) ($firstMsg?->body_text ?? $thread->snippet ?? ''), 0, 4000),
                'page_url' => '/mail',
                'technical_context' => [
                    'mailbox_email' => $mailbox->email_address,
                    'thread_id' => $thread->id,
                ],
            ],
            null,
        );

        $thread->linked_entity_type = 'SUPPORT_TICKET';
        $thread->linked_entity_id = $ticket->id;
        $thread->save();

        return response()->json([
            'success' => true,
            'message' => "Converted to ticket {$ticket->ticket_code}.",
            'data' => [
                'ticket_id' => $ticket->id,
                'ticket_code' => $ticket->ticket_code,
            ],
        ], 201);
    }

    public function downloadAttachment(Request $request, MailAttachment $attachment): StreamedResponse|JsonResponse
    {
        $mailbox = StaffMailbox::query()->find($attachment->mailbox_id);
        if ($mailbox === null || ! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized attachment access.'], 403);
        }

        if (! Storage::disk('local')->exists($attachment->storage_path)) {
            return response()->json(['success' => false, 'message' => 'Attachment file not found.'], 404);
        }

        $safeName = str_replace(['"', "\r", "\n"], '_', basename($attachment->original_name));
        $safeMime = $this->safeDownloadMimeType((string) ($attachment->mime_type ?? ''), $safeName);

        return Storage::disk('local')->download($attachment->storage_path, $safeName, [
            'Content-Type' => $safeMime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ---- Live Personal IMAP Endpoints (Zero MariaDB duplication!) ----

    public function liveFolders(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($suspended = $this->suspendedLoginResponse($mailbox)) {
            return $suspended;
        }

        try {
            return response()->json([
                'success' => true,
                'data' => ['folders' => $this->syncService->listLiveFolders($mailbox)],
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'live_folders',
                $mailbox->id,
                'Unable to load mail folders right now. Please verify mailbox connection or try again later.',
                422,
            );
        }
    }

    public function liveMessages(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($suspended = $this->suspendedLoginResponse($mailbox)) {
            return $suspended;
        }

        $folder = $this->validateImapFolderParam($request->query('folder', 'INBOX'));
        if ($folder === null) {
            return response()->json(['success' => false, 'message' => 'Invalid mail folder name.'], 422);
        }
        $page = max(1, (int) $request->query('page', 1));
        $rawSearch = (string) $request->query('search', '');
        if (mb_strlen($rawSearch) > 200) {
            return response()->json(['success' => false, 'message' => 'Search query must not exceed 200 characters.'], 422);
        }
        $search = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $rawSearch) ?? '';

        try {
            $data = $this->syncService->listLiveMessages($mailbox, $folder, $page, 25, $search);

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'live_messages',
                $mailbox->id,
                'Unable to load messages from the mail server right now. Please try again later.',
                422,
            );
        }
    }

    public function liveMessage(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $access = $this->mailboxAccessFor($request->user(), $mailbox);
        if ($access === null || ! $access['can_view']) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($suspended = $this->suspendedLoginResponse($mailbox)) {
            return $suspended;
        }

        $folder = $this->validateImapFolderParam($request->query('folder', 'INBOX'));
        if ($folder === null) {
            return response()->json(['success' => false, 'message' => 'Invalid mail folder name.'], 422);
        }
        $uid = (int) $request->query('uid', 0);
        $canMarkRead = $access['can_reply'] || $access['can_manage'];

        try {
            $msg = $this->syncService->readLiveMessage($mailbox, $folder, $uid, $canMarkRead);

            return response()->json(['success' => true, 'data' => ['message' => $msg]]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'live_message',
                $mailbox->id,
                'Unable to load this message right now. Please try again later.',
                422,
            );
        }
    }

    public function liveAction(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $access = $this->mailboxAccessFor($request->user(), $mailbox);
        if ($access === null || ! $access['can_view']) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($suspended = $this->suspendedLoginResponse($mailbox)) {
            return $suspended;
        }

        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:100'],
            'uid' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['MARK_READ', 'MARK_UNREAD', 'STAR', 'UNSTAR', 'ARCHIVE', 'TRASH', 'INBOX'])],
        ]);

        $action = (string) $validated['action'];
        if (in_array($action, ['ARCHIVE', 'TRASH', 'INBOX'], true)) {
            if (! $access['can_manage']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: mailbox management permission is required to move, archive, or trash messages.',
                ], 403);
            }
        } elseif (! $access['can_reply'] && ! $access['can_manage']) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: read-only mailbox members cannot modify message status.',
            ], 403);
        }

        $folder = $this->validateImapFolderParam($validated['folder']);
        if ($folder === null) {
            return response()->json(['success' => false, 'message' => 'Invalid mail folder name.'], 422);
        }

        try {
            $ok = $this->syncService->performLiveAction($mailbox, $folder, (int) $validated['uid'], $action);

            return response()->json([
                'success' => $ok,
                'message' => $ok ? 'Action applied.' : 'Mail server did not accept action.',
            ], $ok ? 200 : 422);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'live_action',
                $mailbox->id,
                'Unable to apply this action on the mail server right now. Please try again later.',
                422,
            );
        }
    }

    public function liveAttachment(Request $request, StaffMailbox $mailbox)
    {
        if (! $this->hasMailboxAccess($request->user(), $mailbox, 'can_view')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized mailbox access.'], 403);
        }
        if ($suspended = $this->suspendedLoginResponse($mailbox)) {
            return $suspended;
        }

        $folder = $this->validateImapFolderParam($request->query('folder', 'INBOX'));
        if ($folder === null) {
            return response()->json(['success' => false, 'message' => 'Invalid mail folder name.'], 422);
        }
        $uid = (int) $request->query('uid', 0);
        $index = (int) $request->query('index', 0);

        try {
            $att = $this->syncService->downloadLiveAttachment($mailbox, $folder, $uid, $index);
            $safeName = str_replace(['"', "\r", "\n"], '_', basename($att['name']));
            $safeMime = $this->safeDownloadMimeType((string) ($att['mime'] ?? ''), $safeName);

            return response($att['content'], 200, [
                'Content-Type' => $safeMime,
                'Content-Disposition' => 'attachment; filename="'.$safeName.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'live_attachment',
                $mailbox->id,
                'Attachment not found or unavailable.',
                404,
            );
        }
    }

    private function safeDownloadMimeType(string $rawMime, string $filename): string
    {
        $mime = strtolower(trim(explode(';', $rawMime)[0] ?? ''));
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $blockedExts = ['html', 'htm', 'xhtml', 'svg', 'xml', 'js', 'mjs', 'cjs', 'swf', 'php'];
        $blockedMimes = [
            'text/html',
            'application/xhtml+xml',
            'image/svg+xml',
            'text/xml',
            'application/xml',
            'text/javascript',
            'application/javascript',
            'application/x-javascript',
            'application/x-shockwave-flash',
        ];
        if ($mime === '' || in_array($ext, $blockedExts, true) || in_array($mime, $blockedMimes, true)) {
            return 'application/octet-stream';
        }

        return $mime;
    }

    /**
     * Block disguised executables/active web content even when renamed to an allowed extension.
     *
     * @param  list<UploadedFile>  $uploads
     */
    private function validateOutboundAttachmentContents(array $uploads): ?string
    {
        $blockedMimes = [
            'application/x-dosexec',
            'application/x-msdownload',
            'application/x-msdos-program',
            'application/x-executable',
            'application/x-elf',
            'application/x-sharedlib',
            'application/x-mach-binary',
            'application/x-php',
            'text/x-php',
            'application/x-httpd-php',
            'application/x-sh',
            'text/x-shellscript',
            'application/javascript',
            'text/javascript',
            'text/html',
            'application/xhtml+xml',
            'image/svg+xml',
        ];

        foreach ($uploads as $file) {
            $detectedMime = strtolower(trim((string) ($file->getMimeType() ?? '')));
            if ($detectedMime !== '' && in_array($detectedMime, $blockedMimes, true)) {
                return 'Blocked unsafe attachment content type. Please remove executable, script, or HTML files.';
            }

            $ext = strtolower($file->getClientOriginalExtension());
            $realPath = $file->getRealPath();
            if ($realPath === false || ! is_file($realPath)) {
                continue;
            }
            $head = (string) (@file_get_contents($realPath, false, null, 0, 64) ?: '');
            if ($this->hasUnsafeContentSignature($head)) {
                return 'Blocked unsafe attachment content signature. Please attach safe document/media files only.';
            }

            $isZipMagic = str_starts_with($head, "PK\x03\x04")
                || str_starts_with($head, "PK\x05\x06")
                || str_starts_with($head, "PK\x07\x08");
            $isOoxml = in_array($ext, ['docx', 'xlsx', 'pptx'], true);
            if (($ext === 'zip' || $isZipMagic) && ($zipErr = $this->validateZipAttachment($realPath, $isOoxml)) !== null) {
                return $zipErr;
            }

            if (($ext === 'pdf' || str_starts_with($head, '%PDF-')) && ($pdfErr = $this->validatePdfAttachment($realPath)) !== null) {
                return $pdfErr;
            }

            if ($this->avScanner->isEnabled()) {
                $scan = $this->avScanner->scanFile($realPath);
                if (! $scan['clean']) {
                    return $scan['reason'] ?: 'Blocked attachment: malware scan flagged or could not verify this file.';
                }
            }
        }

        return null;
    }

    private function hasUnsafeContentSignature(string $head): bool
    {
        $trimmedHead = ltrim($head);

        return str_starts_with($head, 'MZ')
            || str_starts_with($head, "\x7fELF")
            || str_starts_with($head, "\xfe\xed\xfa\xce")
            || str_starts_with($head, "\xfe\xed\xfa\xcf")
            || str_starts_with($head, "\xca\xfe\xba\xbe")
            || preg_match('/^(<\?php|#!\/|<!doctype\s+html|<html\b|<script\b|<svg\b)/i', $trimmedHead) === 1;
    }

    /**
     * Inspect ZIP-container archives (by extension OR PK magic bytes) for nested executables/scripts,
     * disguised executable entry headers, nested archives, path traversal, and zip-bomb expansion.
     */
    private function validateZipAttachment(string $realPath, bool $isOoxml = false): ?string
    {
        if (! class_exists(\ZipArchive::class)) {
            return 'ZIP attachments cannot be verified safely on this server right now.';
        }

        $zip = new \ZipArchive();
        if ($zip->open($realPath) !== true) {
            return 'Invalid or unreadable ZIP archive attachment.';
        }

        $blockedInnerExtensions = [
            'exe', 'dll', 'bat', 'cmd', 'com', 'scr', 'pif', 'msi', 'vbs', 'vbe',
            'js', 'jse', 'wsf', 'wsh', 'ps1', 'psm1', 'sh', 'bash', 'zsh',
            'php', 'phtml', 'phar', 'py', 'rb', 'pl', 'jar', 'app', 'dmg', 'apk',
            'deb', 'rpm', 'hta', 'html', 'htm', 'xhtml', 'svg', 'lnk', 'reg', 'chm',
        ];
        $nestedArchiveExtensions = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'iso'];
        $maxEntries = 200;
        $maxUncompressedBytes = 50 * 1024 * 1024;
        $archiveBytes = max(1, (int) (@filesize($realPath) ?: 1));

        try {
            if ($zip->numFiles > $maxEntries) {
                return 'ZIP archive contains too many files (maximum 200 entries allowed).';
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    continue;
                }
                $entryName = (string) ($stat['name'] ?? '');
                if (
                    str_contains($entryName, "\0")
                    || str_starts_with($entryName, '/')
                    || str_starts_with($entryName, '\\')
                    || preg_match('/(^|[\/\\\\])\.\.([\/\\\\]|$)/', $entryName) === 1
                ) {
                    return 'Blocked unsafe path inside ZIP archive attachment.';
                }

                $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if ($entryExt !== '' && in_array($entryExt, $blockedInnerExtensions, true)) {
                    return 'Blocked ZIP archive containing unsafe executable, script, or HTML files.';
                }
                if ($isOoxml && preg_match('/(^|[\/\\\\])(vbaProject\.bin|vbaData\.xml|macrosheets?\/)/i', $entryName) === 1) {
                    return 'Blocked Office document attachment containing macros.';
                }
                if (! $isOoxml && $entryExt !== '' && in_array($entryExt, $nestedArchiveExtensions, true)) {
                    return 'Blocked nested archive inside ZIP attachment. Please attach files directly instead of nested archives.';
                }

                // Scan inner entry magic bytes so renamed executables/scripts (e.g. readme.txt) or nested archives cannot slip through.
                if (! str_ends_with($entryName, '/') && ($stat['size'] ?? 0) > 0) {
                    $stream = $zip->getStreamIndex($i);
                    if (is_resource($stream)) {
                        $entryHead = (string) (@fread($stream, 64) ?: '');
                        fclose($stream);
                        if ($this->hasUnsafeContentSignature($entryHead)) {
                            return 'Blocked ZIP archive containing a disguised executable, script, or HTML payload.';
                        }
                        if (! $isOoxml && $this->hasNestedArchiveSignature($entryHead)) {
                            return 'Blocked disguised nested archive inside ZIP attachment.';
                        }
                    }
                }

                $totalUncompressed += max(0, (int) ($stat['size'] ?? 0));
                if ($totalUncompressed > $maxUncompressedBytes) {
                    return 'ZIP archive uncompressed size exceeds the 50 MB safety limit.';
                }
            }

            if ($archiveBytes > 1024 && $totalUncompressed > ($archiveBytes * 20)) {
                return 'Blocked suspiciously high-compression ZIP archive attachment.';
            }
        } finally {
            $zip->close();
        }

        return null;
    }

    /**
     * Best-effort constant-memory scan blocking obvious active PDF dictionary actions.
     * Note: regex scanning cannot fully inspect compressed/obfuscated PDF object streams
     * or /AA edge cases; full PDF disarmament requires an external CDR/AV engine (e.g. ClamAV).
     * Downloads are always served with Content-Disposition: attachment and X-Content-Type-Options: nosniff.
     */
    private function validatePdfAttachment(string $realPath): ?string
    {
        $handle = @fopen($realPath, 'rb');
        if ($handle === false) {
            return 'Unable to verify PDF attachment.';
        }

        $chunkSize = 512 * 1024;
        $overlap = 64;
        $carry = '';
        $pattern = '/\/(?:JavaScript|Launch|OpenAction|EmbeddedFile|RichMedia|JS(?=\s*[\(\[<\d\/]))/';

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $window = $carry.$chunk;
                if (preg_match($pattern, $window) === 1) {
                    return 'Blocked PDF containing active JavaScript, launch, or embedded-file actions.';
                }
                $carry = strlen($window) > $overlap ? substr($window, -$overlap) : $window;
            }
        } finally {
            fclose($handle);
        }

        return null;
    }

    /**
     * @param  list<array{name: string, mime: string, content: string, size: int}>  $attachmentsMeta
     */
    private function persistOutboundAttachments(MailMessage $msg, StaffMailbox $mailbox, array $attachmentsMeta): void
    {
        foreach ($attachmentsMeta as $att) {
            $ext = strtolower(pathinfo($att['name'], PATHINFO_EXTENSION));
            $safeExt = preg_match('/^[a-z0-9]{1,10}$/', $ext) === 1 ? ".{$ext}" : '.bin';
            $relPath = 'mail-attachments/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(28).$safeExt;
            Storage::disk('local')->put($relPath, $att['content']);

            MailAttachment::query()->create([
                'message_id' => $msg->id,
                'mailbox_id' => $mailbox->id,
                'original_name' => $att['name'],
                'mime_type' => $att['mime'],
                'size_bytes' => $att['size'],
                'storage_path' => $relPath,
                'sha256_hash' => hash('sha256', $att['content']),
            ]);
        }
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function parseEmailsStrict(string $raw): array
    {
        $parts = preg_split('/[,;\s]+/', trim($raw)) ?: [];
        $valid = [];
        $invalid = [];
        foreach ($parts as $p) {
            $email = strtolower(trim($p));
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $email;
            } else {
                $invalid[] = mb_substr($email, 0, 100);
            }
        }

        return [array_values(array_unique($valid)), array_values(array_unique($invalid))];
    }

    /**
     * @return array{can_view: bool, can_reply: bool, can_assign: bool, can_manage: bool}|null
     */
    private function resolveAccess(User $user, StaffMailbox $mb, ?MailMailboxMember $member, bool $isSuper): ?array
    {
        if ($isSuper && $mb->isShared()) {
            return ['can_view' => true, 'can_reply' => true, 'can_assign' => true, 'can_manage' => true];
        }
        if ($mb->user_id !== null && (int) $mb->user_id === (int) $user->id) {
            return ['can_view' => true, 'can_reply' => true, 'can_assign' => true, 'can_manage' => true];
        }
        if ($mb->isShared() && $member !== null && $member->can_view) {
            return [
                'can_view' => true,
                'can_reply' => (bool) $member->can_reply,
                'can_assign' => (bool) $member->can_assign,
                'can_manage' => (bool) $member->can_manage,
            ];
        }
        if ($isSuper && $mb->user_id === null) {
            return ['can_view' => true, 'can_reply' => true, 'can_assign' => true, 'can_manage' => true];
        }

        return null;
    }

    /**
     * @return array{can_view: bool, can_reply: bool, can_assign: bool, can_manage: bool}|null
     */
    private function mailboxAccessFor(User $user, StaffMailbox $mb): ?array
    {
        if (! $mb->is_active || $mb->status === 'ARCHIVED') {
            return null;
        }
        $member = MailMailboxMember::query()
            ->where('mailbox_id', $mb->id)
            ->where('user_id', $user->id)
            ->first();

        return $this->resolveAccess($user, $mb, $member, $user->isSuperAdmin());
    }

    private function hasMailboxAccess(User $user, StaffMailbox $mb, string $ability): bool
    {
        $access = $this->mailboxAccessFor($user, $mb);

        return $access !== null && (bool) ($access[$ability] ?? false);
    }

    private function validateImapFolderParam(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $folder = trim($raw);
        if ($folder === '' || mb_strlen($folder) > 100 || preg_match('/[\x00-\x1f\x7f]/', $folder) === 1) {
            return null;
        }

        return $folder;
    }

    private function hasNestedArchiveSignature(string $head): bool
    {
        return str_starts_with($head, "PK\x03\x04")
            || str_starts_with($head, "PK\x05\x06")
            || str_starts_with($head, "PK\x07\x08")
            || str_starts_with($head, "\x1f\x8b")
            || str_starts_with($head, "Rar!\x1a\x07")
            || str_starts_with($head, "7z\xbc\xaf\x27\x1c");
    }

    private function suspendedLoginResponse(StaffMailbox $mailbox): ?JsonResponse
    {
        if (! $mailbox->suspended_login) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'Login access for this mailbox is currently suspended. Click Resume in Email Accounts (/mail-admin) first.',
        ], 422);
    }
}
