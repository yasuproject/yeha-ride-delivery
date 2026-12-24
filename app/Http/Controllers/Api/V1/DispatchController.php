<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\RideDispatchOffer;
use App\Services\AblyService;
use App\Services\FcmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchController extends Controller
{
    public function nearbyDrivers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
        ]);

        $pickupLat = (float) $data['pickup_lat'];
        $pickupLng = (float) $data['pickup_lng'];
        $radius = isset($data['radius_km']) ? (float) $data['radius_km'] : null;

        $drivers = $this->onlineAvailableDriversQuery($this->tenantId($request))
            ->get()
            ->map(function (Driver $driver) use ($pickupLat, $pickupLng) {
                $lat = (float) ($driver->lat ?? ($driver->location['lat'] ?? 0));
                $lng = (float) ($driver->lng ?? ($driver->location['lng'] ?? 0));
                if ($lat == 0.0 && $lng == 0.0) return null;
                $distanceKm = $this->haversineKm($pickupLat, $pickupLng, $lat, $lng);
                $etaMin = max(1, (int) ceil(($distanceKm / 22) * 60)); // simple city ETA estimate
                return [
                    'id' => $driver->id,
                    'driverId' => $driver->id,
                    'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
                    'phone' => $driver->phone,
                    'photo' => $driver->avatar_url ?? $driver->photo ?? null,
                    'avatarUrl' => $driver->avatar_url ?? $driver->photo ?? null,
                    'vehicle' => $driver->vehicle_model ?? $driver->vehicle_type ?? null,
                    'vehicleModel' => $driver->vehicle_model ?? null,
                    'vehicleType' => $driver->vehicle_type ?? null,
                    'plateNumber' => $driver->plate_number ?? null,
                    'rating' => (float) ($driver->rating ?? 0),
                    'distanceKm' => round($distanceKm, 2),
                    'etaMin' => $etaMin,
                    'availability' => 'online',
                    'status' => 'online',
                    'isOnline' => true,
                    'onTrip' => false,
                    'location' => ['lat' => $lat, 'lng' => $lng],
                ];
            })
            ->filter(function ($d) use ($radius) {
                if (!$d) return false;
                if (!isset($d['location']['lat'], $d['location']['lng'])) return false;
                if ($radius === null) return true;
                return $d['distanceKm'] <= $radius;
            })
            ->sortBy('distanceKm')
            ->values();

        $counts = [
            '500m' => $drivers->filter(fn ($d) => $d['distanceKm'] <= 0.5)->count(),
            '1km' => $drivers->filter(fn ($d) => $d['distanceKm'] <= 1)->count(),
            '3km' => $drivers->filter(fn ($d) => $d['distanceKm'] <= 3)->count(),
            '5km' => $drivers->filter(fn ($d) => $d['distanceKm'] <= 5)->count(),
            'all' => $drivers->count(),
        ];

        return response()->json([
            'data' => $drivers,
            'counts' => $counts,
            'radiusKm' => $radius,
        ]);
    }

    public function dispatch(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $data = $request->validate([
            'driver_ids' => ['nullable', 'array'],
            'driver_ids.*' => ['string'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
            'all_eligible' => ['nullable', 'boolean'],
        ]);

        $ride = Ride::findOrFail($rideId);
        if (in_array($ride->status, ['completed', 'cancelled'], true)) {
            return response()->json(['ok' => false, 'message' => 'Ride is not dispatchable.'], 422);
        }
        if (in_array($ride->status, ['accepted', 'driver_arriving', 'arrived', 'in_progress'], true) && $ride->driver_id) {
            return response()->json(['ok' => false, 'message' => 'Ride already accepted by a driver.'], 409);
        }

        $pickup = $ride->pickup ?? [];
        $pickupLat = (float) ($pickup['lat'] ?? 0);
        $pickupLng = (float) ($pickup['lng'] ?? 0);
        $radius = isset($data['radius_km']) ? (float) $data['radius_km'] : null;

        $driversQuery = $this->onlineAvailableDriversQuery($ride->company_id);
        $drivers = $driversQuery->get()->filter(function (Driver $driver) use ($pickupLat, $pickupLng, $radius) {
            $lat = (float) ($driver->lat ?? ($driver->location['lat'] ?? 0));
            $lng = (float) ($driver->lng ?? ($driver->location['lng'] ?? 0));
            if ($lat == 0.0 && $lng == 0.0) return false;
            $distanceKm = $this->haversineKm($pickupLat, $pickupLng, $lat, $lng);
            $driver->setAttribute('_distance_km', $distanceKm);
            if ($radius === null) return true;
            return $distanceKm <= $radius;
        });

        $selectedIds = collect($data['driver_ids'] ?? [])->filter()->map(fn ($v) => (string) $v)->unique()->values();
        if ($selectedIds->isNotEmpty() && !($data['all_eligible'] ?? false)) {
            $drivers = $drivers->whereIn('id', $selectedIds->all());
        }

        if ($drivers->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'No eligible online drivers found.'], 422);
        }

        $now = now();
        $expiresAt = $now->copy()->addMinutes(2);
        $created = [];

        DB::transaction(function () use ($ride, $drivers, $now, $expiresAt, &$created) {
            $ride->status = 'searching';
            $ride->dispatch_stage = 'searching';
            $ride->dispatch_search_started_at = $ride->dispatch_search_started_at ?: $now;
            $ride->dispatch_last_notified_at = $now;
            $ride->dispatch_radius_km = $ride->dispatch_radius_km;
            $ride->save();

            foreach ($drivers as $driver) {
                $existing = RideDispatchOffer::where('ride_id', $ride->id)
                    ->where('driver_id', $driver->id)
                    ->first();
                if ($existing && in_array($existing->status, ['pending', 'accepted'], true)) {
                    continue;
                }
                $offer = RideDispatchOffer::updateOrCreate(
                    ['ride_id' => $ride->id, 'driver_id' => $driver->id],
                    [
                        'id' => $existing?->id ?: ('rdo_' . $now->getTimestampMs() . '_' . Str::lower(Str::random(6))),
                        'company_id' => $ride->company_id,
                        'status' => 'pending',
                        'sent_at' => $now,
                        'responded_at' => null,
                        'expires_at' => $expiresAt,
                        'meta' => ['distance_km' => round((float) $driver->getAttribute('_distance_km'), 2)],
                    ]
                );
                $created[] = $offer;
            }
        });

        $freshRide = $ride->fresh();
        foreach ($created as $offer) {
            $driver = $drivers->firstWhere('id', $offer->driver_id);
            $payload = $this->rideOfferPayload($freshRide, $driver, $offer);
            $this->publishToDriver($ably, $offer->driver_id, 'trip.requested', $payload);
            $this->sendTripRequestPush($driver, $freshRide, $offer);
        }

        $this->publishDrivers($ably, 'dispatch.update', [
            'rideId' => $ride->id,
            'status' => $freshRide->status,
            'sentCount' => count($created),
            'timestamp' => $now->toISOString(),
        ]);
        $this->publishDrivers($ably, 'ride.status', [
            'rideId' => $ride->id,
            'reference' => $freshRide->reference,
            'status' => $freshRide->status,
            'timestamp' => $now->toISOString(),
        ]);

        return response()->json([
            'ok' => true,
            'data' => $ride->fresh()->toApiArray(),
            'sentCount' => count($created),
            'offers' => $this->offersForRide($ride->id),
        ]);
    }

    public function dispatchStatus(string $rideId): JsonResponse
    {
        $ride = Ride::findOrFail($rideId);
        return response()->json([
            'data' => $ride->toApiArray(),
            'offers' => $this->offersForRide($rideId),
        ]);
    }

    public function cancel(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $ride = Ride::findOrFail($rideId);
        if (in_array($ride->status, ['completed', 'cancelled'], true)) {
            return response()->json(['ok' => true, 'data' => $ride->toApiArray(), 'offers' => $this->offersForRide($rideId)]);
        }

        $driverIds = [];
        DB::transaction(function () use ($ride, $data, &$driverIds) {
            $driverIds = RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->pluck('driver_id')
                ->all();

            RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => now(), 'updated_at' => now()]);

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'cancelled',
                'timestamp' => now()->toISOString(),
                'actor' => $request->user()?->name ?? 'Call Center',
                'note' => $data['reason'] ?? 'Cancelled by operator/passenger',
            ];
            $ride->timeline = $timeline;
            $ride->status = 'cancelled';
            $ride->dispatch_stage = 'cancelled';
            $ride->save();
        });

        $payload = ['rideId' => $ride->id, 'status' => 'cancelled', 'timestamp' => now()->toISOString()];
        foreach (array_unique($driverIds) as $driverId) {
            $this->publishToDriver($ably, $driverId, 'trip.cancelled', $payload);
            $this->sendTripCancelledPush((string) $driverId, $ride->id);
        }
        $this->publishDrivers($ably, 'dispatch.update', $payload);
        $this->publishDrivers($ably, 'ride.status', [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => 'cancelled',
            'timestamp' => $payload['timestamp'],
        ]);

        return response()->json([
            'ok' => true,
            'data' => $ride->fresh()->toApiArray(),
            'offers' => $this->offersForRide($rideId),
        ]);
    }

    public function driverOffers(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $offers = RideDispatchOffer::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->orderByDesc('sent_at')
            ->get();

        $now = now();
        $result = $offers->map(function (RideDispatchOffer $offer) use ($now) {
            $ride = $offer->ride;
            if (!$ride) return null;
            if (in_array($ride->status, ['cancelled', 'completed'], true)) return null;
            if ($ride->driver_id && $ride->driver_id !== $offer->driver_id) return null;
            if ($offer->expires_at && $offer->expires_at->lte($now)) {
                $offer->status = 'expired';
                $offer->responded_at = $now;
                $offer->save();
                return null;
            }
            $meta = is_array($offer->meta) ? $offer->meta : [];
            return [
                'id' => $offer->id,
                'rideId' => $ride->id,
                'status' => $offer->status,
                'sentAt' => optional($offer->sent_at)->toISOString(),
                'expiresAt' => optional($offer->expires_at)->toISOString(),
                'distanceToPickupKm' => $meta['distance_km'] ?? null,
                'ride' => $ride->toApiArray(),
            ];
        })->filter()->values();

        return response()->json(['data' => $result]);
    }

    public function accept(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $now = now();

        $result = DB::transaction(function () use ($rideId, $driver, $now) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();
            $offer = RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', $driver->id)
                ->lockForUpdate()
                ->first();

            if (!$offer) {
                return ['error' => 'Offer not found.', 'code' => 404];
            }
            if (in_array($ride->status, ['cancelled', 'completed'], true)) {
                $offer->status = 'cancelled';
                $offer->responded_at = $now;
                $offer->save();
                return ['error' => 'Ride is no longer available.', 'code' => 409];
            }
            if ($ride->driver_id && $ride->driver_id !== $driver->id) {
                $offer->status = 'cancelled';
                $offer->responded_at = $now;
                $offer->save();
                return ['error' => 'Ride already assigned to another driver.', 'code' => 409];
            }
            if ($offer->status === 'accepted' && $ride->driver_id === $driver->id) {
                return ['ride' => $ride, 'offer' => $offer, 'otherDriverIds' => []];
            }
            if ($offer->status !== 'pending') {
                return ['error' => 'Offer is no longer pending.', 'code' => 409];
            }
            if ($offer->expires_at && $offer->expires_at->lte($now)) {
                $offer->status = 'expired';
                $offer->responded_at = $now;
                $offer->save();
                return ['error' => 'Offer has expired.', 'code' => 409];
            }

            $offer->status = 'accepted';
            $offer->responded_at = $now;
            $offer->save();

            $otherDriverIds = RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', 'pending')
                ->pluck('driver_id')
                ->all();

            RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => $now, 'updated_at' => $now]);

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'accepted',
                'timestamp' => $now->toISOString(),
                'actor' => $driver->name ?: 'Driver',
                'note' => 'Driver accepted dispatch offer',
            ];

            $ride->driver_id = $driver->id;
            $ride->driver_name = $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? ''));
            $ride->driver_phone = $driver->phone;
            $ride->driver_plate = $driver->plate_number;
            $ride->status = 'accepted';
            $ride->dispatch_stage = 'accepted';
            $ride->timeline = $timeline;
            $ride->save();

            return ['ride' => $ride, 'offer' => $offer, 'otherDriverIds' => $otherDriverIds];
        });

        if (isset($result['error'])) {
            return response()->json(['ok' => false, 'message' => $result['error']], $result['code']);
        }

        /** @var Ride $ride */
        $ride = $result['ride'];
        $payload = [
            'rideId' => $ride->id,
            'status' => $ride->status,
            'driverId' => $driver->id,
            'driver' => [
                'id' => $driver->id,
                'name' => $driver->name,
                'phone' => $driver->phone,
                'plateNumber' => $driver->plate_number,
                'vehicleModel' => $driver->vehicle_model,
                'vehicleType' => $driver->vehicle_type,
                'avatarUrl' => $driver->avatar_url ?? null,
            ],
            'ride' => $ride->fresh()->toApiArray(),
            'timestamp' => $now->toISOString(),
        ];

        $this->publishToDriver($ably, $driver->id, 'trip.assigned', $payload);
        foreach (array_unique($result['otherDriverIds']) as $otherId) {
            $this->publishToDriver($ably, $otherId, 'trip.cancelled', [
                'rideId' => $ride->id,
                'status' => 'assigned_to_other_driver',
                'timestamp' => $now->toISOString(),
            ]);
            $this->sendTripCancelledPush((string) $otherId, $ride->id);
        }
        $this->publishDrivers($ably, 'dispatch.update', $payload);
        $this->publishDrivers($ably, 'ride.status', [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'driverId' => $driver->id,
            'timestamp' => $now->toISOString(),
        ]);

        return response()->json(['ok' => true, 'data' => $ride->fresh()->toApiArray(), 'ride' => $ride->fresh()->toApiArray()]);
    }

    public function reject(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $offer = RideDispatchOffer::where('ride_id', $rideId)->where('driver_id', $driver->id)->first();
        if (!$offer) {
            return response()->json(['ok' => false, 'message' => 'Offer not found.'], 404);
        }
        if ($offer->status === 'pending') {
            $offer->status = 'rejected';
            $offer->responded_at = now();
            $meta = $offer->meta ?? [];
            $meta['reject_reason'] = $data['reason'] ?? null;
            $offer->meta = $meta;
            $offer->save();
        }

        $this->publishDrivers($ably, 'dispatch.update', [
            'rideId' => $rideId,
            'driverId' => $driver->id,
            'status' => 'rejected',
            'timestamp' => now()->toISOString(),
        ]);

        return response()->json(['ok' => true]);
    }

    private function offersForRide(string $rideId)
    {
        return RideDispatchOffer::where('ride_id', $rideId)
            ->orderByDesc('sent_at')
            ->get()
            ->map(fn (RideDispatchOffer $o) => [
                'id' => $o->id,
                'rideId' => $o->ride_id,
                'driverId' => $o->driver_id,
                'status' => $o->status,
                'sentAt' => optional($o->sent_at)->toISOString(),
                'respondedAt' => optional($o->responded_at)->toISOString(),
                'expiresAt' => optional($o->expires_at)->toISOString(),
            ])->values();
    }

    private function rideOfferPayload(Ride $ride, $driver, RideDispatchOffer $offer): array
    {
        $pickup = $ride->pickup ?? [];
        $dest = $ride->destination ?? [];
        $driverDistanceKm = $driver ? round((float) $driver->getAttribute('_distance_km'), 2) : null;
        return [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'driveType' => $ride->drive_type ?: 'ride',
            'passengerName' => $ride->passenger_name,
            'passengerPhone' => $ride->passenger_phone,
            'pickup' => $pickup,
            'destination' => $dest,
            'distanceKm' => $ride->distance_km,
            'durationMin' => $ride->duration_min,
            'fareAmount' => $ride->fare_amount,
            'currency' => $ride->currency ?: 'ETB',
            'paymentMethod' => $ride->payment_method ?: 'cash',
            'notes' => $ride->notes,
            'expiresAt' => optional($offer->expires_at)->toISOString(),
            'offerId' => $offer->id,
            'driverDistanceKm' => $driverDistanceKm,
            'distanceToPickupKm' => $driverDistanceKm,
            'ride' => $ride->toApiArray(),
        ];
    }

    private function sendTripRequestPush(?Driver $driver, Ride $ride, RideDispatchOffer $offer): void
    {
        if (!$driver) return;
        try {
            $pickup = is_array($ride->pickup) ? $ride->pickup : [];
            $dest = is_array($ride->destination) ? $ride->destination : [];
            $pickupName = (string) ($pickup['name'] ?? $pickup['address'] ?? 'Pickup');
            $destinationName = (string) ($dest['name'] ?? $dest['address'] ?? 'Drop-off');
            $distanceKm = (float) ($ride->distance_km ?? 0);
            $fare = (float) ($ride->fare_amount ?? 0);
            $currency = (string) ($ride->currency ?: 'ETB');
            $meta = is_array($offer->meta) ? $offer->meta : [];
            $awayKm = $meta['distance_km'] ?? null;

            $lines = ["Pickup: {$pickupName}", "Drop-off: {$destinationName}"];
            if ($awayKm !== null) $lines[] = 'Away: ' . round((float) $awayKm, 2) . ' km';
            if ($distanceKm > 0) $lines[] = 'Trip distance: ' . round($distanceKm, 2) . ' km';
            if ($fare > 0) $lines[] = 'Estimated fare: ' . round($fare, 2) . ' ' . $currency;

            $data = [
                'type' => 'trip_requested',
                'rideId' => (string) $ride->id,
                'offerId' => (string) $offer->id,
                'reference' => (string) $ride->reference,
                'driveType' => (string) ($ride->drive_type ?: 'ride'),
                'title' => 'New trip request',
                'body' => implode("\n", $lines),
                'pickupName' => $pickupName,
                'destinationName' => $destinationName,
                'passengerName' => (string) ($ride->passenger_name ?? 'Passenger'),
                'passengerPhone' => (string) ($ride->passenger_phone ?? ''),
                'distanceKm' => $distanceKm > 0 ? (string) round($distanceKm, 2) : '',
                'distanceToPickupKm' => $awayKm !== null ? (string) round((float) $awayKm, 2) : '',
                'fareAmount' => $fare > 0 ? (string) round($fare, 2) : '',
                'currency' => $currency,
                'paymentMethod' => (string) ($ride->payment_method ?: 'cash'),
                'expiresAt' => (string) optional($offer->expires_at)->toISOString(),
                'status' => (string) $ride->status,
            ];

            app(FcmService::class)->sendToOwner(
                'driver',
                (string) $driver->id,
                'New trip request',
                $data['body'],
                $data
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function sendTripCancelledPush(string $driverId, string $rideId): void
    {
        if ($driverId === '' || $rideId === '') return;
        try {
            app(FcmService::class)->sendToOwner(
                'driver',
                $driverId,
                'Trip request cancelled',
                'This trip request is no longer available.',
                [
                    'type' => 'trip_cancelled',
                    'rideId' => $rideId,
                    'title' => 'Trip request cancelled',
                    'body' => 'This trip request is no longer available.',
                ]
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function onlineAvailableDriversQuery(?string $companyId)
    {
        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $cutoff = now()->subSeconds($staleAfter);

        return Driver::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('availability', ['online', 'busy'])
            ->where(function ($q) use ($cutoff) {
                $q->where('last_heartbeat_at', '>=', $cutoff)
                  ->orWhere('last_location_at', '>=', $cutoff)
                  ->orWhere('updated_at', '>=', $cutoff);
            })
            ->whereDoesntHave('rides', function ($q) {
                $q->whereIn('status', ['accepted', 'driver_arriving', 'arrived', 'waiting_for_passenger', 'in_progress']);
            });
    }

    private function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earth = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $earth * $c;
    }

    private function publishToDriver(AblyService $ably, string $driverId, string $event, array $payload): void
    {
        if (!$ably->enabled()) return;
        try {
            $ably->publish($ably->prefix() . ':driver:' . $driverId, $event, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function publishDrivers(AblyService $ably, string $event, array $payload): void
    {
        if (!$ably->enabled()) return;
        try {
            $ably->publish($ably->prefix() . ':drivers', $event, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
