<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispatchOffer;
use App\Models\Ride;
use App\Services\DispatchMatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DriverDispatchController extends Controller
{
    public function offers(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $offers = DispatchOffer::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function (DispatchOffer $offer) {
                $ride = Ride::find($offer->ride_id);
                return [
                    'id' => $offer->id,
                    'rideId' => $offer->ride_id,
                    'status' => $offer->status,
                    'attempt' => $offer->attempt,
                    'distanceKm' => $offer->distance_km,
                    'expiresAt' => optional($offer->expires_at)->toISOString(),
                    'ride' => $ride?->toApiArray(),
                ];
            })->values();
        return response()->json(['data' => $offers]);
    }

    public function accept(Request $request, string $rideId, DispatchMatchingService $matching): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $result = $matching->accept($rideId, $driver);
        return response()->json($result, $result['status'] ?? 200);
    }

    public function reject(Request $request, string $rideId, DispatchMatchingService $matching): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $result = $matching->reject($rideId, $driver, $data['reason'] ?? null);
        return response()->json($result, $result['status'] ?? 200);
    }

    public function expirePending(Request $request, DispatchMatchingService $matching): JsonResponse
    {
        // Simple ops hook; can be called by scheduler/dashboard.
        $count = $matching->expirePending();
        return response()->json(['ok' => true, 'expired' => $count]);
    }
}
