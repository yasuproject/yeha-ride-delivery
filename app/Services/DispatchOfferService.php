<?php

namespace App\Services;

use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\Ride;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Nearby-driver dispatch for Dispatch Center bookings (and any ride that
 * lands in `searching` status with a pickup location).
 *
 * Flow: booking created -> the API returns the eligible online driver list
 * (same company, fresh location, no active trip, no earlier offer, matching
 * service type, wallet balance above the trip minimum, within the configured
 * radius) and the dispatcher picks who receives the request — one driver,
 * several, or all of them ("send all"). Each pick persists a `pending`
 * DispatchOffer, alerts the driver app on Ably `trip.requested` (prefixed
 * per-driver channel) plus an FCM push fallback, and broadcasts
 * `dispatch.offered` to the dashboard. First accept wins — every other
 * pending offer for the ride is cancelled and its app alert is told to stop.
 * offerNext() stays for the legacy automatic cascade (scheduler sweep and
 * reject fall-through).
 * expireStaleOffers() is the scheduler sweep that keeps things moving even
 * when an offered driver simply ignores the alert.
 */
class DispatchOfferService
{
    public const STAGE_SEQUENCE = [
        ['stage' => 'radius_1km', 'radius_km' => 1.0, 'seconds' => 10],
        ['stage' => 'radius_3km', 'radius_km' => 3.0, 'seconds' => 10],
        ['stage' => 'radius_5km', 'radius_km' => 5.0, 'seconds' => 10],
        ['stage' => 'all_online', 'radius_km' => null, 'seconds' => null],
    ];

    protected AblyService $ably;
    protected FcmService $fcm;
    protected WalletService $walletService;

    public function __construct(AblyService $ably, FcmService $fcm, WalletService $walletService)
    {
        $this->ably = $ably;
        $this->fcm = $fcm;
        $this->walletService = $walletService;
    }

    public function dispatchState(Ride $ride): array
    {
        $stage = $this->normalizeStage((string) ($ride->dispatch_stage ?? ''));
        if ($stage === null && $ride->status === 'searching') $stage = 'radius_1km';
        $expiresAt = $ride->dispatch_stage_expires_at;
        $secondsRemaining = ($expiresAt && in_array($stage, ['radius_1km','radius_3km','radius_5km'], true))
            ? max(0, (int) now()->diffInSeconds($expiresAt, false)) : null;
        $def = $stage ? $this->stageDef($stage) : null;
        $radiusKm = $ride->dispatch_radius_km !== null ? (float) $ride->dispatch_radius_km : ($def['radius_km'] ?? null);
        return [
            'stage' => $stage,
            'radiusKm' => $radiusKm,
            'stageExpiresAt' => $expiresAt?->toIso8601String(),
            'secondsRemaining' => $secondsRemaining,
            'startedAt' => $ride->dispatch_search_started_at?->toIso8601String(),
            'label' => $this->stageLabel($stage),
            'manualOnly' => $stage === 'all_online',
            'stages' => array_map(fn($s) => [
                'stage'=>$s['stage'],'radiusKm'=>$s['radius_km'],'seconds'=>$s['seconds'],
                'active'=>$s['stage']===$stage,'completed'=>$this->stageRank($s['stage']) < $this->stageRank($stage),
            ], self::STAGE_SEQUENCE),
        ];
    }
    protected function stageDef(string $stage): array { foreach(self::STAGE_SEQUENCE as $d){ if($d['stage']===$stage) return $d; } return self::STAGE_SEQUENCE[0]; }
    protected function normalizeStage(string $stage): ?string { foreach(self::STAGE_SEQUENCE as $d){ if($d['stage']===$stage) return $stage; } return null; }
    protected function nextStage(string $stage): string { $order=array_column(self::STAGE_SEQUENCE,'stage'); $idx=array_search($stage,$order,true); if($idx===false) return 'radius_1km'; return $order[min($idx+1,count($order)-1)]; }
    protected function stageRank(?string $stage): int { $order=array_column(self::STAGE_SEQUENCE,'stage'); $idx=$stage?array_search($stage,$order,true):false; return $idx===false?-1:(int)$idx; }
    protected function stageLabel(?string $stage): string { return match($stage){'radius_1km'=>'Searching within 1 km','radius_3km'=>'Searching within 3 km','radius_5km'=>'Searching within 5 km','all_online'=>'All online drivers - manual dispatch available',default=>'Dispatch search'}; }
    protected function publishStageChanged(Ride $ride): void { try { $prefix=$this->ably->prefix(); $payload=['rideId'=>$ride->id,'reference'=>$ride->reference,'status'=>$ride->status,'dispatch'=>$this->dispatchState($ride)]; $this->ably->publish($prefix.':drivers','dispatch.stage.changed',$payload); $this->ably->publish($prefix.':drivers','DispatchSearchStageChanged',$payload); } catch (Throwable $e) { report($e); } }

