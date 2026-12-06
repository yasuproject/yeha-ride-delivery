<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Frontend Runtime Configuration
    |--------------------------------------------------------------------------
    |
    | These values are injected into the SPA via resources/views/app.blade.php
    | as window.config. Keep only public/browser-safe values here.
    | NEVER expose secret keys (e.g. Ably secret, server-side API secrets).
    |
    */

    'app_name' => env('VITE_APP_NAME', env('APP_NAME', 'Yeha Ride')),

    // API
    'api_base_url' => env('VITE_API_BASE_URL', '/api/v1'),
    'api_mode' => env('VITE_API_MODE', 'laravel'), // laravel | mock
    'default_language' => env('VITE_DEFAULT_LANGUAGE', 'en'),

    // Google Maps (public browser key - restrict by HTTP referrer/domain)
    'google_maps_api_key' => env('VITE_GOOGLE_MAPS_API_KEY', ''),
    'google_maps_map_id' => env('VITE_GOOGLE_MAPS_MAP_ID', 'DEMO_MAP_ID'),

    // Ably Realtime (PUBLIC key only)
    'ably_public_key' => env('VITE_ABLY_PUBLIC_KEY', ''),

    // SMS Gateway (browser-safe status only; never expose API key)
    'sms_provider' => env('SMS_PROVIDER', 'sms_ethiopia'),
    'sms_base_url' => env('SMS_ETHIOPIA_BASE_URL', 'https://smsethiopia.com'),
    'sms_configured' => (bool) env('SMS_ETHIOPIA_API_KEY', ''),
];
