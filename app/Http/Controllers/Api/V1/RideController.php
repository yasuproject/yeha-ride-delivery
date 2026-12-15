<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ride;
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

}