    public function advanceDispatchSearch(Ride $ride, bool $forceBroadcast = false): array
    {
        $rideId = $ride->id;
        $result = ['rideId'=>$rideId,'changed'=>false,'offers'=>[]];
        if ($ride->status !== 'searching') return $result;
        $locked = DB::transaction(fn() => Ride::where('id',$rideId)->lockForUpdate()->first());
        if (! $locked || $locked->status !== 'searching' || ! empty($locked->driver_id)) return $result;
        $now = now();
        $stage = $this->normalizeStage((string)($locked->dispatch_stage ?? ''));
        $startedAt = $locked->dispatch_search_started_at ?: $now;
        $expiresAt = $locked->dispatch_stage_expires_at;
        $changed = false;
        if ($stage === null) { $stage='radius_1km'; $expiresAt=$now->copy()->addSeconds(10); $changed=true; }
        while (in_array($stage,['radius_1km','radius_3km','radius_5km'],true) && $expiresAt && $expiresAt->lte($now)) {
            $stage = $this->nextStage($stage);
            $expiresAt = $stage === 'all_online' ? null : $now->copy()->addSeconds(10);
            $changed = true;
        }
        $def=$this->stageDef($stage); $radius=$def['radius_km'];
        $updates=[];
        if (! $locked->dispatch_search_started_at) $updates['dispatch_search_started_at']=$startedAt;
        if ($locked->dispatch_stage !== $stage) $updates['dispatch_stage']=$stage;
        $oldRadius = $locked->dispatch_radius_km !== null ? (float)$locked->dispatch_radius_km : null;
        $newRadius = $radius !== null ? (float)$radius : null;
        if ($oldRadius !== $newRadius) $updates['dispatch_radius_km']=$radius;
        $oldExp=$locked->dispatch_stage_expires_at?->toIso8601String(); $newExp=$expiresAt?->toIso8601String();
        if ($oldExp !== $newExp) $updates['dispatch_stage_expires_at']=$expiresAt;
        if ($updates) { $locked->fill($updates); $locked->save(); $changed=true; }
        $fresh=$locked->fresh() ?? $locked;
        $state=$this->dispatchState($fresh);
        $result['changed']=$changed; $result['dispatch']=$state;
        if (in_array($fresh->dispatch_stage,['radius_1km','radius_3km','radius_5km'],true)) {
            $ids = array_values(array_map(fn($e)=>$e['driver']->id, $this->eligibleDrivers($fresh, $state['radiusKm'])));
            if ($ids) { $outcome=$this->offerToDrivers($fresh,$ids,$fresh->dispatch_stage,$state['radiusKm'],false); $result['offers']=$outcome['offers'] ?? []; }
        }
        if ($changed || $forceBroadcast) $this->publishStageChanged($fresh->fresh() ?? $fresh);
        $result['dispatch']=$this->dispatchState($fresh->fresh() ?? $fresh);
        return $result;
    }


    /**
     * Offer the ride to the nearest eligible driver (automatic cascade).
     *
     * @return array<string,mixed> dispatch outcome:
     *   status: 'offered' | 'no_driver' | 'max_attempts' | 'not_searching'
     *   plus driverId/driverName/distanceKm/expiresAt when offered.
     */
    public function offerNext(Ride $ride): array
    {
        if ($ride->status !== 'searching') {
            return ['status' => 'not_searching', 'rideId' => $ride->id];
        }
        $this->advanceDispatchSearch($ride);
        $ride = $ride->fresh() ?? $ride;
        $state = $this->dispatchState($ride);
        $maxAttempts = max(1, (int) config('services.dispatch.max_attempts', 200));
        $exhausted = DispatchOffer::where('ride_id', $ride->id)->count() >= $maxAttempts;
        if ($exhausted) {
            return ['status' => 'max_attempts', 'rideId' => $ride->id, 'attempts' => $maxAttempts, 'dispatch' => $state];
        }
        $candidate = $this->nearestDriver($ride, ($state['stage'] === 'all_online') ? null : ($state['radiusKm'] ?? null));
        if (! $candidate) {
            return ['status' => 'no_driver', 'rideId' => $ride->id, 'dispatch' => $state];
        }
        $outcome = $this->offerToDriver($ride, $candidate['driver'], $candidate['distance'], $state['stage'] ?? null, $state['radiusKm'] ?? null);
        $outcome['dispatch'] = $this->dispatchState($ride->fresh() ?? $ride);
        return $outcome;
    }

