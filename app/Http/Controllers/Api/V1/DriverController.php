<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DriverController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Driver::query()->orderBy('name');

        if ($request->query('scope') !== 'platform') {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where('company_id', $tenantId);
            }
        }

        return response()->json([
            'data' => $query->get()->map(fn (Driver $driver) => $driver->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'email' => ['nullable', 'string'],
            'avatarUrl' => ['nullable', 'string'],
            'vehicleModel' => ['required', 'string'],
            'vehicleColor' => ['required', 'string'],
            'plateNumber' => ['required', 'string'],
            'vehicleType' => ['sometimes', 'string'],
            'availability' => ['sometimes', 'string'],
            'verificationStatus' => ['sometimes', 'string'],
            'location' => ['nullable', 'array'],
            'documents' => ['sometimes', 'array'],
        ]);

        $driver = Driver::create([
            'id' => 'drv_'.Str::lower(Str::random(10)),
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'name' => $data['name'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'avatar_url' => $data['avatarUrl'] ?? null,
            'vehicle_model' => $data['vehicleModel'],
            'vehicle_color' => $data['vehicleColor'],
            'plate_number' => $data['plateNumber'],
            'vehicle_type' => $data['vehicleType'] ?? 'sedan',
            'availability' => $data['availability'] ?? 'offline',
            'verification_status' => $data['verificationStatus'] ?? 'pending',
            'location' => $data['location'] ?? ['lat' => 13.4967, 'lng' => 39.4753, 'address' => 'Mekelle'],
            'last_location_at' => now(),
            'rating' => 5.0,
            'total_rides' => 0,
            'earnings_today' => 0,
            'wallet_balance' => 0,
            'complaints_count' => 0,
            'joined_at' => now()->toDateString(),
            'documents' => $data['documents'] ?? [],
        ]);

        return response()->json($driver->toApiArray(), 201);
    }

    public function updateVerification(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'verificationStatus' => ['required', 'in:approved,pending,rejected,suspended'],
        ]);

        $driver = Driver::findOrFail($id);
        $driver->verification_status = $data['verificationStatus'];

        if (in_array($data['verificationStatus'], ['suspended', 'rejected'], true)) {
            $driver->availability = 'offline';
        }

        $driver->save();

        return response()->json($driver->fresh()->toApiArray());
    }

    public function updateAvailability(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'availability' => ['required', 'in:online,busy,offline'],
        ]);

        $driver = Driver::findOrFail($id);
        $driver->availability = $data['availability'];
        $driver->last_location_at = now();
        $driver->save();

        return response()->json($driver->fresh()->toApiArray());
    }
}
