<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RoutingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RouteController extends Controller
{
    /**
     * Road distance and driving duration via OSRM. The endpoint is configured
     * through OSRM_BASE_URL so production never depends on the public demo
     * server. Results are cached by rounded coordinates because dozens of
     * drivers quote the same popular routes.
     */
    public function estimate(Request $request, RoutingService $routing): JsonResponse
    {
        $data = $request->validate([
            'pickup' => ['required', 'array'],
            'pickup.lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup.lng' => ['required', 'numeric', 'between:-180,180'],
            'destination' => ['required', 'array'],
            'destination.lat' => ['required', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        try {
            $result = $routing->estimate($data['pickup'], $data['destination']);
            return response()->json(['data' => $result]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
