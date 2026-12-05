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

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => '/auth/github/callback',
    ],

    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect' => '/auth/discord/callback',
    ],

    // Visitor statistics, loaded in the browser only after the visitor consents to statistics.
    // The measurement ID is public. Set GOOGLE_ANALYTICS_ID empty to turn statistics off.
    'google_analytics' => [
        'id' => env('GOOGLE_ANALYTICS_ID', env('APP_ENV') === 'production' ? 'G-MYSC4GDY4Y' : null),
    ],

    // The same statistics on our own Umami server, loaded under the same consent. Both values are
    // public. Set UMAMI_WEBSITE_ID empty to turn it off.
    'umami' => [
        'script' => env('UMAMI_SCRIPT', 'https://insights.ksamods.gg/script.js'),
        'website_id' => env('UMAMI_WEBSITE_ID', env('APP_ENV') === 'production' ? '4b798eab-be73-4441-88c8-67e4ca1e66d7' : null),
    ],

];
