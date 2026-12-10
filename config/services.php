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

    'midtrans' => [
        // Eksplisit, tidak ditebak dari APP_ENV. Kosong = fail-closed.
        'environment' => env('MIDTRANS_ENVIRONMENT'),
        'legacy_is_production' => env('MIDTRANS_IS_PRODUCTION', null),
        'allow_production' => (bool) env('MIDTRANS_ALLOW_PRODUCTION', false),
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        // Sejak 28 Oct 2026 notifikasi ditandatangani dengan Signature Secret Key,
        // bukan lagi Server Key. Nilai lama bisa ditaruh di legacy untuk rotasi.
        'signature_secrets' => array_values(array_filter([
            env('MIDTRANS_SIGNATURE_SECRET_KEY'),
            env('MIDTRANS_LEGACY_SIGNATURE_SECRET_KEY'),
        ], static fn (mixed $value): bool => is_string($value) && trim($value) !== '')),
        // Hanya untuk dokumentasi/assertion; SDK Midtrans memilih endpoint
        // berdasarkan environment tervalidasi di MidtransEnvironment.
        'api_base_url' => match (strtolower(trim((string) env('MIDTRANS_ENVIRONMENT', '')))) {
            'sandbox' => 'https://api.sandbox.midtrans.com',
            'production' => 'https://api.midtrans.com',
            default => '',
        },
        // Halaman yang dibuka Midtrans setelah pembayaran selesai (arahkan ke FE).
        'finish_url' => env('MIDTRANS_FINISH_URL', 'http://localhost:5173/orders'),
    ],

];
