<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Ride;
use App\Services\AblyService;
use App\Services\YehaCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DriverAvailabilityController extends Controller
{
    public function show(Request $request, AblyService $ably): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $driver = $this->freshen($driver->id, $ably);

        return response()->json(['data' => $this->payload($driver, $ably)]);
    }

    public function config(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver')->id, $ably);

        return response()->json([
            'data' => array_merge($ably->configForClient(), [
                'clientId' => 'driver:' . $driver->id,
                'driver' => $this->payload($driver, $ably),
            ]),
        ]);
    }

    public function token(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver')->id, $ably);

        if (! $ably->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Realtime is not configured.'], 503);
        }

        $clientId = 'driver:' . $driver->id;
        $capability = [
            $ably->prefix() . ':drivers' => ['subscribe', 'publish', 'presence'],
            $ably->prefix() . ':driver:' . $driver->id => ['subscribe', 'publish', 'presence'],
        ];

        return response()->json([
            'data' => [
                'tokenRequest' => $ably->tokenRequest($clientId, $capability),
                'clientId' => $clientId,
                'channel' => $ably->prefix() . ':driver:' . $driver->id,
                'channels' => [
                    'drivers' => $ably->prefix() . ':drivers',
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
            $ably->prefix() . ':dispatch' => ['subscribe', 'presence'],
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

        $result = DB::transaction(function () use ($driver, $data) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $requested = $data['availability'];

            if ($activeTrip) {
                if ($requested === 'offline') {
                    return ['error' => response()->json([
                        'ok' => false,
                        'code' => 'ACTIVE_TRIP',
                        'message' => 'You have an active trip. Complete or cancel the trip before going offline.',
                    ], 409), 'driver' => $driver];
                }
                // On-trip drivers stay on_trip in MySQL. Keep their online intent so
                // they can be restored after trip completion/reconnect if needed.
                $driver->online_intent = true;
                $driver->availability = 'busy';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = $activeTrip->id;
                $driver->offline_reason = null;
            } else {
                if ($requested === 'offline') {
                    // Only explicit driver action marks the driver offline.
                    $driver->online_intent = false;
                    $driver->availability = 'offline';
                    $driver->connection_status = 'disconnected';
                    $driver->active_trip_id = null;
                    $driver->offline_reason = 'manual';
                } else {
                    // online/busy requested while no active trip => online (available)
                    $driver->online_intent = true;
                    $driver->availability = 'online';
                    $driver->connection_status = 'connected';
                    $driver->active_trip_id = null;
                    $driver->offline_reason = null;
                }
            }

            // Do not expose live GPS to general availability/list channel while on trip.
            if (! $activeTrip) {
                $this->applyLocation($driver, $data);
            }
            $driver->last_heartbeat_at = now();
            $driver->last_seen_at = now();
            $driver->save();
            return ['driver' => $driver->fresh()];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        $payload = $this->payload($result['driver'], $ably);
        $this->publish($ably, $result['driver'], $payload, 'availability.changed');
        $presenceEvent = match ($result['driver']->availability) {
            'online' => 'driver.online',
            'busy' => 'driver.on_trip',
            default => 'driver.offline',
        };
        $this->publish($ably, $result['driver'], $payload, $presenceEvent);
        try { app(YehaCacheService::class)->cacheDriverState($result['driver']); app(YehaCacheService::class)->invalidateDashboardStats($result['driver']->company_id); } catch (\Throwable $e) {}

        return response()->json(['data' => $payload]);
    }

    public function heartbeat(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracyM' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'heading' => ['nullable', 'numeric', 'between:-360,360'],
            'speedKph' => ['nullable', 'numeric', 'min:0', 'max:400'],
            'availability' => ['nullable', 'in:online,offline,busy'],
            // connection status from client is informational only; server is authority.
            'connectionStatus' => ['nullable', 'string', 'max:30'],
        ]);

        $result = DB::transaction(function () use ($driver, $data, $ably) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $driver = $this->freshenLocked($driver, $activeTrip);

            $previousAvailability = $driver->availability;
            $previousConnection = $driver->connection_status;

            // Never store/publish live GPS to the general availability/driver-list
            // channel during an active trip. Active trip tracking uses the trip
            // tracking endpoint/service instead.
            if (! $activeTrip) {
                $this->applyLocation($driver, $data);
            }
            $driver->last_heartbeat_at = now();
            $driver->last_seen_at = now();

            if ($activeTrip) {
                // On-trip is authoritative: connection/app loss never ends the trip.
                $driver->online_intent = true;
                $driver->availability = 'busy';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = $activeTrip->id;
                $driver->offline_reason = null;
            } elseif (! $driver->online_intent || $driver->offline_reason === 'manual' || $driver->availability === 'offline') {
                // Explicit manual offline is sticky: only the driver can undo it.
                $driver->online_intent = false;
                $driver->availability = 'offline';
                $driver->connection_status = 'disconnected';
                $driver->active_trip_id = null;
                $driver->offline_reason = $driver->offline_reason ?: 'manual';
            } else {
                // Online intent persists across app kills/network loss. A heartbeat
                // proves the app is reachable again, so restore connected state.
                $driver->online_intent = true;
                $driver->availability = 'online';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = null;
                $driver->offline_reason = null;
            }

            $driver->save();
            $fresh = $driver->fresh();
            return [
                'payload' => $this->payload($fresh, $ably),
                'recovered' => $previousConnection !== 'connected' && $fresh->connection_status === 'connected',
                'changed' => $previousAvailability !== $fresh->availability || $previousConnection !== $fresh->connection_status,
            ];
        });

        $payload = $result['payload'];
        $fresh = Driver::find($driver->id);

        // Publish presence transitions immediately so the admin dashboard updates
        // without waiting for the next poll.
        try {
            if ($fresh) {
                if ($result['changed']) {
                    $this->publish($ably, $fresh, $payload, 'availability.changed');
                    $presenceEvent = $result['recovered']
                        ? 'driver.online'
                        : (($fresh?->availability === 'offline') ? 'driver.offline' : 'driver.on_trip');
                    $this->publish($ably, $fresh, $payload, $presenceEvent);
                }
                $cache = app(YehaCacheService::class);
                $hbKey = $cache->key('driver:'.$fresh->id.':hbpub');
                $last = $cache->get($hbKey);
                if (!$last) {
                    $this->publish($ably, $fresh, $payload, 'driver.heartbeat');
                    $cache->put($hbKey, 1, 10); // throttle heartbeat realtime publish
                }
            }
        } catch (\Throwable $e) { report($e); }

        try { if ($fresh) { app(YehaCacheService::class)->cacheDriverState($fresh); if ($result['changed']) app(YehaCacheService::class)->invalidateDashboardStats($fresh->company_id); } } catch (\Throwable $e) {}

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

    private function activeTrip(string $driverId): ?Ride
    {
        return Ride::where('driver_id', $driverId)
            ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
            ->orderByDesc('created_at')
            ->first();
    }

    private function staleAfterSeconds(): int
    {
        // Spec default 3 minutes; configurable.
        return max(60, (int) config('services.ably.stale_timeout_seconds', 180));
    }

    private function locationStaleAfterSeconds(): int
    {
        return max(30, (int) config('services.dispatch.location_stale_after_seconds', 120));
    }

    private function freshen(string $driverId, AblyService $ably): Driver
    {
        return DB::transaction(function () use ($driverId) {
            $driver = Driver::where('id', $driverId)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $driver = $this->freshenLocked($driver, $activeTrip);
            $driver->save();
            return $driver->fresh();
        });
    }

    private function freshenLocked(Driver $driver, ?Ride $activeTrip): Driver
    {
        $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
        $staleAfter = $this->staleAfterSeconds();
        $isStale = $lastSeen instanceof Carbon ? $lastSeen->lt(now()->subSeconds($staleAfter)) : true;
        $locationStaleAfter = $this->locationStaleAfterSeconds();
        $lastLocationAt = $driver->last_location_at;
        $locationIsStale = $lastLocationAt instanceof Carbon
            ? $lastLocationAt->lt(now()->subSeconds($locationStaleAfter))
            : true;

        if ($activeTrip) {
            $driver->online_intent = true;
            $driver->availability = 'busy';
            $driver->active_trip_id = $activeTrip->id;
            // Critical: active trip never becomes offline because of connectivity.
            $driver->connection_status = $isStale ? 'disconnected' : 'connected';
            $driver->offline_reason = null;
            return $driver;
        }

        // No active trip.
        $driver->active_trip_id = null;
        $legacyOnline = (! $driver->online_intent && $driver->availability === 'online' && $driver->offline_reason !== 'manual');
        if ($legacyOnline) {
            $driver->online_intent = true;
        }
        $manualOffline = (! $driver->online_intent && ! $legacyOnline)
            || $driver->offline_reason === 'manual'
            || ($driver->availability === 'offline' && $driver->offline_reason === 'manual');
        if ($manualOffline) {
            $driver->online_intent = false;
            $driver->availability = 'offline';
            $driver->connection_status = 'disconnected';
            $driver->offline_reason = $driver->offline_reason ?: 'manual';
            return $driver;
        }

        // Online intent persists in MySQL. App kill/network loss makes the driver
        // disconnected/unreachable, but NOT manually offline.
        $driver->online_intent = true;
        $driver->availability = 'online';
        $driver->connection_status = $isStale ? 'disconnected' : 'connected';
        $driver->offline_reason = $isStale ? 'connection_lost' : null;
        // Location freshness is tracked separately (see payload/dispatch eligibility).
        if ($locationIsStale) {
            // No state change here; dispatch/read models use location freshness.
        }

        return $driver;
    }

    private function applyLocation(Driver $driver, array $data): void
    {
        $location = is_array($driver->location) ? $driver->location : [];
        if (isset($data['lat'], $data['lng'])) {
            $newLat = (float) $data['lat'];
            $newLng = (float) $data['lng'];
            $oldLat = isset($location['lat']) ? (float) $location['lat'] : null;
            $oldLng = isset($location['lng']) ? (float) $location['lng'] : null;
            $movedMeters = ($oldLat !== null && $oldLng !== null)
                ? \App\Services\FareCalculator::straightLineKm(['lat'=>$oldLat,'lng'=>$oldLng], ['lat'=>$newLat,'lng'=>$newLng]) * 1000
                : 999999;
            $lastLocAt = $driver->last_location_at;
            $secondsSince = $lastLocAt ? now()->diffInSeconds($lastLocAt) : 999999;
            $shouldPersistLocation = $movedMeters >= 30 || $secondsSince >= 15 || $oldLat === null;

            $merged = array_merge($location, [
                'lat' => $newLat,
                'lng' => $newLng,
                'accuracyM' => $data['accuracyM'] ?? ($location['accuracyM'] ?? null),
                'heading' => $data['heading'] ?? ($location['heading'] ?? null),
                'speedKph' => $data['speedKph'] ?? ($location['speedKph'] ?? null),
                'capturedAt' => now()->toISOString(),
            ]);
            $driver->location = $merged;
            if ($shouldPersistLocation) {
                $driver->last_location_at = now();
            }
        }
    }

    private function payload(Driver $driver, AblyService $ably): array
    {
        $activeTrip = $this->activeTrip($driver->id);
        $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
        $staleAfter = $this->staleAfterSeconds();
        $isStale = $lastSeen instanceof Carbon ? $lastSeen->lt(now()->subSeconds($staleAfter)) : true;
        $lastLocationAt = $driver->last_location_at;
        $locationStale = $lastLocationAt instanceof Carbon
            ? $lastLocationAt->lt(now()->subSeconds($this->locationStaleAfterSeconds()))
            : true;
        $onTrip = $activeTrip !== null || ($driver->availability === 'busy' && !empty($driver->active_trip_id));
        $onlineIntent = (bool) ($driver->online_intent ?? ($driver->availability === 'online'));
        $isOnlineAvailable = (!$onTrip && $onlineIntent && ! $isStale && ! $locationStale);

        $availability = $onTrip ? 'on_trip' : (($onlineIntent && $driver->availability !== 'offline') ? 'online' : 'offline');
        $connectionStatus = $onTrip
            ? ($isStale ? 'disconnected' : 'connected')
            : (($onlineIntent && ! $isStale) ? 'connected' : 'disconnected');

        $location = $onTrip ? null : $driver->location;
        $lastLocationAtIso = $onTrip ? null : optional($driver->last_location_at)->toISOString();

        return [
            'driverId' => $driver->id,
            'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
            'phone' => $driver->phone,
            'availability' => $availability,
            'onlineIntent' => $onlineIntent,
            'connectionStatus' => $connectionStatus,
            'isOnline' => $isOnlineAvailable,
            'onTrip' => (bool) $onTrip,
            'activeTripId' => $activeTrip?->id ?? ($onTrip ? $driver->active_trip_id : null),
            'activeTripStatus' => $activeTrip?->status,
            'isStale' => $isStale,
            'locationStale' => $locationStale,
            'lastHeartbeatAt' => optional($driver->last_heartbeat_at)->toISOString(),
            'lastSeenAt' => $lastSeen?->toISOString(),
            'lastLocationAt' => $lastLocationAtIso,
            'location' => $location,
            'vehicleType' => $driver->vehicle_type,
            'serviceTypes' => $driver->service_types ?? [],
            'offlineReason' => $driver->offline_reason,
            'realtime' => [
                'enabled' => $ably->enabled(),
                'channel' => $ably->prefix() . ':driver:' . $driver->id,
                'driversChannel' => $ably->prefix() . ':drivers',
            ],
        ];
    }
}