    /**
     * All eligible online drivers for this ride, nearest first. Used by the
     * Dispatch Center driver-picker dialog; drivers who already received an
     * offer for this ride are excluded so the dispatcher can't double-send.
     *
     * @return array<int, array{driver: Driver, distance: float}>
     */
    public function eligibleDrivers(Ride $ride, ?float $radiusKm = null): array
    {
        $pickup = $ride->pickup;
        if (! is_array($pickup) || ! isset($pickup['lat'], $pickup['lng'])) {
            return [];
        }
        $staleSeconds = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
        $excludedDriverIds = DispatchOffer::where('ride_id', $ride->id)->pluck('driver_id')->toArray();
        $query = Driver::query()
            ->select(['id','name','phone','plate_number','company_id','availability','active_trip_id','location','last_location_at','last_heartbeat_at','verification_status','wallet_balance','service_types'])
            ->where('company_id', $ride->company_id)
            ->where('availability', 'online')
            ->whereNull('active_trip_id')
            ->whereNotNull('location')
            ->whereNotNull('last_location_at')
            ->where('last_location_at', '>=', now()->subSeconds($staleSeconds))
            ->when($excludedDriverIds, fn (Builder $q) => $q->whereNotIn('id', $excludedDriverIds));
        $settings = $this->walletService->settingsFor($ride->company_id);
        if ($settings->wallet_enabled) {
            $query->where('wallet_balance', '>=', (float) $settings->minimum_trip_wallet_balance);
        }
        $driveType = (string) ($ride->drive_type ?? 'ride');
        $useRadius = $radiusKm !== null && $radiusKm > 0;
        return $query->get()
            ->filter(function (Driver $driver) use ($pickup, $driveType, $radiusKm, $useRadius) {
                $loc = $driver->location;
                if (! is_array($loc) || ! isset($loc['lat'], $loc['lng'])) return false;
                if ($driver->verification_status && $driver->verification_status !== 'approved') return false;
                if (! $this->driverServes($driver, $driveType)) return false;
                $dist = FareCalculator::straightLineKm(['lat' => (float) $loc['lat'], 'lng' => (float) $loc['lng']], $pickup);
                return ! $useRadius || $dist <= (float) $radiusKm;
            })
            ->map(fn (Driver $driver) => [
                'driver' => $driver,
                'distance' => FareCalculator::straightLineKm(['lat' => (float) $driver->location['lat'], 'lng' => (float) $driver->location['lng']], $pickup),
            ])
            ->sortBy('distance')->values()->all();
    }

    /**
     * Send the request to specific drivers picked by the dispatcher (one or
     * more). Drivers already offered this ride are skipped; drivers outside
     * the eligible set are skipped too. Returns the dispatcher's dialog data.
     *
     * @param  array<int,string>  $driverIds
     * @return array<string,mixed>
     */
    public function offerToDrivers(Ride $ride, array $driverIds, ?string $stage = null, ?float $radiusKm = null, bool $advanceSearch = true): array
    {
        if ($ride->status !== 'searching') {
            return ['status' => 'not_searching', 'rideId' => $ride->id, 'offers' => []];
        }

        if ($advanceSearch) { $this->advanceDispatchSearch($ride); $ride = $ride->fresh() ?? $ride; }
        $state = $this->dispatchState($ride); $stage = $stage ?? ($state['stage'] ?? null); $radiusKm = $radiusKm ?? ($state['radiusKm'] ?? null);
        $eligible = $this->eligibleDrivers($ride, $radiusKm);
        $byId = [];
        foreach ($eligible as $entry) {
            $byId[$entry['driver']->id] = $entry;
        }

        $offers = [];
        $skipped = [];
        foreach (array_values(array_unique(array_filter($driverIds))) as $driverId) {
            if (! isset($byId[$driverId])) {
                $skipped[] = $driverId;
                continue;
            }
            try {
                $outcome = $this->offerToDriver($ride, $byId[$driverId]['driver'], $byId[$driverId]['distance'], $stage, $radiusKm);
                if ($outcome['status'] === 'offered') {
                    $offers[] = $outcome;
                } else {
                    $skipped[] = $driverId;
                }
            } catch (Throwable $e) {
                report($e);
                $skipped[] = $driverId;
            }
        }

        return [
            'status' => $offers !== [] ? 'offered' : 'no_driver',
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'offers' => $offers,
            'skipped' => array_values(array_unique($skipped)),
            'dispatch' => $this->dispatchState($ride->fresh() ?? $ride),
        ];
    }

