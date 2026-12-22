<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\FareSetting;
use App\Models\Passenger;
use App\Models\Ride;
use App\Services\AblyService;
use App\Services\FareCalculator;
use App\Services\RoutingService;
use App\Support\EthiopianPhone;
use App\Services\DispatchOfferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchController extends Controller
{
    protected DispatchOfferService $offerService;

    public function __construct(DispatchOfferService $offerService)
    {
        $this->offerService = $offerService;
    }

    public function searchPassengers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['data' => []]);
        }

        $query = Passenger::query()
            ->select(['id', 'name', 'phone', 'avatar_url', 'rating', 'total_rides', 'status'])
            ->orderByDesc('total_rides')
            ->limit(10);

        $tenantId = $this->tenantId($request);
        if ($tenantId) {
            $query->where(function ($query) use ($tenantId) {
                $query->where('company_id', $tenantId)->orWhereNull('company_id');
            });
        }

        $normalized = EthiopianPhone::normalize($q);
        $digits = preg_replace('/\D+/', '', $q) ?? '';

        if ($normalized) {
            $query->where('phone', $normalized);
        } elseif ($digits !== '') {
            $query->whereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', '') LIKE ?", ["%{$digits}%"]);
        } else {
            $query->where('name', 'like', "%{$q}%");
        }

        $passengers = $query->get()->map(function (Passenger $p) {
            $names = explode(' ', $p->name, 2);
            return [
                'id' => $p->id,
                'name' => $p->name,
                'firstName' => $names[0] ?? '',
                'lastName' => $names[1] ?? '',
                'phone' => $p->phone,
                'avatarUrl' => $p->avatar_url,
                'rating' => (float) $p->rating,
                'totalRides' => (int) $p->total_rides,
                'status' => $p->status,
            ];
        });

        return response()->json(['data' => $passengers]);
    }

    public function estimateQuote(Request $request, RoutingService $routing): JsonResponse
    {
        $data = $request->validate([
            'pickup' => ['required', 'array'],
            'pickup.lat' => ['required', 'numeric'],
            'pickup.lng' => ['required', 'numeric'],
            'destination' => ['required', 'array'],
            'destination.lat' => ['required', 'numeric'],
            'destination.lng' => ['required', 'numeric'],
            'category' => ['nullable', 'string'],
        ]);

        try {
            $route = $routing->estimate($data['pickup'], $data['destination']);

            $fareConfig = $this->resolveFareConfig($data['category'] ?? null, $this->tenantId($request));
            $breakdown = FareCalculator::breakdown($route['distanceKm'], $route['durationMin'], $fareConfig);

            return response()->json([
                'data' => [
                    'route' => $route,
                    'fare' => $breakdown,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function storeRide(Request $request, RoutingService $routing): JsonResponse
    {
        $data = $request->validate([
            'requestId' => ['required', 'string', 'max:64'],
            'firstName' => ['required', 'string', 'max:60'],
            'lastName' => ['required', 'string', 'max:60'],
            'phone' => ['required', 'string', 'max:20'],
            'pickup' => ['required', 'array'],
            'pickup.name' => ['required', 'string'],
            'pickup.lat' => ['required', 'numeric'],
            'pickup.lng' => ['required', 'numeric'],
            'destination' => ['required', 'array'],
            'destination.name' => ['required', 'string'],
            'destination.lat' => ['required', 'numeric'],
            'destination.lng' => ['required', 'numeric'],
            'category' => ['nullable', 'string'],
            'driveType' => ['nullable', 'in:ride,delivery,car_wash'],
            'paymentMethod' => ['required', 'in:cash,wallet,card'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $phone = EthiopianPhone::normalize($data['phone']);
        if (! $phone) {
            return response()->json(['message' => 'Invalid Ethiopian phone number.'], 422);
        }

        $tenantId = $this->tenantId($request);
        $fullName = trim($data['firstName'] . ' ' . $data['lastName']);

        $ride = DB::transaction(function () use ($data, $phone, $fullName, $tenantId, $routing) {
            // Check for existing ride by requestId
            $existing = Ride::where('client_request_id', $data['requestId'])->first();
            if ($existing) {
                return $existing;
            }

            // Find or create passenger
            $passenger = Passenger::where('phone', $phone)
                ->where(function($q) use ($tenantId) {
                    $q->where('company_id', $tenantId)->orWhereNull('company_id');
                })->first();

            if (! $passenger) {
                try {
                    $passenger = Passenger::create([
                        'id' => 'pas_' . Str::lower(Str::random(10)),
                        'company_id' => $tenantId ?: 'default',
                        'name' => $fullName,
                        'phone' => $phone,
                        'status' => 'active',
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Handle race condition on global unique phone
                    $passenger = Passenger::where('phone', $phone)->firstOrFail();
                }
            } else if ($passenger->name !== $fullName) {
                $passenger->name = $fullName;
                $passenger->save();
            }

            // Get fresh route and fare
            try {
                $route = $routing->estimate($data['pickup'], $data['destination']);
            } catch (\RuntimeException $e) {
                throw $e; // Caught by controller wrapper
            }
            $fareConfig = $this->resolveFareConfig($data['category'] ?? null, $tenantId);
            $breakdown = FareCalculator::breakdown($route['distanceKm'], $route['durationMin'], $fareConfig);

            $rideId = 'ride_' . round(microtime(true) * 1000) . '_' . Str::lower(Str::random(4));

            $ride = Ride::create([
                'id' => $rideId,
                'reference' => $this->generateReference(),
                'client_request_id' => $data['requestId'],
                'company_id' => $tenantId ?: 'default',
                'passenger_id' => $passenger->id,
                'passenger_name' => $fullName,
                'passenger_phone' => $phone,
                'pickup' => $data['pickup'],
                'destination' => $data['destination'],
                'distance_km' => $route['distanceKm'],
                'duration_min' => $route['durationMin'],
                'fare_category' => $fareConfig['category'] ?? 'ride_standard',
                'fare_breakdown' => $breakdown,
                'fare_amount' => $breakdown['fareAmount'],
                'commission_amount' => $breakdown['commissionAmount'],
                'driver_earnings' => $breakdown['driverEarnings'],
                'currency' => $breakdown['currency'],
                'payment_method' => $data['paymentMethod'],
                'status' => 'searching',
                'source' => 'dispatch',
                'drive_type' => $data['driveType'] ?? 'ride',
                'notes' => $data['notes'] ?? null,
                'timeline' => [
                    ['status' => 'searching', 'timestamp' => now()->toIso8601String(), 'actor' => 'dispatcher']
                ],
            ]);

            return $ride;
        });

        $isNew = (bool) ($ride->wasRecentlyCreated ?? false);
        $dispatch = null;
        if ($isNew && $ride->status === 'searching') {
            $dispatch = $this->offerService->advanceDispatchSearch($ride, true);
            $ride = $ride->fresh() ?? $ride;
        }
        $dispatchState = $this->offerService->dispatchState($ride);
        $radius = ($dispatchState['stage'] === 'all_online') ? null : ($dispatchState['radiusKm'] ?? null);
        $nearbyDrivers = $this->nearbyDriverList($ride, $radius, '', 'all');

        return response()->json([
            'data' => $ride->toApiArray(),
            'duplicate' => ! $isNew,
            'drivers' => $nearbyDrivers,
            'dispatch' => $dispatchState,
            'dispatchResult' => $dispatch,
        ], 201);
    }

    /**
     * Nearby drivers for dispatch dialog (online + on-trip) with live status/progress.
     * Supports radius_km filter (0.5,1,3,6,8 or null/all) and q search.
     */
    public function nearbyDrivers(Request $request, string $rideId): JsonResponse
    {
        $ride = Ride::where('id', $rideId)->first()
            ?? Ride::where('reference', $rideId)->first();

        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Ride not found.'], 404);
        }

        $this->offerService->advanceDispatchSearch($ride);
        $ride = $ride->fresh() ?? $ride;
        $dispatch = $this->offerService->dispatchState($ride);

        $radiusKm = $request->query('radius_km');
        $useStageDefault = ($radiusKm === null || $radiusKm === '');
        $radiusKm = ($radiusKm === null || $radiusKm === '' || $radiusKm === 'all') ? null : (float) $radiusKm;
        if ($useStageDefault && $dispatch['stage'] !== 'all_online') {
            $radiusKm = $dispatch['radiusKm'] !== null ? (float) $dispatch['radiusKm'] : $radiusKm;
        }
        $q = trim((string) $request->query('q', ''));
        $status = trim((string) $request->query('status', 'all'));

        $drivers = $this->nearbyDriverList($ride, $radiusKm, $q, $status);

        return response()->json([
            'data' => [
                'rideId' => $ride->id,
                'reference' => $ride->reference,
                'status' => $ride->status,
                'dispatch' => $dispatch,
                'radiusKm' => $radiusKm,
                'counts' => [
                    'all' => count($this->nearbyDriverList($ride, null, $q, 'all')),
                    'online' => count($this->nearbyDriverList($ride, null, $q, 'online')),
                    'on_trip' => count($this->nearbyDriverList($ride, null, $q, 'on_trip')),
                    'eligible' => count(array_filter($drivers, fn ($d) => !empty($d['eligible']))),
                ],
                'drivers' => $drivers,
            ],
        ]);
    }

    /**
     * Send the trip request to dispatcher-picked driver(s): a single driver
     * ({driverId}), several ({driverIds: [...]}), or every eligible online
     * driver ({all: true} — "send all").
     */
    public function sendOffer(Request $request, string $rideId): JsonResponse
    {
        $data = $request->validate([
            'driverId' => ['nullable', 'string'],
            'driverIds' => ['nullable', 'array'],
            'driverIds.*' => ['string'],
            'all' => ['nullable', 'boolean'],
            'radiusKm' => ['nullable'],
        ]);

        $ride = Ride::where('id', $rideId)->first()
            ?? Ride::where('reference', $rideId)->first();

        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Ride not found.'], 404);
        }

        $this->offerService->advanceDispatchSearch($ride);
        $ride = $ride->fresh() ?? $ride;
        $dispatch = $this->offerService->dispatchState($ride);
        $radius = ($dispatch['stage'] === 'all_online') ? null : ($dispatch['radiusKm'] ?? null);
        if (array_key_exists('radiusKm', $data) && $data['radiusKm'] !== null && $data['radiusKm'] !== '' && $data['radiusKm'] !== 'all') {
            $radius = (float) $data['radiusKm'];
        }

        if (! empty($data['all'])) {
            $outcome = $this->offerService->offerToDrivers($ride, array_map(fn($e) => $e['driver']->id, $this->offerService->eligibleDrivers($ride, $radius)), $dispatch['stage'] ?? null, $radius, false);
        } else {
            $ids = $data['driverIds'] ?? (isset($data['driverId']) ? [$data['driverId']] : []);
            $ids = array_values(array_filter($ids));
            if ($ids === []) {
                return response()->json(['ok' => false, 'message' => 'Pick at least one driver, or use send-all.'], 422);
            }
            $outcome = $this->offerService->offerToDrivers($ride, $ids, $dispatch['stage'] ?? null, $radius, false);
        }

        if (($outcome['status'] ?? '') === 'not_searching') {
            return response()->json(['ok' => false, 'message' => 'This ride is no longer searching for a driver.'], 409);
        }

        $outcome['dispatch'] = $this->offerService->dispatchState($ride->fresh() ?? $ride);
        return response()->json(['data' => $outcome]);
    }

    /**
     * Auto-dispatch: offer to the next nearest eligible driver (one-by-one).
     */
    public function offerNext(Request $request, string $rideId): JsonResponse
    {
        $ride = Ride::where('id', $rideId)->first()
            ?? Ride::where('reference', $rideId)->first();

        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Ride not found.'], 404);
        }

        $outcome = $this->offerService->offerNext($ride);
        if (($outcome['status'] ?? '') === 'not_searching') {
            return response()->json(['ok' => false, 'message' => 'This ride is no longer searching for a driver.'], 409);
        }

        $outcome['dispatch'] = $this->offerService->dispatchState($ride->fresh() ?? $ride);
        return response()->json(['data' => $outcome]);
    }

    /**
     * Serializable nearby-driver list for the Dispatch Center dialog.
     * Includes online (eligible) + on_trip drivers for real-time visibility.
     *
     * @return array<int, array<string,mixed>>
     */
    protected function nearbyDriverList(Ride $ride, ?float $radiusKm = null, string $q = '', string $status = 'all'): array
    {
        $pickup = is_array($ride->pickup) ? $ride->pickup : [];
        $pickupLat = isset($pickup['lat']) ? (float) $pickup['lat'] : 0.0;
        $pickupLng = isset($pickup['lng']) ? (float) $pickup['lng'] : 0.0;
        $hasPickup = abs($pickupLat) > 0.0001 && abs($pickupLng) > 0.0001;
        $pickup = ['lat' => $pickupLat, 'lng' => $pickupLng];
        $eligible = collect($this->offerService->eligibleDrivers($ride, $radiusKm))->keyBy(fn($e) => $e['driver']->id);
        $offeredIds = \App\Models\DispatchOffer::where('ride_id', $ride->id)
            ->whereIn('status', ['pending', 'accepted'])
            ->pluck('driver_id')->all();
        $offered = array_flip($offeredIds);

        $drivers = \App\Models\Driver::query()
            ->select(['id','name','phone','plate_number','rating','avatar_url','availability','verification_status','company_id','location','last_location_at','active_trip_id'])
            ->where(function ($qb) {
                $qb->whereNull('verification_status')->orWhere('verification_status', 'approved');
            })
            ->when(!empty($ride->company_id), fn($qb) => $qb->where('company_id', $ride->company_id))
            ->limit(300)
            ->get();

        $driverIds = $drivers->pluck('id')->all();
        $activeTrips = empty($driverIds) ? collect() : \App\Models\Ride::query()
            ->whereIn('driver_id', $driverIds)
            ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
            ->orderByDesc('updated_at')
            ->get()
            ->groupBy('driver_id')
            ->map(fn($g) => $g->first());

        $q = trim((string) $q);
        $status = in_array($status, ['all', 'online', 'on_trip', 'offline'], true) ? $status : 'all';
        $bounds = null;
        if ($hasPickup && $radiusKm !== null && $radiusKm > 0) {
            $latDelta = $radiusKm / 111.0;
            $lngDelta = $radiusKm / (111.0 * max(0.2, abs(cos(deg2rad((float) $pickup['lat'])))));
            $bounds = [
                'minLat' => ((float) $pickup['lat']) - $latDelta,
                'maxLat' => ((float) $pickup['lat']) + $latDelta,
                'minLng' => ((float) $pickup['lng']) - $lngDelta,
                'maxLng' => ((float) $pickup['lng']) + $lngDelta,
            ];
        }

        $items = [];
        foreach ($drivers as $driver) {
            $loc = is_array($driver->location) ? $driver->location : [];
            $dlat = isset($loc['lat']) ? (float) $loc['lat'] : null;
            $dlng = isset($loc['lng']) ? (float) $loc['lng'] : null;
            if ($bounds !== null && $dlat !== null && $dlng !== null) {
                if ($dlat < $bounds['minLat'] || $dlat > $bounds['maxLat'] || $dlng < $bounds['minLng'] || $dlng > $bounds['maxLng']) {
                    continue;
                }
            }
            $dist = ($hasPickup && $dlat !== null && $dlng !== null)
                ? \App\Services\FareCalculator::straightLineKm($pickup, ['lat' => $dlat, 'lng' => $dlng])
                : null;
            if ($hasPickup && $radiusKm !== null && $radiusKm > 0) {
                // If dispatcher picked a real radius, only show drivers we can place by GPS.
                if ($dist === null || $dist > $radiusKm) continue;
            }
            $hay = strtolower(trim(($driver->name ?? '').' '.($driver->phone ?? '').' '.($driver->plate_number ?? '')));
            if ($q !== '' && !str_contains($hay, strtolower($q))) continue;

            $activeTrip = $activeTrips->get($driver->id);
            $lastSeenAt = $driver->last_location_at ? \Illuminate\Support\Carbon::parse($driver->last_location_at) : null;
            $staleMinutes = $lastSeenAt ? $lastSeenAt->diffInMinutes(now()) : null;
            $isStale = $staleMinutes === null ? true : $staleMinutes > 5;
            $isOnTrip = $activeTrip !== null || in_array($driver->availability, ['on_trip', 'busy'], true);
            // Real online = explicitly online, fresh GPS/location heartbeat, and not on trip.
            $isOnline = ! $isOnTrip && ($driver->availability === 'online') && ! $isStale;
            $isOffline = ! $isOnTrip && ! $isOnline;
            if ($status === 'online' && ! $isOnline) continue;
            if ($status === 'on_trip' && ! $isOnTrip) continue;
            if ($status === 'offline' && ! $isOffline) continue;

            $progressPct = null;
            if ($activeTrip) {
                $planned = (float) ($activeTrip->distance_km ?? 0);
                $actual = (float) ($activeTrip->actual_distance_km ?? 0);
                if ($planned > 0 && $actual > 0) $progressPct = max(0, min(99, (int) round(($actual / $planned) * 100)));
                elseif (!empty($activeTrip->started_at)) {
                    $elapsed = max(0, now()->diffInMinutes($activeTrip->started_at));
                    $progressPct = max(0, min(99, (int) round(($elapsed / max(1, (int) ($activeTrip->duration_min ?: 15))) * 100)));
                } else $progressPct = 0;
                if (($activeTrip->status ?? '') === 'completed') $progressPct = 100;
            }

            $isEligible = $isOnline && $eligible->has($driver->id) && !isset($offered[$driver->id]) && ! $activeTrip;
            $items[] = [
                'id' => $driver->id,
                'name' => $driver->name,
                'phone' => $driver->phone,
                'plate' => $driver->plate_number,
                'rating' => isset($driver->rating) ? (float) $driver->rating : null,
                'avatarUrl' => $driver->avatar_url,
                'lat' => $dlat,
                'lng' => $dlng,
                'distanceToPickupKm' => $dist !== null ? round((float) $dist, 2) : null,
                'status' => $isOnTrip ? 'on_trip' : ($isOnline ? 'online' : ($driver->availability ?: 'offline')),
                'online' => $isOnline,
                'onTrip' => $isOnTrip,
                'tripProgressPct' => $progressPct,
                'activeTripStatus' => $activeTrip->status ?? null,
                'activeTripReference' => $activeTrip->reference ?? null,
                'eligible' => $isEligible,
                'alreadyOffered' => isset($offered[$driver->id]),
                'lastLocationAt' => $lastSeenAt?->toIso8601String(),
                'locationStale' => $staleMinutes !== null ? $staleMinutes > 5 : true,
                'locationAgeMin' => $staleMinutes,
            ];
        }

        usort($items, function($a,$b){
            // eligible/online first, then on_trip, then offline, then distance
            $ra = $a['eligible'] ? 0 : ($a['online'] ? 1 : ($a['onTrip'] ? 2 : 3));
            $rb = $b['eligible'] ? 0 : ($b['online'] ? 1 : ($b['onTrip'] ? 2 : 3));
            $da = $a['distanceToPickupKm'] ?? 999999;
            $db = $b['distanceToPickupKm'] ?? 999999;
            return $ra !== $rb ? $ra <=> $rb : ($da <=> $db);
        });
        return $items;
    }

    /**
     * Live status for the Dispatch Center success card: ride state plus the
     * current pending offer (which driver is being alerted and when it
     * expires) or the accepted driver details.
     */
    public function rideStatus(Request $request, string $rideId): JsonResponse
    {
        $ride = Ride::where('id', $rideId)->first();
        if (! $ride) {
            $ride = Ride::where('reference', $rideId)->first();
        }
        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Ride not found.'], 404);
        }

        $offers = \App\Models\DispatchOffer::where('ride_id', $ride->id)
            ->with('driver:id,name,phone,plate_number')
            ->orderBy('attempt')
            ->get();

        $isPending = fn ($offer) => $offer->status === 'pending'
            && ($offer->expires_at === null || $offer->expires_at->gte(now()));
        $pendingOffers = $offers->filter($isPending);

        $dispatch = $this->offerService->dispatchState($ride);
        $data = [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'driver' => null,
            'currentOffer' => null,
            'dispatch' => $dispatch,
            'timeline' => array_values(is_array($ride->timeline) ? $ride->timeline : []),
            'offers' => $offers->map(function ($offer) use ($isPending) {
                $pending = $isPending($offer);

                return [
                    'offerId' => $offer->id,
                    'driverId' => $offer->driver_id,
                    'driverName' => $offer->driver?->name,
                    'driverPhone' => $offer->driver?->phone,
                    'plate' => $offer->driver?->plate_number,
                    'distanceToPickupKm' => round((float) $offer->distance_km, 2),
                    'status' => $pending ? 'pending' : $offer->status,
                    'expiresAt' => $offer->expires_at?->toIso8601String(),
                    'respondedAt' => $offer->responded_at?->toIso8601String(),
                    'attempt' => (int) $offer->attempt,
                    'secondsRemaining' => $pending && $offer->expires_at
                        ? max(0, (int) now()->diffInSeconds($offer->expires_at, false))
                        : 0,
                ];
            })->values(),
        ];

        if ($ride->driver_id) {
            $data['driver'] = [
                'id' => $ride->driver_id,
                'name' => $ride->driver_name,
                'phone' => $ride->driver_phone,
                'plate' => $ride->driver_plate,
            ];
        }

        $latestPending = $pendingOffers->last();
        if ($latestPending) {
            $data['currentOffer'] = [
                'offerId' => $latestPending->id,
                'driverId' => $latestPending->driver_id,
                'driverName' => $latestPending->driver?->name,
                'distanceToPickupKm' => (float) $latestPending->distance_km,
                'expiresAt' => $latestPending->expires_at?->toIso8601String(),
                'attempt' => (int) $latestPending->attempt,
                'secondsRemaining' => $latestPending->expires_at
                    ? max(0, (int) now()->diffInSeconds($latestPending->expires_at, false))
                    : 0,
            ];
        }

        return response()->json(['data' => $data]);
    }

    public function getStats(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $cache = app(\App\Services\YehaCacheService::class);
        $key = $cache->dashboardStatsKey($tenantId);
        $stats = $cache->remember($key, $cache->ttl('dashboard_stats_ttl'), function () use ($tenantId) {
            $query = Ride::query();
            if ($tenantId) {
                $query->where('company_id', $tenantId);
            }

            $driverBase = Driver::query()->when($tenantId, fn($q) => $q->where('company_id', $tenantId));
            $staleSeconds = max(60, (int) config('services.ably.stale_timeout_seconds', 180));
            $onlineQuery = (clone $driverBase)
                ->where('availability', 'online')
                ->whereNull('active_trip_id')
                ->whereNotNull('last_location_at')
                ->where('last_location_at', '>=', now()->subSeconds($staleSeconds));
            $onTripQuery = (clone $driverBase)->where(function ($q) {
                $q->whereIn('availability', ['on_trip', 'busy'])->orWhereNotNull('active_trip_id');
            });
            $online = $onlineQuery->count();
            $onTrip = $onTripQuery->count();
            $all = (clone $driverBase)->count();
            $offline = max(0, $all - $online - $onTrip);
            return [
                'active' => (clone $query)->whereIn('status', ['searching', 'accepted', 'driver_arriving', 'arrived', 'in_progress'])->count(),
                'searching' => (clone $query)->where('status', 'searching')->count(),
                'completedToday' => (clone $query)->where('status', 'completed')->where('created_at', '>=', now()->startOfDay())->count(),
                'driversAll' => $all,
                'driversOnline' => $online,
                'driversOnTrip' => $onTrip,
                'driversOffline' => $offline,
            ];
        });

        return response()->json(['data' => $stats]);
    }

    private function resolveFareConfig(?string $category, ?string $companyId): array
    {
        $category = $category ?: 'ride_standard';
        $cache = app(\App\Services\YehaCacheService::class);
        $key = $cache->fareSettingsKey($companyId, $category);
        return $cache->remember($key, $cache->ttl('fare_settings_ttl'), function () use ($category) {
            $query = FareSetting::query()->where('is_active', true)->where('category', $category);
            $setting = $query->first() ?: FareSetting::where('is_active', true)->first();

            if (! $setting) {
                return [
                    'baseFare' => 130,
                    'perKm' => 40,
                    'perMinute' => 3,
                    'minimumFare' => 130,
                    'commissionPercent' => 15,
                    'currency' => 'ETB',
                ];
            }

            return $setting->toFareConfig();
        });
    }

    private function generateReference(): string
    {
        $date = now()->format('Ymd');
        $random = strtoupper(Str::random(5));
        return "YH-{$date}-{$random}";
    }
}
