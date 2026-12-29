<?php

declare(strict_types=1);

namespace App\DomainMail\Controllers;

use App\DomainMail\Models\MailMailboxMember;
use App\DomainMail\Models\MailSyncLog;
use App\DomainMail\Models\MailTemplate;
use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Services\CpanelUapiMailboxDriver;
use App\DomainMail\Services\MailboxProvisioningService;
use App\DomainMail\Services\MailSyncAndSendService;
use App\DomainMail\Services\SafeMailErrorResponder;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\User;
use App\Support\ListPagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class MailAdminController extends Controller
{
    public function __construct(
        private readonly MailboxProvisioningService $provisioning,
        private readonly MailSyncAndSendService $syncService,
    ) {}

    public function overview(): JsonResponse
    {
        $provider = $this->provisioning->provider();
        $domains = $this->provisioning->availableDomains();
        $defaultDomain = strtolower(trim((string) config('services.mail_ops.default_domain', 'coachingsinsikar.com')));
        if (! in_array($defaultDomain, $domains, true) && $domains !== []) {
            $defaultDomain = $domains[0];
        }

        $warnPct = (int) config('services.mail_ops.alert_warn_pct', 80);
        $criticalPct = (int) config('services.mail_ops.alert_critical_pct', 95);

        $all = StaffMailbox::query()->get([
            'id', 'mailbox_type', 'quota_mb', 'used_mb', 'usage_pct',
            'suspended_login', 'suspended_incoming', 'status', 'is_active',
            'encrypted_imap_password', 'last_synced_at',
        ]);

        $totalMailboxes = $all->count();
        $activeCount = $all->where('is_active', true)->where('status', 'ACTIVE')->count();
        $suspendedCount = $all->filter(fn (StaffMailbox $m): bool => $m->suspended_login || $m->suspended_incoming)->count();
        $archivedCount = $all->where('status', 'ARCHIVED')->count();
        $sharedCount = $all->where('mailbox_type', 'SHARED')->count();
        $personalCount = $all->where('mailbox_type', 'PERSONAL')->count();
        $nearFullCount = $all->filter(fn (StaffMailbox $m): bool => $m->is_active && $m->quota_mb > 0 && $m->usage_pct >= $warnPct)->count();
        $criticalCount = $all->filter(fn (StaffMailbox $m): bool => $m->is_active && $m->quota_mb > 0 && $m->usage_pct >= $criticalPct)->count();
        $inappConnectedCount = $all->filter(fn (StaffMailbox $m): bool => $m->hasInAppCredentials())->count();

        $totalUsedMb = round((float) $all->sum('used_mb'), 2);
        $totalQuotaMb = (int) $all->sum('quota_mb');
        $lastSyncAt = $all->max('last_synced_at');

        $isCpanel = $provider instanceof CpanelUapiMailboxDriver;

        return response()->json([
            'success' => true,
            'data' => [
                'stats' => [
                    'total_mailboxes' => $totalMailboxes,
                    'active' => $activeCount,
                    'suspended' => $suspendedCount,
                    'archived' => $archivedCount,
                    'shared' => $sharedCount,
                    'personal' => $personalCount,
                    'near_full' => $nearFullCount,
                    'critical' => $criticalCount,
                    'inapp_connected' => $inappConnectedCount,
                    'total_used_mb' => $totalUsedMb,
                    'total_quota_mb' => $totalQuotaMb,
                    'last_synced_at' => $lastSyncAt ? (string) $lastSyncAt : null,
                ],
                'domains' => $domains,
                'default_domain' => $defaultDomain,
                'provider' => [
                    'name' => $provider->providerName(),
                    'available' => $provider->isAvailable(),
                    'http_token_configured' => $isCpanel ? $provider->hasHttpToken() : false,
                    'cli_fallback_available' => $isCpanel ? $provider->canUseLocalCli() : false,
                    'default_quota_mb' => (int) config('services.mail_ops.default_quota_mb', 500),
                    'alert_warn_pct' => $warnPct,
                    'alert_critical_pct' => $criticalPct,
                    'imap_host' => (string) config('services.mail_ops.imap.host', 'mail.coachingsinsikar.com'),
                    'smtp_host' => (string) config('services.mail_ops.smtp.host', 'mail.coachingsinsikar.com'),
                    'webmail_url' => (string) config('services.mail_ops.cpanel.webmail_url', 'https://mail.coachingsinsikar.com:2096'),
                ],
            ],
        ]);
    }

    public function dnsHealth(Request $request): JsonResponse
    {
        $domain = strtolower(trim((string) $request->query('domain', config('services.mail_ops.default_domain', 'coachingsinsikar.com'))));
        if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain) !== 1) {
            return response()->json(['success' => false, 'message' => 'Invalid domain format.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $this->provisioning->checkDomainDnsHealth($domain),
        ]);
    }

    public function usersLookup(): JsonResponse
    {
        $users = User::query()
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'campus_id', 'is_active'])
            ->map(static fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role->value,
                'campus_id' => $u->campus_id,
                'is_active' => (bool) $u->is_active,
            ])
            ->values();

        $faculty = Faculty::query()
            ->excludeAdminAccounts()
            ->orderBy('name')
            ->get(['id', 'user_id', 'faculty_code', 'name', 'email', 'subject', 'home_campus_id'])
            ->map(static fn (Faculty $f): array => [
                'id' => $f->id,
                'user_id' => $f->user_id,
                'faculty_code' => $f->faculty_code,
                'name' => $f->name,
                'email' => $f->email,
                'subject' => $f->subject,
                'home_campus_id' => $f->home_campus_id,
            ])
            ->values();

        $campuses = Campus::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'short_name'])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'users' => $users,
                'faculty' => $faculty,
                'campuses' => $campuses,
            ],
        ]);
    }

    public function indexMailboxes(Request $request): JsonResponse
    {
        $domain = strtolower(trim((string) $request->query('domain', 'ALL')));
        $type = strtoupper(trim((string) $request->query('type', 'ALL')));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $search = strtolower(trim((string) $request->query('search', '')));

        $query = StaffMailbox::query()
            ->with([
                'user:id,name,email,role,is_active',
                'faculty:id,faculty_code,name,subject',
                'campus:id,code,name,short_name',
            ])
            ->withCount([
                'members',
                'threads as open_threads_count' => fn ($q) => $q->where('status', 'OPEN'),
                'threads as unread_threads_count' => fn ($q) => $q->where('unread_count', '>', 0),
            ])
            ->orderByDesc('is_active')
            ->orderByRaw("CASE mailbox_type WHEN 'SHARED' THEN 0 ELSE 1 END")
            ->orderBy('email_address');

        if ($domain !== '' && $domain !== 'all') {
            $query->where('domain', $domain);
        }
        if (in_array($type, ['PERSONAL', 'SHARED'], true)) {
            $query->where('mailbox_type', $type);
        }
        if ($status === 'SUSPENDED') {
            $query->where(fn ($q) => $q->where('suspended_login', true)->orWhere('suspended_incoming', true));
        } elseif ($status === 'NEAR_FULL') {
            $warnPct = (int) config('services.mail_ops.alert_warn_pct', 80);
            $query->where('quota_mb', '>', 0)->where('usage_pct', '>=', $warnPct);
        } elseif (in_array($status, ['ACTIVE', 'ARCHIVED', 'LOGIN_SUSPENDED', 'INCOMING_SUSPENDED'], true)) {
            $query->where('status', $status);
        }

        $items = $query->get()
            ->filter(function (StaffMailbox $mb) use ($search): bool {
                if ($search === '') {
                    return true;
                }
                $haystack = strtolower(implode(' ', array_filter([
                    $mb->email_address,
                    $mb->display_name,
                    $mb->domain,
                    $mb->user?->name ?? '',
                    $mb->faculty?->faculty_code ?? '',
                    $mb->faculty?->name ?? '',
                    $mb->campus?->code ?? '',
                ])));

                return str_contains($haystack, $search);
            })
            ->map(fn (StaffMailbox $mb): array => $this->serializeMailbox($mb))
            ->values()
            ->all();

        $paginated = ListPagination::slice($items, $request, 25);

        return response()->json([
            'success' => true,
            'data' => [
                'mailboxes' => $paginated['items'],
                'meta' => $paginated['meta'],
            ],
        ]);
    }

    public function syncFromProvider(Request $request): JsonResponse
    {
        $domain = trim((string) $request->input('domain', ''));
        $cleanDomain = ($domain !== '' && strtoupper($domain) !== 'ALL') ? strtolower($domain) : null;

        try {
            $result = $this->provisioning->syncFromProvider($cleanDomain, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Synced {$result['synced']} mailbox(es) from provider ({$result['created']} new, {$result['updated']} updated).",
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'sync_from_provider', null, 'Unable to sync mailboxes from provider right now.', 422);
        }
    }

    public function storeMailbox(Request $request): JsonResponse
    {
        $minLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'local_part' => ['required', 'string', 'min:1', 'max:64', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._-]*[a-zA-Z0-9]?$/'],
            'domain' => ['required', 'string', 'min:4', 'max:120', 'regex:/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/'],
            'display_name' => ['nullable', 'string', 'max:140'],
            'mailbox_type' => ['required', Rule::in(['PERSONAL', 'SHARED'])],
            'quota_mb' => ['nullable', 'integer', 'min:0', 'max:102400'],
            'password' => ['nullable', 'string', "min:{$minLen}", 'max:100'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'enable_inapp_inbox' => ['nullable', 'boolean'],
            'signature_text' => ['nullable', 'string', 'max:1500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // Prevent linking to PLATFORM_OWNER
        if (! empty($validated['user_id'])) {
            $targetUser = User::query()->find((int) $validated['user_id']);
            if ($targetUser?->role === UserRole::PLATFORM_OWNER) {
                return response()->json(['success' => false, 'message' => 'Cannot assign mailbox to Support Owner account.'], 422);
            }
        }

        try {
            $result = $this->provisioning->createMailbox($validated, $request->user());
            $mb = $result['mailbox']->load(['user:id,name,email,role,is_active', 'faculty:id,faculty_code,name,subject', 'campus:id,code,name,short_name']);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'mailbox' => $this->serializeMailbox($mb),
                    // Shown ONCE in creation response so admin can share securely; never stored in plaintext.
                    'generated_password' => $result['generated_password'],
                ],
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'create_mailbox', null, 'Unable to create mailbox on provider right now.', 502);
        }
    }

    public function updateMailbox(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $validated = $request->validate([
            'display_name' => ['sometimes', 'string', 'min:1', 'max:140'],
            'mailbox_type' => ['sometimes', Rule::in(['PERSONAL', 'SHARED'])],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty,id'],
            'campus_id' => ['nullable', 'integer', 'exists:campuses,id'],
            'signature_text' => ['nullable', 'string', 'max:1500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'ARCHIVED'])],
        ]);

        if (array_key_exists('user_id', $validated) && $validated['user_id'] !== null) {
            $targetUser = User::query()->find((int) $validated['user_id']);
            if ($targetUser?->role === UserRole::PLATFORM_OWNER) {
                return response()->json(['success' => false, 'message' => 'Cannot link mailbox to Support Owner account.'], 422);
            }
        }

        $old = $mailbox->only(['display_name', 'mailbox_type', 'user_id', 'faculty_id', 'campus_id', 'is_active', 'status']);
        $mailbox->fill($validated);
        if (($validated['status'] ?? null) === 'ARCHIVED') {
            $mailbox->is_active = false;
        } elseif (($validated['status'] ?? null) === 'ACTIVE') {
            $mailbox->is_active = true;
            if ($mailbox->suspended_login) {
                $mailbox->status = 'LOGIN_SUSPENDED';
            } elseif ($mailbox->suspended_incoming) {
                $mailbox->status = 'INCOMING_SUSPENDED';
            }
        }
        $mailbox->save();

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => 'MAILBOX_UPDATED',
            'old_values' => $old,
            'new_values' => $mailbox->only(['display_name', 'mailbox_type', 'user_id', 'faculty_id', 'campus_id', 'is_active', 'status']),
            'reason' => 'Updated mailbox settings',
            'created_at' => now('Asia/Kolkata'),
        ]);

        $mailbox->load(['user:id,name,email,role,is_active', 'faculty:id,faculty_code,name,subject', 'campus:id,code,name,short_name']);

        return response()->json([
            'success' => true,
            'message' => 'Mailbox updated.',
            'data' => ['mailbox' => $this->serializeMailbox($mailbox)],
        ]);
    }

    public function resetPassword(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $validated = $request->validate([
            'password' => ['nullable', 'string', "min:{$minPasswordLen}", 'max:100'],
            'auto_generate' => ['nullable', 'boolean'],
            'enable_inapp_inbox' => ['nullable', 'boolean'],
        ]);

        $providedPassword = trim((string) ($validated['password'] ?? ''));
        $autoGenerate = (bool) ($validated['auto_generate'] ?? false);

        if ($providedPassword === '' && ! $autoGenerate) {
            return response()->json([
                'success' => false,
                'message' => "Provide a new password (min {$minPasswordLen} characters) or explicitly enable auto_generate=true.",
            ], 422);
        }

        try {
            $result = $this->provisioning->resetMailboxPassword(
                mailbox: $mailbox,
                newPassword: $providedPassword !== '' ? $providedPassword : null,
                saveForInApp: (bool) ($validated['enable_inapp_inbox'] ?? false),
                actor: $request->user(),
            );

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'mailbox' => $this->serializeMailbox($result['mailbox']),
                    'generated_password' => $result['generated_password'],
                ],
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'reset_mailbox_password', $mailbox->id, 'Unable to reset mailbox password on provider right now.', 502);
        }
    }

    public function updateQuota(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $validated = $request->validate([
            'quota_mb' => ['required', 'integer', 'min:0', 'max:102400'],
        ]);

        try {
            $updated = $this->provisioning->updateMailboxQuota($mailbox, (int) $validated['quota_mb'], $request->user());

            return response()->json([
                'success' => true,
                'message' => 'Storage quota updated.',
                'data' => ['mailbox' => $this->serializeMailbox($updated)],
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'update_quota', $mailbox->id, 'Unable to update mailbox storage quota right now.', 502);
        }
    }

    public function setSuspension(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['required', Rule::in(['LOGIN', 'INCOMING', 'OUTGOING'])],
            'suspended' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $updated = $this->provisioning->setSuspension(
                mailbox: $mailbox,
                scope: (string) $validated['scope'],
                suspended: (bool) $validated['suspended'],
                actor: $request->user(),
                reason: $validated['reason'] ?? null,
            );

            return response()->json([
                'success' => true,
                'message' => ucfirst(strtolower((string) $validated['scope'])).' access '.($validated['suspended'] ? 'suspended' : 'restored').' (mail history preserved).',
                'data' => ['mailbox' => $this->serializeMailbox($updated)],
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'set_suspension', $mailbox->id, 'Unable to update mailbox suspension state right now.', 502);
        }
    }

    public function webmailSso(Request $request, StaffMailbox $mailbox): JsonResponse
    {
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

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => 'MAILBOX_ADMIN_SSO_OPENED',
            'old_values' => null,
            'new_values' => ['email_address' => $mailbox->email_address],
            'reason' => 'Admin opened Webmail SSO session',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return response()->json([
            'success' => true,
            'data' => ['url' => $res['url']],
        ]);
    }

    public function syncMailboxInbox(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        try {
            $res = $this->syncService->syncSharedMailbox($mailbox, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Synced {$res['fetched']} new message(s) into {$mailbox->email_address}.",
                'data' => $res,
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond($e, 'sync_mailbox_inbox', $mailbox->id, 'Unable to sync mailbox inbox right now.', 422);
        }
    }

    public function sendTestEmail(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $validated = $request->validate([
            'to' => ['required', 'email', 'max:190'],
            'subject' => ['nullable', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $toEmail = strtolower(trim($validated['to']));
        $subject = trim((string) ($validated['subject'] ?? '')) ?: "[PCP Mail Check] Test from {$mailbox->email_address}";
        $body = trim((string) ($validated['message'] ?? ''))
            ?: "Hello,\n\nThis is a live connectivity verification email dispatched from {$mailbox->email_address} via the PCP Domain Mail System.\nTime (IST): ".now('Asia/Kolkata')->format('d M Y, h:i A');

        $res = $this->syncService->sendOutbound(
            mailbox: $mailbox,
            to: [$toEmail],
            subject: $subject,
            bodyText: $body,
        );

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => $res['success'] ? 'MAILBOX_TEST_EMAIL_SENT' : 'MAILBOX_TEST_EMAIL_FAILED',
            'old_values' => null,
            'new_values' => [
                'from' => $mailbox->email_address,
                'to' => $toEmail,
                'provider' => $res['provider'],
            ],
            'reason' => 'Admin email delivery test',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return response()->json([
            'success' => $res['success'],
            'message' => $res['message'],
            'data' => [
                'provider' => $res['provider'],
                'message_id' => $res['message_id'],
            ],
        ], $res['success'] ? 200 : 502);
    }

    public function listMembers(StaffMailbox $mailbox): JsonResponse
    {
        $members = MailMailboxMember::query()
            ->where('mailbox_id', $mailbox->id)
            ->with('user:id,name,email,role,is_active')
            ->get()
            ->map(static fn (MailMailboxMember $m): array => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'user_name' => $m->user?->name,
                'user_email' => $m->user?->email,
                'user_role' => $m->user?->role?->value,
                'can_view' => (bool) $m->can_view,
                'can_reply' => (bool) $m->can_reply,
                'can_assign' => (bool) $m->can_assign,
                'can_manage' => (bool) $m->can_manage,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => ['members' => $members],
        ]);
    }

    public function syncMembers(Request $request, StaffMailbox $mailbox): JsonResponse
    {
        $validated = $request->validate([
            'members' => ['present', 'array', 'max:100'],
            'members.*.user_id' => ['required', 'integer', 'exists:users,id'],
            'members.*.can_view' => ['boolean'],
            'members.*.can_reply' => ['boolean'],
            'members.*.can_assign' => ['boolean'],
            'members.*.can_manage' => ['boolean'],
        ]);

        $actor = $request->user();

        DB::transaction(function () use ($mailbox, $validated, $actor): void {
            $keepIds = [];
            foreach ($validated['members'] as $entry) {
                $uid = (int) $entry['user_id'];
                $targetUser = User::query()->find($uid);
                if ($targetUser === null || $targetUser->role === UserRole::PLATFORM_OWNER) {
                    continue;
                }
                $keepIds[] = $uid;
                MailMailboxMember::query()->updateOrCreate(
                    ['mailbox_id' => $mailbox->id, 'user_id' => $uid],
                    [
                        'can_view' => (bool) ($entry['can_view'] ?? true),
                        'can_reply' => (bool) ($entry['can_reply'] ?? true),
                        'can_assign' => (bool) ($entry['can_assign'] ?? false),
                        'can_manage' => (bool) ($entry['can_manage'] ?? false),
                        'added_by_user_id' => $actor->id,
                    ],
                );
            }

            MailMailboxMember::query()
                ->where('mailbox_id', $mailbox->id)
                ->when($keepIds !== [], fn ($q) => $q->whereNotIn('user_id', $keepIds))
                ->delete();
        });

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => 'MAILBOX_MEMBERS_UPDATED',
            'old_values' => null,
            'new_values' => ['count' => count($validated['members'])],
            'reason' => 'Updated shared mailbox team permissions',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return $this->listMembers($mailbox);
    }

    public function listForwarders(Request $request): JsonResponse
    {
        $domain = trim((string) $request->query('domain', ''));
        $cleanDomain = ($domain !== '' && strtoupper($domain) !== 'ALL') ? strtolower($domain) : null;

        try {
            $forwarders = $this->provisioning->provider()->listForwarders($cleanDomain);

            return response()->json([
                'success' => true,
                'data' => ['forwarders' => $forwarders],
            ]);
        } catch (\Throwable $e) {
            return SafeMailErrorResponder::respond(
                $e,
                'list_forwarders',
                null,
                'Unable to load mail forwarders from provider right now.',
                422,
                ['forwarders' => []],
            );
        }
    }

    public function storeForwarder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'max:190'],
            'domain' => ['required', 'string', 'max:120', 'regex:/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/'],
            'forward_to' => ['required', 'email', 'max:190'],
        ]);

        $cleanDomain = strtolower(trim((string) $validated['domain']));
        $rawEmail = strtolower(trim((string) $validated['email']));
        if (str_contains($rawEmail, '@')) {
            $emailDomain = substr(strrchr($rawEmail, '@') ?: '', 1);
            if ($emailDomain !== $cleanDomain) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forwarder email domain must match the selected domain.',
                ], 422);
            }
        }
        $allowedDomains = array_map('strtolower', $this->provisioning->availableDomains());
        if ($allowedDomains !== [] && ! in_array($cleanDomain, $allowedDomains, true)) {
            return response()->json([
                'success' => false,
                'message' => "Domain {$cleanDomain} is not authorized for mail forwarders.",
            ], 422);
        }

        $res = $this->provisioning->provider()->addForwarder(
            $validated['email'],
            $cleanDomain,
            $validated['forward_to'],
        );

        if (! $res['success']) {
            return response()->json(['success' => false, 'message' => $res['message']], 422);
        }

        $fullEmail = str_contains($validated['email'], '@')
            ? strtolower(trim($validated['email']))
            : strtolower(trim($validated['email'])).'@'.strtolower(trim($validated['domain']));

        StaffMailbox::query()
            ->where('email_address', $fullEmail)
            ->update(['forward_to_email' => strtolower(trim($validated['forward_to']))]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => 0,
            'action' => 'MAILBOX_FORWARDER_ADDED',
            'old_values' => null,
            'new_values' => ['email' => $fullEmail, 'forward_to' => strtolower(trim($validated['forward_to']))],
            'reason' => 'Added domain email forwarder',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return response()->json(['success' => true, 'message' => $res['message']], 201);
    }

    public function removeForwarder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'forward_to' => ['required', 'email', 'max:190'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $forwardTo = strtolower(trim((string) $validated['forward_to']));
        $domain = substr(strrchr($email, '@') ?: '', 1);
        $allowedDomains = array_map('strtolower', $this->provisioning->availableDomains());
        if ($domain === '' || ($allowedDomains !== [] && ! in_array($domain, $allowedDomains, true))) {
            return response()->json([
                'success' => false,
                'message' => "Domain {$domain} is not authorized for mail forwarders.",
            ], 422);
        }

        $res = $this->provisioning->provider()->removeForwarder($email, $forwardTo);
        if (! $res['success']) {
            return response()->json(['success' => false, 'message' => $res['message']], 422);
        }

        StaffMailbox::query()
            ->where('email_address', $email)
            ->where('forward_to_email', $forwardTo)
            ->update(['forward_to_email' => null]);

        AuditTrail::query()->create([
            'actor_user_id' => $request->user()?->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => 0,
            'action' => 'MAILBOX_FORWARDER_REMOVED',
            'old_values' => null,
            'new_values' => ['email' => $email, 'forward_to' => $forwardTo],
            'reason' => "Removed domain email forwarder {$email} -> {$forwardTo}",
            'created_at' => now('Asia/Kolkata'),
        ]);

        return response()->json(['success' => true, 'message' => $res['message']]);
    }

    public function listTemplates(): JsonResponse
    {
        $templates = MailTemplate::query()
            ->with('mailbox:id,email_address,display_name')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(static fn (MailTemplate $t): array => [
                'id' => $t->id,
                'mailbox_id' => $t->mailbox_id,
                'mailbox_email' => $t->mailbox?->email_address,
                'name' => $t->name,
                'subject_prefix' => $t->subject_prefix,
                'body_text' => $t->body_text,
                'is_active' => (bool) $t->is_active,
                'created_at' => $t->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => ['templates' => $templates],
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mailbox_id' => ['nullable', 'integer', 'exists:staff_mailboxes,id'],
            'name' => ['required', 'string', 'max:120'],
            'subject_prefix' => ['nullable', 'string', 'max:180'],
            'body_text' => ['required', 'string', 'max:5000'],
        ]);

        $tpl = MailTemplate::query()->create([
            'mailbox_id' => $validated['mailbox_id'] ?? null,
            'name' => trim($validated['name']),
            'subject_prefix' => isset($validated['subject_prefix']) ? trim((string) $validated['subject_prefix']) : null,
            'body_text' => trim($validated['body_text']),
            'is_active' => true,
            'created_by_user_id' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Template saved.', 'data' => ['template' => $tpl]], 201);
    }

    public function updateTemplate(Request $request, MailTemplate $template): JsonResponse
    {
        $validated = $request->validate([
            'mailbox_id' => ['nullable', 'integer', 'exists:staff_mailboxes,id'],
            'name' => ['sometimes', 'string', 'max:120'],
            'subject_prefix' => ['nullable', 'string', 'max:180'],
            'body_text' => ['sometimes', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $template->fill($validated);
        $template->save();

        return response()->json(['success' => true, 'message' => 'Template updated.', 'data' => ['template' => $template]]);
    }

    public function logs(): JsonResponse
    {
        $syncLogs = MailSyncLog::query()
            ->with(['mailbox:id,email_address', 'triggeredBy:id,name'])
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(static fn (MailSyncLog $l): array => [
                'id' => $l->id,
                'mailbox_email' => $l->mailbox?->email_address,
                'action' => $l->action,
                'status' => $l->status,
                'items_processed' => $l->items_processed,
                'error_message' => $l->error_message !== null && $l->error_message !== ''
                    ? mb_substr(SafeMailErrorResponder::redact($l->error_message), 0, 240)
                    : null,
                'meta' => $l->meta_json,
                'actor_name' => $l->triggeredBy?->name ?? 'System Cron',
                'created_at' => $l->created_at?->toIso8601String(),
            ])
            ->values();

        $auditLogs = AuditTrail::query()
            ->with('actor:id,name')
            ->where('entity_type', 'STAFF_MAILBOX')
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(static fn (AuditTrail $a): array => [
                'id' => $a->id,
                'action' => $a->action,
                'entity_id' => $a->entity_id,
                'actor_name' => $a->actor?->name ?? 'System',
                'reason' => $a->reason,
                'old_values' => $a->old_values,
                'new_values' => $a->new_values,
                'created_at' => $a->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'sync_logs' => $syncLogs,
                'audit_logs' => $auditLogs,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMailbox(StaffMailbox $mb): array
    {
        return [
            'id' => $mb->id,
            'email_address' => $mb->email_address,
            'local_part' => $mb->local_part,
            'domain' => $mb->domain,
            'display_name' => $mb->display_name,
            'mailbox_type' => $mb->mailbox_type,
            'provider' => $mb->provider,
            'quota_mb' => $mb->quota_mb,
            'used_mb' => $mb->used_mb,
            'usage_pct' => $mb->usage_pct,
            'status' => $mb->status,
            'suspended_login' => (bool) $mb->suspended_login,
            'suspended_incoming' => (bool) $mb->suspended_incoming,
            'suspended_outgoing' => (bool) $mb->suspended_outgoing,
            'forward_to_email' => $mb->forward_to_email,
            'has_inapp_credentials' => $mb->hasInAppCredentials(),
            'imap_connected_at' => $mb->imap_connected_at?->toIso8601String(),
            'signature_text' => $mb->signature_text,
            'notes' => $mb->notes,
            'is_active' => (bool) $mb->is_active,
            'user_id' => $mb->user_id,
            'user_name' => $mb->user?->name,
            'user_email' => $mb->user?->email,
            'user_role' => $mb->user?->role?->value,
            'faculty_id' => $mb->faculty_id,
            'faculty_code' => $mb->faculty?->faculty_code,
            'faculty_name' => $mb->faculty?->name,
            'campus_id' => $mb->campus_id,
            'campus_code' => $mb->campus?->code,
            'campus_name' => $mb->campus?->name,
            'members_count' => (int) ($mb->members_count ?? 0),
            'open_threads_count' => (int) ($mb->open_threads_count ?? 0),
            'unread_threads_count' => (int) ($mb->unread_threads_count ?? 0),
            'last_synced_at' => $mb->last_synced_at?->toIso8601String(),
            'last_inbox_synced_at' => $mb->last_inbox_synced_at?->toIso8601String(),
            'last_sync_error' => $mb->last_sync_error,
            'created_at' => $mb->created_at?->toIso8601String(),
        ];
    }
}
