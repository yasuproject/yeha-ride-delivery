<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Driver;
use App\Models\Passenger;
use App\Models\Ride;
use App\Services\FareCalculator;
use App\Support\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RideController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Ride::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        if ($ride->driver_id) {
            $ably = app(\App\Services\AblyService::class);
            $ably->publish($ably->prefix() . ':dispatch', 'trip.assigned', [
                'rideId' => $ride->id,
                'driverId' => $ride->driver_id,
                'status' => 'driver_assigned',
            ]);
        }

        $rides = $query->get();
        $pendingOffers = \App\Models\DispatchOffer::whereIn('ride_id', $rides->pluck('id'))
            ->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->get()
            ->groupBy('ride_id');

        return response()->json([
            'data' => $rides->map(function (Ride $ride) use ($pendingOffers) {
                $payload = $ride->toApiArray();
                $payload['pendingOffers'] = $pendingOffers->get($ride->id, collect())->count();
                return $payload;
            }),
        ]);
    }

    public function storeBooking(Request $request, \App\Services\DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'clientRequestId' => ['nullable', 'string', 'max:80'],
            'passengerId' => ['nullable', 'string', 'max:64'],
            'passengerName' => ['required', 'string', 'max:120'],
            'passengerPhone' => ['required', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! EthiopianPhone::isValid((string) $value)) {
                    $fail('Enter a valid Ethiopian mobile number.');
                }
            }],
            'pickup' => ['required', 'array'],
            'pickup.lat' => ['required_without:pickup.placeId', 'nullable', 'numeric', 'between:-90,90'],
            'pickup.lng' => ['required_without:pickup.placeId', 'nullable', 'numeric', 'between:-180,180'],
            'pickup.name' => ['nullable', 'string', 'max:200'],
            'pickup.placeId' => ['nullable', 'string', 'max:60'],
            'destination' => ['required', 'array'],
            'destination.lat' => ['required_without:destination.placeId', 'nullable', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required_without:destination.placeId', 'nullable', 'numeric', 'between:-180,180'],
            'destination.name' => ['nullable', 'string', 'max:200'],
            'destination.placeId' => ['nullable', 'string', 'max:60'],
            'paymentMethod' => ['nullable', Rule::in(['cash', 'telebirr', 'cbe_birr', 'wallet', 'card'])],
            'source' => ['required', Rule::in(['dispatcher', 'telephone', 'phone'])],
            'actorName' => ['sometimes', 'string', 'max:120'],
            'driverId' => ['nullable', 'string', 'max:64'],
            'driverName' => ['nullable', 'string', 'max:120'],
            'driverPhone' => ['nullable', 'string', 'max:30'],
            'driverPlate' => ['nullable', 'string', 'max:40'],
            'scheduledFor' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $companyId = $this->tenantId($request) ?? $request->user()->company_id;
        $clientRequestId = trim((string) ($data['clientRequestId'] ?? ''));
        if ($clientRequestId !== '') {
            $existing = Ride::where('client_request_id', $clientRequestId)->first();
            if ($existing) {
                return response()->json($existing->toApiArray(), 200);
            }
        }

        $pickup = $this->resolvePlacePoint($data['pickup']);
        $destination = $this->resolvePlacePoint($data['destination']);
        if (! $pickup || ! $destination) {
            return response()->json([
                'ok' => false,
                'message' => 'Pickup and destination must include valid coordinates or a valid place ID.',
            ], 422);
        }

        $phone = EthiopianPhone::normalize($data['passengerPhone']);
        $company = Company::find($companyId);
        $fareConfig = $company?->fare_config ?? [];
        $selectedDriver = null;
        if (! empty($data['driverId'])) {
            $selectedDriver = collect($matching->eligibleForPickup(
                $companyId,
                (float) $pickup['lat'],
                (float) $pickup['lng'],
                (float) config('dispatch.radius_km', 8)
            ))->firstWhere('id', $data['driverId']);
            if (! $selectedDriver) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Selected driver is not eligible for this booking.',
                ], 422);
            }
        }

        $ride = DB::transaction(function () use ($request, $data, $companyId, $clientRequestId, $pickup, $destination, $phone, $fareConfig, $selectedDriver) {
            $passenger = $this->resolvePassengerForBooking(
                $companyId,
                (string) ($data['passengerId'] ?? ''),
                (string) $data['passengerName'],
                (string) $phone
            );
            $distanceKm = FareCalculator::distanceKm($pickup, $destination);
            $durationMin = FareCalculator::estimateDurationMin($distanceKm);
            $fare = FareCalculator::calculate($distanceKm, $durationMin, $fareConfig);
            $status = $selectedDriver ? 'driver_assigned' : 'searching';
            $actor = $data['actorName'] ?? $request->user()->name;
            $now = now()->toISOString();

            $ride = Ride::create([
                'id' => 'ride_' . Str::lower(Str::random(12)),
                'reference' => $this->uniqueReference(),
                'client_request_id' => $clientRequestId !== '' ? $clientRequestId : null,
                'company_id' => $companyId,
                'passenger_id' => $passenger?->id,
                'passenger_name' => $passenger?->name ?: (string) $data['passengerName'],
                'passenger_phone' => $phone,
                'driver_id' => $selectedDriver['id'] ?? null,
                'driver_name' => $selectedDriver['name'] ?? null,
                'driver_phone' => $selectedDriver['phone'] ?? null,
                'driver_plate' => $selectedDriver['plateNumber'] ?? null,
                'pickup' => $pickup,
                'destination' => $destination,
                'distance_km' => $distanceKm,
                'duration_min' => $durationMin,
                'fare_amount' => $fare['fareAmount'],
                'commission_amount' => $fare['commissionAmount'],
                'driver_earnings' => $fare['driverEarnings'],
                'fare_breakdown' => FareCalculator::breakdown($distanceKm, $durationMin, $fareConfig),
                'fare_category' => 'ride_standard',
                'currency' => $fareConfig['currency'] ?? 'ETB',
                'payment_method' => $data['paymentMethod'] ?? 'cash',
                'payment_status' => 'pending',
                'status' => $status,
                'source' => $data['source'],
                'scheduled_for' => $data['scheduledFor'] ?? null,
                'timeline' => [
                    ['status' => 'pending', 'timestamp' => $now, 'actor' => $actor, 'note' => $data['notes'] ?? null],
                    ['status' => $status, 'timestamp' => $now, 'actor' => $actor],
                ],
            ]);

            if ($selectedDriver) {
                Driver::where('id', $selectedDriver['id'])->lockForUpdate()->update([
                    'active_trip_id' => $ride->id,
                    'availability' => 'busy',
                    'offline_reason' => null,
                ]);
            }

            return $ride;
        });

        if ($ride->status === 'searching' && ! $ride->driver_id) {
            try { app(\App\Services\DispatchMatchingService::class)->dispatchRide($ride->id, 1); } catch (\Throwable $e) { report($e); }
        }

        return response()->json($ride->fresh()->toApiArray(), 201);
    }

    public function assign(Request $request, string $rideId, \App\Services\DispatchMatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'driverId' => ['required', 'string'],
            'actorName' => ['sometimes', 'string'],
        ]);

        $result = DB::transaction(function () use ($request, $rideId, $data) {
            $ride = Ride::where('id', $rideId)
                ->when($this->tenantId($request), fn ($q, $companyId) => $q->where('company_id', $companyId))
                ->lockForUpdate()
                ->firstOrFail();
            if (in_array($ride->status, ['completed', 'cancelled'], true)) {
                return response()->json(['ok' => false, 'message' => 'Ride cannot be assigned in its current state.'], 409);
            }
            $driver = Driver::where('id', $data['driverId'])->lockForUpdate()->firstOrFail();
            if (($driver->verification_status ?? '') !== 'approved') {
                return response()->json(['ok' => false, 'message' => 'Driver is not approved.'], 422);
            }
            if ($driver->availability !== 'online' || $driver->connection_status !== 'connected') {
                return response()->json(['ok' => false, 'message' => 'Driver is not currently available.'], 409);
            }
            $activeTrip = Ride::where('driver_id', $driver->id)->whereIn('status', ['accepted', 'in_progress'])->where('id', '!=', $ride->id)->exists();
            if ($activeTrip || ($driver->active_trip_id && $driver->active_trip_id !== $ride->id)) {
                return response()->json(['ok' => false, 'message' => 'Driver already has an active trip.'], 409);
            }
            $pickup = is_array($ride->pickup) ? $ride->pickup : [];
            $eligible = collect($matching->eligibleForPickup(
                $ride->company_id,
                (float) ($pickup['lat'] ?? 0),
                (float) ($pickup['lng'] ?? 0),
                (float) config('dispatch.radius_km', 8)
            ))->firstWhere('id', $driver->id);
            if (! $eligible) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Driver is not eligible for this pickup.',
                ], 422);
            }

            $actor = $data['actorName'] ?? $request->user()->name;
            $now = now()->toISOString();

            $ride->driver_id = $driver->id;
            $ride->driver_name = $driver->name;
            $ride->driver_phone = $driver->phone;
            $ride->driver_plate = $driver->plate_number;
            $ride->status = 'driver_assigned';

            $timeline = $ride->timeline ?? [];
            $timeline[] = [
                'status' => 'driver_assigned',
                'timestamp' => $now,
                'actor' => $actor,
                'note' => "Assigned to {$driver->name}",
            ];
            $ride->timeline = $timeline;
            $ride->save();

            $driver->active_trip_id = $ride->id;
            $driver->availability = 'busy';
            $driver->save();

            \App\Models\DispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'responded_at' => now()]);

            return response()->json($ride->fresh()->toApiArray());
        });

        if ($result->getStatusCode() === 200) {
            $ride = $result->getData(true);
            $ably = app(\App\Services\AblyService::class);
            $ably->publish($ably->prefix() . ':dispatch', 'trip.assigned', [
                'rideId' => $ride['id'] ?? null,
                'driverId' => $ride['driverId'] ?? null,
                'status' => 'driver_assigned',
            ]);
        }

        return $result;
    }

    public function updateStatus(Request $request, string $rideId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:pending,searching,driver_assigned,accepted,driver_arriving,arrived,in_progress,completed,cancelled'],
            'note' => ['nullable', 'string'],
            'actorName' => ['sometimes', 'string'],
        ]);

        $ride = Ride::findOrFail($rideId);
        $ride->status = $data['status'];

        if ($data['status'] === 'completed') {
            $ride->payment_status = 'paid';
        }

        $timeline = $ride->timeline ?? [];
        $event = [
            'status' => $data['status'],
            'timestamp' => now()->toISOString(),
            'actor' => $data['actorName'] ?? $request->user()->name,
        ];
        if (! empty($data['note'])) {
            $event['note'] = $data['note'];
        }
        $timeline[] = $event;
        $ride->timeline = $timeline;
        $ride->save();

        return response()->json($ride->fresh()->toApiArray());
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'YH-2026-'.random_int(1000, 9999);
        } while (Ride::where('reference', $reference)->exists());

        return $reference;
    }

    private function resolvePlacePoint(array $point): ?array
    {
        $placeId = (string) ($point['placeId'] ?? '');
        if (($point['lat'] ?? null) === null || ($point['lng'] ?? null) === null) {
            if ($placeId !== '') {
                $place = \App\Models\Place::find($placeId);
                if ($place && $place->latitude !== null && $place->longitude !== null) {
                    $point['lat'] = (float) $place->latitude;
                    $point['lng'] = (float) $place->longitude;
                    $point['name'] = $point['name'] ?? $place->name;
                }
            }
        }
        if (($point['lat'] ?? null) === null || ($point['lng'] ?? null) === null) {
            return null;
        }
        return [
            'name' => (string) ($point['name'] ?? ''),
            'nameTig' => $point['nameTig'] ?? null,
            'lat' => (float) $point['lat'],
            'lng' => (float) $point['lng'],
            'placeId' => $placeId !== '' ? $placeId : null,
        ];
    }

    private function resolvePassengerForBooking(?string $companyId, string $passengerId, string $name, string $phone): ?Passenger
    {
        if ($passengerId !== '') {
            $p = Passenger::query()
                ->where('id', $passengerId)
                ->when($companyId, fn ($q) => $q->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                }))
                ->first();
            if ($p) {
                if ($p->phone !== $phone) {
                    throw ValidationException::withMessages([
                        'passengerId' => ['Passenger does not match the supplied phone number.'],
                    ]);
                }
                return $p;
            }
        }
        $lookup = $phone;
        $query = Passenger::query()->where('phone', $lookup);
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }
        $existing = $query->lockForUpdate()->first();
        if ($existing) return $existing;

        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '' || $lookup === '') return null;
        return Passenger::create([
            'id' => 'pas_' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(10)),
            'company_id' => $companyId ?: 'comp_yeha',
            'name' => $name,
            'phone' => $lookup,
            'status' => 'active',
            'total_rides' => 0,
            'wallet_balance' => 0,
            'rating' => 5.0,
            'complaints_count' => 0,
            'notes' => '',
        ]);
    }
}
