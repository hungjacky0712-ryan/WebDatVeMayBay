
<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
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

    // DUFFEL FLIGHT API
    'duffel' => [
        'token' => env('DUFFEL_ACCESS_TOKEN'),
        'base_url' => env('DUFFEL_API_URL', 'https://api.duffel.com'),
    ],

    // SePay QR + Webhook configuration.
    'sepay' => [
        'webhook_secret' => env('SEPAY_WEBHOOK_SECRET'),
        'bank_code' => env('SEPAY_BANK_CODE'),
        'account_number' => env('SEPAY_ACCOUNT_NUMBER'),
        'account_holder' => env('SEPAY_ACCOUNT_HOLDER'),
        'qr_base_url' => env('SEPAY_QR_BASE_URL', 'https://vietqr.app/img'),
        'payment_prefix' => env('SEPAY_PAYMENT_PREFIX', 'DVMB'),
        'payment_expire_minutes' => (int) env('SEPAY_PAYMENT_EXPIRE_MINUTES', 15),
        'timestamp_tolerance' => (int) env('SEPAY_WEBHOOK_TIMESTAMP_TOLERANCE', 300),
    ],
];
