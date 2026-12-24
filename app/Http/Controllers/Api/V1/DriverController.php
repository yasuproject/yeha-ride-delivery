<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Rules\EthiopianPhone;
use App\Services\SmsEthiopiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DriverController extends Controller
{
    public function index(Request $request, \App\Services\AblyService $ably): JsonResponse
    {
        $query = Driver::query()->orderBy('name');

        if ($request->query('scope') !== 'platform') {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where(function ($q) use ($tenantId) {
                    $q->where('company_id', $tenantId)->orWhereNull('company_id');
                });
            }
        }

        $drivers = $query->get();
        $ids = $drivers->pluck('id')->all();

        $stats = collect();
        if (!empty($ids)) {
            $stats = \App\Models\Ride::query()
                ->select('driver_id')
                ->selectRaw("COUNT(*) as total_trips")
                ->selectRaw("COALESCE(SUM(COALESCE(actual_distance_km, distance_km, 0)), 0) as total_distance_km")
                ->selectRaw("COALESCE(SUM(COALESCE(driver_earnings, 0)), 0) as driver_earnings")
                ->selectRaw("COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as company_earnings")
                ->whereIn('driver_id', $ids)
                ->where('status', 'completed')
                ->groupBy('driver_id')
                ->get()
                ->keyBy('driver_id');
        }

        $wallets = collect();
        if (!empty($ids)) {
            $wallets = \App\Models\DriverWallet::whereIn('driver_id', $ids)->get()->keyBy('driver_id');
        }

        $activeTrips = collect();
        if (!empty($ids)) {
            $activeTrips = \App\Models\Ride::whereIn('driver_id', $ids)
                ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
                ->orderByDesc('created_at')
                ->get()
                ->keyBy('driver_id');
        }
        $activeTripDriverIds = $activeTrips->map(fn($r) => $r->id)->all();
        $activeTripDriverIds = array_flip(array_values($activeTripDriverIds));

        $staleAfter = max(60, (int) config('services.ably.stale_timeout_seconds', 180));

        return response()->json([
            'data' => $drivers->map(function (Driver $driver) use ($stats, $wallets, $activeTrips, $staleAfter, $ably) {
                $row = $stats->get($driver->id);
                $wallet = $wallets->get($driver->id);
                $activeTrip = $activeTrips->get($driver->id);
                $payload = $driver->toApiArray();
                $payload['walletBalance'] = round((float) ($wallet->available_balance ?? $driver->wallet_balance ?? 0), 2);
                $payload['totalTrips'] = (int) ($row->total_trips ?? 0);
                $payload['totalDistanceKm'] = round((float) ($row->total_distance_km ?? 0), 2);
                $payload['driverEarnings'] = round((float) ($row->driver_earnings ?? 0), 2);
                $payload['companyEarnings'] = round((float) ($row->company_earnings ?? 0), 2);

                $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
                $isStale = $lastSeen ? \Illuminate\Support\Carbon::parse($lastSeen)->lt(now()->subSeconds($staleAfter)) : true;
                $onTrip = $activeTrip !== null;

                // Resolve status transitions on every dashboard read so an offline
                // driver appears without waiting for the app to report again.
                // An active trip is never flipped to offline by a connectivity timeout.
                $changed = false;
                $event = null;
                if (! $onTrip) {
                    if ($isStale && in_array($driver->availability, ['online', 'busy'], true)) {
                        $driver->availability = 'offline';
                        $driver->connection_status = 'disconnected';
                        $driver->offline_reason = $driver->offline_reason ?: 'heartbeat_timeout';
                        $changed = true;
                        $event = 'driver.offline';
                    } elseif (! $isStale && $driver->availability === 'offline' && $driver->offline_reason === 'heartbeat_timeout') {
                        // Heartbeat resumed after the 3-minute timeout: restore online.
                        $driver->availability = 'online';
                        $driver->connection_status = 'connected';
                        $driver->offline_reason = null;
                        $changed = true;
                        $event = 'driver.online';
                    }
                } elseif ($driver->availability !== 'busy' || $driver->active_trip_id !== $activeTrip->id) {
                    $driver->availability = 'busy';
                    $driver->active_trip_id = $activeTrip->id;
                    $driver->offline_reason = null;
                    $changed = true;
                    $event = 'availability.changed';
                }
                if ($changed) {
                    $driver->save();
                }

                $availability = $onTrip ? 'on_trip' : ((($driver->availability === 'online' || $driver->availability === 'busy') && !$isStale) ? 'online' : 'offline');
                $connectionStatus = $onTrip ? ($isStale ? 'disconnected' : 'connected') : ($availability === 'online' ? 'connected' : 'disconnected');

                $progressPct = null;
                if ($activeTrip) {
                    $planned = (float) ($activeTrip->distance_km ?? 0);
                    $actual = (float) ($activeTrip->actual_distance_km ?? 0);
                    if ($planned > 0) {
                        $progressPct = max(0, min(99, (int) round(($actual / $planned) * 100)));
                    } elseif (($activeTrip->duration_min ?? 0) > 0 && $activeTrip->started_at) {
                        $elapsed = max(0, now()->diffInMinutes($activeTrip->started_at));
                        $progressPct = max(0, min(99, (int) round(($elapsed / max(1, (int) $activeTrip->duration_min)) * 100)));
                    } else {
                        $progressPct = 0;
                    }
                    if (($activeTrip->status ?? '') === 'completed') $progressPct = 100;
                }

                $payload['onTrip'] = $onTrip;
                $payload['isOnline'] = $availability === 'online';
                $payload['activeTripId'] = $activeTrip?->id;
                $payload['activeTripStatus'] = $activeTrip?->status;
                $payload['activeTripStartedAt'] = $activeTrip?->started_at?->toISOString();
                $payload['activeTripProgressPct'] = $progressPct;
                $payload['tripProgressPct'] = $progressPct;
                $payload['availability'] = $availability;
                $payload['status'] = $availability;
                $payload['connectionStatus'] = $connectionStatus;
                $payload['offlineReason'] = $driver->offline_reason;
                $payload['driverId'] = $driver->id;
                $payload['lastHeartbeatAt'] = $driver->last_heartbeat_at?->toISOString();
                $payload['lastSeenAt'] = $lastSeen ? \Illuminate\Support\Carbon::parse($lastSeen)->toISOString() : null;
                // Privacy: do not expose live GPS coordinates while on an active trip.
                $payload['lastLocationAt'] = $onTrip ? null : ($driver->last_location_at?->toISOString());
                $payload['location'] = $onTrip ? null : $driver->location;

                if ($changed && $ably->enabled()) {
                    try {
                        $channel = $ably->prefix() . ':drivers';
                        $ably->publish($channel, 'availability.changed', $payload);
                        if ($event) {
                            $ably->publish($channel, $event, $payload);
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                return $payload;
            }),
        ]);
    }


    private function driverPayload(Driver $driver): array
    {
        $row = \App\Models\Ride::query()
            ->selectRaw("COUNT(*) as total_trips")
            ->selectRaw("COALESCE(SUM(COALESCE(actual_distance_km, distance_km, 0)), 0) as total_distance_km")
            ->selectRaw("COALESCE(SUM(COALESCE(driver_earnings, 0)), 0) as driver_earnings")
            ->selectRaw("COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as company_earnings")
            ->where('driver_id', $driver->id)
            ->where('status', 'completed')
            ->first();
        $wallet = \App\Models\DriverWallet::where('driver_id', $driver->id)->first();

        $payload = $driver->toApiArray();
        $payload['walletBalance'] = round((float) ($wallet->available_balance ?? $driver->wallet_balance ?? 0), 2);
        $payload['totalTrips'] = (int) ($row->total_trips ?? 0);
        $payload['totalDistanceKm'] = round((float) ($row->total_distance_km ?? 0), 2);
        $payload['driverEarnings'] = round((float) ($row->driver_earnings ?? 0), 2);
        $payload['companyEarnings'] = round((float) ($row->company_earnings ?? 0), 2);

        $latestLocation = \App\Models\DriverLocation::query()
            ->where('driver_id', $driver->id)
            ->first();
        if ($latestLocation) {
            $payload['location'] = [
                'lat' => (float) $latestLocation->latitude,
                'lng' => (float) $latestLocation->longitude,
                'accuracyM' => $latestLocation->accuracy !== null ? (float) $latestLocation->accuracy : null,
                'capturedAt' => optional($latestLocation->recorded_at)->toISOString(),
            ];
            $payload['lastLocationAt'] = optional($latestLocation->last_seen_at)->toISOString();
            $payload['locationRecord'] = [
                'latitude' => (float) $latestLocation->latitude,
                'longitude' => (float) $latestLocation->longitude,
                'accuracy' => $latestLocation->accuracy !== null ? (float) $latestLocation->accuracy : null,
                'recordedAt' => optional($latestLocation->recorded_at)->toISOString(),
                'lastSeenAt' => optional($latestLocation->last_seen_at)->toISOString(),
            ];
        } else {
            // Keep existing legacy payload shape; frontend can still read it.
            $payload['locationRecord'] = null;
        }

        return $payload;
    }
    public function store(Request $request): JsonResponse
    {
        // Normalize phone before validation (supports 09..., 9..., +2510..., etc.)
        if ($request->has('phone')) {
            $request->merge([
                'phone' => EthiopianPhone::normalize((string) $request->input('phone', '')),
            ]);
        }

        $data = $request->validate([
            'firstName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:200'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'email' => ['nullable', 'string', 'email', 'max:150'],
            'avatarUrl' => ['nullable', 'string'],
            'profileImage' => ['nullable', 'file', 'image', 'max:5120'],
            'vehicleModel' => ['required', 'string', 'max:150'],
            'vehicleColor' => ['nullable', 'string', 'max:50'],
            'plateNumber' => ['required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['nullable', 'string', 'max:100'],
            'vehicleType' => ['sometimes', 'string', 'max:50'],
            'serviceTypes' => ['nullable', 'array'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
            'availability' => ['sometimes', 'string'],
            'verificationStatus' => ['sometimes', 'string'],
            'location' => ['nullable', 'array'],
            'documents' => ['sometimes', 'array'],
            'carImage' => ['nullable', 'file', 'image', 'max:5120'],
            'driverLicenseImage' => ['nullable', 'file', 'image', 'max:5120'],
            'libreImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdFrontImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdBackImage' => ['nullable', 'file', 'image', 'max:5120'],
        ]);

        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $fullName = trim((string) ($data['name'] ?? ''));
        if ($fullName === '') {
            $fullName = trim($firstName . ' ' . $lastName);
        }
        if ($firstName === '' && $fullName !== '') {
            $parts = preg_split('/\s+/', $fullName, 2);
            $firstName = $parts[0] ?? '';
            $lastName = $parts[1] ?? '';
        }

        $disk = 'public';
        $upload = function (string $key) use ($request, $disk): ?string {
            if (!$request->hasFile($key)) return null;
            $path = $request->file($key)->store('drivers', $disk);
            return '/storage/' . ltrim($path, '/');
        };

        $profileImage = $upload('profileImage');

        $driver = Driver::create([
            'id' => 'drv_' . Str::lower(Str::random(10)),
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'first_name' => $firstName ?: null,
            'last_name' => $lastName ?: null,
            'name' => $fullName ?: ($data['phone']),
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'avatar_url' => $profileImage ?: ($data['avatarUrl'] ?? null),
            'car_image' => $upload('carImage'),
            'driver_license_image' => $upload('driverLicenseImage'),
            'libre_image' => $upload('libreImage'),
            'national_id_front_image' => $upload('nationalIdFrontImage'),
            'national_id_back_image' => $upload('nationalIdBackImage'),
            'vehicle_model' => $data['vehicleModel'],
            'vehicle_color' => $data['vehicleColor'] ?? 'Black',
            'plate_number' => $data['plateNumber'],
            'driving_license_number' => $data['drivingLicenseNumber'] ?? null,
            'vehicle_type' => $data['vehicleType'] ?? 'sedan',
            'service_types' => $data['serviceTypes'] ?? ['ride'],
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

        return response()->json($this->driverPayload($driver), 201);
    }

    public function updateVerification(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'verificationStatus' => ['required', 'in:approved,pending,rejected,suspended'],
        ]);

        $driver = Driver::findOrFail($id);
        $previousStatus = $driver->verification_status;
        $driver->verification_status = $data['verificationStatus'];

        if (in_array($data['verificationStatus'], ['suspended', 'rejected'], true)) {
            $driver->availability = 'offline';
        }

        $driver->save();
        $driver = $driver->fresh();

        if ($data['verificationStatus'] === 'approved' && $previousStatus !== 'approved') {
            $fullName = trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? ''));
            if ($fullName === '') {
                $fullName = $driver->name ?: 'Driver';
            }
            $message = "Hello {$fullName}, your Yeha Ride registration is approved. You can start driving now.";
            app(SmsEthiopiaService::class)->send((string) $driver->phone, $message);
        }

        return response()->json($this->driverPayload($driver));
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

        return response()->json($this->driverPayload($driver->fresh()));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $driver = Driver::findOrFail($id);
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'firstName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lastName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'phone' => ['sometimes', 'required', 'string', new EthiopianPhone],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:150'],
            'vehicleModel' => ['sometimes', 'required', 'string', 'max:150'],
            'vehicleColor' => ['sometimes', 'nullable', 'string', 'max:50'],
            'plateNumber' => ['sometimes', 'required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['sometimes', 'nullable', 'string', 'max:100'],
            'serviceTypes' => ['sometimes', 'nullable', 'array'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
        ]);

        $map = [
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'name' => 'name',
            'phone' => 'phone',
            'email' => 'email',
            'vehicleModel' => 'vehicle_model',
            'vehicleColor' => 'vehicle_color',
            'plateNumber' => 'plate_number',
            'drivingLicenseNumber' => 'driving_license_number',
            'serviceTypes' => 'service_types',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $data)) $driver->{$col} = $data[$in];
        }
        $first = $driver->first_name ?: '';
        $last = $driver->last_name ?: '';
        $full = trim($first . ' ' . $last);
        if ($full !== '') $driver->name = $full;
        $driver->save();

        return response()->json($this->driverPayload($driver->fresh()));
    }

    public function destroy(string $id): JsonResponse
    {
        $driver = Driver::findOrFail($id);
        $driver->delete();
        return response()->json(['ok' => true]);
    }
}
