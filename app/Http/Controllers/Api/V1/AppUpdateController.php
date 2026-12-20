<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class AppUpdateController extends Controller
{
    public function show(): JsonResponse
    {
        $android = config('app_update.android', []);
        return response()->json([
            'data' => [
                'android' => [
                    'latest_version' => (string) ($android['latest_version'] ?? '1.0.0'),
                    'latest_build' => (int) ($android['latest_build'] ?? 1),
                    'min_supported_build' => (int) ($android['min_supported_build'] ?? 1),
                    'force' => (bool) ($android['force'] ?? false),
                    'title' => (string) ($android['title'] ?? 'Update available'),
                    'message' => (string) ($android['message'] ?? 'A new version is available.'),
                    'apk_url' => (string) ($android['apk_url'] ?? ''),
                ],
            ],
        ]);
    }
}
