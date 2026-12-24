<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use App\DomainMail\Contracts\MailboxProviderInterface;
use App\DomainMail\Models\MailSyncLog;
use App\DomainMail\Models\StaffMailbox;
use App\Models\AuditTrail;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\FcmNotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class MailboxProvisioningService
{
    public function __construct(
        private readonly MailboxProviderInterface $provider,
        private readonly FcmNotificationService $fcmService,
    ) {}

    public function provider(): MailboxProviderInterface
    {
        return $this->provider;
    }

    /**
     * @return list<string>
     */
    public function availableDomains(): array
    {
        return $this->provider->listMailDomains();
    }

    /**
     * Pull live mailboxes, disk quotas, and suspension flags from provider and reconcile `staff_mailboxes`.
     * Never deletes existing local records (preserves archival history).
     *
     * @return array{synced: int, created: int, updated: int, alerts_sent: int, warnings: list<string>}
     */
    public function syncFromProvider(?string $domain = null, ?User $actor = null): array
    {
        $created = 0;
        $updated = 0;
        $alertsSent = 0;
        $warnings = [];

        try {
            $remoteList = $this->provider->listMailboxesWithUsage($domain);
        } catch (\Throwable $e) {
            MailSyncLog::query()->create([
                'mailbox_id' => null,
                'action' => 'SYNC_QUOTAS',
                'status' => 'ERROR',
                'items_processed' => 0,
                'error_message' => mb_substr(SafeMailErrorResponder::redact($e->getMessage()), 0, 580),
                'meta_json' => ['domain' => $domain],
                'triggered_by_user_id' => $actor?->id,
            ]);

            throw $e;
        }

        $seenEmails = [];
        $warnPct = max(1, (int) config('services.mail_ops.alert_warn_pct', 80));
        $criticalPct = max($warnPct, (int) config('services.mail_ops.alert_critical_pct', 95));

        foreach ($remoteList as $row) {
            $email = strtolower(trim($row['email']));
            if ($email === '') {
                continue;
            }
            $seenEmails[] = $email;

            $existing = StaffMailbox::query()->where('email_address', $email)->first();
            $status = $this->deriveStatus(
                suspendedLogin: $row['suspended_login'],
                suspendedIncoming: $row['suspended_incoming'],
                currentStatus: $existing?->status,
            );

            $payload = [
                'domain' => $row['domain'],
                'local_part' => $row['user'],
                'provider' => $this->provider->providerName(),
                'provider_account_id' => $email,
                'quota_mb' => $row['quota_mb'],
                'used_mb' => $row['used_mb'],
                'usage_pct' => $row['usage_pct'],
                'used_bytes' => $row['used_bytes'],
                'quota_bytes' => $row['quota_bytes'],
                'suspended_login' => $row['suspended_login'],
                'suspended_incoming' => $row['suspended_incoming'],
                'suspended_outgoing' => $row['suspended_outgoing'],
                'status' => $status,
                'last_synced_at' => now('Asia/Kolkata'),
                'last_sync_error' => null,
            ];

            if ($existing === null) {
                $mb = StaffMailbox::query()->create(array_merge($payload, [
                    'email_address' => $email,
                    'display_name' => $this->defaultDisplayName($row['user']),
                    'mailbox_type' => $this->guessMailboxType($row['user']),
                    'is_active' => true,
                    'created_by_user_id' => $actor?->id,
                ]));
                $created++;
            } else {
                $existing->fill($payload);
                $existing->save();
                $mb = $existing;
                $updated++;
            }

            if ($mb->quota_mb > 0 && $mb->is_active) {
                $alertLevel = null;
                if ($mb->usage_pct >= $criticalPct) {
                    $alertLevel = 'CRITICAL';
                } elseif ($mb->usage_pct >= $warnPct) {
                    $alertLevel = 'WARN';
                }

                if (
                    $alertLevel !== null
                    && (
                        $mb->last_quota_alert_level !== $alertLevel
                        || $mb->last_quota_alert_at === null
                        || $mb->last_quota_alert_at->lt(now('Asia/Kolkata')->subHours(24))
                    )
                ) {
                    $this->dispatchQuotaAlert($mb, $alertLevel);
                    $mb->last_quota_alert_level = $alertLevel;
                    $mb->last_quota_alert_at = now('Asia/Kolkata');
                    $mb->save();
                    $alertsSent++;
                } elseif ($alertLevel === null && $mb->last_quota_alert_level !== null) {
                    $mb->last_quota_alert_level = null;
                    $mb->save();
                }
            }
        }

        // Flag local active mailboxes missing on provider without deleting them
        $missingQuery = StaffMailbox::query()->where('is_active', true)->where('status', '!=', 'ARCHIVED');
        if ($domain !== null && trim($domain) !== '') {
            $missingQuery->where('domain', strtolower(trim($domain)));
        }
        if ($seenEmails !== []) {
            $missingQuery->whereNotIn('email_address', $seenEmails);
        }
        $missing = $missingQuery->get(['id', 'email_address']);
        foreach ($missing as $m) {
            $warnings[] = "Mailbox {$m->email_address} exists in portal DB but was not returned by provider.";
        }

        $totalSynced = $created + $updated;
        MailSyncLog::query()->create([
            'mailbox_id' => null,
            'action' => 'SYNC_QUOTAS',
            'status' => $warnings !== [] ? 'WARN' : 'OK',
            'items_processed' => $totalSynced,
            'error_message' => $warnings !== [] ? mb_substr(implode(' | ', array_slice($warnings, 0, 3)), 0, 580) : null,
            'meta_json' => [
                'domain' => $domain,
                'created' => $created,
                'updated' => $updated,
                'alerts_sent' => $alertsSent,
            ],
            'triggered_by_user_id' => $actor?->id,
        ]);

        return [
            'synced' => $totalSynced,
            'created' => $created,
            'updated' => $updated,
            'alerts_sent' => $alertsSent,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{mailbox: StaffMailbox, generated_password: string|null, message: string}
     */
    public function createMailbox(array $data, User $actor): array
    {
        $localPart = strtolower(trim((string) $data['local_part']));
        $domain = strtolower(trim((string) $data['domain']));
        $allowedDomains = array_map('strtolower', $this->availableDomains());
        if ($allowedDomains !== [] && ! in_array($domain, $allowedDomains, true)) {
            throw new \InvalidArgumentException("Domain {$domain} is not authorized for mailbox provisioning.");
        }
        $email = "{$localPart}@{$domain}";

        if (StaffMailbox::query()->where('email_address', $email)->exists()) {
            throw new \InvalidArgumentException("Mailbox {$email} already exists in portal records.");
        }

        $rawPassword = trim((string) ($data['password'] ?? ''));
        $generated = null;
        if ($rawPassword === '') {
            $rawPassword = self::generateStrongPassword();
            $generated = $rawPassword;
        }

        $quotaMb = max(0, (int) ($data['quota_mb'] ?? config('services.mail_ops.default_quota_mb', 500)));
        $res = $this->provider->createMailbox($localPart, $domain, $rawPassword, $quotaMb);
        if (! $res['success']) {
            throw new \RuntimeException($res['message']);
        }

        $saveForInApp = (bool) ($data['enable_inapp_inbox'] ?? false);
        $mailboxType = strtoupper(trim((string) ($data['mailbox_type'] ?? 'PERSONAL')));
        if (! in_array($mailboxType, ['PERSONAL', 'SHARED'], true)) {
            $mailboxType = 'PERSONAL';
        }

        $mb = StaffMailbox::query()->create([
            'user_id' => ! empty($data['user_id']) ? (int) $data['user_id'] : null,
            'faculty_id' => ! empty($data['faculty_id']) ? (int) $data['faculty_id'] : null,
            'campus_id' => ! empty($data['campus_id']) ? (int) $data['campus_id'] : null,
            'domain' => $domain,
            'local_part' => $localPart,
            'email_address' => $email,
            'display_name' => trim((string) ($data['display_name'] ?? $this->defaultDisplayName($localPart))),
            'mailbox_type' => $mailboxType,
            'provider' => $this->provider->providerName(),
            'provider_account_id' => $res['provider_account_id'] ?? $email,
            'quota_mb' => $quotaMb,
            'used_mb' => 0,
            'usage_pct' => 0,
            'used_bytes' => 0,
            'quota_bytes' => $quotaMb * 1048576,
            'status' => 'ACTIVE',
            'suspended_login' => false,
            'suspended_incoming' => false,
            'suspended_outgoing' => false,
            'encrypted_imap_password' => $saveForInApp ? $rawPassword : null,
            'imap_connected_at' => $saveForInApp ? now('Asia/Kolkata') : null,
            'signature_text' => isset($data['signature_text']) ? trim((string) $data['signature_text']) : null,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            'is_active' => true,
            'last_synced_at' => now('Asia/Kolkata'),
            'created_by_user_id' => $actor->id,
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mb->id,
            'action' => 'MAILBOX_CREATED',
            'old_values' => null,
            'new_values' => [
                'email_address' => $mb->email_address,
                'mailbox_type' => $mb->mailbox_type,
                'quota_mb' => $mb->quota_mb,
                'user_id' => $mb->user_id,
                'inapp_enabled' => $saveForInApp,
            ],
            'reason' => 'Created domain mailbox from PCP Email Control Center',
            'created_at' => now('Asia/Kolkata'),
        ]);

        MailSyncLog::query()->create([
            'mailbox_id' => $mb->id,
            'action' => 'CREATE_MAILBOX',
            'status' => 'OK',
            'items_processed' => 1,
            'meta_json' => ['email' => $mb->email_address, 'quota_mb' => $mb->quota_mb],
            'triggered_by_user_id' => $actor->id,
        ]);

        return [
            'mailbox' => $mb,
            'generated_password' => $generated,
            'message' => $res['message'],
        ];
    }

    /**
     * @return array{mailbox: StaffMailbox, generated_password: string|null, message: string}
     */
    public function resetMailboxPassword(
        StaffMailbox $mailbox,
        ?string $newPassword,
        bool $saveForInApp,
        User $actor,
    ): array {
        $password = trim((string) ($newPassword ?? ''));
        $generated = null;
        if ($password === '') {
            $password = self::generateStrongPassword();
            $generated = $password;
        }

        $res = $this->provider->resetPassword($mailbox->local_part, $mailbox->domain, $password);
        if (! $res['success']) {
            throw new \RuntimeException($res['message']);
        }

        if ($saveForInApp) {
            $mailbox->encrypted_imap_password = $password;
            $mailbox->imap_connected_at = now('Asia/Kolkata');
        } else {
            // Clear stale credential so portal doesn't keep retrying an outdated password
            $mailbox->encrypted_imap_password = null;
            $mailbox->imap_connected_at = null;
        }
        $mailbox->last_sync_error = null;
        $mailbox->save();

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => 'MAILBOX_PASSWORD_RESET',
            'old_values' => null,
            'new_values' => [
                'email_address' => $mailbox->email_address,
                'inapp_credential_updated' => $saveForInApp,
            ],
            'reason' => 'Admin mailbox password reset',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return [
            'mailbox' => $mailbox,
            'generated_password' => $generated,
            'message' => $res['message'],
        ];
    }

    public function updateMailboxQuota(StaffMailbox $mailbox, int $quotaMb, User $actor): StaffMailbox
    {
        $cleanQuota = max(0, $quotaMb);
        $oldQuota = $mailbox->quota_mb;

        $res = $this->provider->updateQuota($mailbox->local_part, $mailbox->domain, $cleanQuota);
        if (! $res['success']) {
            throw new \RuntimeException($res['message']);
        }

        $mailbox->quota_mb = $cleanQuota;
        $mailbox->quota_bytes = $cleanQuota * 1048576;
        $mailbox->usage_pct = $cleanQuota > 0
            ? min(100.0, round(($mailbox->used_bytes / ($cleanQuota * 1048576)) * 100, 2))
            : 0.0;
        $mailbox->last_synced_at = now('Asia/Kolkata');
        $mailbox->save();

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => 'MAILBOX_QUOTA_UPDATED',
            'old_values' => ['quota_mb' => $oldQuota],
            'new_values' => ['quota_mb' => $cleanQuota],
            'reason' => 'Updated mailbox storage quota',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return $mailbox;
    }

    public function setSuspension(StaffMailbox $mailbox, string $scope, bool $suspended, User $actor, ?string $reason = null): StaffMailbox
    {
        $normScope = strtoupper(trim($scope));
        $res = $this->provider->setSuspension($mailbox->email_address, $normScope, $suspended);
        if (! $res['success']) {
            throw new \RuntimeException($res['message']);
        }

        $old = [
            'suspended_login' => $mailbox->suspended_login,
            'suspended_incoming' => $mailbox->suspended_incoming,
            'suspended_outgoing' => $mailbox->suspended_outgoing,
            'status' => $mailbox->status,
        ];

        if ($normScope === 'LOGIN') {
            $mailbox->suspended_login = $suspended;
        } elseif ($normScope === 'INCOMING') {
            $mailbox->suspended_incoming = $suspended;
        } elseif ($normScope === 'OUTGOING') {
            $mailbox->suspended_outgoing = $suspended;
        }

        $mailbox->status = $this->deriveStatus(
            suspendedLogin: (bool) $mailbox->suspended_login,
            suspendedIncoming: (bool) $mailbox->suspended_incoming,
            currentStatus: $mailbox->status,
        );
        $mailbox->last_synced_at = now('Asia/Kolkata');
        $mailbox->save();

        AuditTrail::query()->create([
            'actor_user_id' => $actor->id,
            'entity_type' => 'STAFF_MAILBOX',
            'entity_id' => $mailbox->id,
            'action' => $suspended ? "MAILBOX_{$normScope}_SUSPENDED" : "MAILBOX_{$normScope}_RESTORED",
            'old_values' => $old,
            'new_values' => [
                'suspended_login' => $mailbox->suspended_login,
                'suspended_incoming' => $mailbox->suspended_incoming,
                'suspended_outgoing' => $mailbox->suspended_outgoing,
                'status' => $mailbox->status,
            ],
            'reason' => $reason ?: 'Mailbox access toggled without deleting email history',
            'created_at' => now('Asia/Kolkata'),
        ]);

        return $mailbox;
    }

    /**
     * Check public DNS email deliverability health (MX, SPF, DKIM, DMARC) for a domain.
     *
     * @return array{domain: string, checks: list<array{key: string, label: string, status: string, value: string|null, hint: string}>}
     */
    public function checkDomainDnsHealth(string $domain): array
    {
        $clean = strtolower(trim($domain));
        $checks = [];

        if (app()->environment('testing')) {
            return [
                'domain' => $clean,
                'checks' => [
                    ['key' => 'MX', 'label' => 'MX Record', 'status' => 'OK', 'value' => "mail.{$clean}", 'hint' => 'Inbound mail routing active.'],
                    ['key' => 'SPF', 'label' => 'SPF Record', 'status' => 'OK', 'value' => 'v=spf1 a mx ~all', 'hint' => 'Sender policy record present.'],
                    ['key' => 'DKIM', 'label' => 'DKIM Key', 'status' => 'OK', 'value' => 'default._domainkey', 'hint' => 'DKIM signing key active.'],
                    ['key' => 'DMARC', 'label' => 'DMARC Policy', 'status' => 'WARN', 'value' => null, 'hint' => 'Add _dmarc TXT record to protect inbox placement.'],
                ],
            ];
        }

        // MX
        $mx = @dns_get_record($clean, DNS_MX) ?: [];
        $mxHosts = array_values(array_filter(array_map(static fn (array $r): string => (string) ($r['target'] ?? ''), $mx)));
        $checks[] = [
            'key' => 'MX',
            'label' => 'MX Record (Incoming)',
            'status' => $mxHosts !== [] ? 'OK' : 'ERROR',
            'value' => $mxHosts !== [] ? implode(', ', array_slice($mxHosts, 0, 2)) : null,
            'hint' => $mxHosts !== [] ? 'Incoming mail routing configured.' : 'Missing MX record — domain cannot receive emails.',
        ];

        // SPF
        $txt = @dns_get_record($clean, DNS_TXT) ?: [];
        $spf = null;
        foreach ($txt as $r) {
            $val = (string) ($r['txt'] ?? '');
            if (stripos($val, 'v=spf1') !== false) {
                $spf = $val;
                break;
            }
        }
        $checks[] = [
            'key' => 'SPF',
            'label' => 'SPF Record (Sender Auth)',
            'status' => $spf !== null ? 'OK' : 'ERROR',
            'value' => $spf,
            'hint' => $spf !== null
                ? 'Sender policy record active.'
                : 'Add TXT v=spf1 a mx ~all (with your hosting mail server IPs).',
        ];

        // DKIM
        $dkim = @dns_get_record("default._domainkey.{$clean}", DNS_TXT) ?: [];
        $hasDkim = false;
        foreach ($dkim as $r) {
            if (stripos((string) ($r['txt'] ?? ''), 'v=DKIM1') !== false) {
                $hasDkim = true;
                break;
            }
        }
        $checks[] = [
            'key' => 'DKIM',
            'label' => 'DKIM Record (default)',
            'status' => $hasDkim ? 'OK' : 'WARN',
            'value' => $hasDkim ? "default._domainkey.{$clean}" : null,
            'hint' => $hasDkim ? 'DKIM signature key published.' : 'Enable DKIM in cPanel Email Deliverability.',
        ];

        // DMARC
        $dmarcRecords = @dns_get_record("_dmarc.{$clean}", DNS_TXT) ?: [];
        $dmarc = null;
        foreach ($dmarcRecords as $r) {
            $val = (string) ($r['txt'] ?? '');
            if (stripos($val, 'v=DMARC1') !== false) {
                $dmarc = $val;
                break;
            }
        }
        $checks[] = [
            'key' => 'DMARC',
            'label' => 'DMARC Policy',
            'status' => $dmarc !== null ? 'OK' : 'WARN',
            'value' => $dmarc,
            'hint' => $dmarc !== null
                ? 'DMARC policy active.'
                : "Add TXT _dmarc.{$clean} => v=DMARC1; p=none; rua=mailto:admin@{$clean}",
        ];

        return [
            'domain' => $clean,
            'checks' => $checks,
        ];
    }

    public static function generateStrongPassword(int $length = 14): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '@#$%&*!';
        $all = $upper.$lower.$digits.$symbols;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
        ];

        while (count($chars) < max(12, $length)) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Fisher-Yates shuffle with CSPRNG
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function deriveStatus(bool $suspendedLogin, bool $suspendedIncoming, ?string $currentStatus): string
    {
        if ($currentStatus === 'ARCHIVED') {
            return 'ARCHIVED';
        }
        if ($suspendedLogin) {
            return 'LOGIN_SUSPENDED';
        }
        if ($suspendedIncoming) {
            return 'INCOMING_SUSPENDED';
        }

        return 'ACTIVE';
    }

    private function defaultDisplayName(string $localPart): string
    {
        $clean = str_replace(['.', '_', '-'], ' ', $localPart);

        return Str::title(trim($clean)) ?: $localPart;
    }

    private function guessMailboxType(string $localPart): string
    {
        $sharedHandles = ['admin', 'info', 'support', 'admissions', 'admission', 'accounts', 'account', 'hr', 'office', 'contact', 'help', 'enquiry', 'inquiry', 'principal', 'director', 'billing', 'ca', 'finance', 'noreply', 'no-reply'];

        return in_array(strtolower($localPart), $sharedHandles, true) ? 'SHARED' : 'PERSONAL';
    }

    private function dispatchQuotaAlert(StaffMailbox $mailbox, string $level): void
    {
        $title = $level === 'CRITICAL'
            ? "Mailbox almost full ({$mailbox->usage_pct}%)"
            : "Mailbox storage warning ({$mailbox->usage_pct}%)";
        $body = "{$mailbox->email_address} is using {$mailbox->used_mb} MB of {$mailbox->quota_mb} MB. Please archive old emails or request quota upgrade.";

        try {
            $recipientIds = [];
            if ($mailbox->user_id !== null) {
                $recipientIds[] = (int) $mailbox->user_id;
            }
            $superAdmins = User::query()->where('is_active', true)->where('is_super_admin', true)->pluck('id')->all();
            foreach ($superAdmins as $adminId) {
                $recipientIds[] = (int) $adminId;
            }
            $recipientIds = array_values(array_unique($recipientIds));

            foreach ($recipientIds as $uid) {
                NotificationLog::query()->create([
                    'user_id' => $uid,
                    'channel' => 'WEB_PUSH',
                    'event_type' => 'MAILBOX_QUOTA_'.$level,
                    'schedule_date' => now('Asia/Kolkata')->toDateString(),
                    'recipient' => $mailbox->email_address,
                    'title' => $title,
                    'body' => $body,
                    'payload' => [
                        'mailbox_id' => $mailbox->id,
                        'email_address' => $mailbox->email_address,
                        'usage_pct' => $mailbox->usage_pct,
                        'url' => '/mail',
                    ],
                    'status' => 'LOGGED',
                    'sent_at' => now('Asia/Kolkata'),
                ]);
            }

            if ($this->fcmService->isFcmConfigured() && $mailbox->user_id !== null) {
                $targetUser = User::query()->find($mailbox->user_id);
                if ($targetUser !== null) {
                    $this->fcmService->sendToUser(
                        $targetUser,
                        $title,
                        $body,
                        'MAILBOX_QUOTA_'.$level,
                        ['url' => '/mail', 'mailbox_id' => (string) $mailbox->id],
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Mailbox quota alert failed for {$mailbox->email_address}: {$e->getMessage()}");
        }
    }
}
