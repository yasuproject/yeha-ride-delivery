<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Passenger;
use App\Models\Ride;
use App\Services\AblyService;
use App\Services\DispatchMatchingService;
use App\Services\FareCalculator;
use App\Support\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DispatchController extends Controller
{
    public function lookupPassenger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
        ]);

        $normalized = EthiopianPhone::normalize($data['phone']);
        if ($normalized === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number.',
            ], 422);
        }

        $companyId = $this->tenantId($request) ?? $request->user()?->company_id;
        $query = Passenger::query()->where('phone', $normalized);
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }
        $passenger = $query->orderByDesc('total_rides')->first();

        if (! $passenger) {
            return response()->json(['data' => null, 'exists' => false, 'phone' => $normalized]);
        }

        $rides = Ride::query()
            ->where('passenger_id', $passenger->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (Ride $r) => $r->toApiArray())
            ->values();

        return response()->json([
            'data' => $this->passengerPayload($passenger),
            'exists' => true,
            'phone' => $normalized,
            'recentRides' => $rides,
        ]);
    }

    public function storePassenger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'firstName' => ['required', 'string', 'max:60'],
            'lastName' => ['required', 'string', 'max:60'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $phone = EthiopianPhone::normalize($data['phone']);
        if ($phone === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number.',
                'errors' => ['phone' => ['Enter a valid Ethiopian mobile number.']],
            ], 422);
        }

        $name = trim(preg_replace('/\s+/', ' ', $data['firstName'] . ' ' . $data['lastName']));
        if ($name === '') {
            return response()->json(['ok' => false, 'message' => 'Passenger name is required.', 'errors' => ['name' => ['Passenger name is required.']]], 422);
        }

        $companyId = $this->tenantId($request) ?? $request->user()?->company_id ?? 'comp_yeha';

        $existing = Passenger::query()
            ->where('phone', $phone)
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->lockForUpdate()
            ->first();

        if ($existing) {
            return response()->json([
                'data' => $this->passengerPayload($existing),
                'created' => false,
                'duplicate' => true,
                'message' => 'Passenger already exists for this phone number.',
            ], 200);
        }

        try {
            $passenger = Passenger::create([
                'id' => 'pas_' . Str::lower(Str::random(10)),
                'company_id' => $companyId,
                'name' => $name,
                'phone' => $phone,
                'email' => $data['email'] ?? null,
                'status' => 'active',
                'total_rides' => 0,
                'wallet_balance' => 0,
                'rating' => 5.0,
                'complaints_count' => 0,
                'notes' => $data['notes'] ?? '',
            ]);
        } catch (\Throwable $e) {
            $existing = Passenger::query()->where('phone', $phone)->where('company_id', $companyId)->first();
            if ($existing) {
                return response()->json([
                    'data' => $this->passengerPayload($existing),
                    'created' => false,
                    'duplicate' => true,
                ], 200);
            }
            throw $e;
        }

        return response()->json([
            'data' => $this->passengerPayload($passenger),
            'created' => true,
            'duplicate' => false,
        ], 201);
    }

    public function nearbyDrivers(Request $request, DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'radiusKm' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'vehicleType' => ['nullable', 'string', 'max:40'],
        ]);

        $lat = (float) $data['lat'];
        $lng = (float) $data['lng'];
        $radiusKm = (float) ($data['radiusKm'] ?? config('dispatch.radius_km', 8));
        $limit = (int) ($data['limit'] ?? 20);
        $companyId = $this->tenantId($request) ?? $request->user()?->company_id;
        $eligible = array_slice($matching->eligibleForPickup($companyId, $lat, $lng, $radiusKm), 0, $limit);

        return response()->json([
            'data' => $eligible,
            'meta' => [
                'count' => count($eligible),
                'radiusKm' => $radiusKm,
                'pickup' => ['lat' => $lat, 'lng' => $lng],
                'realtime' => ['enabled' => app(AblyService::class)->enabled()],
            ],
        ]);
    }

    public function cancel(Request $request, string $rideId, DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'actorName' => ['nullable', 'string', 'max:120'],
        ]);

        $ride = $this->tenantRide($request, $rideId);
        $result = $matching->cancelRide(
            $ride->id,
            $data['reason'] ?? 'Cancelled by dispatcher',
            $data['actorName'] ?? $request->user()?->name ?? 'dispatcher'
        );
        if (! $result['ok']) {
            return response()->json($result, $result['status']);
        }
        return response()->json(['data' => $result['ride']->toApiArray()]);
    }

    public function retry(Request $request, string $rideId, DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'actorName' => ['nullable', 'string', 'max:120'],
        ]);
        $ride = $this->tenantRide($request, $rideId);
        $result = $matching->retryRide($ride->id, $data['actorName'] ?? $request->user()?->name ?? 'dispatcher');
        if (! $result['ok']) {
            return response()->json($result, $result['status']);
        }
        return response()->json(['data' => $result['ride']->toApiArray()]);
    }

    public function showBooking(Request $request, string $rideId): JsonResponse
    {
        $ride = $this->tenantRide($request, $rideId);
        $payload = $ride->toApiArray();
        $payload['offers'] = \App\Models\DispatchOffer::where('ride_id', $ride->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (\App\Models\DispatchOffer $offer) => [
                'id' => $offer->id,
                'driverId' => $offer->driver_id,
                'status' => $offer->status,
                'attempt' => $offer->attempt,
                'expiresAt' => optional($offer->expires_at)->toISOString(),
            ]);
        return response()->json(['data' => $payload]);
    }

    public function updateBooking(Request $request, string $rideId, DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'passengerName' => ['sometimes', 'string', 'max:120'],
            'passengerPhone' => ['sometimes', 'string', 'max:30'],
            'pickup' => ['sometimes', 'array'],
            'pickup.name' => ['nullable', 'string', 'max:200'],
            'pickup.placeId' => ['nullable', 'string', 'max:60'],
            'pickup.lat' => ['required_without:pickup.placeId', 'nullable', 'numeric', 'between:-90,90'],
            'pickup.lng' => ['required_without:pickup.placeId', 'nullable', 'numeric', 'between:-180,180'],
            'destination' => ['sometimes', 'array'],
            'destination.name' => ['nullable', 'string', 'max:200'],
            'destination.placeId' => ['nullable', 'string', 'max:60'],
            'destination.lat' => ['required_without:destination.placeId', 'nullable', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required_without:destination.placeId', 'nullable', 'numeric', 'between:-180,180'],
            'paymentMethod' => ['sometimes', Rule::in(['cash', 'telebirr', 'cbe_birr', 'wallet', 'card'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $ride = $this->tenantRide($request, $rideId);
        if (! in_array($ride->status, ['pending', 'searching'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Only pending or searching bookings can be edited.',
                'data' => $ride->toApiArray(),
            ], 409);
        }

        if (isset($data['passengerPhone']) && ! EthiopianPhone::isValid($data['passengerPhone'])) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number.',
                'errors' => ['passengerPhone' => ['Enter a valid Ethiopian mobile number.']],
            ], 422);
        }

        $pickup = isset($data['pickup']) ? $this->resolvePoint($data['pickup']) : $ride->pickup;
        $destination = isset($data['destination']) ? $this->resolvePoint($data['destination']) : $ride->destination;
        if (! $pickup || ! $destination) {
            return response()->json([
                'ok' => false,
                'message' => 'Pickup and destination must include valid coordinates or a valid place ID.',
            ], 422);
        }

        $phone = isset($data['passengerPhone'])
            ? EthiopianPhone::normalize($data['passengerPhone'])
            : $ride->passenger_phone;
        $passengerName = trim((string) ($data['passengerName'] ?? $ride->passenger_name));
        if ($passengerName === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Passenger name is required.',
            ], 422);
        }

        $passenger = Passenger::where('phone', $phone)
            ->where(function ($q) use ($ride) {
                $q->where('company_id', $ride->company_id)->orWhereNull('company_id');
            })
            ->first();
        if (! $passenger) {
            return response()->json([
                'ok' => false,
                'message' => 'Register the passenger before editing the booking phone.',
            ], 422);
        }

        $timeline = is_array($ride->timeline) ? $ride->timeline : [];
        $timeline[] = [
            'status' => $ride->status,
            'timestamp' => now()->toISOString(),
            'actor' => $request->user()?->name ?? 'dispatcher',
            'note' => $data['notes'] ?? 'Booking edited',
        ];
        $distanceKm = FareCalculator::distanceKm($pickup, $destination);
        $durationMin = FareCalculator::estimateDurationMin($distanceKm);
        $fareConfig = $ride->company?->fare_config ?? [];
        $fare = FareCalculator::calculate($distanceKm, $durationMin, $fareConfig);
        $ride->fill([
            'passenger_id' => $passenger->id,
            'passenger_name' => $passengerName,
            'passenger_phone' => $phone,
            'pickup' => $pickup,
            'destination' => $destination,
            'distance_km' => $distanceKm,
            'duration_min' => $durationMin,
            'fare_amount' => $fare['fareAmount'],
            'commission_amount' => $fare['commissionAmount'],
            'driver_earnings' => $fare['driverEarnings'],
            'fare_breakdown' => FareCalculator::breakdown($distanceKm, $durationMin, $fareConfig),
            'payment_method' => $data['paymentMethod'] ?? $ride->payment_method,
            'timeline' => $timeline,
        ])->save();

        \App\Models\DispatchOffer::where('ride_id', $ride->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'responded_at' => now()]);
        $matching->dispatchRide($ride->id, 1);

        return response()->json(['data' => $ride->fresh()->toApiArray()]);
    }

    private function passengerPayload(Passenger $p): array
    {
        $name = (string) ($p->name ?? '');
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? trim(implode(' ', array_slice($parts, 1))) : '';
        return [
            'id' => $p->id,
            'name' => $name,
            'firstName' => $first,
            'lastName' => $last,
            'phone' => $p->phone,
            'email' => $p->email,
            'status' => $p->status,
            'totalRides' => (int) ($p->total_rides ?? 0),
            'rating' => $p->rating !== null ? (float) $p->rating : null,
            'notes' => $p->notes ?? '',
            'companyId' => $p->company_id,
        ];
    }

    private function tenantRide(Request $request, string $rideId): Ride
    {
        $companyId = $this->tenantId($request);
        return Ride::query()
            ->where('id', $rideId)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->firstOrFail();
    }

    private function resolvePoint(array $point): ?array
    {
        $placeId = (string) ($point['placeId'] ?? '');
        if (($point['lat'] ?? null) === null || ($point['lng'] ?? null) === null) {
            if ($placeId === '') {
                return null;
            }
            $place = \App\Models\Place::find($placeId);
            if (! $place || $place->latitude === null || $place->longitude === null) {
                return null;
            }
            $point['lat'] = (float) $place->latitude;
            $point['lng'] = (float) $place->longitude;
            $point['name'] = $point['name'] ?? $place->name;
        }

        return [
            'name' => (string) ($point['name'] ?? ''),
            'lat' => (float) $point['lat'],
            'lng' => (float) $point['lng'],
            'placeId' => $placeId !== '' ? $placeId : null,
        ];
    }
}
