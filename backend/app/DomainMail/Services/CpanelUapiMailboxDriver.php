<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use App\DomainMail\Contracts\MailboxProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

final class CpanelUapiMailboxDriver implements MailboxProviderInterface
{
    public function providerName(): string
    {
        return 'CPANEL_UAPI';
    }

    public function isAvailable(): bool
    {
        if ($this->hasHttpToken()) {
            return true;
        }

        return $this->canUseLocalCli();
    }

    public function hasHttpToken(): bool
    {
        $user = trim((string) config('services.mail_ops.cpanel.username', ''));
        $token = trim((string) config('services.mail_ops.cpanel.api_token', ''));

        return $user !== '' && $token !== '';
    }

    public function canUseLocalCli(): bool
    {
        if (! filter_var(config('services.mail_ops.cpanel.use_cli_fallback', true), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return false;
        }

        return is_executable('/usr/bin/uapi') || is_executable('/usr/local/cpanel/bin/uapi');
    }

    public function listMailDomains(): array
    {
        $defaultDomain = strtolower(trim((string) config('services.mail_ops.default_domain', 'coachingsinsikar.com')));
        $allowed = array_values(array_filter((array) config('services.mail_ops.allowed_domains', [])));

        $response = $this->execute('Email', 'list_mail_domains');
        if (! $response['success']) {
            return $allowed !== [] ? $allowed : [$defaultDomain];
        }

        $domains = [];
        foreach ((array) ($response['data'] ?? []) as $row) {
            $domain = strtolower(trim((string) (is_array($row) ? ($row['domain'] ?? '') : $row)));
            if ($domain === '' || ! $this->isValidDomain($domain)) {
                continue;
            }
            // Skip technical cPanel addon-subdomain mirror entries like "pcpsikar.com.coachingsinsikar.com"
            if (
                $defaultDomain !== ''
                && $domain !== $defaultDomain
                && str_ends_with($domain, '.'.$defaultDomain)
                && preg_match('/\.[a-z]{2,}\.'.preg_quote($defaultDomain, '/').'$/i', $domain) === 1
            ) {
                continue;
            }
            if ($allowed !== [] && ! in_array($domain, $allowed, true)) {
                continue;
            }
            $domains[] = $domain;
        }

        $domains = array_values(array_unique($domains));
        if ($domains === [] && $defaultDomain !== '') {
            return [$defaultDomain];
        }

        usort($domains, static function (string $a, string $b) use ($defaultDomain): int {
            if ($a === $defaultDomain) {
                return -1;
            }
            if ($b === $defaultDomain) {
                return 1;
            }

            return strcmp($a, $b);
        });

        return $domains;
    }

    public function listMailboxesWithUsage(?string $domain = null): array
    {
        $params = ['get_restrictions' => '1'];
        if ($domain !== null && trim($domain) !== '') {
            $cleanDomain = strtolower(trim($domain));
            if ($this->isValidDomain($cleanDomain)) {
                $params['domain'] = $cleanDomain;
            }
        }

        $response = $this->execute('Email', 'list_pops_with_disk', $params);
        if (! $response['success']) {
            throw new \RuntimeException($response['message'] ?: 'Failed to fetch mailboxes from cPanel.');
        }

        $items = [];
        foreach ((array) ($response['data'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($email === '' || ! str_contains($email, '@')) {
                continue;
            }
            [$user, $rowDomain] = explode('@', $email, 2);
            if ($domain !== null && trim($domain) !== '' && strtolower(trim($domain)) !== $rowDomain) {
                continue;
            }

            $usedBytes = (int) ($row['_diskused'] ?? 0);
            $rawQuotaBytes = $row['_diskquota'] ?? 0;
            $quotaBytes = is_numeric($rawQuotaBytes) ? (int) $rawQuotaBytes : 0;
            $quotaMbRaw = $row['diskquota'] ?? 0;
            $quotaMb = (is_numeric($quotaMbRaw) && (float) $quotaMbRaw > 0)
                ? (int) round((float) $quotaMbRaw)
                : ($quotaBytes > 0 ? (int) round($quotaBytes / 1048576) : 0);

            $usedMb = $usedBytes > 0
                ? round($usedBytes / 1048576, 2)
                : (is_numeric($row['diskused'] ?? null) ? round((float) $row['diskused'], 2) : 0.0);

            $usagePct = $quotaBytes > 0
                ? min(100.0, round(($usedBytes / $quotaBytes) * 100, 2))
                : (is_numeric($row['diskusedpercent_float'] ?? null) ? round((float) $row['diskusedpercent_float'], 2) : 0.0);

            $items[] = [
                'email' => $email,
                'user' => $user,
                'domain' => $rowDomain,
                'quota_mb' => max(0, $quotaMb),
                'used_mb' => max(0.0, $usedMb),
                'usage_pct' => max(0.0, $usagePct),
                'used_bytes' => max(0, $usedBytes),
                'quota_bytes' => max(0, $quotaBytes),
                'suspended_login' => (int) ($row['suspended_login'] ?? 0) === 1,
                'suspended_incoming' => (int) ($row['suspended_incoming'] ?? 0) === 1,
                'suspended_outgoing' => (int) ($row['suspended_outgoing'] ?? 0) === 1 || (int) ($row['hold_outgoing'] ?? 0) === 1,
            ];
        }

        return $items;
    }

    public function createMailbox(string $localPart, string $domain, string $password, int $quotaMb): array
    {
        $cleanLocal = strtolower(trim($localPart));
        $cleanDomain = strtolower(trim($domain));

        if (! $this->isValidLocalPart($cleanLocal) || ! $this->isValidDomain($cleanDomain)) {
            return ['success' => false, 'message' => 'Invalid email username or domain format.'];
        }

        $res = $this->execute('Email', 'add_pop', [
            'email' => $cleanLocal,
            'domain' => $cleanDomain,
            'password' => $password,
            'quota' => (string) max(0, $quotaMb),
            'skip_update_db' => '0',
        ]);

        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: 'cPanel refused mailbox creation.'];
        }

        return [
            'success' => true,
            'message' => "Mailbox {$cleanLocal}@{$cleanDomain} created on cPanel.",
            'provider_account_id' => "{$cleanLocal}@{$cleanDomain}",
        ];
    }

    public function resetPassword(string $localPart, string $domain, string $newPassword): array
    {
        $cleanLocal = strtolower(trim($localPart));
        $cleanDomain = strtolower(trim($domain));

        if (! $this->isValidLocalPart($cleanLocal) || ! $this->isValidDomain($cleanDomain)) {
            return ['success' => false, 'message' => 'Invalid email username or domain format.'];
        }

        $res = $this->execute('Email', 'passwd_pop', [
            'email' => $cleanLocal,
            'domain' => $cleanDomain,
            'password' => $newPassword,
        ]);

        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: 'cPanel refused password reset.'];
        }

