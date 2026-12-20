<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\SosAlert;
use App\Services\AblyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SosAlertController extends Controller
{
    // Driver app: create SOS alert
    public function store(Request $request, AblyService $ably): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'rideId' => ['nullable', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:1000'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $alert = SosAlert::create([
            'id' => (string) Str::uuid(),
            'company_id' => $driver->company_id ?? null,
            'driver_id' => $driver->id,
            'ride_id' => $data['rideId'] ?? $driver->active_trip_id,
            'status' => 'open',
            'message' => $data['message'] ?? null,
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
            'source' => 'driver_app',
            'meta' => [
                'driverName' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
                'driverPhone' => $driver->phone,
                'plate' => $driver->plate_number,
            ],
        ]);

        $payload = $this->payload($alert->fresh(['driver']));
        $this->publish($ably, $alert, 'sos.created', $payload);

        return response()->json(['ok' => true, 'data' => $payload], 201);
    }

    // Driver app: list my SOS alerts (latest)
    public function myAlerts(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $items = SosAlert::where('driver_id', $driver->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn ($a) => $this->payload($a))
            ->values();

        return response()->json(['data' => $items]);
    }

    // Admin: list SOS alerts
    public function index(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $q = SosAlert::query()->with('driver:id,name,phone,plate_number,company_id')->orderByDesc('created_at');
        if ($status !== '' && $status !== 'all') $q->where('status', $status);
        $items = $q->limit(100)->get()->map(fn ($a) => $this->payload($a))->values();
        return response()->json(['data' => $items]);
    }

    // Admin: update status
    public function update(Request $request, string $id, AblyService $ably): JsonResponse
    {
        $alert = SosAlert::findOrFail($id);
        $data = $request->validate([
            'status' => ['required', 'in:open,acknowledged,resolved'],
        ]);
        $alert->status = $data['status'];
        if ($data['status'] === 'resolved') {
            $alert->resolved_at = now();
            $alert->resolved_by = $request->user()?->id;
        } elseif ($data['status'] !== 'resolved') {
            $alert->resolved_at = null;
        }
        $alert->save();

        $payload = $this->payload($alert->fresh(['driver']));
        $this->publish($ably, $alert, 'sos.updated', $payload);

        return response()->json(['ok' => true, 'data' => $payload]);
    }

    private function payload(SosAlert $alert): array
    {
        $driver = $alert->relationLoaded('driver') ? $alert->driver : Driver::find($alert->driver_id);
        return [
            'id' => $alert->id,
            'driverId' => $alert->driver_id,
            'driverName' => $driver?->name ?: ($alert->meta['driverName'] ?? null),
            'driverPhone' => $driver?->phone ?: ($alert->meta['driverPhone'] ?? null),
            'plate' => $driver?->plate_number ?: ($alert->meta['plate'] ?? null),
            'rideId' => $alert->ride_id,
            'status' => $alert->status,
            'message' => $alert->message,
            'lat' => $alert->lat !== null ? (float) $alert->lat : null,
            'lng' => $alert->lng !== null ? (float) $alert->lng : null,
            'source' => $alert->source,
            'createdAt' => optional($alert->created_at)->toIso8601String(),
            'resolvedAt' => optional($alert->resolved_at)->toIso8601String(),
        ];
    }

    private function publish(AblyService $ably, SosAlert $alert, string $event, array $payload): void
    {
        try {
            $prefix = $ably->prefix();
            $ably->publish($prefix . ':drivers', $event, $payload);
            $ably->publish($prefix . ':driver:' . $alert->driver_id, $event, $payload);
            $ably->publish($prefix . ':dispatch', $event, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
