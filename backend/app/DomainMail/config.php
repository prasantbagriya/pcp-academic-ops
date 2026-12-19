<?php

declare(strict_types=1);

return [
    'driver' => env('MAIL_OPS_DRIVER', 'cpanel_uapi'),
    'default_domain' => env('MAIL_OPS_DEFAULT_DOMAIN', 'coachingsinsikar.com'),
    'allowed_domains' => array_values(array_filter(array_map(
        static fn (string $d): string => strtolower(trim($d)),
        explode(',', (string) env('MAIL_OPS_ALLOWED_DOMAINS', '')),
    ))),
    'default_quota_mb' => (int) env('MAIL_OPS_DEFAULT_QUOTA_MB', 500),
    'alert_warn_pct' => (int) env('MAIL_OPS_ALERT_WARN_PCT', 80),
    'alert_critical_pct' => (int) env('MAIL_OPS_ALERT_CRITICAL_PCT', 95),
    'max_attachment_mb' => (int) env('MAIL_OPS_MAX_ATTACHMENT_MB', 15),
    'sync_batch_limit' => (int) env('MAIL_OPS_SYNC_BATCH_LIMIT', 40),
    'cpanel' => [
        'scheme' => env('CPANEL_SCHEME', 'https'),
        'host' => env('CPANEL_HOST', '127.0.0.1'),
        'port' => (int) env('CPANEL_PORT', 2083),
        'username' => env('CPANEL_USERNAME', ''),
        'api_token' => env('CPANEL_API_TOKEN', ''),
        'verify_ssl' => env('CPANEL_VERIFY_SSL', null),
        'use_cli_fallback' => filter_var(env('CPANEL_USE_CLI_FALLBACK', true), FILTER_VALIDATE_BOOL),
        'webmail_url' => env('CPANEL_WEBMAIL_URL', 'https://mail.coachingsinsikar.com:2096'),
    ],
    'imap' => [
        'host' => env('MAIL_OPS_IMAP_HOST', 'mail.coachingsinsikar.com'),
        'port' => (int) env('MAIL_OPS_IMAP_PORT', 993),
        'encryption' => env('MAIL_OPS_IMAP_ENCRYPTION', 'ssl'),
        'verify_ssl' => filter_var(env('MAIL_OPS_IMAP_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
        'timeout' => (int) env('MAIL_OPS_IMAP_TIMEOUT', 15),
    ],
    'smtp' => [
        'host' => env('MAIL_OPS_SMTP_HOST', 'mail.coachingsinsikar.com'),
        'port' => (int) env('MAIL_OPS_SMTP_PORT', 465),
        'encryption' => env('MAIL_OPS_SMTP_ENCRYPTION', 'ssl'),
        'timeout' => (int) env('MAIL_OPS_SMTP_TIMEOUT', 15),
    ],
];
