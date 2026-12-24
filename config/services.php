<?php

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

    'osrm' => [
        // Self-hosted or commercial OSRM instance. The public demo server is
        // fine for local development only; production must override this.
        'base_url' => env('OSRM_BASE_URL', 'https://router.project-osrm.org'),
        'timeout' => env('OSRM_TIMEOUT', 8),
        'cache_minutes' => (int) env('OSRM_CACHE_MINUTES', 10),
    ],

    // Fallback-only routing estimate (used when OSRM is unavailable). These
    // values are clearly labeled as estimates and never replace real GPS/OSRM.
    'routing' => [
        'road_factor' => (float) env('ROUTE_ROAD_FACTOR', 1.28),
        'average_speed_kmh' => (float) env('ROUTE_AVERAGE_SPEED_KMH', 24),
    ],

    'ably' => [
        'key' => env('ABLY_KEY', ''),
        'environment' => env('ABLY_ENVIRONMENT', 'production'),
        'channel_prefix' => env('ABLY_CHANNEL_PREFIX', 'yeha'),
        'token_ttl_seconds' => (int) env('ABLY_TOKEN_TTL_SECONDS', 3600),
        'heartbeat_interval_seconds' => (int) env('ABLY_HEARTBEAT_INTERVAL_SECONDS', 30),
        'stale_timeout_seconds' => (int) env('ABLY_STALE_TIMEOUT_SECONDS', 180),
    ],

    'dispatch' => [
        'offer_expiry_seconds' => (int) env('DISPATCH_OFFER_EXPIRY_SECONDS', 20),
        'default_max_drivers' => (int) env('DISPATCH_DEFAULT_MAX_DRIVERS', 3),
        'max_drivers' => (int) env('DISPATCH_MAX_DRIVERS', 10),
        'max_radius_km' => (float) env('DISPATCH_MAX_RADIUS_KM', 15.0),
        'max_attempts' => (int) env('DISPATCH_MAX_ATTEMPTS', 5),
        'location_stale_after_seconds' => (int) env('DISPATCH_LOCATION_STALE_AFTER_SECONDS', 120),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
