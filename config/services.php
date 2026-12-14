<?php

declare(strict_types=1);

return [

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

    'lastfm' => [
        'key' => env('LASTFM_API_KEY'),
        'user' => env('LASTFM_USER', 'svigle'),
        'url' => env('LASTFM_API_URL', 'http://ws.audioscrobbler.com/2.0/'),
        'top_songs' => env('LASTFM_TOP_SONGS', 20),
        'top_songs_by_month' => env('LASTFM_TOP_SONGS_BY_MONTH', 50),
        'show_logs' => env('LASTFM_SHOW_LOGS', false),
    ],

    'deezer' => [
        'url' => env('DEEZER_API_URL', 'https://api.deezer.com'),
        'oauth_url' => env('DEEZER_OAUTH_URL', 'https://connect.deezer.com/oauth'),
        'app_id' => env('DEEZER_APP_ID'),
        'app_secret' => env('DEEZER_APP_SECRET'),
        'redirect_uri' => env('DEEZER_REDIRECT_URI'),
        'access_token' => env('DEEZER_ACCESS_TOKEN'),
        'user_id' => env('DEEZER_USER_ID', 'me'),
        'cache_ttl' => (int) env('DEEZER_CACHE_TTL', 86400),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'backup_api_keys' => array_values(array_filter(
            array_map(trim(...), explode(',', (string) env('GEMINI_BACKUP_API_KEYS', ''))),
            static fn (string $key): bool => $key !== '',
        )),
        'url' => env('GEMINI_API_URL', 'https://generativelanguage.googleapis.com/v1'),
        'model' => env('GEMINI_MODEL', 'gemini-4-hydrogen'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),
    ],

];
