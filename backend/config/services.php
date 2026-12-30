<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        'api_url' => env('WHATSAPP_API_URL'),
        'token' => env('WHATSAPP_ACCESS_TOKEN'),
    ],

    'brevo' => [
        'api_key' => env('BREVO_API_KEY', env('BREVO_KEY')),
        'smtp_key' => env('BREVO_SMTP_KEY'),
        'sms_sender' => env('BREVO_SMS_SENDER', 'PrinceEdu'),
        'sender_email' => env('BREVO_SENDER_EMAIL', env('MAIL_FROM_ADDRESS', 'noreply@coachingsinsikar.com')),
        'sender_name' => env('BREVO_SENDER_NAME', env('MAIL_FROM_NAME', 'PCP Academic Ops')),
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'sender_id' => env('FIREBASE_SENDER_ID', '1049460003770'),
        'vapid_public_key' => env(
            'FIREBASE_VAPID_PUBLIC_KEY',
            'BIOYyGqXWdoidPPEydvXqye2nGmWPjdTycPouCut7PQPLqwD80jsJ9CQ7LMIJ-sa25IQWnSbmGgbqXzeutHETR0'
        ),
        'web_api_key' => env('FIREBASE_WEB_API_KEY'),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
        'storage_bucket' => env('FIREBASE_STORAGE_BUCKET'),
        'app_id' => env('FIREBASE_APP_ID'),
        'measurement_id' => env('FIREBASE_MEASUREMENT_ID'),
        'android_package_name' => env('FIREBASE_ANDROID_PACKAGE_NAME', 'scheduler.app'),
        'android_app_id' => env('FIREBASE_ANDROID_APP_ID', '1:1049460003770:android:0e9029b899d2ddc1c00383'),
        'ios_bundle_id' => env('FIREBASE_IOS_BUNDLE_ID', 'scheduler.app'),
        'ios_app_id' => env('FIREBASE_IOS_APP_ID', '1:1049460003770:ios:438ecb9817b521fbc00383'),
        'ios_api_key' => env('FIREBASE_IOS_API_KEY'),
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
        'app_check_site_key' => env('FIREBASE_APP_CHECK_SITE_KEY'),
        'app_check_provider' => env('FIREBASE_APP_CHECK_PROVIDER', 'recaptcha_v3'),
        'phone_lookup_global_hourly_limit' => max(1, (int) env('FIREBASE_PHONE_LOOKUP_GLOBAL_HOURLY_LIMIT', 60)),
        'phone_lookup_global_daily_limit' => max(1, (int) env('FIREBASE_PHONE_LOOKUP_GLOBAL_DAILY_LIMIT', 250)),
        'allowed_sms_prefixes' => array_values(array_filter(array_map(
            static fn (string $prefix): string => trim($prefix),
            explode(',', (string) env('FIREBASE_SMS_ALLOWED_PREFIXES', ''))
        ))),
    ],

    'web_push' => [
        'subject' => env('WEB_PUSH_VAPID_SUBJECT', 'mailto:noreply@coachingsinsikar.com'),
        'public_key' => env('WEB_PUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEB_PUSH_VAPID_PRIVATE_KEY'),
    ],

    'webauthn' => [
        'enabled' => filter_var(env('WEBAUTHN_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'rp_name' => env('WEBAUTHN_RP_NAME', 'PCP Academic Ops'),
        'rp_id' => trim((string) env('WEBAUTHN_RP_ID', '')),
        'frontend_url' => trim((string) env('FRONTEND_URL', '')),
        'allowed_origins' => array_values(array_filter(array_map(
            static fn (string $o): string => rtrim(trim($o), '/'),
            explode(',', (string) env('WEBAUTHN_ALLOWED_ORIGINS', ''))
        ))),
        'timeout_ms' => 60000,
        'challenge_ttl_seconds' => 300,
    ],

    'play_review' => [
        'phone' => trim((string) env('PLAY_REVIEW_DEMO_PHONE', '9000000099')),
        'password' => trim((string) env('PLAY_REVIEW_DEMO_PASSWORD', '')),
    ],

    'monitoring' => [
        'edit_lock_grace_minutes' => (int) env('FLOOR_EDIT_LOCK_GRACE_MINUTES', 10),
    ],

    'support_desk' => [
        'owner_name' => env('SUPPORT_OWNER_NAME', 'Technical Support'),
        'owner_phone' => env('SUPPORT_OWNER_PHONE', ''),
        'owner_email' => env('SUPPORT_OWNER_EMAIL', 'support@example.com'),
        'owner_password' => env('SUPPORT_OWNER_PASSWORD'),
        'captcha_provider' => strtolower(trim((string) env('SUPPORT_CAPTCHA_PROVIDER', ''))),
        'captcha_project_id' => trim((string) env('SUPPORT_CAPTCHA_PROJECT_ID', '')),
        'captcha_site_key' => trim((string) env('SUPPORT_CAPTCHA_SITE_KEY', '')),
        'captcha_secret_key' => trim((string) env('SUPPORT_CAPTCHA_SECRET_KEY', '')),
        'captcha_required' => filter_var(env('SUPPORT_CAPTCHA_REQUIRED', false), FILTER_VALIDATE_BOOLEAN),
        'captcha_auth_enabled' => filter_var(env('SUPPORT_CAPTCHA_AUTH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'captcha_expected_action' => trim((string) env('SUPPORT_CAPTCHA_EXPECTED_ACTION', 'support_ticket')),
        'captcha_allowed_hostnames' => array_values(array_filter(array_map(
            static fn (string $h): string => strtolower(trim($h)),
            explode(',', (string) env('SUPPORT_CAPTCHA_ALLOWED_HOSTNAMES', ''))
        ))),
        'captcha_min_score' => (float) env('SUPPORT_CAPTCHA_MIN_SCORE', 0.5),
    ],

    'mobile_app' => [
        'android_sha256_fingerprints' => array_values(array_filter(array_map(
            static fn (string $fp): string => strtoupper(trim($fp)),
            explode(',', (string) env('ANDROID_APP_SHA256_FINGERPRINTS', ''))
        ))),
        'apple_team_id' => trim((string) env('APPLE_TEAM_ID', '')),
        'support_email' => env('MOBILE_SUPPORT_EMAIL', env('MAIL_FROM_ADDRESS', 'admin@coachingsinsikar.com')),
    ],

    'importer' => [
        'default_password' => env('LEGACY_IMPORTER_DEFAULT_PASSWORD'),
    ],

    'exports' => [
        'max_csv_rows' => max(100, (int) env('REPORT_MAX_EXPORT_ROWS', 10000)),
    ],

    'malware_scan' => [
        'enabled' => filter_var(env('MAIL_AV_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'driver' => strtolower(trim((string) env('MAIL_AV_DRIVER', 'clamd'))),
        'clamd_host' => trim((string) env('MAIL_AV_CLAMD_HOST', '127.0.0.1')),
        'clamd_port' => max(1, (int) env('MAIL_AV_CLAMD_PORT', 3310)),
        'clamd_socket' => trim((string) env('MAIL_AV_CLAMD_SOCKET', '')),
        'clamd_timeout' => max(1, min(30, (int) env('MAIL_AV_TIMEOUT_SECONDS', 5))),
        'clamscan_binary' => trim((string) env('MAIL_AV_CLAMSCAN_BINARY', 'clamdscan')),
        'fail_closed' => filter_var(env('MAIL_AV_FAIL_CLOSED', true), FILTER_VALIDATE_BOOLEAN),
    ],

];
