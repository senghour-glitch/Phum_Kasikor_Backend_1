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

    'mocean' => [
        'token' => env('MOCEAN_API_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'google_maps' => [
        'api_key' => env('GOOGLE_MAPS_SERVER_API_KEY'),
    ],

    'nominatim' => [
        'url' => env(
            'NOMINATIM_REVERSE_URL',
            'https://nominatim.openstreetmap.org/reverse',
        ),
        'ca_bundle' => env('NOMINATIM_CA_BUNDLE'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],

    'weather' => [
        'url' => env(
            'WEATHER_API_URL',
            'https://api.open-meteo.com/v1/forecast'
        ),
    ],

    'meteosource' => [
        'api_key' => env('METEOSOURCE_API_KEY'),
        'base_url' => env('METEOSOURCE_BASE_URL', 'https://www.meteosource.com'),
        'endpoint' => env('METEOSOURCE_ENDPOINT', '/api/v1/free/point'),
    ],

];
