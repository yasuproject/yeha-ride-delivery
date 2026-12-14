<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Services\AblyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DriverAvailabilityController extends Controller
{
    public function show(Request $request, AblyService $ably): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $driver = $this->freshen($driver);

        return response()->json(['data' => $this->payload($driver, $ably)]);
    }

    public function config(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver'));

        return response()->json([
            'data' => array_merge($ably->configForClient(), [
                'clientId' => 'driver:' . $driver->id,
                'driver' => $this->payload($driver, $ably),
            ]),
        ]);
    }

    public function token(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver'));

        if (! $ably->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Realtime is not configured.'], 503);
        }

        $clientId = 'driver:' . $driver->id;
        $capability = [
            $ably->prefix() . ':drivers' => ['subscribe', 'publish', 'presence'],
            $ably->prefix() . ':dispatch' => ['subscribe'],
            $ably->prefix() . ':driver:' . $driver->id => ['subscribe', 'publish', 'presence'],
        ];

        return response()->json([
            'data' => [
                'tokenRequest' => $ably->tokenRequest($clientId, $capability),
                'clientId' => $clientId,
                'channel' => $ably->prefix() . ':driver:' . $driver->id,
                'channels' => [
                    'drivers' => $ably->prefix() . ':drivers',
                    'dispatch' => $ably->prefix() . ':dispatch',
                ],
            ],
        ]);
    }

    public function adminConfig(Request $request, AblyService $ably): JsonResponse
    {
        $user = $request->user();
        $clientId = 'admin:' . ($user?->id ?? 'dashboard');
        return response()->json([
            'data' => array_merge($ably->configForClient(), [
                'clientId' => $clientId,
            ]),
        ]);
    }

    public function adminToken(Request $request, AblyService $ably): JsonResponse
    {
        if (! $ably->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Realtime is not configured.'], 503);
        }
        $user = $request->user();
        $clientId = 'admin:' . ($user?->id ?? 'dashboard');
        $capability = [
            $ably->prefix() . ':drivers' => ['subscribe', 'presence'],
            $ably->prefix() . ':dispatch' => ['subscribe', 'publish'],
            $ably->prefix() . ':driver:*' => ['subscribe', 'presence'],
        ];
        return response()->json([
            'data' => [
                'tokenRequest' => $ably->tokenRequest($clientId, $capability),
                'clientId' => $clientId,
                'channels' => [
                    'drivers' => $ably->prefix() . ':drivers',
                    'dispatch' => $ably->prefix() . ':dispatch',
                ],
            ],
        ]);
    }

    public function update(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');

        $data = $request->validate([
            'availability' => ['required', 'in:online,offline,busy'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracyM' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'heading' => ['nullable', 'numeric', 'between:-360,360'],
            'speedKph' => ['nullable', 'numeric', 'min:0', 'max:400'],
        ]);

        $driver->availability = $data['availability'];
        $location = is_array($driver->location) ? $driver->location : [];
        if (isset($data['lat'], $data['lng'])) {
            $location = array_merge($location, [
                'lat' => (float) $data['lat'],
                'lng' => (float) $data['lng'],
                'accuracyM' => $data['accuracyM'] ?? ($location['accuracyM'] ?? null),
                'heading' => $data['heading'] ?? ($location['heading'] ?? null),
                'speedKph' => $data['speedKph'] ?? ($location['speedKph'] ?? null),
                'capturedAt' => now()->toISOString(),
            ]);
            $driver->location = $location;
            $driver->last_location_at = now();
        } elseif ($driver->availability === 'online' && $driver->last_location_at === null) {
            $driver->last_location_at = now();
        }

        $driver->save();
        $payload = $this->payload($driver->fresh(), $ably);
        $this->publish($ably, $driver, $payload, 'availability.changed');

        return response()->json(['data' => $payload]);
    }

    public function heartbeat(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver'));

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracyM' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'heading' => ['nullable', 'numeric', 'between:-360,360'],
            'speedKph' => ['nullable', 'numeric', 'min:0', 'max:400'],
            'availability' => ['nullable', 'in:online,offline,busy'],
        ]);

        $changed = false;
        $location = is_array($driver->location) ? $driver->location : [];
        if (isset($data['lat'], $data['lng'])) {
            $location = array_merge($location, [
                'lat' => (float) $data['lat'],
                'lng' => (float) $data['lng'],
                'accuracyM' => $data['accuracyM'] ?? ($location['accuracyM'] ?? null),
                'heading' => $data['heading'] ?? ($location['heading'] ?? null),
                'speedKph' => $data['speedKph'] ?? ($location['speedKph'] ?? null),
                'capturedAt' => now()->toISOString(),
            ]);
            $driver->location = $location;
            $driver->last_location_at = now();
            $changed = true;
        }

        if (isset($data['availability'])) {
            $driver->availability = $data['availability'];
            $changed = true;
        }

        if (! $changed) {
            $driver->forceFill(['updated_at' => now()])->save();
        } else {
            if ($driver->availability === 'online' && $driver->last_location_at === null) {
                $driver->last_location_at = now();
            }
            $driver->save();
        }

        $payload = $this->payload($driver->fresh(), $ably);
        $this->publish($ably, $driver, $payload, 'driver.heartbeat');

        return response()->json(['data' => $payload]);
    }

    private function publish(AblyService $ably, Driver $driver, array $payload, string $event): void
    {
        if (! $ably->enabled()) {
            return;
        }
        try {
            $ably->publish($ably->prefix() . ':drivers', $event, $payload);
            $ably->publish($ably->prefix() . ':driver:' . $driver->id, $event, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function freshen(Driver $driver): Driver
    {
        $driver->refresh();
        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $lastSeen = $driver->last_location_at ?: $driver->updated_at;
        if ($driver->availability === 'online' && $lastSeen instanceof Carbon && $lastSeen->lt(now()->subSeconds($staleAfter))) {
            $driver->availability = 'offline';
            $driver->save();
            $driver->refresh();
        }
        return $driver;
    }

    private function payload(Driver $driver, AblyService $ably): array
    {
        $lastSeen = $driver->last_location_at ?: $driver->updated_at;
        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $isStale = $lastSeen instanceof Carbon ? $lastSeen->lt(now()->subSeconds($staleAfter)) : true;
        $isOnline = ($driver->availability === 'online') && ! $isStale;

        $onTrip = \App\Models\Ride::where('driver_id', $driver->id)->whereIn('status', ['accepted','in_progress'])->exists();
        $availability = $onTrip ? 'on_trip' : ($isOnline ? 'online' : ($driver->availability ?: 'offline'));
        return [
            'driverId' => $driver->id,
            'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
            'phone' => $driver->phone,
            'availability' => $availability,
            'isOnline' => $isOnline,
            'onTrip' => $onTrip,
            'isStale' => $isStale,
            'lastSeenAt' => $lastSeen?->toISOString(),
            'location' => $driver->location,
            'vehicleType' => $driver->vehicle_type,
            'serviceTypes' => $driver->service_types ?? [],
            'realtime' => [
                'enabled' => $ably->enabled(),
                'channel' => $ably->prefix() . ':driver:' . $driver->id,
                'driversChannel' => $ably->prefix() . ':drivers',
            ],
        ];
    }
}