<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Driver;
use App\Models\FareSetting;
use App\Models\Passenger;
use App\Models\Ride;
use App\Services\AblyService;
use App\Services\FareCalculator;
use App\Services\RoutingService;
use App\Support\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class RideController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Ride::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        if ($source = $request->query('source')) {
            $query->where('source', (string) $source);
        }

        if ($limit = $request->query('limit')) {
            $query->limit(max(1, min(200, (int) $limit)));
        }

        return response()->json([
            'data' => $query->get()->map(fn (Ride $ride) => $ride->toApiArray()),
        ]);
    }

    /**
     * Creates a booking from the Call Center / Admin panel.
     *
     * Server is authoritative on Ethiopian phone normalization, passenger
     * resolution (respecting unique phone), route distance guard, and fare
     * calculation. Safe against duplicate submits via clientRequestId.
     */
    public function store(Request $request, RoutingService $routing, AblyService $ably): JsonResponse
    {
        $data = $request->validate([
            'clientRequestId' => ['nullable', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:30'],
            'firstName' => ['nullable', 'string', 'max:80'],
            'lastName' => ['nullable', 'string', 'max:80'],
            'passengerName' => ['nullable', 'string', 'max:160'],
            'pickup' => ['required', 'array'],
            'pickup.name' => ['required', 'string', 'max:200'],
            'pickup.nameTig' => ['nullable', 'string', 'max:200'],
            'pickup.address' => ['nullable', 'string', 'max:250'],
            'pickup.lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup.lng' => ['required', 'numeric', 'between:-180,180'],
            'pickup.placeId' => ['nullable', 'string', 'max:60'],
            'destination' => ['required', 'array'],
            'destination.name' => ['required', 'string', 'max:200'],
            'destination.nameTig' => ['nullable', 'string', 'max:200'],
            'destination.address' => ['nullable', 'string', 'max:250'],
            'destination.lat' => ['required', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required', 'numeric', 'between:-180,180'],
            'destination.placeId' => ['nullable', 'string', 'max:60'],
            'distanceKm' => ['nullable', 'numeric', 'min:0.1', 'max:1000'],
            'durationMin' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'category' => ['nullable', 'string', 'max:80'],
            'serviceType' => ['nullable', 'in:ride,delivery,carwash'],
            'driveType' => ['nullable', 'in:ride,delivery,carwash'],
            'driverId' => ['nullable', 'string', 'max:80'],
            'paymentMethod' => ['nullable', 'in:cash,wallet,card'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $phone = EthiopianPhone::normalize($data['phone']);
        if ($phone === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number (09..., 07... or +251...).',
                'errors' => ['phone' => ['Enter a valid Ethiopian mobile number (09..., 07... or +251...).']],
            ], 422);
        }

        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $fullName = trim((string) ($data['passengerName'] ?? ''));
        if ($fullName === '') {
            $fullName = trim($firstName . ' ' . $lastName);
        }
        if ($fullName === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Enter the passenger first name or full name.',
                'errors' => ['firstName' => ['First name is required.']],
            ], 422);
        }

        $clientRequestId = isset($data['clientRequestId']) && trim($data['clientRequestId']) !== ''
            ? trim($data['clientRequestId'])
            : null;

        if ($clientRequestId !== null) {
            $existing = Ride::where('client_request_id', $clientRequestId)->first();
            if ($existing) {
                $existingPassenger = $existing->passenger_id ? Passenger::find($existing->passenger_id) : null;

                return response()->json([
                    'data' => $existing->toApiArray(),
                    'fare' => $existing->fare_breakdown,
                    'passenger' => $existingPassenger?->toApiArray(),
                    'duplicate' => true,
                ]);
            }
        }

        $companyId = $this->tenantId($request)
            ?? $request->user()?->company_id
            ?? Company::query()->orderBy('id')->value('id');

        if (! $companyId) {
            return response()->json([
                'ok' => false,
                'message' => 'Company configuration is missing.',
            ], 422);
        }

        $straightKm = FareCalculator::straightLineKm($data['pickup'], $data['destination']);
        if ($straightKm < 0.05) {
            return response()->json([
                'ok' => false,
                'message' => 'Pickup and drop-off are too close. Please choose two distinct locations.',
            ], 422);
        }

        $distanceKm = isset($data['distanceKm']) ? round((float) $data['distanceKm'], 2) : null;
        $durationMin = isset($data['durationMin']) ? (int) $data['durationMin'] : null;

        $minDistance = max(0.1, $straightKm * 0.9 - 0.3);
        $maxDistance = max($minDistance + 1, $straightKm * 5 + 30);
        if ($distanceKm === null || $durationMin === null || $distanceKm < $minDistance || $distanceKm > $maxDistance) {
            try {
                $estimate = $routing->estimate($data['pickup'], $data['destination']);
                $distanceKm = (float) $estimate['distanceKm'];
                $durationMin = (int) $estimate['durationMin'];
            } catch (\RuntimeException $e) {
                $distanceKm = max(0.1, round(FareCalculator::distanceKm($data['pickup'], $data['destination']), 2));
                $durationMin = FareCalculator::estimateDurationMin($distanceKm);
            }
        }

        $driver = null;
        $driverId = isset($data['driverId']) ? trim((string) $data['driverId']) : '';
        if ($driverId !== '') {
            $driver = Driver::query()
                ->where('id', $driverId)
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->first();

            if (! $driver) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Selected driver was not found.',
                    'errors' => ['driverId' => ['Selected driver was not found.']],
                ], 422);
            }
        }

        $fareConfig = $this->fareConfig($data['category'] ?? null, $companyId);
        $breakdown = FareCalculator::breakdown($distanceKm, $durationMin, $fareConfig);
        $passenger = $this->resolvePassenger($phone, $companyId, $fullName);

        $status = $driver ? 'driver_assigned' : 'pending';
        $actorName = $request->user()?->name ?? 'Call Center';
        $clock = now();
        $now = $clock->toISOString();
        $noteText = isset($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null;

        $timelineEvent = [
            'status' => $status,
            'timestamp' => $now,
            'actor' => $actorName,
            'note' => $driver
                ? "Call center booking assigned to {$driver->name}"
                : 'Booked via call center',
        ];

        $payload = [
            'id' => 'ride_' . now()->getTimestampMs() . '_' . Str::lower(Str::random(4)),
            'reference' => $this->uniqueReference(),
            'client_request_id' => $clientRequestId,
            'company_id' => $companyId,
            'passenger_id' => $passenger?->id,
            'passenger_name' => $fullName,
            'passenger_phone' => $phone,
            'driver_id' => $driver?->id,
            'driver_name' => $driver ? ($driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? ''))) : null,
            'driver_phone' => $driver?->phone,
            'driver_plate' => $driver?->plate_number,
            'pickup' => [
                'name' => trim($data['pickup']['name']),
                'nameTig' => $data['pickup']['nameTig'] ?? null,
                'address' => $data['pickup']['address'] ?? trim($data['pickup']['name']),
                'lat' => (float) $data['pickup']['lat'],
                'lng' => (float) $data['pickup']['lng'],
                'placeId' => $data['pickup']['placeId'] ?? null,
            ],
            'destination' => [
                'name' => trim($data['destination']['name']),
                'nameTig' => $data['destination']['nameTig'] ?? null,
                'address' => $data['destination']['address'] ?? trim($data['destination']['name']),
                'lat' => (float) $data['destination']['lat'],
                'lng' => (float) $data['destination']['lng'],
                'placeId' => $data['destination']['placeId'] ?? null,
            ],
            'distance_km' => $distanceKm,
            'duration_min' => $durationMin,
            'fare_category' => $breakdown['category'],
            'fare_breakdown' => $breakdown,
            'fare_amount' => $breakdown['fareAmount'],
            'commission_amount' => $breakdown['commissionAmount'],
            'driver_earnings' => $breakdown['driverEarnings'],
            'currency' => $breakdown['currency'],
            'payment_method' => $data['paymentMethod'] ?? 'cash',
            'payment_status' => 'pending',
            'status' => $status,
            'source' => 'call_center',
            'drive_type' => $data['driveType'] ?? $data['serviceType'] ?? 'ride',
            'notes' => $noteText,
            'timeline' => [$timelineEvent],
        ];

        $cancelledRideIds = [];
        try {
            $created = DB::transaction(function () use ($payload, $phone, $driver, $clock, &$cancelledRideIds) {
                // An unanswered ride whose offers all expired is not an active ride:
                // expire stale offers and cancel it before checking for conflicts.
                $cancelledRideIds = DispatchController::cancelUnansweredRides(
                    Ride::where('passenger_phone', $phone),
                    $clock
                );

                // A passenger cannot have two active rides at once. Locking the
                // matching rows (and the index gap) serializes concurrent bookings
                // for the same phone number.
                $active = Ride::where('passenger_phone', $phone)
                    ->whereIn('status', [
                        'pending', 'searching', 'driver_assigned', 'accepted',
                        'driver_arriving', 'arrived', 'waiting_for_passenger', 'in_progress',
                    ])
                    ->lockForUpdate()
                    ->first();
                if ($active) {
                    return ['conflict' => $active];
                }

                $lockedDriver = $driver
                    ? Driver::where('id', $driver->id)->lockForUpdate()->first()
                    : null;
                if ($lockedDriver) {
                    $eligibility = DispatchController::driverEligibilityError($lockedDriver);
                    if ($eligibility !== null) {
                        return ['driver_error' => $eligibility];
                    }
                }

                $newRide = Ride::create($payload);
                if ($lockedDriver) {
                    $lockedDriver->availability = 'busy';
                    $lockedDriver->connection_status = 'connected';
                    $lockedDriver->active_trip_id = $newRide->id;
                    $lockedDriver->last_heartbeat_at = now();
                    $lockedDriver->last_seen_at = now();
                    $lockedDriver->save();
                }

                return ['ride' => $newRide];
            });
            if (isset($created['conflict'])) {
                $existing = $created['conflict'];
                return response()->json([
                    'ok' => false,
                    'code' => 'ACTIVE_RIDE_EXISTS',
                    'message' => 'This passenger already has an active ride.',
                    'ride' => $existing->toApiArray(),
                ], 409);
            }
            if (isset($created['driver_error'])) {
                $error = $created['driver_error'];
                return response()->json(array_merge([
                    'ok' => false,
                    'code' => $error['code'],
                    'message' => $error['message'],
                ], $error['extra'] ?? []), $error['httpStatus']);
            }
            $ride = $created['ride'];
        } catch (Throwable $e) {
            if ($clientRequestId !== null) {
                $existing = Ride::where('client_request_id', $clientRequestId)->first();
                if ($existing) {
                    return response()->json([
                        'data' => $existing->toApiArray(),
                        'fare' => $existing->fare_breakdown,
                        'passenger' => $passenger?->toApiArray(),
                        'duplicate' => true,
                    ]);
                }
            }

            report($e);

            return response()->json([
                'ok' => false,
                'message' => 'Could not create the booking. Please try again.',
            ], 500);
        }

        if ($ably->enabled()) {
            try {
                $ably->publish($ably->prefix() . ':drivers', 'ride.status', [
                    'rideId' => $ride->id,
                    'reference' => $ride->reference,
                    'status' => $ride->status,
                    'source' => $ride->source,
                    'driverId' => $ride->driver_id,
                    'timestamp' => $now,
                ]);
            } catch (Throwable $e) {
                report($e);
            }

            foreach ($cancelledRideIds as $cancelledRideId) {
                try {
                    $cancelledRide = Ride::find($cancelledRideId);
                    $ably->publish($ably->prefix() . ':drivers', 'ride.status', [
                        'rideId' => $cancelledRide?->id,
                        'reference' => $cancelledRide?->reference,
                        'status' => 'cancelled',
                        'timestamp' => $now,
                    ]);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return response()->json([
            'data' => $ride->fresh()->toApiArray(),
            'fare' => $breakdown,
            'passenger' => $passenger?->toApiArray(),
        ], 201);
    }

    public function updateStatus(Request $request, string $rideId, AblyService $ably): JsonResponse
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

        if ($ably->enabled()) {
            try {
                $ably->publish($ably->prefix() . ':drivers', 'ride.status', [
                    'rideId' => $ride->id,
                    'reference' => $ride->reference,
                    'status' => $ride->status,
                    'driverId' => $ride->driver_id,
                    'timestamp' => $event['timestamp'],
                ]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json($ride->fresh()->toApiArray());
    }

    private function resolvePassenger(string $phone, string $companyId, string $fullName): ?Passenger
    {
        $existing = Passenger::where('phone', $phone)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return Passenger::create([
                'id' => 'pas_' . Str::lower(Str::random(10)),
                'company_id' => $companyId,
                'name' => $fullName,
                'phone' => $phone,
                'email' => null,
                'status' => 'active',
                'total_rides' => 0,
                'wallet_balance' => 0,
                'rating' => 5.0,
                'complaints_count' => 0,
                'notes' => '',
            ]);
        } catch (Throwable) {
            return Passenger::where('phone', $phone)->first();
        }
    }

    private function fareConfig(?string $category, string $companyId): array
    {
        if ($category !== null && $category !== '') {
            $setting = FareSetting::where('category', $category)->where('is_active', true)->first();
            if ($setting) {
                return $setting->toFareConfig();
            }
        }

        $setting = FareSetting::where('is_active', true)
            ->orderByRaw("CASE WHEN category = 'ride_standard' THEN 0 ELSE 1 END")
            ->orderBy('label')
            ->first();
        if ($setting) {
            return $setting->toFareConfig();
        }

        $company = Company::find($companyId);

        return $company?->fare_config ?? [];
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'YH-' . now()->format('Ymd') . '-' . random_int(10000, 99999);
        } while (Ride::where('reference', $reference)->exists());

        return $reference;
    }
}
