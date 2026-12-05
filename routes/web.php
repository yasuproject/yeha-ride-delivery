<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
    $appUrl = rtrim((string) config('app.url'), '/');

    // When the SPA and API share one origin, the built Vue app lives in
    // public/index.html and is served here (or directly by the web server).
    if ($frontendUrl === '' || $frontendUrl === $appUrl) {
        $index = public_path('index.html');

        if (is_file($index)) {
            return response()->file($index);
        }

        return response()->json([
            'name' => config('app.name'),
            'status' => 'ok',
            'api' => config('app.api_url'),
        ]);
    }

    return redirect()->away($frontendUrl);
});

// SPA fallback for Vue Router history mode. The built app is copied into
// public/ by `npm run build`, so any non-API, non-file route returns the app
// shell instead of a 404. API and sanctum requests keep their JSON 404s.
Route::fallback(function (Request $request) {
    $path = ltrim($request->path(), '/');
    $isApi = $path === 'api' || str_starts_with($path, 'api/');
    $isSanctum = $path === 'sanctum' || str_starts_with($path, 'sanctum/');

    if ($isApi || $isSanctum || $request->expectsJson()) {
        abort(404);
    }

    $index = public_path('index.html');

    if (is_file($index)) {
        return response()->file($index);
    }

    abort(404);
});
