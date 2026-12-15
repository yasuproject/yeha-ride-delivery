<?php

namespace App\Services;

use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\Company;
use App\Services\AblyService;
use App\Services\FareCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DispatchOfferService
{
    protected AblyService $ably;

    public function __construct(AblyService $ably)
    {
        $this->ably = $ably;
    }

    public function offerNext(Ride $ride): void
    {
        $attempt = DispatchOffer::where('ride_id', $ride->id)->max('attempt') ?? 0;
        $attempt++;

        $excludedDriverIds = DispatchOffer::where('ride_id', $ride->id)->pluck('driver_id')->toArray();

        $eligibleDrivers = Driver::where('company_id', $ride->company_id)
            ->where('availability', 'online')
            ->whereNull('active_trip_id')
            ->whereNotIn('id', $excludedDriverIds)
            ->whereNotNull('location')
            ->where('last_location_at', '>=', now()->subSeconds(config('services.ably.stale_timeout_seconds', 180)))
            ->get();

        $candidates = $eligibleDrivers->filter(function ($driver) use ($ride) {
            $loc = $driver->location;
            if (!isset($loc['lat'], $loc['lng'])) return false;
            return true;
        })->map(function ($driver) use ($ride) {
            $dist = FareCalculator::straightLineKm(
                $driver->location['lat'], $driver->location['lng'],
                $ride->pickup['lat'], $ride->pickup['lng']
            );
            return ['driver' => $driver, 'distance' => $dist];
        })->sortBy('distance')->take(5);

        if ($candidates->isEmpty()) {
            return;
        }

        $candidate = $candidates->first();
        $driver = $candidate['driver'];

        $offerId = 'off_' . Str::lower(Str::random(12));
        $expiry = now()->addSeconds(30);

        DispatchOffer::create([
            'id' => $offerId,
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'company_id' => $ride->company_id,
            'status' => 'pending',
            'attempt' => $attempt,
            'distance_km' => $candidate['distance'],
            'expires_at' => $expiry,
        ]);

        $payload = [
            'rideId' => $ride->id,
            'ride' => $ride->toApiArray(),
            'distanceToPickupKm' => round($candidate['distance'], 2),
            'expiresAt' => $expiry->toIso8601String(),
            'fareAmount' => $ride->fare_amount,
            'paymentMethod' => $ride->payment_method,
        ];

        $this->ably->publish('driver:' . $driver->id, 'trip.requested', $payload);
    }
}
