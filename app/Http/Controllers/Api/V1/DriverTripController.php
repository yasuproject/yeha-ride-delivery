<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\FareSetting;
use App\Models\Passenger;
use App\Models\Ride;
use App\Services\FareCalculator;
use App\Services\WalletService;
use App\Support\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DriverTripController extends Controller
{
    /**
     * Creates a ride booked from the driver app. The driver is taken from the
     * bearer token, never from the request body, and the fare is recalculated
     * on the server so a modified client can never change what is charged.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'requestId' => ['required', 'string', 'max:80'],
            'passengerName' => ['required', 'string', 'max:120'],
            'passengerPhone' => ['required', 'string', 'max:30'],
            'pickup' => ['required', 'array'],
            'pickup.name' => ['required', 'string', 'max:200'],
            'pickup.nameTig' => ['nullable', 'string', 'max:200'],
            'pickup.lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup.lng' => ['required', 'numeric', 'between:-180,180'],
            'pickup.placeId' => ['nullable', 'string', 'max:60'],
            'destination' => ['required', 'array'],
            'destination.name' => ['required', 'string', 'max:200'],
            'destination.nameTig' => ['nullable', 'string', 'max:200'],
            'destination.lat' => ['required', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required', 'numeric', 'between:-180,180'],
            'destination.placeId' => ['nullable', 'string', 'max:60'],
            'distanceKm' => ['required', 'numeric', 'min:0.1', 'max:1000'],
            'durationMin' => ['required', 'integer', 'min:1', 'max:1440'],
            'category' => ['nullable', 'string', 'max:80'],
            'paymentMethod' => ['nullable', 'in:cash,wallet,card'],
        ]);

        /** @var \App\Models\Driver $driver */
        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $phone = EthiopianPhone::normalize($data['passengerPhone']);
        if ($phone === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number (09..., 07... or +251...).',
                'errors' => ['passengerPhone' => ['Enter a valid Ethiopian mobile number.']],
            ], 422);
        }

        $passenger = $this->resolvePassenger($phone, $driver->company_id, $data['passengerName']);

        $existing = Ride::where('client_request_id', $data['requestId'])
            ->where('driver_id', $driver->id)
            ->first();
        if ($existing) {
            return response()->json([
                'data' => $existing->toApiArray(),
                'fare' => $existing->fare_breakdown,
                'passenger' => $this->publicPassenger($passenger),
                'duplicate' => true,
            ]);
        }

        $straightKm = FareCalculator::straightLineKm($data['pickup'], $data['destination']);
        $distanceKm = round((float) $data['distanceKm'], 2);
        $durationMin = (int) $data['durationMin'];

        // Guard against a tampered distance: it can be longer than the straight
        // line because roads bend, but never shorter than the direct line.
        $minDistance = max(0.1, $straightKm * 0.9 - 0.3);
        $maxDistance = max($minDistance + 1, $straightKm * 5 + 30);
        if ($distanceKm < $minDistance || $distanceKm > $maxDistance) {
            return response()->json([
                'ok' => false,
                'message' => 'The route distance could not be verified. Please recalculate the trip.',
            ], 422);
        }

        $companyId = $driver->company_id ?: Company::query()->orderBy('id')->value('id');
        if (! $companyId) {
            return response()->json([
                'ok' => false,
                'message' => 'Your company is not configured for bookings yet.',
            ], 422);
        }

        try {
            app(WalletService::class)->assertCanStartTrip($driver);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'INSUFFICIENT_WALLET_BALANCE|')) {
                [, $min, $balance] = array_pad(explode('|', $e->getMessage()), 3, null);
                return response()->json([
                    'ok' => false,
                    'code' => 'INSUFFICIENT_WALLET_BALANCE',
                    'message' => 'Insufficient wallet balance. Minimum required: ' . (float) $min . ' ETB.',
                    'minimumBalance' => (float) $min,
                    'walletBalance' => (float) $balance,
                ], 422);
            }
            throw $e;
        }

        $fareConfig = $this->fareConfig($data['category'] ?? null, $companyId);
        $breakdown = FareCalculator::breakdown($distanceKm, $durationMin, $fareConfig);

        $now = now()->toISOString();
        $payload = [
            'id' => 'ride_' . now()->getTimestampMs() . '_' . Str::lower(Str::random(4)),
            'reference' => $this->uniqueReference(),
            'client_request_id' => $data['requestId'],
            'company_id' => $companyId,
            'passenger_id' => $passenger?->id,
            'passenger_name' => trim($data['passengerName']),
            'passenger_phone' => $phone,
            'driver_id' => $driver->id,
            'driver_name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
            'driver_phone' => $driver->phone,
            'driver_plate' => $driver->plate_number,
            'pickup' => [
                'name' => trim($data['pickup']['name']),
                'nameTig' => $data['pickup']['nameTig'] ?? null,
                'lat' => (float) $data['pickup']['lat'],
                'lng' => (float) $data['pickup']['lng'],
                'placeId' => $data['pickup']['placeId'] ?? null,
            ],
            'destination' => [
                'name' => trim($data['destination']['name']),
                'nameTig' => $data['destination']['nameTig'] ?? null,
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
            'status' => 'accepted',
            'source' => 'driver_app',
            'timeline' => [
                ['status' => 'accepted', 'timestamp' => $now, 'actor' => $driver->name ?: $driver->phone],
            ],
        ];

        try {
            $ride = DB::transaction(fn () => Ride::create($payload));
        } catch (Throwable $e) {
            // Two taps can race past the existence check above. The unique
            // request id makes the second one return the first booking.
            $ride = Ride::where('client_request_id', $data['requestId'])
                ->where('driver_id', $driver->id)
                ->first();

            if (! $ride) {
                report($e);

                return response()->json([
                    'ok' => false,
                    'message' => 'Could not create the booking. Please try again.',
                ], 500);
            }

            return response()->json([
                'data' => $ride->toApiArray(),
                'fare' => $ride->fare_breakdown,
                'passenger' => $this->publicPassenger($passenger),
                'duplicate' => true,
            ]);
        }

        try {
            $driver->availability = 'busy';
            $driver->connection_status = 'connected';
            $driver->active_trip_id = $ride->id;
            $driver->last_heartbeat_at = now();
            $driver->last_seen_at = now();
            $driver->offline_reason = null;
            $driver->save();
            $ably = app(\App\Services\AblyService::class);
            if ($ably->enabled()) {
                $payload = [
                    'driverId' => $driver->id,
                    'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
                    'phone' => $driver->phone,
                    'availability' => 'on_trip',
                    'connectionStatus' => 'connected',
                    'isOnline' => true,
                    'onTrip' => true,
                    'activeTripId' => $ride->id,
                    'lastSeenAt' => now()->toISOString(),
                ];
                $ably->publish($ably->prefix() . ':drivers', 'availability.changed', $payload);
                $ably->publish($ably->prefix() . ':drivers', 'trip.started', $payload);
            }
        } catch (\Throwable $e) { report($e); }

        return response()->json([
            'data' => $ride->toApiArray(),
            'fare' => $breakdown,
            'passenger' => $this->publicPassenger($passenger),
        ], 201);
    }

    /**
     * Starts (or resumes) the active trip. Idempotent: calling it twice never
     * resets the driver's real started_at time or the accumulated distance.
     */
    public function start(Request $request, string $rideId): JsonResponse
    {
        $ride = $this->driverRide($request, $rideId);
        if ($ride instanceof JsonResponse) {
            return $ride;
        }

        if (in_array($ride->status, ['completed', 'cancelled', 'rejected'], true)) {
            return response()->json([
                'ok' => false,
                'code' => 'TRIP_CLOSED',
                'message' => 'This trip is already closed.',
            ], 422);
        }

        if ($ride->status === 'in_progress' && $ride->started_at !== null) {
            return response()->json([
                'data' => $ride->fresh()->toApiArray(),
                'serverTime' => now()->toISOString(),
                'duplicate' => true,
            ]);
        }

        if (! in_array($ride->status, ['accepted', 'driver_arriving', 'arrived', 'waiting_for_passenger'], true)) {
            return response()->json([
                'ok' => false,
                'code' => 'INVALID_TRIP_STATE',
                'message' => 'This trip cannot be started in its current state.',
            ], 409);
        }

        $other = Ride::where('driver_id', $ride->driver_id)
            ->where('id', '!=', $ride->id)
            ->whereIn('status', ['in_progress'])
            ->exists();
        if ($other) {
            return response()->json([
                'ok' => false,
                'code' => 'ACTIVE_TRIP_EXISTS',
                'message' => 'You already have another trip in progress.',
            ], 409);
        }

        try {
            $driver = $request->attributes->get('driver');
            if ($driver) app(WalletService::class)->assertCanStartTrip($driver);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'INSUFFICIENT_WALLET_BALANCE|')) {
                [, $min, $balance] = array_pad(explode('|', $e->getMessage()), 3, null);
                return response()->json([
                    'ok' => false,
                    'code' => 'INSUFFICIENT_WALLET_BALANCE',
                    'message' => 'Insufficient wallet balance. Minimum required: ' . (float) $min . ' ETB.',
                    'minimumBalance' => (float) $min,
                    'walletBalance' => (float) $balance,
                ], 422);
            }
            throw $e;
        }

        $ride->started_at = $ride->started_at ?: now();
        $ride->status = 'in_progress';
        $ride->timeline = $this->appendTimeline($ride->timeline, 'in_progress', $ride->started_at);
        $ride->save();

        $this->publishTripEvent($ride, 'trip.started', [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'startedAt' => optional($ride->started_at)->toISOString(),
            'pickup' => $ride->pickup,
            'destination' => $ride->destination,
        ]);

        return response()->json([
            'data' => $ride->fresh()->toApiArray(),
            'serverTime' => now()->toISOString(),
        ]);
    }

    public function arriving(Request $request, string $rideId): JsonResponse
    {
        return $this->updateDispatchPhase($request, $rideId, 'driver_arriving', 'trip.arriving');
    }

    public function arrived(Request $request, string $rideId): JsonResponse
    {
        return $this->updateDispatchPhase($request, $rideId, 'arrived', 'trip.arrived');
    }

    public function waiting(Request $request, string $rideId): JsonResponse
    {
        return $this->updateDispatchPhase($request, $rideId, 'waiting_for_passenger', 'trip.waiting');
    }

    private function updateDispatchPhase(Request $request, string $rideId, string $status, string $event): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $result = DB::transaction(function () use ($driver, $rideId, $status) {
            $ride = Ride::where('id', $rideId)
                ->where('driver_id', $driver->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($ride->status, ['completed', 'cancelled', 'rejected'], true)) {
                return ['ride' => null, 'code' => 'TRIP_CLOSED', 'message' => 'Trip is already closed.'];
            }

            if ($ride->status === $status) {
                return ['ride' => $ride, 'message' => null, 'duplicate' => true];
            }

            $allowed = match ($status) {
                'driver_arriving' => ['accepted', 'driver_assigned'],
                'arrived' => ['accepted', 'driver_arriving', 'driver_assigned'],
                'waiting_for_passenger' => ['arrived', 'driver_arriving', 'accepted'],
                default => [],
            };
            if (! in_array($ride->status, $allowed, true)) {
                return ['ride' => null, 'code' => 'INVALID_TRIP_STATE', 'message' => 'Trip is not in a valid phase for this update.'];
            }

            $ride->status = $status;
            $ride->timeline = $this->appendTimeline($ride->timeline, $status, now());
            $ride->save();
            return ['ride' => $ride->fresh(), 'message' => null];
        });

        if (! $result['ride']) {
            return response()->json([
                'ok' => false,
                'code' => $result['code'] ?? 'INVALID_TRIP_STATE',
                'message' => $result['message'],
            ], 409);
        }
        $ride = $result['ride'];

        $this->publishTripEvent($ride, $event, [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => $ride->status,
            'driverId' => $driver->id,
        ]);

        return response()->json(['data' => $ride->toApiArray(), 'duplicate' => $result['duplicate'] ?? false]);
    }

    /**
     * Accepts a batch of GPS points. Every point carries a client generated id
     * so a retried batch after a dropped connection is a no-op instead of a
     * duplicate track segment.
     */
    public function track(Request $request, string $rideId): JsonResponse
    {
        $ride = $this->driverRide($request, $rideId);
        if ($ride instanceof JsonResponse) {
            return $ride;
        }

        if (in_array($ride->status, ['cancelled', 'rejected'], true)) {
            return response()->json([
                'ok' => false,
                'code' => 'TRIP_CLOSED',
                'message' => 'This trip is already closed.',
            ], 422);
        }

        // GPS batches that arrive after the trip was completed (for example a
        // late upload from an offline trip) are still stored for the audit
        // trail, but they never change the final distance or fare.
        $alreadyCompleted = $ride->status === 'completed' || $ride->completed_at !== null;

        if (! $alreadyCompleted && $ride->status !== 'in_progress') {
            return response()->json([
                'ok' => false,
                'code' => 'INVALID_TRIP_STATE',
                'message' => 'Trip tracking is allowed only while the trip is in progress.',
            ], 409);
        }

        $data = $request->validate([
            'points' => ['required', 'array', 'max:500'],
            'points.*.id' => ['required', 'string', 'max:80'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'points.*.speed' => ['nullable', 'numeric', 'min:0', 'max:120'],
            'points.*.heading' => ['nullable', 'numeric', 'min:0', 'max:360'],
            'points.*.recordedAt' => ['required', 'date'],
            'distanceKm' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'durationSec' => ['nullable', 'integer', 'min:0', 'max:172800'],
        ]);

        $now = now();
        $rows = [];
        foreach ($data['points'] as $point) {
            $rows[] = [
                'client_point_id' => $point['id'],
                'ride_id' => $ride->id,
                'latitude' => (float) $point['lat'],
                'longitude' => (float) $point['lng'],
                'accuracy' => isset($point['accuracy']) ? (float) $point['accuracy'] : null,
                'speed' => isset($point['speed']) ? (float) $point['speed'] : null,
                'heading' => isset($point['heading']) ? (float) $point['heading'] : null,
                'recorded_at' => $point['recordedAt'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('ride_track_points')->insertOrIgnore($rows);
        }

        $distance = isset($data['distanceKm']) ? round((float) $data['distanceKm'], 2) : null;
        $duration = isset($data['durationSec']) ? (int) $data['durationSec'] : null;

        $changed = false;
        if (! $alreadyCompleted
            && $distance !== null
            && ($ride->actual_distance_km === null || $distance > $ride->actual_distance_km)) {
            $ride->actual_distance_km = $distance;
            $changed = true;
        }
        if (! $alreadyCompleted
            && $duration !== null
            && ($ride->actual_duration_sec === null || $duration > $ride->actual_duration_sec)) {
            $ride->actual_duration_sec = $duration;
            $changed = true;
        }
        if ($changed) {
            $ride->save();
        }

        $total = DB::table('ride_track_points')->where('ride_id', $ride->id)->count();

        // One Ably message per accepted batch keeps live tracking responsive
        // without flooding the channel with every raw GPS fix.
        $this->publishTripEvent($ride, 'trip.location', [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'distanceKm' => $ride->actual_distance_km,
            'durationSec' => $ride->actual_duration_sec,
            'points' => $total,
            'lastPoint' => $rows !== [] ? [
                'lat' => (float) end($rows)['latitude'],
                'lng' => (float) end($rows)['longitude'],
                'recordedAt' => end($rows)['recorded_at'],
            ] : null,
        ]);

        return response()->json([
            'ok' => true,
            'received' => count($rows),
            'totalPoints' => $total,
            'distanceKm' => $ride->actual_distance_km,
            'durationSec' => $ride->actual_duration_sec,
            'serverTime' => now()->toISOString(),
        ]);
    }

    /**
     * Finalises the trip. The server is authoritative for the final fare and
     * is idempotent, so a completion retried after a timeout never charges the
     * passenger twice.
     */
    public function complete(Request $request, string $rideId): JsonResponse
    {
        $ride = $this->driverRide($request, $rideId);
        if ($ride instanceof JsonResponse) {
            return $ride;
        }

        // Idempotency key: a retried or re-sent offline completion returns the
        // exact same stored result and never completes or charges twice.
        $idempotencyKey = trim((string) (
            $request->input('idempotencyKey')
            ?? $request->header('Idempotency-Key')
            ?? ''
        ));
        if ($idempotencyKey !== '') {
            $keyExists = DB::table('ride_sync_keys')
                ->where('idempotency_key', $idempotencyKey)
                ->where('ride_id', $ride->id)
                ->exists();
            if ($keyExists) {
                $fresh = $ride->fresh();
                if ($fresh) {
                    return response()->json([
                        'data' => $fresh->toApiArray(),
                        'fare' => $fresh->final_breakdown ?? $fresh->fare_breakdown,
                        'duplicate' => true,
                    ]);
                }
            }
        }

        if ($ride->completed_at !== null) {
            return response()->json([
                'data' => $ride->toApiArray(),
                'fare' => $ride->final_breakdown ?? $ride->fare_breakdown,
                'duplicate' => true,
            ]);
        }

        $data = $request->validate([
            'distanceKm' => ['required', 'numeric', 'min:0', 'max:2000'],
            'durationSec' => ['required', 'integer', 'min:0', 'max:172800'],
            'finalPoint' => ['nullable', 'array'],
            'finalPoint.lat' => ['required_with:finalPoint', 'numeric', 'between:-90,90'],
            'finalPoint.lng' => ['required_with:finalPoint', 'numeric', 'between:-180,180'],
            'idempotencyKey' => ['nullable', 'string', 'max:80'],
            'startedAt' => ['nullable', 'date'],
            'completedAt' => ['nullable', 'date'],
            'clientTripUuid' => ['nullable', 'string', 'max:80'],
        ]);

        if (in_array($ride->status, ['cancelled', 'rejected'], true)) {
            return response()->json([
                'ok' => false,
                'code' => 'TRIP_CLOSED',
                'message' => 'This trip is already closed.',
            ], 422);
        }

        // A trip started on the phone while the network was weak may never
        // have reached /start. An offline upload that carries its real timestamps
        // is allowed to complete it in one step.
        $preStart = ['accepted', 'driver_assigned', 'driver_arriving', 'arrived', 'waiting_for_passenger'];
        $offlineUpload = $request->input('startedAt') !== null || $request->input('completedAt') !== null;
        if ($ride->status !== 'in_progress'
            && ! ($offlineUpload && in_array($ride->status, $preStart, true))) {
            return response()->json([
                'ok' => false,
                'code' => 'INVALID_TRIP_STATE',
                'message' => 'Trip can only be completed after it has started.',
            ], 409);
        }

        // Server-side guard: the GPS distance can never exceed a generous
        // multiple of the planned road distance (protects against tampering).
        $planned = max(0.1, (float) $ride->distance_km);
        $distanceKm = round((float) $data['distanceKm'], 2);
        // Dispatch/manual trips may have no GPS samples (0 km). Fall back to the
        // planned/quoted distance so fare calculation matches driver-started trips.
        if ($distanceKm <= 0 && (float) $ride->distance_km > 0) {
            $distanceKm = round((float) $ride->distance_km, 2);
        }
        if ($distanceKm > $planned * 4 + 40) {
            $distanceKm = round($planned * 4 + 40, 2);
        }

        $startedAt = $ride->started_at
            ?? (isset($data['startedAt'])
                ? \Illuminate\Support\Carbon::parse($data['startedAt'])
                : null);
        $completedAtInput = isset($data['completedAt'])
            ? \Illuminate\Support\Carbon::parse($data['completedAt'])
            : null;

        $durationSec = max(0, (int) $data['durationSec']);
        if ($startedAt !== null) {
            $endForWall = $completedAtInput ?? now();
            // Authoritative actual duration from timestamps when available.
            $wall = max(0, (int) abs($endForWall->diffInSeconds($startedAt)));
            // Trust client timer when close; cap impossible values by timestamp window.
            if ($durationSec <= 0 || $durationSec > $wall + 120) {
                $durationSec = $wall;
            }
        }
        $durationSec = max(1, $durationSec);

        // Fare uses actual elapsed seconds (fractional minutes) for accuracy.
        $durationMinForFare = $durationSec / 60.0;
        $durationMin = max(1, (int) round($durationMinForFare));

        $companyId = $ride->company_id ?: (string) Company::query()->orderBy('id')->value('id');
        $config = $this->fareConfig($ride->fare_category, $companyId);
        $breakdown = FareCalculator::breakdown($distanceKm, $durationMinForFare, $config);
        $breakdown['durationSec'] = $durationSec;
        $breakdown['actualDurationSec'] = $durationSec;

        // If dispatch booking already has an agreed fare and we have no measured
        // distance, keep the agreed fare to avoid a zero/incorrect recalculation.
        $agreedFare = (float) ($ride->fare_amount ?? 0);
        if ($agreedFare > 0 && (float) ($data['distanceKm'] ?? 0) <= 0 && (float) $ride->distance_km <= 0) {
            $commissionPercent = (float) ($breakdown['commissionPercent'] ?? 15);
            $commission = round($agreedFare * $commissionPercent / 100, 2);
            $breakdown['fareAmount'] = round($agreedFare, 2);
            $breakdown['commissionAmount'] = $commission;
            $breakdown['driverEarnings'] = round($agreedFare - $commission, 2);
            $breakdown['subtotal'] = $breakdown['fareAmount'];
            $breakdown['distanceKm'] = $distanceKm;
            $breakdown['durationMin'] = $durationMin;
        }

        // Lock the ride and re-check completion inside one transaction. Two
        // simultaneous or repeated requests can never complete, charge the
        // passenger or count the driver's trip twice.
        $result = DB::transaction(function () use ($ride, $distanceKm, $durationSec, $breakdown, $data, $startedAt, $idempotencyKey) {
            $locked = Ride::where('id', $ride->id)->lockForUpdate()->first();
            if (! $locked) {
                return ['ride' => null, 'duplicate' => false];
            }
            if ($locked->completed_at !== null) {
                return ['ride' => $locked->fresh(), 'duplicate' => true];
            }

            $completedAt = isset($data['completedAt'])
                ? \Illuminate\Support\Carbon::parse($data['completedAt'])
                : now();
            $effectiveStartedAt = $locked->started_at ?? $startedAt;
            if ($effectiveStartedAt === null && isset($data['startedAt'])) {
                $effectiveStartedAt = \Illuminate\Support\Carbon::parse($data['startedAt']);
            }
            if ($effectiveStartedAt !== null && $completedAt->lt($effectiveStartedAt)) {
                $completedAt = $effectiveStartedAt->copy()->addSeconds($durationSec);
            }

            $locked->status = 'completed';
            $locked->started_at = $effectiveStartedAt ?? $completedAt->copy()->subSeconds($durationSec);
            $locked->completed_at = $completedAt;
            $locked->actual_distance_km = $distanceKm;
            $locked->actual_duration_sec = $durationSec;
            $locked->final_breakdown = $breakdown;
            $locked->fare_amount = $breakdown['fareAmount'];
            $locked->commission_amount = $breakdown['commissionAmount'];
            $locked->driver_earnings = $breakdown['driverEarnings'];
            if (! empty($data['clientTripUuid']) && empty($locked->client_trip_uuid)) {
                $locked->client_trip_uuid = $data['clientTripUuid'];
            }
            if ($idempotencyKey !== '') {
                $locked->synced_offline_at = now();
            }
            $locked->timeline = $this->appendTimeline($locked->timeline, 'completed', $locked->completed_at);
            $locked->save();

            if ($locked->passenger_id) {
                Passenger::where('id', $locked->passenger_id)->increment('total_rides');
            }

            if (isset($data['finalPoint'])) {
                DB::table('ride_track_points')->insertOrIgnore([[
                    'client_point_id' => 'final_' . $locked->id,
                    'ride_id' => $locked->id,
                    'latitude' => (float) $data['finalPoint']['lat'],
                    'longitude' => (float) $data['finalPoint']['lng'],
                    'recorded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]]);
            }

            if ($idempotencyKey !== '') {
                DB::table('ride_sync_keys')->insertOrIgnore([
                    'idempotency_key' => $idempotencyKey,
                    'ride_id' => $locked->id,
                    'endpoint' => 'complete',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return ['ride' => $locked->fresh(), 'duplicate' => false];
        });

        $ride = $result['ride'];
        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Trip not found.'], 404);
        }
        if ($result['duplicate'] ?? false) {
            return response()->json([
                'data' => $ride->toApiArray(),
                'fare' => $ride->final_breakdown ?? $ride->fare_breakdown,
                'duplicate' => true,
            ]);
        }

        try {
            app(WalletService::class)->deductCommissionForRide($ride);
            $ride = $ride->fresh();
        } catch (\Throwable $e) {
            report($e);
        }

        $this->publishTripEvent($ride, 'trip.completed', [
            'rideId' => $ride->id,
            'reference' => $ride->reference,
            'status' => 'completed',
            'distanceKm' => $ride->actual_distance_km,
            'durationSec' => $ride->actual_duration_sec,
            'fareAmount' => $ride->fare_amount,
            'driverEarnings' => $ride->driver_earnings,
            'commissionAmount' => $ride->commission_amount,
            'completedAt' => optional($ride->completed_at)->toISOString(),
        ]);

        try {
            $driver = $request->attributes->get('driver');
            if ($driver) {
                $driver = \App\Models\Driver::where('id', $driver->id)->lockForUpdate()->first() ?? $driver;
                $hasOtherActiveTrip = \App\Models\Ride::where('driver_id', $driver->id)
                    ->whereIn('status', ['accepted','in_progress'])
                    ->where('id', '!=', $ride->id)
                    ->exists();
                $wasManualOffline = $driver->offline_reason === 'manual';
                if ($hasOtherActiveTrip) {
                    $driver->availability = 'busy';
                    $driver->connection_status = 'connected';
                } elseif ($wasManualOffline) {
                    $driver->availability = 'offline';
                    $driver->connection_status = 'disconnected';
                    $driver->active_trip_id = null;
                } else {
                    $driver->availability = 'online';
                    $driver->connection_status = 'connected';
                    $driver->active_trip_id = null;
                    $driver->offline_reason = null;
                }
                $driver->last_heartbeat_at = now();
                $driver->last_seen_at = now();
                $driver->last_location_at = now();
                $driver->save();
                $ably = app(\App\Services\AblyService::class);
                if ($ably->enabled()) {
                    $payload = [
                        'driverId' => $driver->id,
                        'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
                        'phone' => $driver->phone,
                        'availability' => $hasOtherActiveTrip ? 'on_trip' : (($driver->availability === 'online') ? 'online' : 'offline'),
                        'connectionStatus' => $driver->connection_status,
                        'isOnline' => $driver->availability === 'online',
                        'onTrip' => $hasOtherActiveTrip,
                        'activeTripId' => $hasOtherActiveTrip ? $driver->active_trip_id : null,
                        'lastSeenAt' => now()->toISOString(),
                    ];
                    $ably->publish($ably->prefix() . ':drivers', 'availability.changed', $payload);
                    $ably->publish($ably->prefix() . ':drivers', 'trip.completed', $payload);
                }
            }
        } catch (\Throwable $e) { report($e); }

        return response()->json([
            'data' => $ride->toApiArray(),
            'fare' => $breakdown,
        ]);
    }

    /**
     * The driver's currently open trip, used for crash / restart recovery.
     */
    public function active(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $ride = Ride::where('driver_id', $driver->id)
            ->whereIn('status', ['accepted', 'driver_arriving', 'arrived', 'waiting_for_passenger', 'in_progress'])
            ->orderByDesc('created_at')
            ->first();

        if (! $ride) {
            return response()->json(['data' => null, 'serverTime' => now()->toISOString()]);
        }

        return response()->json([
            'data' => $ride->toApiArray(),
            'trackPoints' => DB::table('ride_track_points')->where('ride_id', $ride->id)->count(),
            'serverTime' => now()->toISOString(),
        ]);
    }

    public function show(Request $request, string $rideId): JsonResponse
    {
        $ride = $this->driverRide($request, $rideId);
        if ($ride instanceof JsonResponse) {
            return $ride;
        }

        return response()->json([
            'data' => $ride->toApiArray(),
            'fare' => $ride->final_breakdown ?? $ride->fare_breakdown,
            'trackPoints' => DB::table('ride_track_points')->where('ride_id', $ride->id)->count(),
            'serverTime' => now()->toISOString(),
        ]);
    }

    /**
     * Finds the company passenger record for a booked phone number so the trip
     * is linked to the real customer and can show their avatar / rating. A new
     * passenger typed by the driver is saved automatically and reused later.
     */
    private function resolvePassenger(string $phone, ?string $companyId, string $name): ?Passenger
    {
        $existing = Passenger::query()
            ->where('phone', $phone)
            ->when($companyId, function ($query) use ($companyId) {
                $query->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                });
            })
            ->orderByDesc('total_rides')
            ->first();

        if ($existing) {
            return $existing;
        }

        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return null;
        }

        $company = $companyId ?: Company::query()->orderBy('id')->value('id');
        if (! $company) {
            return null;
        }

        try {
            return Passenger::create([
                'id' => 'pas_' . Str::lower(Str::random(10)),
                'company_id' => $company,
                'name' => $name,
                'phone' => $phone,
                'email' => null,
                'status' => 'active',
                'total_rides' => 0,
                'wallet_balance' => 0,
                'rating' => 5.0,
                'complaints_count' => 0,
                'notes' => '',
            ]);
        } catch (\Throwable) {
            // A concurrent request may have saved the number first.
            return Passenger::query()
                ->where('phone', $phone)
                ->orderByDesc('total_rides')
                ->first();
        }
    }

    /**
     * Only the fields a driver needs to confirm the passenger in the car are
     * returned. Wallet balances, notes and complaint history stay private.
     *
     * @return array<string, mixed>|null
     */
    private function publicPassenger(?Passenger $passenger): ?array
    {
        if (! $passenger) {
            return null;
        }

        return [
            'id' => $passenger->id,
            'name' => $passenger->name,
            'phone' => $passenger->phone,
            'avatarUrl' => $passenger->avatar_url,
            'rating' => $passenger->rating !== null ? (float) $passenger->rating : null,
            'totalRides' => (int) $passenger->total_rides,
        ];
    }

    /**
     * Resolves the ride owned by the authenticated driver.
     *
     * @return Ride|JsonResponse
     */
    private function driverRide(Request $request, string $rideId): Ride|JsonResponse
    {
        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $ride = Ride::where('id', $rideId)->where('driver_id', $driver->id)->first();
        if (! $ride) {
            return response()->json(['ok' => false, 'message' => 'Trip not found.'], 404);
        }

        return $ride;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $timeline
     * @return array<int, array<string, mixed>>
     */
    private function appendTimeline(?array $timeline, string $status, mixed $at): array
    {
        $timeline = is_array($timeline) ? $timeline : [];
        $timeline[] = [
            'status' => $status,
            'timestamp' => $at instanceof \DateTimeInterface
                ? \Illuminate\Support\Carbon::instance($at)->toISOString()
                : now()->toISOString(),
            'actor' => 'driver',
        ];

        return $timeline;
    }

    /**
     * Best-effort realtime update. A missing key or network error must never
     * fail the trip operation itself.
     */
    private function publishTripEvent(Ride $ride, string $event, array $payload): void
    {
        try {
            $ably = app(\App\Services\AblyService::class);
            if (! $ably->enabled()) {
                return;
            }
            $prefix = $ably->prefix();
            $ably->publish($prefix . ':driver:' . $ride->driver_id, $event, $payload);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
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

        return is_array($company?->fare_config) ? $company->fare_config : [];
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'YH-' . now()->format('Ymd') . '-' . random_int(10000, 99999);
        } while (Ride::where('reference', $reference)->exists());

        return $reference;
    }
}
