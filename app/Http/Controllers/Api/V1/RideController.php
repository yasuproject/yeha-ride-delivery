<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Driver;
use App\Models\Ride;
use App\Services\FareCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RideController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Ride::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (Ride $ride) => $ride->toApiArray()),
        ]);
    }

    public function storeBooking(Request $request): JsonResponse
    {
        $data = $request->validate([
            'passengerId' => ['required', 'string'],
            'passengerName' => ['required', 'string'],
            'passengerPhone' => ['required', 'string'],
            'pickup' => ['required', 'array'],
            'destination' => ['required', 'array'],
            'paymentMethod' => ['required', 'string'],
            'source' => ['required', 'string'],
            'actorName' => ['sometimes', 'string'],
            'driverId' => ['nullable', 'string'],
            'driverName' => ['nullable', 'string'],
            'driverPhone' => ['nullable', 'string'],
            'driverPlate' => ['nullable', 'string'],
            'scheduledFor' => ['nullable', 'string'],
        ]);

        $companyId = $this->tenantId($request) ?? $request->user()->company_id;
        $company = Company::find($companyId);
        $fareConfig = $company?->fare_config ?? [];

        $distanceKm = FareCalculator::distanceKm($data['pickup'], $data['destination']);
        $durationMin = FareCalculator::estimateDurationMin($distanceKm);
        $fare = FareCalculator::calculate($distanceKm, $durationMin, $fareConfig);

        $status = ! empty($data['driverId']) ? 'driver_assigned' : 'searching';
        $actor = $data['actorName'] ?? $request->user()->name;
        $now = now()->toISOString();

        $ride = Ride::create([
            'id' => 'ride_'.now()->getTimestampMs(),
            'reference' => $this->uniqueReference(),
            'company_id' => $companyId,
            'passenger_id' => $data['passengerId'],
            'passenger_name' => $data['passengerName'],
            'passenger_phone' => $data['passengerPhone'],
            'driver_id' => $data['driverId'] ?? null,
            'driver_name' => $data['driverName'] ?? null,
            'driver_phone' => $data['driverPhone'] ?? null,
            'driver_plate' => $data['driverPlate'] ?? null,
            'pickup' => $data['pickup'],
            'destination' => $data['destination'],
            'distance_km' => $distanceKm,
            'duration_min' => $durationMin,
            'fare_amount' => $fare['fareAmount'],
            'commission_amount' => $fare['commissionAmount'],
            'driver_earnings' => $fare['driverEarnings'],
            'currency' => $fareConfig['currency'] ?? 'ETB',
            'payment_method' => $data['paymentMethod'],
            'payment_status' => 'pending',
            'status' => $status,
            'source' => $data['source'],
            'scheduled_for' => $data['scheduledFor'] ?? null,
            'timeline' => [
                ['status' => 'pending', 'timestamp' => $now, 'actor' => $actor],
                ['status' => $status, 'timestamp' => $now, 'actor' => $actor],
            ],
        ]);

        return response()->json($ride->toApiArray(), 201);
    }

    public function assign(Request $request, string $rideId): JsonResponse
    {
        $data = $request->validate([
            'driverId' => ['required', 'string'],
            'actorName' => ['sometimes', 'string'],
        ]);

        $ride = Ride::findOrFail($rideId);
        $driver = Driver::findOrFail($data['driverId']);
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

        return response()->json($ride->fresh()->toApiArray());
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
}
