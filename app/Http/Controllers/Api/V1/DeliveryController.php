<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Driver;
use App\Services\FareCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Delivery::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (Delivery $delivery) => $delivery->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'senderName' => ['required', 'string'],
            'senderPhone' => ['required', 'string'],
            'recipientName' => ['required', 'string'],
            'recipientPhone' => ['required', 'string'],
            'pickup' => ['required', 'array'],
            'dropoff' => ['required', 'array'],
            'packageDescription' => ['nullable', 'string'],
            'weightKg' => ['sometimes', 'numeric'],
            'courierId' => ['nullable', 'string'],
            'courierName' => ['nullable', 'string'],
        ]);

        $companyId = $this->tenantId($request) ?? $request->user()->company_id;
        $company = Company::find($companyId);
        $fareConfig = $company?->fare_config ?? [];

        $distanceKm = FareCalculator::distanceKm($data['pickup'], $data['dropoff']);
        $feeAmount = FareCalculator::deliveryFee($distanceKm, $fareConfig);

        $delivery = Delivery::create([
            'id' => 'del_'.now()->getTimestampMs(),
            'tracking_code' => $this->uniqueTrackingCode(),
            'company_id' => $companyId,
            'sender_name' => $data['senderName'],
            'sender_phone' => $data['senderPhone'],
            'recipient_name' => $data['recipientName'],
            'recipient_phone' => $data['recipientPhone'],
            'pickup' => $data['pickup'],
            'dropoff' => $data['dropoff'],
            'package_description' => $data['packageDescription'] ?? '',
            'weight_kg' => $data['weightKg'] ?? 0,
            'distance_km' => $distanceKm,
            'fee_amount' => $feeAmount,
            'currency' => $fareConfig['currency'] ?? 'ETB',
            'courier_id' => $data['courierId'] ?? null,
            'courier_name' => $data['courierName'] ?? null,
            'status' => ! empty($data['courierId']) ? 'assigned' : 'pending',
        ]);

        return response()->json($delivery->toApiArray(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:pending,assigned,picked_up,in_transit,delivered,cancelled'],
            'courierId' => ['nullable', 'string'],
        ]);

        $delivery = Delivery::findOrFail($id);

        if (! empty($data['courierId'])) {
            $driver = Driver::find($data['courierId']);
            if ($driver) {
                $delivery->courier_id = $driver->id;
                $delivery->courier_name = $driver->name;
            }
        }

        if (isset($data['status'])) {
            $delivery->status = $data['status'];
        }

        $delivery->save();

        return response()->json($delivery->fresh()->toApiArray());
    }

    private function uniqueTrackingCode(): string
    {
        do {
            $code = 'YHD-'.random_int(1000, 9999);
        } while (Delivery::where('tracking_code', $code)->exists());

        return $code;
    }
}
