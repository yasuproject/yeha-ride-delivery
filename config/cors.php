<?php

$allowedOrigins = env('CORS_ALLOWED_ORIGINS');

if (is_string($allowedOrigins) && trim($allowedOrigins) !== '') {
    $allowedOrigins = array_values(array_filter(array_map('trim', explode(',', $allowedOrigins))));
} else {
    $allowedOrigins = array_values(array_unique(array_filter([
        env('FRONTEND_URL'),
        env('APP_URL'),
    ])));
}

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | The SPA and API may be served from the same origin in production or from
    | different local ports during development. Origins come from .env so no
    | environment-specific URL is hard-coded in the source.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => (bool) env('CORS_SUPPORTS_CREDENTIALS', false),

];
