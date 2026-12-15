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

        // Post-commit: offer to the nearest online driver. The booking is
        // already committed, so a dispatch failure must never 500 the booking.
        $isNew = (bool) ($ride->wasRecentlyCreated ?? false);
        $outcome = ['status' => 'duplicate'];
        if ($isNew) {
            try {
                $outcome = $this->offerService->offerNext($ride);
            } catch (\Throwable $e) {
                report($e);
                $outcome = ['status' => 'dispatch_failed', 'rideId' => $ride->id];
            }
        }

        return response()->json([
            'data' => $ride->toApiArray(),
            'duplicate' => ! $isNew,
            'dispatch' => $outcome,
        ], 201);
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

        $pendingOffer = \App\Models\DispatchOffer::where('ride_id', $ride->id)
            ->where('status', 'pending')
            ->where('expires_at', '>=', now())
            ->with('driver:id,name,phone,plate_number')
            ->orderByDesc('attempt')
            ->first();

        $data = [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'driver' => null,
            'currentOffer' => null,
        ];

        if ($ride->driver_id) {
            $data['driver'] = [
                'id' => $ride->driver_id,
                'name' => $ride->driver_name,
                'phone' => $ride->driver_phone,
                'plate' => $ride->driver_plate,
            ];
        }

        if ($pendingOffer) {
            $data['currentOffer'] = [
                'offerId' => $pendingOffer->id,
                'driverId' => $pendingOffer->driver_id,
                'driverName' => $pendingOffer->driver?->name,
                'distanceToPickupKm' => (float) $pendingOffer->distance_km,
                'expiresAt' => $pendingOffer->expires_at?->toIso8601String(),
                'attempt' => (int) $pendingOffer->attempt,
                'secondsRemaining' => max(0, (int) now()->diffInSeconds($pendingOffer->expires_at, false)),
            ];
        }

        return response()->json(['data' => $data]);
    }

    public function getStats(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $query = Ride::query();
        if ($tenantId) {
            $query->where('company_id', $tenantId);
        }

        $stats = [
            'active' => (clone $query)->whereIn('status', ['searching', 'accepted', 'driver_arriving', 'arrived', 'in_progress'])->count(),
            'searching' => (clone $query)->where('status', 'searching')->count(),
            'completedToday' => (clone $query)->where('status', 'completed')->where('created_at', '>=', now()->startOfDay())->count(),
            'driversOnline' => Driver::where('availability', 'online')->when($tenantId, fn($q) => $q->where('company_id', $tenantId))->count(),
        ];

        return response()->json(['data' => $stats]);
    }

    private function resolveFareConfig(?string $category, ?string $companyId): array
    {
        $query = FareSetting::query()->where('is_active', true);

        if ($category) {
            $query->where('category', $category);
        } else {
            $query->where('category', 'ride_standard');
        }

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
    }

    private function generateReference(): string
    {
        $date = now()->format('Ymd');
        $random = strtoupper(Str::random(5));
        return "YH-{$date}-{$random}";
    }
}
