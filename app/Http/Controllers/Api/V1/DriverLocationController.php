<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Services\AblyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DriverLocationController extends Controller
{
    public function update(Request $request, AblyService $ably): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'recorded_at' => ['nullable', 'date'],
        ]);

        $status = strtolower((string) $driver->availability);
        $onTrip = \App\Models\Ride::query()
            ->where('driver_id', $driver->id)
            ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
            ->exists();
        if ($onTrip || $status === 'busy' || $driver->active_trip_id) {
            return response()->json([
                'ok' => false,
                'code' => 'ON_TRIP',
                'message' => 'Location sharing is paused while a trip is active.',
            ], 422);
        }
        if ($status === 'offline') {
            return response()->json([
                'ok' => false,
                'code' => 'OFFLINE',
                'message' => 'Driver is offline. Enable online status to report location.',
            ], 422);
        }

        $lat = (float) $data['latitude'];
        $lng = (float) $data['longitude'];
        $acc = isset($data['accuracy']) ? (float) $data['accuracy'] : null;
        $recordedAt = isset($data['recorded_at']) ? Carbon::parse($data['recorded_at']) : now();

        $loc = DB::transaction(function () use ($driver, $lat, $lng, $acc, $recordedAt) {
            $loc = DriverLocation::query()->lockForUpdate()->firstOrNew(['driver_id' => $driver->id]);
            $loc->latitude = $lat;
            $loc->longitude = $lng;
            $loc->accuracy = $acc;
            $loc->recorded_at = $recordedAt;
            $loc->last_seen_at = now();
            $loc->save();

            // Keep legacy columns in sync for older clients/UI
            $driver->location = [
                'lat' => $lat,
                'lng' => $lng,
                'accuracyM' => $acc,
                'capturedAt' => now()->toISOString(),
            ];
            $driver->last_location_at = now();
            $driver->save();

            return $loc->fresh();
        });

        $payload = [
            'driverId' => $driver->id,
            'id' => $driver->id,
            'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
            'phone' => $driver->phone,
            'availability' => $driver->active_trip_id ? 'on_trip' : (strtolower((string) $driver->availability) === 'busy' ? 'on_trip' : 'online'),
            'status' => $driver->active_trip_id ? 'on_trip' : (strtolower((string) $driver->availability) === 'busy' ? 'on_trip' : 'online'),
            'onTrip' => (bool) $driver->active_trip_id || strtolower((string) $driver->availability) === 'busy',
            'latitude' => (float) $loc->latitude,
            'longitude' => (float) $loc->longitude,
            'accuracy' => $loc->accuracy !== null ? (float) $loc->accuracy : null,
            'recorded_at' => optional($loc->recorded_at)->toISOString(),
            'last_seen_at' => optional($loc->last_seen_at)->toISOString(),
            'lastSeenAt' => optional($loc->last_seen_at)->toISOString(),
            'lastLocationAt' => optional($loc->last_seen_at)->toISOString(),
            'location' => [
                'lat' => (float) $loc->latitude,
                'lng' => (float) $loc->longitude,
                'accuracyM' => $loc->accuracy !== null ? (float) $loc->accuracy : null,
                'capturedAt' => optional($loc->recorded_at)->toISOString(),
            ],
            'locationRecord' => [
                'latitude' => (float) $loc->latitude,
                'longitude' => (float) $loc->longitude,
                'accuracy' => $loc->accuracy !== null ? (float) $loc->accuracy : null,
                'recordedAt' => optional($loc->recorded_at)->toISOString(),
                'lastSeenAt' => optional($loc->last_seen_at)->toISOString(),
            ],
        ];

        if ($ably->enabled()) {
            try {
                $ably->publish($ably->prefix() . ':drivers', 'driver.location.updated', $payload);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Driver location updated',
            'data' => [
                'latitude' => (float) $loc->latitude,
                'longitude' => (float) $loc->longitude,
                'accuracy' => $loc->accuracy !== null ? (float) $loc->accuracy : null,
                'last_seen_at' => optional($loc->last_seen_at)->toISOString(),
            ],
        ]);
    }
}
