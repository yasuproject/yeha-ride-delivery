<?php

return [
    'android' => [
        'latest_version' => env('ANDROID_LATEST_VERSION', '1.0.0'),
        'latest_build' => (int) env('ANDROID_LATEST_BUILD', 1),
        'min_supported_build' => (int) env('ANDROID_MIN_SUPPORTED_BUILD', 1),
        'force' => filter_var(env('ANDROID_FORCE_UPDATE', false), FILTER_VALIDATE_BOOLEAN),
        'title' => env('ANDROID_UPDATE_TITLE', 'Update available'),
        'message' => env('ANDROID_UPDATE_MESSAGE', 'A new version of Yeha Ride is available. Please update for the best experience.'),
        'apk_url' => env('ANDROID_UPDATE_APK_URL', ''),
    ],
];
