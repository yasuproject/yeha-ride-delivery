<?php

return [
    'cache' => [
        'enabled' => env('YEHA_CACHE_ENABLED', true),
        'store' => env('YEHA_CACHE_STORE', env('CACHE_STORE', 'database')),
        'prefix' => env('YEHA_CACHE_PREFIX', 'yeha'),
        'driver_status_ttl' => (int) env('YEHA_DRIVER_STATUS_TTL_SECONDS', 300),
        'driver_location_ttl' => (int) env('YEHA_DRIVER_LOCATION_TTL_SECONDS', 120),
        'driver_profile_ttl' => (int) env('YEHA_DRIVER_PROFILE_TTL_SECONDS', 600),
        'dashboard_stats_ttl' => (int) env('YEHA_DASHBOARD_STATS_TTL_SECONDS', 30),
        'fare_settings_ttl' => (int) env('YEHA_FARE_SETTINGS_TTL_SECONDS', 1800),
        'online_drivers_ttl' => (int) env('YEHA_ONLINE_DRIVERS_TTL_SECONDS', 60),
        'stale_heartbeat_seconds' => (int) env('ABLY_STALE_TIMEOUT_SECONDS', 180),
    ],
];
