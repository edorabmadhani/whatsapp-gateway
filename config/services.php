<?php

return [

    'mpwa' => [
        'base_url' => env('MPWA_BASE_URL', 'http://127.0.0.1:13715'),
        'api_key' => env('MPWA_API_KEY'),
        // 8 detik: cukup untuk gerbang normal (<1 detik) tapi tidak menyandera
        // request web kalau gerbangnya lambat.
        'timeout' => (int) env('MPWA_TIMEOUT', 8),
        // Rahasia untuk endpoint webhook. KOSONG = pintu tertutup, bukan terbuka.
        'webhook_secret' => env('MPWA_WEBHOOK_SECRET'),
        // Basis URL webhook yang dipakai gateway untuk memanggil panel.
        // Kosong = URL publik (url()). Lihat DeviceController::urlWebhook().
        'webhook_base_url' => env('WA_WEBHOOK_BASE_URL'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
