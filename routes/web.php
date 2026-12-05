<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
    $appUrl = rtrim((string) config('app.url'), '/');

    // When the SPA and API share one origin, the web server serves the SPA at
    // "/", so Laravel normally never receives this request. Guard against a
    // redirect loop if it does (for example during a CLI/health check).
    if ($frontendUrl === '' || $frontendUrl === $appUrl) {
        return response()->json([
            'name' => config('app.name'),
            'status' => 'ok',
            'api' => config('app.api_url'),
        ]);
    }

    return redirect()->away($frontendUrl);
});