    /**
     * Send the request to every eligible online driver near the pickup.
     *
     * @return array<string,mixed>
     */
    public function offerToAll(Ride $ride): array
    {
        if ($ride->status !== 'searching') {
            return ['status' => 'not_searching', 'rideId' => $ride->id, 'offers' => []];
        }
        $this->advanceDispatchSearch($ride);
        $ride = $ride->fresh() ?? $ride;
        $state = $this->dispatchState($ride);
        $radius = ($state['stage'] === 'all_online') ? null : ($state['radiusKm'] ?? null);
        $ids = array_map(fn ($e) => $e['driver']->id, $this->eligibleDrivers($ride, $radius));
        $outcome = $this->offerToDrivers($ride, $ids, $state['stage'] ?? null, $radius, false);
        $outcome['dispatch'] = $this->dispatchState($ride->fresh() ?? $ride);
        return $outcome;
    }

    /**
     * Create a pending offer for one driver and alert their app (Ably +
     * FCM + in-app notification + dashboard broadcast).
     *
     * @return array<string,mixed>
     */
    public function offerToDriver(Ride $ride, Driver $driver, ?float $distanceKm = null, ?string $stage = null, ?float $radiusKm = null): array
    {
        if ($ride->status !== 'searching') {
            return ['status' => 'not_searching', 'rideId' => $ride->id];
        }
        $existing = DispatchOffer::where('ride_id', $ride->id)->where('driver_id', $driver->id)->first();
        if ($existing) {
            return ['status' => 'already_offered', 'rideId' => $ride->id, 'driverId' => $driver->id, 'offerId' => $existing->id];
        }

        $offerId = 'off_' . Str::lower(Str::random(12));
        $expiry = now()->addSeconds((int) config('services.dispatch.offer_expiry_seconds', 90));
        $distanceKm = round($distanceKm ?? $this->distanceToPickup($driver, $ride), 2);

        $offer = DispatchOffer::create([
            'id' => $offerId,
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'company_id' => $ride->company_id,
            'status' => 'pending',
            'attempt' => (int) (DispatchOffer::where('ride_id', $ride->id)->max('attempt') ?? 0) + 1,
            'distance_km' => $distanceKm,
            'expires_at' => $expiry,
            'meta' => array_filter(['stage' => $stage, 'radius_km' => $radiusKm]),
        ]);

        $payload = $this->offerPayload($ride->fresh() ?? $ride, $offer, $distanceKm);

        // Realtime and push are independent delivery paths. An Ably outage
        // must never prevent FCM from notifying a driver whose app is closed.
        try {
            $prefix = $this->ably->prefix();
            $this->ably->publish($prefix . ':driver:' . $driver->id, 'trip.requested', $payload);
        } catch (Throwable $e) {
            report($e);
        }

        // Persist the in-app notification and send FCM regardless of Ably state.
        $this->notifyDriverOffer($driver, $ride, $offer);

        try {
            $prefix = $this->ably->prefix();
            $this->ably->publish($prefix . ':drivers', 'dispatch.offered', [
                'rideId' => $ride->id,
                'reference' => $ride->reference,
                'driverId' => $driver->id,
                'driverName' => $driver->name,
                'offerId' => $offer->id,
                'attempt' => $offer->attempt,
                'distanceToPickupKm' => $distanceKm,
                'expiresAt' => $expiry->toIso8601String(),
                'stage' => $stage,
                'radiusKm' => $radiusKm,
            ]);
            $this->ably->publish($prefix . ':drivers', 'DriverRequestSent', [
                'rideId'=>$ride->id,'reference'=>$ride->reference,'driverId'=>$driver->id,'driverName'=>$driver->name,'offerId'=>$offer->id,'stage'=>$stage,'radiusKm'=>$radiusKm,'expiresAt'=>$expiry->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return [
            'status' => 'offered',
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'offerId' => $offer->id,
            'driverId' => $driver->id,
            'driverName' => $driver->name,
            'distanceToPickupKm' => $distanceKm,
            'expiresAt' => $expiry->toIso8601String(),
            'attempt' => $offer->attempt,
        ];
    }

    /**
     * Stop a losing driver's alert when a trip gets assigned or cancelled:
     * Ably for live apps plus data-only FCM for background/terminated apps.
     */
    /**
     * Cancel all pending-offer driver alerts for a ride (dispatcher cancel).
     */
    public function notifyRideCancelled(Ride $ride, string $reason = 'ride_cancelled'): void
    {
        $driverIds = DispatchOffer::where('ride_id', $ride->id)
            ->whereIn('status', ['pending', 'expired', 'cancelled'])
            ->pluck('driver_id')->unique()->all();
        foreach ($driverIds as $driverId) {
            $driver = Driver::find($driverId);
            if ($driver) {
                $this->notifyDriverOfferCancelled($driver, $ride, $reason);
            }
        }
    }

    public function notifyDriverOfferCancelled(Driver $driver, Ride $ride, string $reason = 'trip_assigned'): void
    {
        try {
            $prefix = $this->ably->prefix();
            $this->ably->publish($prefix . ':driver:' . $driver->id, 'trip.cancelled', [
                'rideId' => $ride->id,
                'reason' => $reason,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            $this->fcm->sendToOwner('driver', $driver->id, 'Trip request cancelled', 'This trip request is no longer available.', [
                'type' => 'trip_cancelled',
                'rideId' => $ride->id,
                'reference' => $ride->reference ?? '',
                'reason' => $reason,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function distanceToPickup(Driver $driver, Ride $ride): float
    {
        $loc = $driver->location;
        $pickup = $ride->pickup;
        if (! is_array($loc) || ! isset($loc['lat'], $loc['lng']) || ! is_array($pickup) || ! isset($pickup['lat'], $pickup['lng'])) {
            return 0.0;
        }

        return FareCalculator::straightLineKm(
            ['lat' => (float) $loc['lat'], 'lng' => (float) $loc['lng']],
            $pickup
        );
    }

    /**
     * Rich `trip.requested` payload shared by the Ably push and the HTTP
     * polling fallback (GET /driver/dispatch/offers), so the Flutter app
     * renders identical offer cards either way.
     *
     * @return array<string,mixed>
     */
    public function offerPayload(Ride $ride, DispatchOffer $offer, ?float $distanceKm = null): array
    {
        $payload = [
            'rideId' => $ride->id,
            'offerId' => $offer->id,
            'ride' => $ride->toApiArray(),
            'distanceToPickupKm' => $distanceKm !== null ? round($distanceKm, 2) : round((float) $offer->distance_km, 2),
            'expiresAt' => $offer->expires_at?->toIso8601String(),
            'fareAmount' => (float) $ride->fare_amount,
            'driverEarnings' => (float) $ride->driver_earnings,
            'paymentMethod' => $ride->payment_method,
            'driveType' => $ride->drive_type ?? 'ride',
            'reference' => $ride->reference,
            'passengerName' => $ride->passenger_name,
            'passengerPhone' => $ride->passenger_phone,
            'pickup' => $ride->pickup,
            'destination' => $ride->destination,
            'dispatch' => $this->dispatchState($ride),
        ];

        if ($ride->passenger_id) {
            try {
                $passenger = $ride->passenger()->first();
                if ($passenger) {
                    $payload['passengerName'] = $passenger->name ?: $ride->passenger_name;
                    $payload['passengerPhone'] = $passenger->phone ?: $ride->passenger_phone;
                    $payload['passengerRating'] = isset($passenger->rating) ? (float) $passenger->rating : null;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $payload;
    }

    /**
     * Expire pending offers past their deadline and cascade searching rides
     * to the next driver. Safe to run every minute (scheduler) and lazily.
     *
     * @return array{expired:int, offered:int, exhausted:int}
     */
    public function expireStaleOffers(): array
    {
        $stats = ['expired' => 0, 'offered' => 0, 'exhausted' => 0, 'advanced' => 0];
        $stale = DispatchOffer::where('status', 'pending')->where('expires_at', '<', now())->get();
        foreach ($stale as $offer) {
            try {
                $updated = DispatchOffer::where('id', $offer->id)->where('status', 'pending')->update(['status' => 'expired', 'responded_at' => now()]);
                if (! $updated) continue;
                $stats['expired']++;
                try {
                    $prefix = $this->ably->prefix();
                    $this->ably->publish($prefix . ':driver:' . $offer->driver_id, 'trip.cancelled', ['rideId' => $offer->ride_id, 'reason' => 'offer_expired']);
                } catch (Throwable $e) { report($e); }
            } catch (Throwable $e) { report($e); }
        }
        $searching = Ride::where('status', 'searching')->get();
        foreach ($searching as $ride) {
            try {
                $before = $ride->dispatch_stage;
                $res = $this->advanceDispatchSearch($ride->fresh() ?? $ride);
                $after = Ride::find($ride->id);
                if (($after?->dispatch_stage) !== $before) $stats['advanced']++;
                $stats['offered'] += count($res['offers'] ?? []);
            } catch (Throwable $e) { report($e); }
        }
        return $stats;
    }

    /**
     * Nearest eligible driver for this ride, or null when nobody qualifies.
     *
     * @return array{driver: Driver, distance: float}|null
     */
    protected function nearestDriver(Ride $ride, ?float $radiusKm = null): ?array
    {
        $eligible = $this->eligibleDrivers($ride, $radiusKm);

        return $eligible[0] ?? null;
    }

    /**
     * Whether the driver offers the requested drive type. Empty service_types
     * means "all services" (historical default in the app).
     */
    protected function driverServes(Driver $driver, string $driveType): bool
    {
        $types = is_array($driver->service_types) ? $driver->service_types : [];
        if ($types === []) {
            return true;
        }
        $normalized = array_map(function ($t) {
            return $t === 'carWash' ? 'car_wash' : (string) $t;
        }, $types);
        return in_array($driveType, $normalized, true);
    }

    protected function notifyDriverOffer(Driver $driver, Ride $ride, DispatchOffer $offer): void
    {
        try {
            DriverNotification::create([
                'id' => 'ntf_' . Str::lower(Str::random(10)),
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'title' => 'New trip request',
                'body' => trim(($ride->pickup['name'] ?? 'Pickup') . ' → ' . ($ride->destination['name'] ?? 'Destination')),
                'category' => 'trip',
                'type' => 'trip_requested',
                'data' => [
                    'rideId' => $ride->id,
                    'offerId' => $offer->id,
                    'reference' => $ride->reference,
                    'distanceToPickupKm' => round((float) $offer->distance_km, 2),
                    'expiresAt' => $offer->expires_at?->toIso8601String(),
                ],
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Data-only on purpose: the Android background handler creates
            // the local heads-up notification with Accept/Reject actions.
            // Keep title/body and ride details in the data block for that path.
            $pickupName = trim((string) ($ride->pickup['name'] ?? 'Pickup'));
            $destinationName = trim((string) ($ride->destination['name'] ?? 'Destination'));
            $this->fcm->sendToOwner('driver', $driver->id, 'New trip request', 'A passenger is waiting nearby. Tap to accept or reject.', [
                'type' => 'trip_requested',
                'rideId' => $ride->id,
                'offerId' => $offer->id,
                'reference' => $ride->reference ?? '',
                'title' => 'New trip request',
                'body' => $pickupName . ' → ' . $destinationName,
                'pickupName' => $pickupName,
                'destinationName' => $destinationName,
                'passengerName' => (string) ($ride->passenger_name ?? ''),
                'fareAmount' => (string) ($ride->fare_amount ?? ''),
                'distanceToPickupKm' => (string) round((float) $offer->distance_km, 2),
                'distanceKm' => (string) ($ride->distance_km ?? ''),
                'expiresAt' => $offer->expires_at?->toIso8601String() ?? '',
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