        return ['success' => true, 'message' => 'Mailbox password updated on cPanel.'];
    }

    public function updateQuota(string $localPart, string $domain, int $quotaMb): array
    {
        $cleanLocal = strtolower(trim($localPart));
        $cleanDomain = strtolower(trim($domain));

        if (! $this->isValidLocalPart($cleanLocal) || ! $this->isValidDomain($cleanDomain)) {
            return ['success' => false, 'message' => 'Invalid email username or domain format.'];
        }

        $res = $this->execute('Email', 'edit_pop_quota', [
            'email' => $cleanLocal,
            'domain' => $cleanDomain,
            'quota' => (string) max(0, $quotaMb),
        ]);

        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: 'cPanel refused quota update.'];
        }

        return ['success' => true, 'message' => 'Mailbox storage quota updated on cPanel.'];
    }

    public function setSuspension(string $email, string $scope, bool $suspended): array
    {
        $cleanEmail = strtolower(trim($email));
        if (! filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid email address.'];
        }

        $func = match (strtoupper(trim($scope))) {
            'LOGIN' => $suspended ? 'suspend_login' : 'unsuspend_login',
            'INCOMING' => $suspended ? 'suspend_incoming' : 'unsuspend_incoming',
            'OUTGOING' => $suspended ? 'suspend_outgoing' : 'unsuspend_outgoing',
            default => '',
        };

        if ($func === '') {
            return ['success' => false, 'message' => 'Unsupported suspension scope.'];
        }

        $res = $this->execute('Email', $func, ['email' => $cleanEmail]);
        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: "cPanel refused {$func}."];
        }

        $label = $suspended ? 'suspended' : 'restored';

        return ['success' => true, 'message' => ucfirst(strtolower($scope))." access {$label} for {$cleanEmail}."];
    }

    public function listForwarders(?string $domain = null): array
    {
        $params = [];
        if ($domain !== null && trim($domain) !== '' && $this->isValidDomain(strtolower(trim($domain)))) {
            $params['domain'] = strtolower(trim($domain));
        }

        $res = $this->execute('Email', 'list_forwarders', $params);
        if (! $res['success']) {
            throw new \RuntimeException($res['message'] ?: 'Failed to fetch forwarders from cPanel.');
        }

        $out = [];
        foreach ((array) ($res['data'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $dest = strtolower(trim((string) ($row['dest'] ?? $row['email'] ?? '')));
            $forward = strtolower(trim((string) ($row['forward'] ?? $row['html_forward'] ?? '')));
            $rowDomain = strtolower(trim((string) ($row['domain'] ?? (str_contains($dest, '@') ? explode('@', $dest, 2)[1] : ''))));
            if ($dest === '' || $forward === '') {
                continue;
            }
            $out[] = [
                'email' => $dest,
                'domain' => $rowDomain,
                'forward_to' => $forward,
            ];
        }

        return $out;
    }

    public function addForwarder(string $email, string $domain, string $forwardTo): array
    {
        $cleanEmail = strtolower(trim($email));
        $cleanDomain = strtolower(trim($domain));
        $cleanTarget = strtolower(trim($forwardTo));

        if (! $this->isValidDomain($cleanDomain) || ! filter_var($cleanTarget, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid forwarder domain or destination email.'];
        }

        $fullEmail = str_contains($cleanEmail, '@') ? $cleanEmail : "{$cleanEmail}@{$cleanDomain}";
        if (! filter_var($fullEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid source email address.'];
        }
        $sourceDomain = strtolower(substr($fullEmail, strrpos($fullEmail, '@') + 1));
        if ($sourceDomain !== $cleanDomain) {
            return ['success' => false, 'message' => 'Forwarder source email must belong to the specified domain.'];
        }

        $res = $this->execute('Email', 'add_forwarder', [
            'domain' => $cleanDomain,
            'email' => $fullEmail,
            'fwdopt' => 'fwd',
            'fwdemail' => $cleanTarget,
        ]);

        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: 'cPanel refused forwarder creation.'];
        }

        return ['success' => true, 'message' => "Forwarder {$fullEmail} -> {$cleanTarget} created."];
    }

    public function removeForwarder(string $email, string $forwardTo): array
    {
        $cleanEmail = strtolower(trim($email));
        $cleanTarget = strtolower(trim($forwardTo));

        if (! filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) || ! filter_var($cleanTarget, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid forwarder source or destination email.'];
        }

        $res = $this->execute('Email', 'delete_forwarder', [
            'address' => $cleanEmail,
            'forwarder' => $cleanTarget,
        ]);

        if (! $res['success']) {
            return ['success' => false, 'message' => $res['message'] ?: 'cPanel refused forwarder removal.'];
        }

        return ['success' => true, 'message' => "Forwarder {$cleanEmail} -> {$cleanTarget} removed."];
    }

    public function createWebmailSessionUrl(string $email, string $domain, ?string $remoteIp = null): array
    {
        $cleanEmail = strtolower(trim($email));
        $cleanDomain = strtolower(trim($domain));

        if (! $this->isValidDomain($cleanDomain)) {
            return ['success' => false, 'url' => null, 'message' => 'Invalid mailbox domain.'];
        }

        // cPanel UAPI expects local-part (before "@") in `login` when `domain` is supplied.
        if (str_contains($cleanEmail, '@')) {
            if (! filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'url' => null, 'message' => 'Invalid mailbox email address.'];
            }
            [$localPart] = explode('@', $cleanEmail, 2);
        } else {
            $localPart = $cleanEmail;
        }

        if (! $this->isValidLocalPart($localPart)) {
            return ['success' => false, 'url' => null, 'message' => 'Invalid mailbox username.'];
        }

        $params = [
            'login' => $localPart,
            'domain' => $cleanDomain,
        ];
        if ($remoteIp !== null && filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            $params['remote_address'] = $remoteIp;
        }

        $res = $this->execute('Session', 'create_webmail_session_for_mail_user', $params);
        if (! $res['success'] || ! is_array($res['data'] ?? null)) {
            return [
                'success' => false,
                'url' => null,
                'message' => $res['message'] ?: 'Unable to create Webmail SSO session.',
            ];
        }

        $token = trim((string) ($res['data']['token'] ?? ''));
        $session = trim((string) ($res['data']['session'] ?? ''));
        $hostname = trim((string) ($res['data']['hostname'] ?? ''));
        $baseUrl = rtrim((string) config('services.mail_ops.cpanel.webmail_url', 'https://mail.coachingsinsikar.com:2096'), '/');

        if ($hostname !== '' && preg_match('/^[a-z0-9.-]+$/i', $hostname) === 1) {
            $baseUrl = "https://{$hostname}:2096";
        }

        if ($token === '' || $session === '') {
            return [
                'success' => false,
                'url' => null,
                'message' => 'cPanel did not return a valid webmail session token.',
            ];
        }

        $url = "{$baseUrl}{$token}/login/?session=".rawurlencode($session);

        return [
            'success' => true,
            'url' => $url,
            'message' => 'Webmail SSO session created.',
        ];
    }

    /**
     * @param  array<string, string>  $params
     * @return array{success: bool, data: mixed, message: string}
     */
    private function execute(string $module, string $function, array $params = []): array
    {
        if (preg_match('/^[A-Za-z]+$/', $module) !== 1 || preg_match('/^[A-Za-z0-9_]+$/', $function) !== 1) {
            return ['success' => false, 'data' => null, 'message' => 'Invalid UAPI module or function name.'];
        }

        if ($this->hasHttpToken()) {
            $httpResult = $this->executeViaHttp($module, $function, $params);
            if ($httpResult['success'] || ! $this->canUseLocalCli()) {
                return $httpResult;
            }
            Log::warning("cPanel UAPI HTTP failed for {$module}::{$function}, attempting local CLI fallback: {$httpResult['message']}");
        }

        if ($this->canUseLocalCli()) {
            return $this->executeViaCli($module, $function, $params);
        }

        return [
            'success' => false,
            'data' => null,
            'message' => 'cPanel UAPI is not configured. Set CPANEL_USERNAME and CPANEL_API_TOKEN in backend/.env (or run on cPanel server with uapi CLI enabled).',
        ];
    }

    /**
     * @param  array<string, string>  $params
     * @return array{success: bool, data: mixed, message: string}
     */
    private function executeViaHttp(string $module, string $function, array $params): array
    {
        $scheme = strtolower(trim((string) config('services.mail_ops.cpanel.scheme', 'https'))) === 'http' ? 'http' : 'https';
        $host = trim((string) config('services.mail_ops.cpanel.host', '127.0.0.1'));
        $port = (int) config('services.mail_ops.cpanel.port', 2083);
        $user = trim((string) config('services.mail_ops.cpanel.username', ''));
        $token = trim((string) config('services.mail_ops.cpanel.api_token', ''));

        $isLocalHost = in_array(strtolower(trim($host, '[]')), ['127.0.0.1', 'localhost', '::1'], true);
        $verifySslCfg = config('services.mail_ops.cpanel.verify_ssl');
        $verifySsl = $verifySslCfg !== null
            ? filter_var($verifySslCfg, FILTER_VALIDATE_BOOL)
            : ! $isLocalHost;

        // Hard-enforce HTTPS and TLS verification for non-local cPanel hosts in production regardless of env overrides.
        if (app()->environment('production') && ! $isLocalHost) {
            if ($scheme !== 'https') {
                Log::warning('cpanel_https_forced_enabled', ['host' => $host]);
                $scheme = 'https';
            }
            if (! $verifySsl) {
                Log::warning('cpanel_ssl_verify_forced_enabled', ['host' => $host]);
                $verifySsl = true;
            }
        }

        $url = "{$scheme}://{$host}:{$port}/execute/{$module}/{$function}";

        try {
            $req = Http::withHeaders([
                'Authorization' => "cpanel {$user}:{$token}",
                'Accept' => 'application/json',
            ])->timeout(20);

            if (! $verifySsl) {
                $req = $req->withoutVerifying();
            }

            // Use POST form body so sensitive values (e.g. passwords) never sit in URL query strings or access logs.
            $response = $params === [] ? $req->get($url) : $req->asForm()->post($url, $params);
            if (! $response->successful()) {
                return [
                    'success' => false,
                    'data' => null,
                    'message' => "cPanel HTTP {$response->status()} returned for {$module}::{$function}.",
                ];
            }

            return $this->parseUapiJson($response->body(), "{$module}::{$function}");
        } catch (\Throwable $e) {
            Log::warning("cPanel HTTP request failed for {$module}::{$function}", [
                'exception' => $e::class,
                'detail' => $this->redactSecrets($e->getMessage()),
            ]);

            return [
                'success' => false,
                'data' => null,
                'message' => "cPanel HTTP request failed for {$module}::{$function}.",
            ];
        }
    }

    /**
     * @param  array<string, string>  $params
     * @return array{success: bool, data: mixed, message: string}
     */
    private function executeViaCli(string $module, string $function, array $params): array
    {
        $binary = is_executable('/usr/bin/uapi') ? '/usr/bin/uapi' : '/usr/local/cpanel/bin/uapi';
        $cmd = [$binary, '--output=json', $module, $function];

        foreach ($params as $k => $v) {
            if (preg_match('/^[a-z0-9_]+$/i', $k) !== 1) {
                return ['success' => false, 'data' => null, 'message' => "Invalid UAPI parameter key: {$k}"];
            }
            if (preg_match('/^(password|pass|api[_-]?token|token|secret|authorization)$/i', $k) === 1) {
                return [
                    'success' => false,
                    'data' => null,
                    'message' => 'Refusing to pass sensitive credentials via local CLI arguments. Configure CPANEL_USERNAME and CPANEL_API_TOKEN for HTTPS POST transport.',
                ];
            }
            $cmd[] = "{$k}={$v}";
        }

        try {
            $process = new Process($cmd);
            $process->setTimeout(25);
            $process->run();

            $stdout = trim($process->getOutput());
            if ($stdout === '') {
                $stderr = trim($process->getErrorOutput());
                Log::warning("cPanel CLI uapi returned empty stdout for {$module}::{$function}", [
                    'exit_code' => $process->getExitCode(),
                    'stderr' => $this->redactSecrets(mb_substr($stderr, 0, 500)),
                ]);

                return [
                    'success' => false,
                    'data' => null,
                    'message' => "cPanel CLI uapi exited with code {$process->getExitCode()} for {$module}::{$function}.",
                ];
            }

            // Strip any non-JSON warning lines emitted by cPanel Perl modules before the JSON payload
            $jsonStart = strpos($stdout, '{');
            if ($jsonStart !== false && $jsonStart > 0) {
                $stdout = substr($stdout, $jsonStart);
            }

            return $this->parseUapiJson($stdout, "{$module}::{$function}");
        } catch (\Throwable $e) {
            Log::warning("cPanel CLI uapi failed for {$module}::{$function}", [
                'exception' => $e::class,
                'detail' => $this->redactSecrets($e->getMessage()),
            ]);

            return [
                'success' => false,
                'data' => null,
                'message' => "cPanel CLI uapi failed for {$module}::{$function}.",
            ];
        }
    }

    private function redactSecrets(string $text): string
    {
        return (string) preg_replace('/(password|api[_-]?token|secret|authorization)=([^\s&]+)/i', '$1=[REDACTED]', $text);
    }

    /**
     * @return array{success: bool, data: mixed, message: string}
     */
    private function parseUapiJson(string $raw, string $opLabel): array
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return ['success' => false, 'data' => null, 'message' => "Invalid JSON received from cPanel for {$opLabel}."];
        }

        $result = $decoded['result'] ?? $decoded;
        $status = (int) ($result['status'] ?? 0);
        $errors = array_values(array_filter(array_map('strval', (array) ($result['errors'] ?? []))));

        if ($status !== 1) {
            return [
                'success' => false,
                'data' => $result['data'] ?? null,
                'message' => $errors !== [] ? implode(' ', $errors) : "cPanel {$opLabel} returned failure status.",
            ];
        }

        return [
            'success' => true,
            'data' => $result['data'] ?? null,
            'message' => 'OK',
        ];
    }

    private function isValidDomain(string $domain): bool
    {
        return strlen($domain) >= 4
            && strlen($domain) <= 120
            && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain) === 1;
    }

    private function isValidLocalPart(string $localPart): bool
    {
        return strlen($localPart) >= 1
            && strlen($localPart) <= 64
            && preg_match('/^[a-z0-9][a-z0-9._-]*[a-z0-9]?$/', $localPart) === 1
            && ! str_contains($localPart, '..');
    }
}
