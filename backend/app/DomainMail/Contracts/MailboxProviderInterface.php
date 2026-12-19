<?php

declare(strict_types=1);

namespace App\DomainMail\Contracts;

interface MailboxProviderInterface
{
    public function providerName(): string;

    public function isAvailable(): bool;

    /**
     * @return list<string>
     */
    public function listMailDomains(): array;

    /**
     * @return list<array{
     *     email: string,
     *     user: string,
     *     domain: string,
     *     quota_mb: int,
     *     used_mb: float,
     *     usage_pct: float,
     *     used_bytes: int,
     *     quota_bytes: int,
     *     suspended_login: bool,
     *     suspended_incoming: bool,
     *     suspended_outgoing: bool,
     * }>
     */
    public function listMailboxesWithUsage(?string $domain = null): array;

    /**
     * @return array{success: bool, message: string, provider_account_id?: string|null}
     */
    public function createMailbox(string $localPart, string $domain, string $password, int $quotaMb): array;

    /**
     * @return array{success: bool, message: string}
     */
    public function resetPassword(string $localPart, string $domain, string $newPassword): array;

    /**
     * @return array{success: bool, message: string}
     */
    public function updateQuota(string $localPart, string $domain, int $quotaMb): array;

    /**
     * @return array{success: bool, message: string}
     */
    public function setSuspension(string $email, string $scope, bool $suspended): array;

    /**
     * @return list<array{email: string, domain: string, forward_to: string}>
     */
    public function listForwarders(?string $domain = null): array;

    /**
     * @return array{success: bool, message: string}
     */
    public function addForwarder(string $email, string $domain, string $forwardTo): array;

    /**
     * @return array{success: bool, message: string}
     */
    public function removeForwarder(string $email, string $forwardTo): array;

    /**
     * Generate a one-time authenticated webmail redirect URL (passwordless SSO when supported).
     *
     * @return array{success: bool, url: string|null, message: string}
     */
    public function createWebmailSessionUrl(string $email, string $domain, ?string $remoteIp = null): array;
}
