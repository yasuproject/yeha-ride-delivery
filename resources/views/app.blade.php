<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ config('app.name', 'Yeha Ride') }}</title>

    <!-- App Configuration (runtime, injected by Laravel) -->
    @php
        $apiBase = config('frontend.api_base_url', '/api/v1');
        $apiBaseUrl = \Illuminate\Support\Str::startsWith($apiBase, ['http://', 'https://'])
            ? $apiBase
            : url($apiBase);
    @endphp
    <script>
        window.config = {
            appName: @json(config('frontend.app_name', config('app.name', 'Yeha Ride'))),
            apiBaseUrl: @json(rtrim($apiBaseUrl, '/')),
            apiMode: @json(config('frontend.api_mode', 'laravel')),
            defaultLanguage: @json(config('frontend.default_language', 'en')),
            googleMapsApiKey: @json(config('frontend.google_maps_api_key', '')),
            googleMapsMapId: @json(config('frontend.google_maps_map_id', 'DEMO_MAP_ID')),
            ablyPublicKey: @json(config('frontend.ably_public_key', '')),
            locale: @json(app()->getLocale()),
        };
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="antialiased bg-neutral-50 dark:bg-neutral-950">
    <div id="app"></div>
</body>
</html>
