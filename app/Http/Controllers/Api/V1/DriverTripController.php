<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\FareSetting;
use App\Models\Ride;
use App\Services\FareCalculator;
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

        $existing = Ride::where('client_request_id', $data['requestId'])
            ->where('driver_id', $driver->id)
            ->first();
        if ($existing) {
            return response()->json([
                'data' => $existing->toApiArray(),
                'fare' => $existing->fare_breakdown,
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

        $fareConfig = $this->fareConfig($data['category'] ?? null, $companyId);
        $breakdown = FareCalculator::breakdown($distanceKm, $durationMin, $fareConfig);

        $now = now()->toISOString();
        $payload = [
            'id' => 'ride_' . now()->getTimestampMs() . '_' . Str::lower(Str::random(4)),
            'reference' => $this->uniqueReference(),
            'client_request_id' => $data['requestId'],
            'company_id' => $companyId,
            'passenger_id' => null,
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
                'duplicate' => true,
            ]);
        }

        return response()->json([
            'data' => $ride->toApiArray(),
            'fare' => $breakdown,
        ], 201);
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
