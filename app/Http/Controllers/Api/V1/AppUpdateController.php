<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use Illuminate\Http\JsonResponse;

class AppUpdateController extends Controller
{
    public function show(): JsonResponse
    {
        $cfg = config('app_update.android', []);
        $stored = SystemSetting::getValue('app_update_android', []);
        if (!is_array($stored)) {
            $stored = [];
        }

        $latestVersion = trim((string) ($stored['latestVersion'] ?? $cfg['latest_version'] ?? '1.0.0'));
        $latestBuild = (int) ($stored['latestBuild'] ?? $cfg['latest_build'] ?? 1);
        $minSupportedBuild = (int) ($stored['minSupportedBuild'] ?? $cfg['min_supported_build'] ?? 1);
        $force = array_key_exists('force', $stored) ? (bool) $stored['force'] : (bool) ($cfg['force'] ?? false);
        $title = trim((string) ($stored['title'] ?? $cfg['title'] ?? 'Update available'));
        $message = trim((string) ($stored['message'] ?? $cfg['message'] ?? 'A new version is available.'));
        $apkUrl = trim((string) ($stored['apkUrl'] ?? $cfg['apk_url'] ?? ''));

        return response()->json([
            'data' => [
                'android' => [
                    'latest_version' => $latestVersion !== '' ? $latestVersion : '1.0.0',
                    'latest_build' => $latestBuild,
                    'min_supported_build' => $minSupportedBuild,
                    'force' => $force,
                    'title' => $title !== '' ? $title : 'Update available',
                    'message' => $message !== '' ? $message : 'A new version is available.',
                    'apk_url' => $apkUrl,
                ],
            ],
        ]);
    }
}
