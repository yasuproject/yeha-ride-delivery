<?php

namespace App\Services;

use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverWallet;
use App\Models\Ride;
use App\Models\WalletSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchMatchingService
{
    public function __construct(private AblyService $ably) {}

    public function dispatchRide(string $rideId, int $attempt = 1): ?DispatchOffer
    {
        $result = DB::transaction(function () use ($rideId, $attempt) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride || ! in_array($ride->status, ['pending', 'searching'], true)) {
                return ['offer' => null, 'candidate' => null, 'noDriver' => false];
            }

            $pickup = is_array($ride->pickup) ? $ride->pickup : [];
            $lat = isset($pickup['lat']) ? (float) $pickup['lat'] : null;
            $lng = isset($pickup['lng']) ? (float) $pickup['lng'] : null;
            if ($lat === null || $lng === null) {
                return ['offer' => null, 'candidate' => null, 'noDriver' => false];
            }

            $maxAttempts = max(1, (int) config('dispatch.max_attempts', 5));
            if ($attempt > $maxAttempts) {
                return ['offer' => null, 'candidate' => null, 'noDriver' => true];
            }

            $radiusKm = max(0.5, (float) config('dispatch.radius_km', 8));
            $candidates = $this->eligibleDrivers($ride, $lat, $lng, $radiusKm);
            $offeredDriverIds = DispatchOffer::where('ride_id', $ride->id)->pluck('driver_id')->all();
            $candidate = collect($candidates)->first(fn (array $item) => ! in_array($item['id'], $offeredDriverIds, true));
            if (! $candidate) {
                return ['offer' => null, 'candidate' => null, 'noDriver' => true];
            }

            $timeout = max(15, (int) config('dispatch.offer_timeout_seconds', 25));
            $offer = DispatchOffer::create([
                'id' => 'dsp_' . Str::lower(Str::random(12)),
                'ride_id' => $ride->id,
                'driver_id' => $candidate['id'],
                'company_id' => $ride->company_id,
                'status' => 'pending',
                'attempt' => $attempt,
                'distance_km' => $candidate['distanceKm'],
                'expires_at' => now()->addSeconds($timeout),
                'meta' => ['pickup' => $pickup, 'destination' => $ride->destination],
            ]);

            $timeline = is_array($ride->timeline) ? $ride->timeline : [];
            $timeline[] = [
                'status' => 'searching',
                'timestamp' => now()->toISOString(),
                'actor' => 'dispatch_engine',
                'note' => "Offer sent to driver {$candidate['id']} (attempt {$attempt})",
            ];
            $ride->update(['status' => 'searching', 'timeline' => $timeline]);

            return ['offer' => $offer->fresh(), 'candidate' => $candidate, 'noDriver' => false];
        });

        if ($result['offer']) {
            $this->publishOffer($result['offer'], $result['candidate']);
            return $result['offer'];
        }

        if ($result['noDriver']) {
            $this->publishNoDriver($rideId);
        }

        return null;
    }

    public function accept(string $rideId, Driver $driver): array
    {
        $result = DB::transaction(function () use ($rideId, $driver) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                return ['ok' => false, 'status' => 404, 'message' => 'Ride not found.'];
            }

            $offer = DispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->orderByDesc('created_at')
                ->first();
            if (! $offer) {
                return ['ok' => false, 'status' => 409, 'message' => 'No pending offer for this ride.'];
            }
            if ($offer->expires_at && $offer->expires_at->isPast()) {
                $offer->update(['status' => 'expired', 'responded_at' => now()]);
                return [
                    'ok' => false,
                    'status' => 410,
                    'message' => 'Offer expired.',
                    'retryAttempt' => (int) $offer->attempt + 1,
                ];
            }
            if (! in_array($ride->status, ['pending', 'searching'], true) || ($ride->driver_id && $ride->driver_id !== $driver->id)) {
                return ['ok' => false, 'status' => 409, 'message' => 'Ride is no longer available.'];
            }

            $lockedDriver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = Ride::where('driver_id', $lockedDriver->id)
                ->whereIn('status', ['accepted', 'in_progress'])
                ->where('id', '!=', $ride->id)
                ->lockForUpdate()
                ->exists();
            if ($activeTrip || $lockedDriver->active_trip_id || $lockedDriver->verification_status !== 'approved'
                || $lockedDriver->availability !== 'online' || $lockedDriver->connection_status !== 'connected'
                || ! $this->walletEligible($lockedDriver)) {
                $offer->update([
                    'status' => 'rejected',
                    'responded_at' => now(),
                    'meta' => array_merge((array) $offer->meta, ['reason' => 'driver_unavailable']),
                ]);
                return [
                    'ok' => false,
                    'status' => 409,
                    'message' => 'Driver is no longer eligible for dispatch.',
                    'retryAttempt' => (int) $offer->attempt + 1,
                ];
            }

            $now = now();
            $offer->update(['status' => 'accepted', 'responded_at' => $now]);
            DispatchOffer::where('ride_id', $rideId)
                ->where('id', '!=', $offer->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => $now]);

            $timeline = is_array($ride->timeline) ? $ride->timeline : [];
            $timeline[] = [
                'status' => 'accepted',
                'timestamp' => $now->toISOString(),
                'actor' => $lockedDriver->name ?: $lockedDriver->id,
                'note' => 'Driver accepted dispatch offer',
            ];
            $ride->fill([
                'driver_id' => $lockedDriver->id,
                'driver_name' => $lockedDriver->name ?: trim(($lockedDriver->first_name ?? '') . ' ' . ($lockedDriver->last_name ?? '')),
                'driver_phone' => $lockedDriver->phone,
                'driver_plate' => $lockedDriver->plate_number,
                'status' => 'accepted',
                'timeline' => $timeline,
            ])->save();

            $lockedDriver->update([
                'active_trip_id' => $ride->id,
                'availability' => 'busy',
                'offline_reason' => null,
            ]);

            return [
                'ok' => true,
                'status' => 200,
                'ride' => $ride->fresh(),
                'offer' => $offer->fresh(),
                'retryAttempt' => null,
            ];
        });

        if (($result['retryAttempt'] ?? null) && $result['ok'] !== true) {
            $this->dispatchRide($rideId, (int) $result['retryAttempt']);
        }

        if ($result['ok'] === true) {
            $payload = [
                'rideId' => $rideId,
                'offerId' => $result['offer']->id,
                'driverId' => $result['ride']->driver_id,
                'status' => 'accepted',
            ];
            $this->publish($this->ably->prefix() . ':dispatch', 'trip.accepted', $payload + ['ride' => $result['ride']->toApiArray()]);
            $this->publish($this->ably->prefix() . ':driver:' . $result['ride']->driver_id, 'trip.assigned', $payload);
            $this->publish($this->ably->prefix() . ':drivers', 'trip.assigned', $payload);
            return [
                'ok' => true,
                'status' => 200,
                'ride' => $result['ride']->toApiArray(),
                'offer' => $result['offer']->toArray(),
            ];
        }

        unset($result['retryAttempt']);
        return $result;
    }

    public function reject(string $rideId, Driver $driver, ?string $reason = null): array
    {
        $result = DB::transaction(function () use ($rideId, $driver, $reason) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                return ['ok' => false, 'status' => 404, 'message' => 'Ride not found.'];
            }
            $offer = DispatchOffer::where('ride_id', $rideId)
                ->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->orderByDesc('created_at')
                ->first();
            if (! $offer) {
                return ['ok' => false, 'status' => 409, 'message' => 'No pending offer for this ride.'];
            }
            $offer->update([
                'status' => 'rejected',
                'responded_at' => now(),
                'meta' => array_merge((array) $offer->meta, ['reason' => $reason]),
            ]);

            return [
                'ok' => true,
                'status' => 200,
                'offer' => $offer->fresh(),
                'retryAttempt' => in_array($ride->status, ['pending', 'searching'], true) ? (int) $offer->attempt + 1 : null,
            ];
        });

        $this->publish($this->ably->prefix() . ':dispatch', 'trip.rejected', [
            'rideId' => $rideId,
            'driverId' => $driver->id,
            'offerId' => $result['offer']->id ?? null,
            'reason' => $reason,
        ]);

        if ($result['retryAttempt'] ?? null) {
            $this->dispatchRide($rideId, (int) $result['retryAttempt']);
        }

        unset($result['offer'], $result['retryAttempt']);
        return $result;
    }

    public function expirePending(): int
    {
        $expired = 0;
        $offerIds = DispatchOffer::where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->limit(50)
            ->pluck('id');

        foreach ($offerIds as $offerId) {
            $result = DB::transaction(function () use ($offerId) {
                $offer = DispatchOffer::where('id', $offerId)->where('status', 'pending')->lockForUpdate()->first();
                if (! $offer || ! $offer->expires_at || ! $offer->expires_at->isPast()) {
                    return null;
                }
                $ride = Ride::where('id', $offer->ride_id)->lockForUpdate()->first();
                $offer->update(['status' => 'expired', 'responded_at' => now()]);
                return [
                    'rideId' => $offer->ride_id,
                    'driverId' => $offer->driver_id,
                    'offerId' => $offer->id,
                    'attempt' => (int) $offer->attempt,
                    'retry' => $ride && in_array($ride->status, ['pending', 'searching'], true),
                ];
            });

            if (! $result) {
                continue;
            }

            $expired++;
            $this->publish($this->ably->prefix() . ':dispatch', 'trip.expired', [
                'rideId' => $result['rideId'],
                'driverId' => $result['driverId'],
                'offerId' => $result['offerId'],
            ]);
            if ($result['retry']) {
                $this->dispatchRide($result['rideId'], $result['attempt'] + 1);
            }
        }

        return $expired;
    }

    public function cancelRide(string $rideId, string $reason, string $actor): array
    {
        $result = DB::transaction(function () use ($rideId, $reason, $actor) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                return ['ok' => false, 'status' => 404, 'message' => 'Ride not found.'];
            }
            if (in_array($ride->status, ['completed', 'cancelled'], true)) {
                return ['ok' => false, 'status' => 409, 'message' => 'Ride cannot be cancelled in its current state.', 'ride' => $ride];
            }

            $driverId = $ride->driver_id;
            $timeline = is_array($ride->timeline) ? $ride->timeline : [];
            $timeline[] = [
                'status' => 'cancelled',
                'timestamp' => now()->toISOString(),
                'actor' => $actor,
                'note' => $reason,
            ];
            $ride->update(['status' => 'cancelled', 'timeline' => $timeline]);
            DispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => now()]);

            if ($driverId) {
                $driver = Driver::where('id', $driverId)->lockForUpdate()->first();
                if ($driver && $driver->active_trip_id === $ride->id) {
                    $driver->active_trip_id = null;
                    $driver->availability = $driver->offline_reason === 'manual' ? 'offline' : 'online';
                    $driver->connection_status = $driver->offline_reason === 'manual' ? 'disconnected' : 'connected';
                    $driver->save();
                }
            }

            return ['ok' => true, 'status' => 200, 'ride' => $ride->fresh(), 'driverId' => $driverId];
        });

        if ($result['ok']) {
            $payload = ['rideId' => $rideId, 'status' => 'cancelled', 'reason' => $reason];
            if ($result['driverId']) {
                $payload['driverId'] = $result['driverId'];
            }
            $this->publish($this->ably->prefix() . ':dispatch', 'trip.cancelled', $payload);
            if ($result['driverId']) {
                $this->publish($this->ably->prefix() . ':driver:' . $result['driverId'], 'trip.cancelled', $payload);
            }
        }

        return $result;
    }

    public function retryRide(string $rideId, string $actor): array
    {
        $result = DB::transaction(function () use ($rideId, $actor) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                return ['ok' => false, 'status' => 404, 'message' => 'Ride not found.'];
            }
            if (in_array($ride->status, ['completed', 'cancelled', 'in_progress'], true)) {
                return ['ok' => false, 'status' => 409, 'message' => 'Ride cannot be retried in its current state.', 'ride' => $ride];
            }

            $driverId = $ride->driver_id;
            if ($driverId) {
                $driver = Driver::where('id', $driverId)->lockForUpdate()->first();
                if ($driver && $driver->active_trip_id === $ride->id) {
                    $driver->active_trip_id = null;
                    $driver->availability = 'online';
                    $driver->connection_status = 'connected';
                    $driver->offline_reason = null;
                    $driver->save();
                }
            }

            DispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => now()]);
            $timeline = is_array($ride->timeline) ? $ride->timeline : [];
            $timeline[] = [
                'status' => 'searching',
                'timestamp' => now()->toISOString(),
                'actor' => $actor,
                'note' => 'Dispatcher retried driver search',
            ];
            $ride->fill([
                'status' => 'searching',
                'driver_id' => null,
                'driver_name' => null,
                'driver_phone' => null,
                'driver_plate' => null,
                'timeline' => $timeline,
            ])->save();

            return ['ok' => true, 'status' => 200, 'ride' => $ride->fresh()];
        });

        if ($result['ok']) {
            $this->dispatchRide($rideId, 1);
        }
        return $result;
    }

    public function eligibleForPickup(?string $companyId, float $lat, float $lng, float $radiusKm): array
    {
        return $this->eligibleDrivers(null, $lat, $lng, $radiusKm, $companyId);
    }

    private function eligibleDrivers(?Ride $ride, float $lat, float $lng, float $radiusKm, ?string $companyId = null): array
    {
        $companyId = $companyId ?? $ride?->company_id;
        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $settings = WalletSetting::where('company_id', $companyId)->first()
            ?? WalletSetting::whereNull('company_id')->first();
        $walletEnabled = (bool) ($settings->wallet_enabled ?? true);
        $minimumWallet = (float) ($settings->minimum_trip_wallet_balance ?? 200);

        $drivers = Driver::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where('verification_status', 'approved')
            ->where('availability', 'online')
            ->where('connection_status', 'connected')
            ->where(function ($q) {
                $q->whereNull('active_trip_id')->orWhere('active_trip_id', '');
            })
            ->lockForUpdate()
            ->get();

        $eligible = [];
        foreach ($drivers as $driver) {
            $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
            if (! $lastSeen instanceof Carbon || $lastSeen->lt(now()->subSeconds($staleAfter))) {
                continue;
            }

            $location = is_array($driver->location) ? $driver->location : [];
            $driverLat = isset($location['lat']) ? (float) $location['lat'] : null;
            $driverLng = isset($location['lng']) ? (float) $location['lng'] : null;
            if ($driverLat === null || $driverLng === null || ! $this->validCoordinate($driverLat, $driverLng)) {
                continue;
            }

            $wallet = DriverWallet::where('driver_id', $driver->id)->first();
            $walletBalance = (float) ($wallet?->available_balance ?? $driver->wallet_balance ?? 0);
            if ($walletEnabled && $walletBalance < $minimumWallet) {
                continue;
            }

            $distanceKm = $this->distanceKm($lat, $lng, $driverLat, $driverLng);
            if ($distanceKm > $radiusKm) {
                continue;
            }

            $eligible[] = [
                'id' => $driver->id,
                'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
                'phone' => $driver->phone,
                'availability' => 'online',
                'vehicleType' => $driver->vehicle_type,
                'vehicleModel' => $driver->vehicle_model,
                'plateNumber' => $driver->plate_number,
                'location' => ['lat' => $driverLat, 'lng' => $driverLng],
                'distanceKm' => round($distanceKm, 2),
                'etaMin' => max(2, (int) ceil(($distanceKm / 24) * 60)),
                'walletBalance' => $walletBalance,
                'lastSeenAt' => $lastSeen->toISOString(),
            ];
        }

        usort($eligible, fn ($a, $b) => $a['distanceKm'] <=> $b['distanceKm']);
        return $eligible;
    }

    private function publishOffer(DispatchOffer $offer, array $candidate): void
    {
        $ride = Ride::findOrFail($offer->ride_id);
        $payload = [
            'type' => 'trip_request',
            'offerId' => $offer->id,
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'attempt' => $offer->attempt,
            'expiresAt' => optional($offer->expires_at)->toISOString(),
            'distanceToPickupKm' => $candidate['distanceKm'],
            'pickup' => $ride->pickup,
            'destination' => $ride->destination,
            'passenger' => ['name' => $ride->passenger_name, 'phone' => $ride->passenger_phone],
            'fareAmount' => $ride->fare_amount,
            'currency' => $ride->currency ?: 'ETB',
            'paymentMethod' => $ride->payment_method,
        ];
        $this->publish($this->ably->prefix() . ':driver:' . $offer->driver_id, 'trip.requested', $payload);
        $this->publish($this->ably->prefix() . ':dispatch', 'trip.requested', $payload + ['driverId' => $offer->driver_id]);
    }

    private function publishNoDriver(string $rideId): void
    {
        $this->publish($this->ably->prefix() . ':dispatch', 'dispatch.no_driver', [
            'rideId' => $rideId,
            'status' => 'searching',
            'reason' => 'no_eligible_driver',
        ]);
    }

    private function publish(string $channel, string $event, array $payload): void
    {
        try {
            if (! $this->ably->publish($channel, $event, $payload)) {
                logger()->warning('Ably dispatch event was not published.', [
                    'channel' => $channel,
                    'event' => $event,
                    'rideId' => $payload['rideId'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function validCoordinate(float $lat, float $lng): bool
    {
        return $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180;
    }

    private function walletEligible(Driver $driver): bool
    {
        $settings = WalletSetting::where('company_id', $driver->company_id)->first()
            ?? WalletSetting::whereNull('company_id')->first();
        if (! (bool) ($settings->wallet_enabled ?? true)) {
            return true;
        }
        $wallet = DriverWallet::where('driver_id', $driver->id)->first();
        $balance = (float) ($wallet?->available_balance ?? $driver->wallet_balance ?? 0);
        return $balance >= (float) ($settings->minimum_trip_wallet_balance ?? 200);
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $toRad = static fn (float $deg): float => $deg * M_PI / 180;
        $dLat = $toRad($lat2 - $lat1);
        $dLng = $toRad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos($toRad($lat1)) * cos($toRad($lat2)) * sin($dLng / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
