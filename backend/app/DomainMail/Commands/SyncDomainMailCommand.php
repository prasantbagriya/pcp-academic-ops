<?php

declare(strict_types=1);

namespace App\DomainMail\Commands;

use App\DomainMail\Models\StaffMailbox;
use App\DomainMail\Services\MailboxProvisioningService;
use App\DomainMail\Services\MailSyncAndSendService;
use Illuminate\Console\Command;

final class SyncDomainMailCommand extends Command
{
    protected $signature = 'mail:sync {--mode=all : quotas|shared|all} {--domain= : Optional single domain for quota sync}';

    protected $description = 'Sync domain mailbox storage quotas from cPanel UAPI and/or pull new emails into shared team inboxes via IMAP.';

    public function handle(
        MailboxProvisioningService $provisioning,
        MailSyncAndSendService $syncService,
    ): int {
        $mode = strtolower(trim((string) $this->option('mode')));
        $domainOpt = trim((string) $this->option('domain'));
        $domain = $domainOpt !== '' ? strtolower($domainOpt) : null;
        $exitCode = self::SUCCESS;

        if ($mode === 'quotas' || $mode === 'all') {
            if (! $provisioning->provider()->isAvailable()) {
                $this->warn('Mailbox provider is not configured/available; skipping quota sync.');
            } else {
                try {
                    $res = $provisioning->syncFromProvider($domain);
                    $this->info("Quotas synced: {$res['synced']} mailbox(es) ({$res['created']} new, {$res['updated']} updated, {$res['alerts_sent']} alerts).");
                } catch (\Throwable $e) {
                    $this->error("Quota sync failed: {$e->getMessage()}");
                    $exitCode = self::FAILURE;
                }
            }
        }

        if ($mode === 'shared' || $mode === 'all') {
            $sharedMailboxes = StaffMailbox::query()
                ->where('is_active', true)
                ->where('mailbox_type', 'SHARED')
                ->where('status', '!=', 'ARCHIVED')
                ->whereNotNull('encrypted_imap_password')
                ->get();

            if ($sharedMailboxes->isEmpty()) {
                $this->line('No connected shared mailboxes pending IMAP sync.');
            }

            foreach ($sharedMailboxes as $mb) {
                try {
                    $res = $syncService->syncSharedMailbox($mb);
                    $this->info("Shared inbox {$mb->email_address}: {$res['fetched']} fetched, {$res['skipped']} skipped.");
                } catch (\Throwable $e) {
                    $this->error("Shared inbox {$mb->email_address} failed: {$e->getMessage()}");
                    $exitCode = self::FAILURE;
                }
            }
        }

        return $exitCode;
    }
}
