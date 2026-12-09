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
        'sender_id' => env('FIREBASE_SENDER_ID', '811192298061'),
        'vapid_public_key' => env(
            'FIREBASE_VAPID_PUBLIC_KEY',
            'BHtIyujiPnevX63uqPqDVxUWXH8dcmdXQ89itZVMgjegS4yMzb1bLQnWI7pcSWdYIU-Nkm735_wN2yRzNKA7cdU'
        ),
        'web_api_key' => env('FIREBASE_WEB_API_KEY'),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
        'app_id' => env('FIREBASE_APP_ID'),
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
    ],

    'monitoring' => [
        'edit_lock_grace_minutes' => (int) env('FLOOR_EDIT_LOCK_GRACE_MINUTES', 10),
    ],

    'support_desk' => [
        'owner_name' => env('SUPPORT_OWNER_NAME', 'Prasant Bagriya'),
        'owner_phone' => env('SUPPORT_OWNER_PHONE', '7877217768'),
        'owner_email' => env('SUPPORT_OWNER_EMAIL', 'prasant@support.pcp'),
        'owner_password' => env('SUPPORT_OWNER_PASSWORD'),
    ],

    'importer' => [
        'default_password' => env('LEGACY_IMPORTER_DEFAULT_PASSWORD'),
    ],

];
