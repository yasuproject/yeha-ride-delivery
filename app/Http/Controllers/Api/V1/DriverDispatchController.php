<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Ride;
use App\Services\AblyService;
use App\Services\DispatchOfferService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class DriverDispatchController extends Controller
{
    protected AblyService $ably;
    protected WalletService $walletService;
    protected DispatchOfferService $offerService;

    public function __construct(
        AblyService $ably,
        WalletService $walletService,
        DispatchOfferService $offerService
    ) {
        $this->ably = $ably;
        $this->walletService = $walletService;
        $this->offerService = $offerService;
    }

    protected function getDriver(Request $request): Driver
    {
        $driver = $request->attributes->get('driver');
        if (! $driver instanceof Driver) {
            abort(401, 'Unauthenticated driver token.');
        }
        return $driver;
    }

    public function index(Request $request): JsonResponse
    {
        return $this->getOffers($request);
    }

    public function assign(Request $request, string $rideId): JsonResponse
    {
        return $this->acceptOffer($request, $rideId);
    }

    public function cancel(Request $request, string $rideId): JsonResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($rideId) {
            $ride = \App\Models\Ride::query()->lockForUpdate()->find($rideId);
            if (! $ride) {
                return response()->json(['ok' => false, 'message' => 'Ride not found.'], 404);
            }
            if (in_array($ride->status, ['completed', 'cancelled'], true)) {
                return response()->json(['ok' => true, 'data' => $ride->fresh()->toApiArray(), 'duplicate' => true]);
            }
            if ($ride->status === 'in_progress') {
                return response()->json(['ok' => false, 'message' => 'An in-progress trip cannot be cancelled from dispatch.'], 409);
            }

            $previousStatus = $ride->status;
            $assignedDriverId = $ride->driver_id;
            $ride->status = 'cancelled';
            $timeline = is_array($ride->timeline) ? $ride->timeline : [];
            $timeline[] = ['status' => 'cancelled', 'timestamp' => now()->toISOString(), 'actor' => 'dispatch', 'from' => $previousStatus];
            $ride->timeline = $timeline;
            $ride->save();

            \Illuminate\Support\Facades\DB::table('dispatch_offers')->where('ride_id', $ride->id)->whereIn('status', ['pending'])->update([
                'status' => 'expired',
                'responded_at' => now(),
                'updated_at' => now(),
            ]);

            if ($assignedDriverId) {
                $driver = \App\Models\Driver::find($assignedDriverId);
                if ($driver) {
                    $hasOther = \App\Models\Ride::query()->where('driver_id', $driver->id)
                        ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
                        ->where('id', '!=', $ride->id)->exists();
                    if (! $hasOther) {
                        $driver->active_trip_id = null;
                        if ($driver->availability !== 'offline') {
                            $driver->availability = 'online';
                            $driver->connection_status = 'connected';
                        }
                        $driver->save();
                    }
                }
                app(\App\Services\AblyService::class)->publishTo('driver:' . $assignedDriverId, 'trip.cancelled', ['rideId' => $ride->id, 'status' => $ride->status]);
            }

            app(\App\Services\AblyService::class)->publish('dispatch.cancelled', ['rideId' => $ride->id, 'status' => $ride->status]);
            try { $this->offerService->notifyRideCancelled($ride, 'ride_cancelled'); } catch (\Throwable $e) { report($e); }

            return response()->json(['ok' => true, 'data' => $ride->fresh()->toApiArray()]);
        });
    }

    public function getOffers(Request $request): JsonResponse
    {
        $driver = $this->getDriver($request);

        // Use get_offers presence as a cheap heartbeat so newly-online drivers
        // are not treated as stale/offline by Dispatch Center.
        try {
            $now = now();
            $touch = [];
            if (! $driver->last_heartbeat_at || $driver->last_heartbeat_at->lt($now->copy()->subSeconds(20))) {
                $touch['last_heartbeat_at'] = $now;
                $touch['last_seen_at'] = $now;
            }
            if ($driver->availability === 'online' && $driver->connection_status !== 'connected') {
                $touch['connection_status'] = 'connected';
            }
            if (! empty($touch)) {
                $driver->forceFill($touch)->save();
            }
        } catch (Throwable $e) {
            // Presence touch must not block offer delivery.
        }

        // Lazy expiry sweep: expire anything stale (any driver) and cascade
        // searching rides to the next candidate. Cheap no-op when nothing due.
        try {
            $this->offerService->expireStaleOffers();
        } catch (Throwable $e) {
            report($e);
        }

        $offers = DispatchOffer::with('ride')
            ->where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->where('expires_at', '>=', now())
            ->orderBy('expires_at')
            ->get();

        $data = $offers->map(function (DispatchOffer $offer) {
            $ride = $offer->ride;
            if (! $ride || $ride->status !== 'searching') {
                return null;
            }
            // Same rich payload as the Ably trip.requested push.
            return array_merge(
                ['id' => $ride->id],
                $this->offerService->offerPayload($ride, $offer)
            );
        })->filter()->values();

        return response()->json(['data' => $data]);
    }

    public function acceptOffer(Request $request, string $rideId): JsonResponse
    {
        $driver = $this->getDriver($request);

        try {
            $this->walletService->assertCanStartTrip($driver);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'code' => 'INSUFFICIENT_WALLET_BALANCE',
            ], 422);
        }

        try {
            $losingDriverIds = [];
            $ride = DB::transaction(function () use ($driver, $rideId, &$losingDriverIds) {
                $lockedDriver = Driver::whereKey($driver->id)->lockForUpdate()->firstOrFail();
                $hasActiveTrip = $lockedDriver->active_trip_id ||
                    Ride::where('driver_id', $lockedDriver->id)
                        ->whereIn('status', [
                            'accepted',
                            'driver_arriving',
                            'arrived',
                            'waiting_for_passenger',
                            'in_progress',
                        ])
                        ->exists();
                if ($hasActiveTrip) {
                    throw new RuntimeException('Driver already has an active trip.');
                }

                $ride = Ride::where('id', $rideId)->lockForUpdate()->firstOrFail();

                if ($ride->status !== 'searching') {
                    throw new RuntimeException('Ride is no longer available.');
                }

                $offer = DispatchOffer::where('ride_id', $ride->id)
                    ->where('driver_id', $driver->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->first();

                if (! $offer) {
                    throw new RuntimeException('No active offer found for this ride.');
                }

                if ($offer->expires_at && $offer->expires_at->isPast()) {
                    $offer->status = 'expired';
                    $offer->responded_at = now();
                    $offer->save();
                    throw new RuntimeException('OFFER_EXPIRED');
                }

                $offer->status = 'accepted';
                $offer->responded_at = now();
                $offer->save();

                // Cancel any other pending offers for this ride (send-all
                // mode: first driver to accept wins). Remember the losers
                // so their ringing alerts can be stopped after commit.
                $losingDriverIds = DispatchOffer::where('ride_id', $ride->id)
                    ->where('id', '!=', $offer->id)
                    ->where('status', 'pending')
                    ->pluck('driver_id')
                    ->unique()
                    ->values()
                    ->all();

                DispatchOffer::where('ride_id', $ride->id)
                    ->where('id', '!=', $offer->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'responded_at' => now()]);

                // Update ride
                $ride->driver_id = $driver->id;
                $ride->driver_name = $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? ''));
                $ride->driver_phone = $driver->phone;
                $ride->driver_plate = $driver->plate_number;
                $ride->status = 'accepted';

                $timeline = $ride->timeline ?? [];
                $timeline[] = [
                    'status' => 'accepted',
                    'timestamp' => now()->toIso8601String(),
                    'actor' => 'driver',
                    'driver_id' => $driver->id,
                ];
                $ride->timeline = $timeline;
                $ride->save();

                // Update driver state
                $lockedDriver->availability = 'busy';
                $lockedDriver->connection_status = 'connected';
                $lockedDriver->active_trip_id = $ride->id;
                $lockedDriver->last_heartbeat_at = now();
                $lockedDriver->last_seen_at = now();
                $lockedDriver->offline_reason = null;
                $lockedDriver->save();

                return $ride;
            });
        } catch (RuntimeException $e) {
            $code = $e->getMessage() === 'OFFER_EXPIRED' ? 'OFFER_EXPIRED' : 'NOT_AVAILABLE';
            return response()->json([
                'ok' => false,
                'message' => $code === 'OFFER_EXPIRED'
                    ? 'This offer has expired. The request has been passed to the next driver.'
                    : $e->getMessage(),
                'code' => $code,
            ], 409);
        }

        // Publish events (best effort; the booking itself already committed).
        try {
            $prefix = $this->ably->prefix();
            $rideData = $ride->toApiArray();

            $this->ably->publish($prefix . ':driver:' . $driver->id, 'trip.assigned', [
                'rideId' => $ride->id,
                'ride' => $rideData,
            ]);

            $this->ably->publish($prefix . ':drivers', 'availability.changed', [
                'driverId' => $driver->id,
                'name' => $driver->name,
                'phone' => $driver->phone,
                'availability' => 'on_trip',
                'connectionStatus' => 'connected',
                'isOnline' => false,
                'onTrip' => true,
                'activeTripId' => $ride->id,
                'lastSeenAt' => now()->toIso8601String(),
            ]);

            $this->ably->publish($prefix . ':drivers', 'trip.started', [
                'driverId' => $driver->id,
                'rideId' => $ride->id,
            ]);

            $this->ably->publish($prefix . ':drivers', 'dispatch.accepted', [
                'rideId' => $ride->id,
                'reference' => $ride->reference,
                'driverId' => $driver->id,
                'driverName' => $ride->driver_name,
                'driverPhone' => $driver->phone,
                'driverPlate' => $driver->plate_number,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        // Stop the losing drivers' ringing alerts (Ably trip.cancelled for
        // live apps + data-only FCM trip_cancelled for killed apps).
        foreach ($losingDriverIds as $losingDriverId) {
            $losingDriver = Driver::find($losingDriverId);
            if ($losingDriver) {
                $this->offerService->notifyDriverOfferCancelled($losingDriver, $ride, 'trip_assigned');
            }
        }

        return response()->json([
            'ok' => true,
            'ride' => $ride->toApiArray(),
        ]);
    }

    public function rejectOffer(Request $request, string $rideId): JsonResponse
    {
        $driver = $this->getDriver($request);
        $reason = (string) $request->input('reason', 'driver_rejected');

        $ride = DB::transaction(function () use ($driver, $rideId, $reason) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                return null;
            }

            $offer = DispatchOffer::where('ride_id', $ride->id)
                ->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if ($offer) {
                $offer->status = 'rejected';
                $offer->responded_at = now();
                $offer->meta = ['reason' => $reason];
                $offer->save();
            }

            return $ride;
        });

        // Idempotent: no pending offer is fine (expired/cancelled/already handled).
        if (! $ride) {
            return response()->json(['ok' => true, 'idempotent' => true]);
        }

        $outcome = null;
        if ($ride->status === 'searching') {
            // Dispatcher-led mode can leave other drivers holding pending
            // offers; only auto-cascade when nobody else is ringing.
            $otherPending = DispatchOffer::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                })
                ->exists();

            if (! $otherPending) {
                try {
                    $outcome = $this->offerService->offerNext($ride);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        // Tell the rejecting driver the offer is closed (Flutter onCancelled),
        // and let the dashboard live-update its dispatch board.
        try {
            $prefix = $this->ably->prefix();
            $this->ably->publish($prefix . ':driver:' . $driver->id, 'trip.cancelled', [
                'rideId' => $rideId,
                'reason' => $reason,
            ]);
            $this->ably->publish($prefix . ':drivers', 'dispatch.rejected', [
                'rideId' => $rideId,
                'driverId' => $driver->id,
                'reason' => $reason,
                'next' => $outcome,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true, 'dispatch' => $outcome]);
    }
}
