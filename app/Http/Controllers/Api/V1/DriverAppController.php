<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DriverDocument;
use App\Models\DriverNotification;
use App\Models\DriverSetting;
use App\Models\DriverSupportMessage;
use App\Models\DriverSupportTicket;
use App\Models\DriverVehicle;
use App\Models\PayoutRequest;
use App\Models\Ride;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DriverAppController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        return $this->bootstrap($request);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $driverId = $driver->id;
        $companyId = $driver->company_id;

        $rides = Ride::where('driver_id', $driverId)->orderByDesc('created_at')->limit(200)->get();
        $deliveries = Delivery::where('courier_id', $driverId)->orderByDesc('created_at')->limit(200)->get();
        $txns = Transaction::where('company_id', $companyId)
            ->where(function ($q) use ($driver) {
                $q->where('party_name', $driver->name)->orWhere('party_role', 'driver');
            })
            ->orderByDesc('created_at')->limit(200)->get();

        $completedRides = $rides->where('status', 'completed');
        $completedDeliveries = $deliveries->where('status', 'delivered');
        $today = now()->toDateString();
        $weekStart = now()->startOfWeek();
        $monthStart = now()->startOfMonth();

        $todayEarnings = $completedRides->filter(fn ($r) => optional($r->created_at)->toDateString() === $today)->sum('driver_earnings')
            + $completedDeliveries->filter(fn ($d) => optional($d->created_at)->toDateString() === $today)->sum('fee_amount');
        $weekEarnings = $completedRides->filter(fn ($r) => $r->created_at && $r->created_at >= $weekStart)->sum('driver_earnings')
            + $completedDeliveries->filter(fn ($d) => $d->created_at && $d->created_at >= $weekStart)->sum('fee_amount');
        $monthEarnings = $completedRides->filter(fn ($r) => $r->created_at && $r->created_at >= $monthStart)->sum('driver_earnings')
            + $completedDeliveries->filter(fn ($d) => $d->created_at && $d->created_at >= $monthStart)->sum('fee_amount');

        $settings = DriverSetting::firstOrCreate(['driver_id' => $driverId], []);
        $this->ensureDefaultDocsAndVehicle($driver);

        $notifications = DriverNotification::where('driver_id', $driverId)->orderByDesc('created_at')->limit(100)->get();
        $documents = DriverDocument::where('driver_id', $driverId)->orderBy('doc_type')->get();
        $vehicles = DriverVehicle::where('driver_id', $driverId)->orderByDesc('is_active')->orderByDesc('created_at')->get();
        $tickets = DriverSupportTicket::with('messages')->where('driver_id', $driverId)->orderByDesc('created_at')->limit(50)->get();

        $totalEarnings = (float) $completedRides->sum('driver_earnings') + (float) $completedDeliveries->sum('fee_amount');
        // Match dashboard driver-list metrics (same source of truth).
        $distanceTrips = $rides->whereIn('status', ['completed', 'in_progress', 'accepted']);
        $totalDistanceKm = (float) $distanceTrips->sum(fn ($r) => (float) ($r->actual_distance_km ?? $r->distance_km ?? 0));
        $totalTrips = (int) $distanceTrips->count();
        $todayTrips = $completedRides->filter(fn ($r) => optional($r->created_at)->toDateString() === $today)->count()
            + $completedDeliveries->filter(fn ($d) => optional($d->created_at)->toDateString() === $today)->count();
        $cancelledRides = $rides->where('status', 'cancelled')->count();
        $acceptanceRate = $rides->count() > 0 ? round(($completedRides->count() + $rides->where('status', 'in_progress')->count()) / max(1, $rides->count()), 2) : 1.0;
        $cancellationRate = $rides->count() > 0 ? round($cancelledRides / max(1, $rides->count()), 2) : 0.0;
        $daily = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            $dayEarnings = $completedRides->filter(fn ($r) => optional($r->created_at)->toDateString() === $day)->sum('driver_earnings')
                + $completedDeliveries->filter(fn ($d) => optional($d->created_at)->toDateString() === $day)->sum('fee_amount');
            $dayTrips = $completedRides->filter(fn ($r) => optional($r->created_at)->toDateString() === $day)->count()
                + $completedDeliveries->filter(fn ($d) => optional($d->created_at)->toDateString() === $day)->count();
            $daily[] = [
                'date' => $day,
                'label' => now()->subDays($i)->format('D'),
                'earnings' => round((float) $dayEarnings, 2),
                'trips' => $dayTrips,
            ];
        }
        $recentTrips = $rides->take(5)->map(fn ($r) => $r->toApiArray())->values();

        return response()->json([
            'data' => [
                'driver' => $driver->fresh()->toApiArray(),
                'summary' => [
                    'todayEarnings' => round((float) $todayEarnings, 2),
                    'todayTrips' => $todayTrips,
                    'totalEarnings' => round($totalEarnings, 2),
                    'totalDistanceKm' => round($totalDistanceKm, 2),
                    'totalTrips' => $totalTrips,
                    'weekEarnings' => round((float) $weekEarnings, 2),
                    'monthEarnings' => round((float) $monthEarnings, 2),
                    'rating' => (float) ($driver->rating ?? 5),
                    'completionRate' => $rides->count() > 0 ? round($completedRides->count() / max(1, $rides->count()), 2) : 1.0,
                    'acceptanceRate' => $acceptanceRate,
                    'cancellationRate' => $cancellationRate,
                ],
                'performance' => [
                    'daily' => $daily,
                ],
                'recentTrips' => $recentTrips,
                'earnings' => [
                    'today' => round((float) $todayEarnings, 2),
                    'week' => round((float) $weekEarnings, 2),
                    'month' => round((float) $monthEarnings, 2),
                    'trips' => $completedRides->count(),
                    'deliveries' => $completedDeliveries->count(),
                    'washes' => 0,
                    'km' => round($totalDistanceKm, 2),
                    'onlineHours' => 0,
                    'rating' => (float) ($driver->rating ?? 5),
                    'acceptanceRate' => $acceptanceRate,
                    'cancellationRate' => $cancellationRate,
                    'completionRate' => $rides->count() > 0 ? round($completedRides->count() / max(1, $rides->count()), 2) : 1.0,
                ],
                'wallet' => (function () use ($driver, $driverId, $completedRides, $totalEarnings) {
                    $wallet = \App\Models\DriverWallet::where('driver_id', $driverId)->first();
                    $settings = \App\Models\WalletSetting::where('company_id', $driver->company_id)->first() ?? \App\Models\WalletSetting::whereNull('company_id')->first();
                    $min = (float) ($settings->minimum_trip_wallet_balance ?? 200);
                    $warn = (float) ($settings->low_balance_warning ?? 300);
                    $available = round((float) ($wallet->available_balance ?? $driver->wallet_balance ?? 0), 2);
                    $status = $available < $min ? 'insufficient' : ($available < $warn ? 'low' : 'healthy');
                    return [
                        'available' => $available,
                        'pending' => round((float) PayoutRequest::where('driver_id', $driverId)->where('status', 'pending')->sum('amount'), 2),
                        'cashCollected' => round((float) $completedRides->where('payment_method', 'cash')->sum('fare_amount'), 2),
                        'lifetime' => round($totalEarnings, 2),
                        'currency' => 'ETB',
                        'totalDeposited' => round((float) ($wallet->total_deposited ?? 0), 2),
                        'totalCommissionDeducted' => round((float) ($wallet->total_commission_deducted ?? 0), 2),
                        'pendingRechargeAmount' => round((float) \App\Models\WalletRechargeRequest::where('driver_id', $driverId)->where('status', 'PENDING')->sum('amount'), 2),
                        'status' => $status,
                        'minimumTripWalletBalance' => $min,
                        'lowBalanceWarning' => $warn,
                        'minimumRechargeAmount' => (float) ($settings->minimum_recharge_amount ?? 2000),
                    ];
                })(),
                'transactions' => $txns->map(fn ($t) => $t->toApiArray())->values(),
                'rides' => $rides->map(fn ($r) => $r->toApiArray())->values(),
                'deliveries' => $deliveries->map(fn ($d) => $d->toApiArray())->values(),
                'notifications' => $notifications->values(),
                'documents' => $documents->values(),
                'vehicles' => $vehicles->values(),
                'tickets' => $tickets->values(),
                'settings' => $settings,
            ],
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $items = DriverNotification::where('driver_id', $driver->id)->orderByDesc('created_at')->limit(200)->get();
        return response()->json(['data' => $items->values()]);
    }

    public function markNotificationRead(Request $request, string $id): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $n = DriverNotification::where('driver_id', $driver->id)->where('id', $id)->firstOrFail();
        if (! $n->read_at) {
            $n->forceFill(['read_at' => now()])->save();
        }
        return response()->json(['data' => $n->fresh()]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        DriverNotification::where('driver_id', $driver->id)->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['ok' => true]);
    }

    public function documents(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $this->ensureDefaultDocsAndVehicle($driver);
        return response()->json(['data' => DriverDocument::where('driver_id', $driver->id)->orderBy('doc_type')->get()->values()]);
    }

    public function upsertDocument(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'docType' => ['required', 'string', 'max:80'],
            'fileUrl' => ['nullable', 'string', 'max:500'],
            'fileName' => ['nullable', 'string', 'max:200'],
            'expiryDate' => ['nullable', 'date'],
        ]);

        $existing = DriverDocument::where('driver_id', $driver->id)->where('doc_type', $data['docType'])->first();
        $doc = DriverDocument::updateOrCreate(
            ['driver_id' => $driver->id, 'doc_type' => $data['docType']],
            [
                'id' => $existing?->id ?? ('doc_' . Str::lower(Str::random(10))),
                'company_id' => $driver->company_id,
                'status' => 'pending',
                'file_url' => $data['fileUrl'] ?? null,
                'file_name' => $data['fileName'] ?? null,
                'expiry_date' => $data['expiryDate'] ?? null,
                'notes' => null,
                'verified_at' => null,
            ]
        );

        return response()->json(['data' => $doc->fresh()]);
    }

    public function vehicles(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $this->ensureDefaultDocsAndVehicle($driver);
        return response()->json(['data' => DriverVehicle::where('driver_id', $driver->id)->orderByDesc('is_active')->get()->values()]);
    }

    public function storeVehicle(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $this->validateVehicle($request);
        $vehicle = DriverVehicle::create(array_merge($data, [
            'id' => 'veh_' . Str::lower(Str::random(10)),
            'driver_id' => $driver->id,
            'company_id' => $driver->company_id,
            'status' => 'pending',
            'is_active' => false,
        ]));
        return response()->json(['data' => $vehicle], 201);
    }

    public function updateVehicle(Request $request, string $id): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $vehicle = DriverVehicle::where('driver_id', $driver->id)->where('id', $id)->firstOrFail();
        $data = $this->validateVehicle($request, true);
        $vehicle->fill($data);
        $vehicle->save();
        return response()->json(['data' => $vehicle->fresh()]);
    }

    public function activateVehicle(Request $request, string $id): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $vehicle = DriverVehicle::where('driver_id', $driver->id)->where('id', $id)->firstOrFail();
        DriverVehicle::where('driver_id', $driver->id)->update(['is_active' => false]);
        $vehicle->is_active = true;
        $vehicle->status = $vehicle->status === 'rejected' ? 'pending' : $vehicle->status;
        $vehicle->save();

        $driver->vehicle_model = trim(($vehicle->make ? $vehicle->make . ' ' : '') . $vehicle->model);
        $driver->plate_number = $vehicle->plate_number;
        $driver->vehicle_type = $vehicle->type;
        $driver->vehicle_color = $vehicle->color;
        $driver->save();

        return response()->json(['data' => $vehicle->fresh()]);
    }

    public function tickets(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $tickets = DriverSupportTicket::with('messages')->where('driver_id', $driver->id)->orderByDesc('created_at')->get();
        return response()->json(['data' => $tickets->values()]);
    }

    public function storeTicket(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', 'max:80'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $ticket = DriverSupportTicket::create([
            'id' => 'dst_' . Str::lower(Str::random(10)),
            'ticket_number' => 'TKT-' . now()->format('Ymd') . '-' . random_int(1000, 9999),
            'driver_id' => $driver->id,
            'company_id' => $driver->company_id,
            'subject' => $data['subject'],
            'category' => $data['category'],
            'priority' => 'normal',
            'status' => 'open',
        ]);

        DriverSupportMessage::create([
            'id' => 'dsm_' . Str::lower(Str::random(10)),
            'ticket_id' => $ticket->id,
            'sender_type' => 'driver',
            'sender_name' => $driver->name,
            'message' => $data['message'],
        ]);

        return response()->json(['data' => $ticket->load('messages')], 201);
    }

    public function replyTicket(Request $request, string $id): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $ticket = DriverSupportTicket::where('driver_id', $driver->id)->where('id', $id)->firstOrFail();
        $data = $request->validate(['message' => ['required', 'string', 'max:5000']]);

        DriverSupportMessage::create([
            'id' => 'dsm_' . Str::lower(Str::random(10)),
            'ticket_id' => $ticket->id,
            'sender_type' => 'driver',
            'sender_name' => $driver->name,
            'message' => $data['message'],
        ]);

        if ($ticket->status === 'resolved') {
            $ticket->status = 'open';
            $ticket->save();
        }

        return response()->json(['data' => $ticket->fresh()->load('messages')]);
    }

    public function requestPayout(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'amount' => ['required','numeric','min:1'],
            'method' => ['nullable','string','max:60'],
            'accountRef' => ['nullable','string','max:120'],
        ]);
        $amount = (float) $data['amount'];
        if ($amount > (float) ($driver->wallet_balance ?? 0)) {
            return response()->json(['ok'=>false,'message'=>'Insufficient wallet balance.'], 422);
        }
        $payout = PayoutRequest::create([
            'id' => 'pout_'.Str::lower(Str::random(10)),
            'company_id' => $driver->company_id ?? 'comp_yeha',
            'driver_id' => $driver->id,
            'driver_name' => $driver->name ?: trim(($driver->first_name ?? '').' '.($driver->last_name ?? '')),
            'amount' => $amount,
            'currency' => 'ETB',
            'method' => $data['method'] ?? 'bank_transfer',
            'account_ref' => $data['accountRef'] ?? ($driver->phone ?? ''),
            'status' => 'pending',
            'requested_at' => now(),
        ]);
        return response()->json(['data' => $payout->fresh()->toApiArray()], 201);
    }

    public function getSettings(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $settings = DriverSetting::firstOrCreate(['driver_id' => $driver->id], []);
        return response()->json(['data' => $settings]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $settings = DriverSetting::firstOrCreate(['driver_id' => $driver->id], []);
        $data = $request->validate([
            'online' => ['sometimes', 'boolean'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'trip_alerts' => ['sometimes', 'boolean'],
            'promo_alerts' => ['sometimes', 'boolean'],
            'sound_enabled' => ['sometimes', 'boolean'],
            'vibration_enabled' => ['sometimes', 'boolean'],
            'preferred_language' => ['sometimes', 'string', 'max:10'],
            'theme_mode' => ['sometimes', 'string', 'max:20'],
            'preferences' => ['sometimes', 'array'],
        ]);
        $settings->fill($data);
        $settings->save();
        return response()->json(['data' => $settings->fresh()]);
    }

    private function ensureDefaultDocsAndVehicle($driver): void
    {
        $defaults = [
            ['doc_type' => 'driver_license', 'status' => $driver->driver_license_image ? 'pending' : 'missing', 'file_url' => $driver->driver_license_image, 'file_name' => $driver->driver_license_image ? 'driver_license' : null],
            ['doc_type' => 'national_id', 'status' => ($driver->national_id_front_image || $driver->national_id_back_image) ? 'pending' : 'missing', 'file_url' => $driver->national_id_front_image ?: $driver->national_id_back_image, 'file_name' => ($driver->national_id_front_image || $driver->national_id_back_image) ? 'national_id' : null],
            ['doc_type' => 'vehicle_libre', 'status' => $driver->libre_image ? 'pending' : 'missing', 'file_url' => $driver->libre_image, 'file_name' => $driver->libre_image ? 'libre' : null],
        ];

        foreach ($defaults as $d) {
            DriverDocument::firstOrCreate(
                ['driver_id' => $driver->id, 'doc_type' => $d['doc_type']],
                array_merge($d, [
                    'id' => 'doc_' . Str::lower(Str::random(10)),
                    'company_id' => $driver->company_id,
                ])
            );
        }

        if (! DriverVehicle::where('driver_id', $driver->id)->exists()) {
            DriverVehicle::create([
                'id' => 'veh_' . Str::lower(Str::random(10)),
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'type' => $driver->vehicle_type ?: 'sedan',
                'make' => null,
                'model' => $driver->vehicle_model ?: 'Vehicle',
                'year' => null,
                'color' => $driver->vehicle_color,
                'plate_number' => $driver->plate_number ?: 'N/A',
                'seats' => 4,
                'category' => 'Ride',
                'status' => $driver->verification_status === 'approved' ? 'active' : 'pending',
                'is_active' => true,
                'insurance_expiry' => null,
            ]);
        }
    }

    private function validateVehicle(Request $request, bool $partial = false): array
    {
        $rules = [
            'type' => [$partial ? 'sometimes' : 'required', 'string', 'max:50'],
            'make' => ['nullable', 'string', 'max:80'],
            'model' => [$partial ? 'sometimes' : 'required', 'string', 'max:120'],
            'year' => ['nullable', 'string', 'max:10'],
            'color' => ['nullable', 'string', 'max:50'],
            'plate_number' => [$partial ? 'sometimes' : 'required', 'string', 'max:60'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:60'],
            'category' => ['nullable', 'string', 'max:50'],
            'insurance_expiry' => ['nullable', 'date'],
        ];

        $data = $request->validate($rules);
        if (array_key_exists('plate_number', $data)) {
            $data['plate_number'] = strtoupper(trim((string) $data['plate_number']));
        }
        return $data;
    }
}