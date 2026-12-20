<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SystemSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function roles(): JsonResponse
    {
        return response()->json([
            'data' => Role::query()->get()->map(fn (Role $role) => $role->toApiArray()),
        ]);
    }

    public function togglePermission(Request $request, string $roleKey): JsonResponse
    {
        $data = $request->validate([
            'module' => ['required', 'string'],
            'action' => ['required', 'string'],
        ]);

        $role = Role::findOrFail($roleKey);
        $permissions = $role->permissions ?? [];
        $current = $permissions[$data['module']] ?? [];

        if (in_array($data['action'], $current, true)) {
            $current = array_values(array_filter($current, fn ($a) => $a !== $data['action']));
        } else {
            $current[] = $data['action'];
        }

        $permissions[$data['module']] = $current;
        $role->permissions = $permissions;
        $role->save();

        return response()->json($role->fresh()->toApiArray());
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::query()->orderByDesc('created_at');

        if (! $this->isSuperAdmin($request)) {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where('company_id', $tenantId);
            }
        }

        return response()->json([
            'data' => $query->get()->map(fn (AuditLog $log) => $log->toApiArray()),
        ]);
    }

    public function getFcmSettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('fcm', []);
        if (!is_array($s)) $s = [];
        return response()->json([
            'enabled' => (bool) ($s['enabled'] ?? false),
            'projectId' => (string) ($s['projectId'] ?? env('FCM_PROJECT_ID', env('FIREBASE_PROJECT_ID', 'yeha-ride'))),
            'serverKey' => isset($s['serverKey']) && $s['serverKey'] !== '' ? '********' : '',
            'hasServerKey' => !empty($s['serverKey']) || !empty(env('FCM_SERVER_KEY')),
            'serviceAccountJson' => isset($s['serviceAccountJson']) && $s['serviceAccountJson'] !== '' ? '[saved]' : '',
            'hasServiceAccount' => !empty($s['serviceAccountJson']) || !empty(env('FIREBASE_CREDENTIALS')),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateFcmSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'projectId' => ['nullable', 'string', 'max:190'],
            'serverKey' => ['nullable', 'string', 'max:5000'],
            'serviceAccountJson' => ['nullable', 'string'],
        ]);
        $current = SystemSetting::getValue('fcm', []);
        if (!is_array($current)) $current = [];

        $next = $current;
        $next['enabled'] = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) ($current['enabled'] ?? false);
        if (array_key_exists('projectId', $data)) $next['projectId'] = trim((string) $data['projectId']);
        // Only overwrite secrets when a real value is provided (not masked placeholder).
        if (array_key_exists('serverKey', $data)) {
            $v = trim((string) $data['serverKey']);
            if ($v !== '' && $v !== '********') $next['serverKey'] = $v;
            if ($v === '') unset($next['serverKey']);
        }
        if (array_key_exists('serviceAccountJson', $data)) {
            $v = trim((string) $data['serviceAccountJson']);
            if ($v !== '' && $v !== '[saved]') {
                $json = json_decode($v, true);
                if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
                    return response()->json(['message' => 'Invalid service account JSON.'], 422);
                }
                $next['serviceAccountJson'] = $v;
                if (empty($next['projectId']) && !empty($json['project_id'])) $next['projectId'] = $json['project_id'];
            }
            if ($v === '') unset($next['serviceAccountJson']);
        }
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('fcm', $next);

        return $this->getFcmSettings($request);
    }

    public function getMapsSettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('maps', []);
        if (!is_array($s)) $s = [];
        return response()->json([
            'apiKey' => (string) ($s['apiKey'] ?? ''),
            'mapId' => (string) ($s['mapId'] ?? ''),
            'hasApiKey' => !empty($s['apiKey']),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateMapsSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apiKey' => ['nullable', 'string', 'max:500'],
            'mapId' => ['nullable', 'string', 'max:190'],
        ]);
        $current = SystemSetting::getValue('maps', []);
        if (!is_array($current)) $current = [];
        $next = $current;
        if (array_key_exists('apiKey', $data)) $next['apiKey'] = trim((string) $data['apiKey']);
        if (array_key_exists('mapId', $data)) $next['mapId'] = trim((string) $data['mapId']);
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('maps', $next);
        return $this->getMapsSettings($request);
    }

    public function getAblySettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('ably', []);
        if (!is_array($s)) $s = [];
        return response()->json([
            'publicKey' => (string) ($s['publicKey'] ?? ''),
            'serverKey' => !empty($s['serverKey']) ? '********' : '',
            'hasServerKey' => !empty($s['serverKey']),
            'channelPrefix' => (string) ($s['channelPrefix'] ?? 'yeha'),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateAblySettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'publicKey' => ['nullable', 'string', 'max:500'],
            'serverKey' => ['nullable', 'string', 'max:500'],
            'channelPrefix' => ['nullable', 'string', 'max:100'],
        ]);
        $current = SystemSetting::getValue('ably', []);
        if (!is_array($current)) $current = [];
        $next = $current;
        if (array_key_exists('publicKey', $data)) $next['publicKey'] = trim((string) $data['publicKey']);
        if (array_key_exists('channelPrefix', $data)) $next['channelPrefix'] = trim((string) $data['channelPrefix']) ?: 'yeha';
        if (array_key_exists('serverKey', $data)) {
            $v = trim((string) $data['serverKey']);
            if ($v !== '' && $v !== '********') $next['serverKey'] = $v;
            if ($v === '') unset($next['serverKey']);
        }
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('ably', $next);
        return $this->getAblySettings($request);
    }

    public function getAppUpdateSettings(Request $request): JsonResponse
    {
        $cfg = config('app_update.android', []);
        $s = SystemSetting::getValue('app_update_android', []);
        if (!is_array($s)) $s = [];

        return response()->json([
            'android' => [
                'latestVersion' => (string) ($s['latestVersion'] ?? $cfg['latest_version'] ?? '1.0.0'),
                'latestBuild' => (int) ($s['latestBuild'] ?? $cfg['latest_build'] ?? 1),
                'minSupportedBuild' => (int) ($s['minSupportedBuild'] ?? $cfg['min_supported_build'] ?? 1),
                'force' => array_key_exists('force', $s) ? (bool) $s['force'] : (bool) ($cfg['force'] ?? false),
                'title' => (string) ($s['title'] ?? $cfg['title'] ?? 'Update available'),
                'message' => (string) ($s['message'] ?? $cfg['message'] ?? 'A new version is available.'),
                'apkUrl' => (string) ($s['apkUrl'] ?? $cfg['apk_url'] ?? ''),
                'updatedAt' => $s['updatedAt'] ?? null,
            ],
        ]);
    }

    public function updateAppUpdateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latestVersion' => ['nullable', 'string', 'max:50'],
            'latestBuild' => ['nullable', 'integer', 'min:0'],
            'minSupportedBuild' => ['nullable', 'integer', 'min:0'],
            'force' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:1000'],
            'apkUrl' => ['nullable', 'string', 'max:2000'],
        ]);

        $current = SystemSetting::getValue('app_update_android', []);
        if (!is_array($current)) $current = [];
        $next = $current;

        if (array_key_exists('latestVersion', $data)) $next['latestVersion'] = trim((string) $data['latestVersion']);
        if (array_key_exists('latestBuild', $data)) $next['latestBuild'] = (int) $data['latestBuild'];
        if (array_key_exists('minSupportedBuild', $data)) $next['minSupportedBuild'] = (int) $data['minSupportedBuild'];
        if (array_key_exists('force', $data)) $next['force'] = (bool) $data['force'];
        if (array_key_exists('title', $data)) $next['title'] = trim((string) $data['title']);
        if (array_key_exists('message', $data)) $next['message'] = trim((string) $data['message']);
        if (array_key_exists('apkUrl', $data)) $next['apkUrl'] = trim((string) $data['apkUrl']);
        $next['updatedAt'] = now()->toISOString();

        SystemSetting::setValue('app_update_android', $next);
        return $this->getAppUpdateSettings($request);
    }

    public function getPublicSettings(): JsonResponse
    {
        $maps = SystemSetting::getValue('maps', []);
        $ably = SystemSetting::getValue('ably', []);
        $fcm = SystemSetting::getValue('fcm', []);
        return response()->json([
            'maps' => [
                'apiKey' => is_array($maps) ? (string) ($maps['apiKey'] ?? '') : '',
                'mapId' => is_array($maps) ? (string) ($maps['mapId'] ?? '') : '',
            ],
            'ably' => [
                'publicKey' => is_array($ably) ? (string) ($ably['publicKey'] ?? '') : '',
                'channelPrefix' => is_array($ably) ? (string) ($ably['channelPrefix'] ?? 'yeha') : 'yeha',
            ],
            'firebase' => [
                'projectId' => is_array($fcm) ? (string) ($fcm['projectId'] ?? '') : '',
            ],
        ]);
    }
}
