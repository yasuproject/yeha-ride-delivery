<?php

return [
    // API key in the form keyName:keySecret. Keep server-side only.
    'key' => env('ABLY_KEY', ''),
    'environment' => env('ABLY_ENVIRONMENT', 'production'),
    'channel_prefix' => env('ABLY_CHANNEL_PREFIX', 'yeha'),
    'token_ttl_seconds' => (int) env('ABLY_TOKEN_TTL_SECONDS', 3600),
    'heartbeat_interval_seconds' => (int) env('ABLY_HEARTBEAT_INTERVAL_SECONDS', 30),
    'stale_timeout_seconds' => (int) env('ABLY_STALE_TIMEOUT_SECONDS', 180),
];
