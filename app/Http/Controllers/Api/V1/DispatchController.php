<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverWallet;
use App\Models\Ride;
use App\Models\RideDispatchOffer;
use App\Services\AblyService;
use App\Services\FcmService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DispatchController extends Controller
{
    public const ACTIVE_RIDE_STATUSES = [
        'accepted', 'driver_arriving', 'arrived', 'waiting_for_passenger', 'in_progress',
    ];

    public const TERMINAL_RIDE_STATUSES = ['completed', 'cancelled'];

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

        $tenantId = $this->tenantId($request);
        $onlineDrivers = $this->onlineAvailableDriversQuery($tenantId)->get();
        $walletSettings = app(WalletService::class)->settingsFor($tenantId);
        $walletEnabled = (bool) ($walletSettings->wallet_enabled ?? false);
        $minWalletBalance = (float) ($walletSettings->minimum_trip_wallet_balance ?? 0);
        $wallets = DriverWallet::whereIn('driver_id', $onlineDrivers->pluck('id')->all())->get()->keyBy('driver_id');

        $drivers = $onlineDrivers
            ->map(function (Driver $driver) use ($pickupLat, $pickupLng, $wallets, $walletEnabled, $minWalletBalance) {
                $lat = (float) ($driver->lat ?? ($driver->location['lat'] ?? 0));
                $lng = (float) ($driver->lng ?? ($driver->location['lng'] ?? 0));
                if ($lat == 0.0 && $lng == 0.0) return null;
                $distanceKm = $this->haversineKm($pickupLat, $pickupLng, $lat, $lng);
                $etaMin = max(1, (int) ceil(($distanceKm / 22) * 60)); // simple city ETA estimate

                $wallet = $wallets->get($driver->id);
                $walletActive = $wallet === null || (string) ($wallet->status ?? 'active') === 'active';
                $balance = $wallet ? (float) $wallet->available_balance : (float) ($driver->wallet_balance ?? 0);
                $walletEligible = !$walletEnabled || ($walletActive && $balance >= $minWalletBalance);
                $eligibilityReason = $walletEligible ? null : (!$walletActive ? 'WALLET_INACTIVE' : 'INSUFFICIENT_WALLET_BALANCE');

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
                    'verificationStatus' => $driver->verification_status,
                    'walletBalance' => round($balance, 2),
                    'minimumWalletBalance' => round($minWalletBalance, 2),
                    'walletEligible' => $walletEligible,
                    'canReceiveDispatch' => $walletEligible,
                    'eligibilityReason' => $eligibilityReason,
                    'lastHeartbeatAt' => optional($driver->last_heartbeat_at)->toIso8601String(),
                    'lastLocationAt' => optional($driver->last_location_at)->toIso8601String(),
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
            'timeout_seconds' => ['nullable', 'integer', 'min:5', 'max:300'],
            'max_drivers' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $now = now();
        $expirySeconds = $this->offerExpirySeconds($request);
        $expiresAt = $now->copy()->addSeconds($expirySeconds);
        $maxDrivers = $this->maxDrivers($request);
        $created = [];
        $expiredDriverIds = [];
        $freshRide = null;

        $outcome = DB::transaction(function () use (
            $request, $rideId, $data, $ably, $now, $expiresAt, $expirySeconds, $maxDrivers,
            &$created, &$expiredDriverIds, &$freshRide
        ) {
            $lockedRide = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();
            if (in_array($lockedRide->status, self::TERMINAL_RIDE_STATUSES, true)) {
                return $this->errorResponse(422, 'RIDE_NOT_DISPATCHABLE', 'Ride is not dispatchable.');
            }
            if ($lockedRide->driver_id && in_array($lockedRide->status, self::ACTIVE_RIDE_STATUSES, true)) {
                return $this->errorResponse(409, 'RIDE_TAKEN', 'Ride already accepted by a driver.', [
                    'driverId' => $lockedRide->driver_id,
                ]);
            }

            $expiredDriverIds = $this->expireOffersForRide($rideId, $now);

            $pickup = $lockedRide->pickup ?? [];
            $pickupLat = (float) ($pickup['lat'] ?? 0);
            $pickupLng = (float) ($pickup['lng'] ?? 0);
            $radius = isset($data['radius_km']) ? (float) $data['radius_km'] : null;

            $drivers = $this->eligibleDriversByWallet(
                $this->onlineAvailableDriversQuery($lockedRide->company_id)->get(),
                $lockedRide->company_id
            )->filter(function (Driver $driver) use ($pickupLat, $pickupLng, $radius) {
                $lat = (float) ($driver->lat ?? ($driver->location['lat'] ?? 0));
                $lng = (float) ($driver->lng ?? ($driver->location['lng'] ?? 0));
                if ($lat == 0.0 && $lng == 0.0) return false;
                $distanceKm = $this->haversineKm($pickupLat, $pickupLng, $lat, $lng);
                $driver->setAttribute('_distance_km', $distanceKm);
                if ($radius === null) return true;
                return $distanceKm <= $radius;
            })->sortBy('_distance_km')->values();

            $selectedIds = collect($data['driver_ids'] ?? [])->filter()->map(fn ($v) => (string) $v)->unique()->values();
            if ($selectedIds->isNotEmpty() && !($data['all_eligible'] ?? false)) {
                $drivers = $drivers->whereIn('id', $selectedIds->all())->values();
            }

            // Default maximum fan-out is 3 nearest eligible drivers; operator can raise it explicitly.
            $drivers = $drivers->take($maxDrivers);
            if ($drivers->isEmpty()) {
                return $this->errorResponse(422, 'NO_ELIGIBLE_DRIVERS', 'No eligible online drivers found.');
            }

            // Re-check inside the locked transaction so a concurrent accept/cancel wins cleanly.
            if (in_array($lockedRide->status, self::TERMINAL_RIDE_STATUSES, true)) {
                return $this->errorResponse(422, 'RIDE_NOT_DISPATCHABLE', 'Ride is not dispatchable.');
            }
            if ($lockedRide->driver_id) {
                return $this->errorResponse(409, 'RIDE_TAKEN', 'Ride already accepted by a driver.', [
                    'driverId' => $lockedRide->driver_id,
                ]);
            }

            $lockedRide->status = 'searching';
            $lockedRide->save();

            foreach ($drivers as $driver) {
                $existing = RideDispatchOffer::where('ride_id', $lockedRide->id)
                    ->where('driver_id', $driver->id)
                    ->lockForUpdate()
                    ->first();
                if ($existing && in_array($existing->status, ['pending', 'accepted'], true)) {
                    continue;
                }
                $offer = RideDispatchOffer::updateOrCreate(
                    ['ride_id' => $lockedRide->id, 'driver_id' => $driver->id],
                    [
                        'id' => $existing?->id ?: ('rdo_' . $now->getTimestampMs() . '_' . Str::lower(Str::random(6))),
                        'company_id' => $lockedRide->company_id,
                        'status' => 'pending',
                        'accepted_lock' => null,
                        'sent_at' => $now,
                        'responded_at' => null,
                        'expires_at' => $expiresAt,
                        'meta' => ['distance_km' => round((float) $driver->getAttribute('_distance_km'), 2)],
                    ]
                );
                $created[] = ['offer' => $offer, 'driver' => $driver];
            }

            $freshRide = $lockedRide->fresh();

            DB::afterCommit(function () use ($ably, $created, $expiredDriverIds, $drivers, $freshRide, $now, $expirySeconds) {
                foreach ($created as $entry) {
                    $payload = $this->rideOfferPayload($freshRide, $entry['driver'], $entry['offer'], $expirySeconds);
                    $this->publishToDriver($ably, $entry['offer']->driver_id, 'trip.requested', $payload);
                    $this->sendTripRequestPush($entry['driver'], $freshRide, $entry['offer'], $expirySeconds);
                }
                foreach (array_unique($expiredDriverIds) as $driverId) {
                    $this->notifyUnavailable($ably, (string) $driverId, $freshRide->id, 'EXPIRED', $now);
                }

                $this->publishDrivers($ably, 'dispatch.update', [
                    'rideId' => $freshRide->id,
                    'status' => $freshRide->status,
                    'sentCount' => count($created),
                    'timeoutSeconds' => $expirySeconds,
                    'timestamp' => $now->toISOString(),
                ]);
                $this->publishDrivers($ably, 'ride.status', [
                    'rideId' => $freshRide->id,
                    'reference' => $freshRide->reference,
                    'status' => $freshRide->status,
                    'timestamp' => $now->toISOString(),
                ]);
            });

            return null;
        });

        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }

        return response()->json([
            'ok' => true,
            'data' => $freshRide->toApiArray(),
            'sentCount' => count($created),
            'timeoutSeconds' => $expirySeconds,
            'offers' => $this->offersForRide($rideId),
        ]);
    }

    public function dispatchStatus(string $rideId, AblyService $ably): JsonResponse
    {
        $now = now();
        $cancelled = false;
        DB::transaction(function () use ($rideId, $now, &$cancelled) {
            $cancelled = self::cancelUnansweredRides(Ride::where('id', $rideId), $now) !== [];
        });
        if ($cancelled) {
            $this->publishCancelledStatus($ably, $rideId, $now);
        }

        $ride = Ride::findOrFail($rideId);
        return response()->json([
            'data' => $ride->toApiArray(),
            'offers' => $this->offersForRide($rideId),
        ]);
    }

    /**
     * Expires stale offers and cancels unaccepted pending/searching rides that
     * no longer have any live offer. Must run inside a DB transaction with row
     * locks held by the caller.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Ride>  $query
     * @return array<int,string> Cancelled ride IDs
     */
    public static function cancelUnansweredRides($query, Carbon $now): array
    {
        $expirySeconds = max(5, (int) config('services.dispatch.offer_expiry_seconds', 40));
        $cutoff = $now->copy()->subSeconds($expirySeconds);
        $cancelled = [];

        $rides = $query->whereIn('status', ['pending', 'searching'])
            ->whereNull('driver_id')
            ->lockForUpdate()
            ->get();

        foreach ($rides as $ride) {
            $staleOffers = RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->where(function ($q) use ($now) {
                    $q->where('expires_at', '<=', $now)->orWhereNull('expires_at');
                })
                ->lockForUpdate()
                ->get();

            foreach ($staleOffers as $offer) {
                $offer->status = 'expired';
                $offer->responded_at = $now;
                $offer->save();
            }

            $hasLiveOffer = RideDispatchOffer::where('ride_id', $ride->id)
                ->whereIn('status', ['pending', 'accepted'])
                ->exists();
            $hasRejectedOffer = RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'rejected')
                ->exists();
            $createdAt = $ride->created_at ? Carbon::parse($ride->created_at) : null;
            $timedOut = $staleOffers->isNotEmpty()
                || $hasRejectedOffer
                || ($createdAt !== null && $createdAt->lte($cutoff));

            if ($hasLiveOffer || ! $timedOut) {
                continue;
            }

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'cancelled',
                'timestamp' => $now->toISOString(),
                'actor' => 'System',
                'note' => 'No driver accepted the trip request.',
            ];
            $ride->timeline = $timeline;
            $ride->status = 'cancelled';
            $ride->save();
            $cancelled[] = $ride->id;
        }

        return $cancelled;
    }

    private function publishCancelledStatus(AblyService $ably, string $rideId, Carbon $now): void
    {
        if (! $ably->enabled()) {
            return;
        }
        $ride = Ride::find($rideId);
        $this->publishDrivers($ably, 'dispatch.update', [
            'rideId' => $rideId,
            'status' => 'cancelled',
            'reason' => 'NO_DRIVER_ACCEPTED',
            'timestamp' => $now->toISOString(),
        ]);
        $this->publishDrivers($ably, 'ride.status', [
            'rideId' => $rideId,
            'reference' => $ride?->reference,
            'status' => 'cancelled',
            'timestamp' => $now->toISOString(),
        ]);
    }

    public function cancel(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $now = now();
        $driverIds = [];
        $freshRide = null;
        $outcome = DB::transaction(function () use ($request, $rideId, $data, $ably, $now, &$driverIds, &$freshRide) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();
            if (in_array($ride->status, self::TERMINAL_RIDE_STATUSES, true)) {
                return null;
            }
            // A concurrent acceptance wins: never cancel an already accepted ride here.
            if ($ride->driver_id) {
                return $this->errorResponse(409, 'RIDE_ALREADY_ACCEPTED', 'Ride was already accepted by a driver.', [
                    'driverId' => $ride->driver_id,
                ]);
            }

            $driverIds = RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->pluck('driver_id')
                ->all();

            RideDispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => $now, 'updated_at' => $now]);

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'cancelled',
                'timestamp' => $now->toISOString(),
                'actor' => $request->user()?->name ?? 'Call Center',
                'note' => $data['reason'] ?? 'Cancelled by operator/passenger',
            ];
            $ride->timeline = $timeline;
            $ride->status = 'cancelled';
            $ride->save();
            $freshRide = $ride->fresh();

            DB::afterCommit(function () use ($ably, $driverIds, $freshRide, $now) {
                foreach (array_unique($driverIds) as $driverId) {
                    $this->notifyUnavailable($ably, (string) $driverId, $freshRide->id, 'CANCELLED', $now);
                }
                $payload = ['rideId' => $freshRide->id, 'status' => 'cancelled', 'reason' => 'CANCELLED', 'timestamp' => $now->toISOString()];
                $this->publishDrivers($ably, 'dispatch.update', $payload);
                $this->publishDrivers($ably, 'ride.status', [
                    'rideId' => $freshRide->id,
                    'reference' => $freshRide->reference,
                    'status' => 'cancelled',
                    'timestamp' => $now->toISOString(),
                ]);
            });

            return null;
        });

        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }
        $freshRide = $freshRide ?: Ride::findOrFail($rideId);

        return response()->json([
            'ok' => true,
            'data' => $freshRide->toApiArray(),
            'offers' => $this->offersForRide($rideId),
        ]);
    }

    public function driverOffers(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $now = now();
        $expiredRideIds = [];
        $cancelledRideIds = [];

        DB::transaction(function () use ($driver, $now, &$expiredRideIds, &$cancelledRideIds) {
            $expiredRideIds = $this->expireDriverOffers($driver->id, $now);
            foreach ($expiredRideIds as $rideId) {
                $cancelledRideIds = array_merge(
                    $cancelledRideIds,
                    self::cancelUnansweredRides(Ride::where('id', $rideId), $now)
                );
            }
        });

        if ($expiredRideIds !== [] || $cancelledRideIds !== []) {
            DB::afterCommit(function () use ($ably, $driver, $expiredRideIds, $cancelledRideIds, $now) {
                foreach ($expiredRideIds as $rideId) {
                    $this->notifyUnavailable($ably, (string) $driver->id, (string) $rideId, 'EXPIRED', $now);
                }
                foreach (array_unique($cancelledRideIds) as $rideId) {
                    $this->publishCancelledStatus($ably, (string) $rideId, $now);
                }
            });
        }

        $offers = RideDispatchOffer::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->orderByDesc('sent_at')
            ->get();

        $result = $offers->map(function (RideDispatchOffer $offer) use ($now) {
            $ride = $offer->ride;
            if (!$ride) return null;
            if (in_array($ride->status, self::TERMINAL_RIDE_STATUSES, true)) return null;
            if ($ride->driver_id && $ride->driver_id !== $offer->driver_id) return null;
            if ($offer->expires_at && $offer->expires_at->lte($now)) return null;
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
        $expiredDriverIds = [];
        $freshDriver = null;

        $result = DB::transaction(function () use ($rideId, $driver, $now, $ably, &$expiredDriverIds, &$freshDriver) {
            // Lock the ride first so every accept/cancel for this ride is serialized.
            $ride = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();
            $offer = RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', $driver->id)
                ->lockForUpdate()
                ->first();

            if (!$offer) {
                if ($ride->driver_id && $ride->driver_id !== $driver->id) {
                    return $this->errorResponse(409, 'RIDE_TAKEN', 'Another driver accepted this request.', [
                        'rideId' => $rideId,
                        'driverId' => $ride->driver_id,
                    ]);
                }
                return $this->errorResponse(404, 'OFFER_NOT_FOUND', 'Offer not found.');
            }

            if (in_array($ride->status, self::TERMINAL_RIDE_STATUSES, true)) {
                if ($offer->status === 'pending') {
                    $offer->status = 'cancelled';
                    $offer->responded_at = $now;
                    $offer->save();
                }
                return $this->errorResponse(409, 'RIDE_CANCELLED', 'Ride is no longer available.');
            }

            if ($ride->driver_id && $ride->driver_id !== $driver->id) {
                if ($offer->status === 'pending') {
                    $offer->status = 'cancelled';
                    $offer->responded_at = $now;
                    $offer->save();
                }
                return $this->errorResponse(409, 'RIDE_TAKEN', 'Another driver accepted this request.', [
                    'rideId' => $rideId,
                    'driverId' => $ride->driver_id,
                ]);
            }

            // Double-click / retry on an already won offer is idempotent.
            if ($offer->status === 'accepted' && $ride->driver_id === $driver->id) {
                return ['ride' => $ride, 'offer' => $offer, 'driver' => $driver, 'otherDriverIds' => [], 'idempotent' => true];
            }

            $expiredDriverIds = $this->expireOffersForRide($rideId, $now);
            if (in_array($driver->id, $expiredDriverIds, true)) {
                return $this->errorResponse(409, 'OFFER_EXPIRED', 'Offer has expired.');
            }

            if ($offer->status !== 'pending' || $offer->accepted_lock !== null) {
                return $this->errorResponse(409, 'RIDE_TAKEN', 'Another driver accepted this request.', [
                    'rideId' => $rideId,
                ]);
            }

            // Lock the driver row to serialize simultaneous accepts across different rides
            // by the same driver, then validate status, balance, and active trips.
            $freshDriver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $eligibility = self::driverEligibilityError($freshDriver);
            if ($eligibility !== null) {
                return $this->errorResponse(
                    $eligibility['httpStatus'],
                    $eligibility['code'],
                    $eligibility['message'],
                    $eligibility['extra'] ?? []
                );
            }

            // The unique accepted_lock column is the DB-level single-winner guard.
            $offer->status = 'accepted';
            $offer->accepted_lock = $ride->id;
            $offer->responded_at = $now;
            $offer->save();

            $otherDriverIds = RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', '!=', 'accepted')
                ->lockForUpdate()
                ->pluck('driver_id')
                ->all();

            RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', '!=', 'accepted')
                ->update(['status' => 'cancelled', 'accepted_lock' => null, 'responded_at' => $now, 'updated_at' => $now]);

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'accepted',
                'timestamp' => $now->toISOString(),
                'actor' => $freshDriver->name ?: 'Driver',
                'note' => 'Driver accepted dispatch offer',
            ];

            $ride->driver_id = $freshDriver->id;
            $ride->driver_name = $freshDriver->name ?: trim(($freshDriver->first_name ?? '') . ' ' . ($freshDriver->last_name ?? ''));
            $ride->driver_phone = $freshDriver->phone;
            $ride->driver_plate = $freshDriver->plate_number;
            $ride->status = 'accepted';
            $ride->timeline = $timeline;
            $ride->save();

            // Keep the accepted driver on_trip until completion.
            $freshDriver->availability = 'busy';
            $freshDriver->connection_status = 'connected';
            $freshDriver->active_trip_id = $ride->id;
            $freshDriver->last_heartbeat_at = $now;
            $freshDriver->last_seen_at = $now;
            $freshDriver->save();

            $freshRide = $ride->fresh();
            $winnerId = $freshDriver->id;
            $winnerName = $ride->driver_name;

            DB::afterCommit(function () use (
                $ably, $freshRide, $freshDriver, $winnerId, $winnerName,
                $otherDriverIds, $expiredDriverIds, $now
            ) {
                $payload = [
                    'rideId' => $freshRide->id,
                    'status' => $freshRide->status,
                    'driverId' => $winnerId,
                    'driver' => [
                        'id' => $winnerId,
                        'name' => $winnerName,
                        'phone' => $freshDriver->phone,
                        'plateNumber' => $freshDriver->plate_number,
                        'vehicleModel' => $freshDriver->vehicle_model,
                        'vehicleType' => $freshDriver->vehicle_type,
                        'avatarUrl' => $freshDriver->avatar_url ?? null,
                    ],
                    'ride' => $freshRide->toApiArray(),
                    'timestamp' => $now->toISOString(),
                ];

                $this->publishToDriver($ably, (string) $winnerId, 'trip.assigned', $payload);
                foreach (array_unique($otherDriverIds) as $otherId) {
                    $this->notifyUnavailable($ably, (string) $otherId, $freshRide->id, 'RIDE_TAKEN', $now);
                }
                foreach (array_unique($expiredDriverIds) as $expiredId) {
                    if ((string) $expiredId === (string) $winnerId) continue;
                    $this->notifyUnavailable($ably, (string) $expiredId, $freshRide->id, 'EXPIRED', $now);
                }

                $this->publishDrivers($ably, 'availability.changed', [
                    'driverId' => $winnerId,
                    'name' => $winnerName,
                    'availability' => 'on_trip',
                    'isOnline' => true,
                    'onTrip' => true,
                    'activeTripId' => $freshRide->id,
                    'lastSeenAt' => $now->toISOString(),
                ]);
                $this->publishDrivers($ably, 'dispatch.update', $payload);
                $this->publishDrivers($ably, 'ride.status', [
                    'rideId' => $freshRide->id,
                    'reference' => $freshRide->reference,
                    'status' => $freshRide->status,
                    'driverId' => $winnerId,
                    'timestamp' => $now->toISOString(),
                ]);
            });

            return ['ride' => $freshRide, 'offer' => $offer, 'otherDriverIds' => $otherDriverIds, 'idempotent' => false];
        }, 3);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'ok' => true,
            'data' => $result['ride']->toApiArray(),
            'ride' => $result['ride']->toApiArray(),
        ]);
    }

    public function reject(Request $request, string $rideId, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $now = now();
        $expired = false;
        $cancelled = false;

        DB::transaction(function () use ($rideId, $driver, $data, $now, &$expired, &$cancelled) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();
            $offer = RideDispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', $driver->id)
                ->lockForUpdate()
                ->first();
            if (!$offer) {
                return;
            }
            if ($offer->status !== 'pending') {
                return;
            }
            if (($offer->expires_at && $offer->expires_at->lte($now)) || !$offer->expires_at) {
                $offer->status = 'expired';
                $offer->responded_at = $now;
                $offer->save();
                $expired = true;
                return;
            }
            if (in_array($ride->status, self::TERMINAL_RIDE_STATUSES, true) || ($ride->driver_id && $ride->driver_id !== $driver->id)) {
                $offer->status = 'cancelled';
                $offer->responded_at = $now;
                $offer->save();
                return;
            }
            $offer->status = 'rejected';
            $offer->responded_at = $now;
            $meta = is_array($offer->meta) ? $offer->meta : [];
            $meta['reject_reason'] = $data['reason'] ?? null;
            $offer->meta = $meta;
            $offer->save();

            $cancelled = self::cancelUnansweredRides(Ride::where('id', $rideId), $now) !== [];
        });

        $expiredRideId = $expired ? $rideId : null;
        DB::afterCommit(function () use ($ably, $rideId, $driver, $expiredRideId, $cancelled, $now) {
            $this->publishDrivers($ably, 'dispatch.update', [
                'rideId' => $rideId,
                'driverId' => $driver->id,
                'status' => 'rejected',
                'timestamp' => $now->toISOString(),
            ]);
            if ($expiredRideId !== null) {
                $this->notifyUnavailable($ably, (string) $driver->id, $expiredRideId, 'EXPIRED', $now);
            }
            if ($cancelled) {
                $this->publishCancelledStatus($ably, $rideId, $now);
            }
        });

        return response()->json(['ok' => true]);
    }

    /**
     * Shared eligibility gate for both dispatch offers and direct call-center
     * driver assignment. Caller must hold a lock on the driver row.
     *
     * @return array{code:string,message:string,httpStatus:int,extra?:array<string,mixed>}|null
     */
    public static function driverEligibilityError(Driver $driver): ?array
    {
        if (in_array(strtolower((string) $driver->verification_status), ['suspended', 'rejected', 'banned', 'deactivated'], true)) {
            return ['code' => 'DRIVER_NOT_ELIGIBLE', 'message' => 'Your driver account is suspended and cannot accept trips.', 'httpStatus' => 409];
        }
        if ($driver->active_trip_id) {
            return ['code' => 'DRIVER_ON_TRIP', 'message' => 'You already have an active trip.', 'httpStatus' => 409];
        }
        $otherActiveRide = Ride::where('driver_id', $driver->id)
            ->whereIn('status', self::ACTIVE_RIDE_STATUSES)
            ->lockForUpdate()
            ->first();
        if ($otherActiveRide) {
            return [
                'code' => 'DRIVER_ON_TRIP',
                'message' => 'You already have an active trip.',
                'httpStatus' => 409,
                'extra' => ['activeRideId' => $otherActiveRide->id],
            ];
        }
        if ($driver->availability !== 'online') {
            return ['code' => 'DRIVER_NOT_ELIGIBLE', 'message' => 'You must be online to accept this request.', 'httpStatus' => 409];
        }

        try {
            app(WalletService::class)->assertCanStartTrip($driver);
        } catch (RuntimeException $e) {
            $parts = explode('|', $e->getMessage());
            return [
                'code' => 'INSUFFICIENT_WALLET_BALANCE',
                'message' => 'Your wallet balance is below the minimum required to accept trips.',
                'httpStatus' => 422,
                'extra' => [
                    'minimumBalance' => isset($parts[1]) ? (float) $parts[1] : null,
                    'walletBalance' => isset($parts[2]) ? (float) $parts[2] : null,
                ],
            ];
        }

        return null;
    }

    private function errorResponse(int $httpStatus, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'ok' => false,
            'code' => $code,
            'message' => $message,
        ], $extra), $httpStatus);
    }

    /** @return array<int,string> Driver IDs whose pending offers were expired. */
    private function expireOffersForRide(string $rideId, Carbon $now): array
    {
        $stale = RideDispatchOffer::where('ride_id', $rideId)
            ->where('status', 'pending')
            ->where(function ($q) use ($now) {
                $q->where('expires_at', '<=', $now)->orWhereNull('expires_at');
            })
            ->lockForUpdate()
            ->get();

        foreach ($stale as $offer) {
            $offer->status = 'expired';
            $offer->responded_at = $now;
            $offer->save();
        }

        return $stale->pluck('driver_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** @return array<int,string> Ride IDs whose pending offers were expired. */
    private function expireDriverOffers(string $driverId, Carbon $now): array
    {
        $stale = RideDispatchOffer::where('driver_id', $driverId)
            ->where('status', 'pending')
            ->where(function ($q) use ($now) {
                $q->where('expires_at', '<=', $now)->orWhereNull('expires_at');
            })
            ->lockForUpdate()
            ->get();

        foreach ($stale as $offer) {
            $offer->status = 'expired';
            $offer->responded_at = $now;
            $offer->save();
        }

        return $stale->pluck('ride_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    private function notifyUnavailable(AblyService $ably, string $driverId, string $rideId, string $reason, ?Carbon $now = null): void
    {
        if ($driverId === '' || $rideId === '') return;
        $now = $now ?: now();
        $payload = [
            'rideId' => $rideId,
            'status' => $reason === 'RIDE_TAKEN' ? 'assigned_to_other_driver' : strtolower($reason),
            'reason' => $reason,
            'timestamp' => $now->toISOString(),
        ];
        $this->publishToDriver($ably, $driverId, 'ride.unavailable', $payload);
        $this->publishToDriver($ably, $driverId, 'trip.cancelled', $payload);
        $this->sendTripCancelledPush($driverId, $rideId, $reason);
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

    private function rideOfferPayload(Ride $ride, $driver, RideDispatchOffer $offer, ?int $timeoutSeconds = null): array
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
            'timeoutSeconds' => $timeoutSeconds,
            'offerId' => $offer->id,
            'driverDistanceKm' => $driverDistanceKm,
            'distanceToPickupKm' => $driverDistanceKm,
            'ride' => $ride->toApiArray(),
        ];
    }

    private function sendTripRequestPush(?Driver $driver, Ride $ride, RideDispatchOffer $offer, ?int $timeoutSeconds = null): void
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
                'timeoutSeconds' => (string) ($timeoutSeconds ?? 40),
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

    private function sendTripCancelledPush(string $driverId, string $rideId, string $reason = 'CANCELLED'): void
    {
        if ($driverId === '' || $rideId === '') return;
        try {
            $taken = $reason === 'RIDE_TAKEN';
            $title = $taken ? 'Request no longer available' : 'Trip request cancelled';
            $body = $taken
                ? 'Another driver accepted this request.'
                : ($reason === 'EXPIRED' ? 'This trip request has expired.' : 'This trip request is no longer available.');

            app(FcmService::class)->sendToOwner(
                'driver',
                $driverId,
                $title,
                $body,
                [
                    'type' => 'trip_cancelled',
                    'rideId' => $rideId,
                    'reason' => $reason,
                    'status' => $taken ? 'assigned_to_other_driver' : strtolower($reason),
                    'title' => $title,
                    'body' => $body,
                ]
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function offerExpirySeconds(Request $request): int
    {
        $configured = (int) config('services.dispatch.offer_expiry_seconds', 40);
        $requested = $request->input('timeout_seconds');
        if ($requested !== null) {
            return max(5, min(300, (int) $requested));
        }
        return max(5, min(300, $configured));
    }

    private function maxDrivers(Request $request): int
    {
        $default = max(1, (int) config('services.dispatch.default_max_drivers', 3));
        $max = max($default, (int) config('services.dispatch.max_drivers', 10));
        $requested = $request->input('max_drivers');
        if ($requested !== null) {
            return max(1, min($max, (int) $requested));
        }
        return $default;
    }

    /**
     * Eligibility shared by nearby-drivers and dispatch: ONLINE intent, approved,
     * fresh heartbeat + fresh location, no active trip, and sufficient wallet balance.
     * Drivers remain "online" in MySQL across app/network loss, but stale/unreachable
     * drivers are excluded from dispatch.
     */
    private function onlineAvailableDriversQuery(?string $companyId)
    {
        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $heartbeatCutoff = now()->subSeconds($staleAfter);
        $locationCutoff = now()->subSeconds(max(30, (int) config('services.dispatch.location_stale_after_seconds', 120)));

        return Driver::query()
            ->when($companyId, function ($q) use ($companyId) {
                $q->where(function ($inner) use ($companyId) {
                    $inner->where('company_id', $companyId)->orWhereNull('company_id');
                });
            })
            ->where('availability', 'online')
            ->where(function ($q) {
                // Exclude suspended/rejected/banned drivers, but keep pending/legacy
                // approved drivers visible so real online drivers are not hidden.
                $q->whereNull('verification_status')
                    ->orWhereNotIn('verification_status', ['suspended', 'rejected', 'banned', 'deactivated']);
            })
            ->where(function ($q) use ($heartbeatCutoff) {
                // Enforce freshness when heartbeat exists; allow legacy null heartbeat
                // so existing online drivers still appear until the app reports heartbeats.
                $q->whereNull('last_heartbeat_at')
                    ->orWhere('last_heartbeat_at', '>=', $heartbeatCutoff);
            })
            ->where(function ($q) use ($locationCutoff) {
                $q->whereNull('last_location_at')
                    ->orWhere('last_location_at', '>=', $locationCutoff);
            })
            ->whereNull('active_trip_id')
            ->whereDoesntHave('rides', function ($q) {
                $q->whereIn('status', self::ACTIVE_RIDE_STATUSES);
            });
    }

    private function eligibleDriversByWallet(Collection $drivers, ?string $companyId): Collection
    {
        if ($drivers->isEmpty()) return $drivers;
        $settings = app(WalletService::class)->settingsFor($companyId);
        if (! $settings->wallet_enabled) return $drivers->values();

        $min = (float) $settings->minimum_trip_wallet_balance;
        $wallets = DriverWallet::whereIn('driver_id', $drivers->pluck('id')->all())
            ->get()
            ->keyBy('driver_id');

        return $drivers->filter(function (Driver $driver) use ($wallets, $min) {
            $wallet = $wallets->get($driver->id);
            if ($wallet && (string) ($wallet->status ?? 'active') !== 'active') return false;
            $balance = $wallet
                ? (float) $wallet->available_balance
                : (float) ($driver->wallet_balance ?? 0);
            return $balance >= $min;
        })->values();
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
