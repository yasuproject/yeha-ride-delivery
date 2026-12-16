<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceTokenController extends Controller
{
    public function storeDriverToken(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['nullable', 'string', 'max:30'],
            'locale' => ['nullable', 'string', 'max:10'],
        ]);
        $this->upsert('driver', (string) $driver->id, $data['token'], $data['platform'] ?? 'android', $data['locale'] ?? null);
        return response()->json(['ok' => true]);
    }

    public function storeAdminToken(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['nullable', 'string', 'max:30'],
        ]);
        $this->upsert('admin', (string) $user->id, $data['token'], $data['platform'] ?? 'web');
        return response()->json(['ok' => true]);
    }

    private function upsert(string $ownerType, string $ownerId, string $token, string $platform, ?string $locale = null): void
    {
        $attrs = ['platform' => $platform, 'last_seen_at' => now()];
        if (is_string($locale) && $locale !== '') {
            $attrs['locale'] = strtolower(substr($locale, 0, 10));
        }
        // The database has a global unique index on token. Upsert by token
        // first so a device changing driver accounts is reassigned cleanly
        // instead of causing a duplicate-key exception.
        DeviceToken::updateOrCreate(
            ['token' => $token],
            array_merge($attrs, [
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
            ])
        );
    }
}
