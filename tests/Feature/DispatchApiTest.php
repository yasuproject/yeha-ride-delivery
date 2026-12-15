<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverWallet;
use App\Models\Passenger;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletSetting;
use App\Models\WalletTransaction;
use App\Services\DispatchMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DispatchApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'id' => 'comp_test',
            'name' => 'Test',
            'slug' => 'test',
            'status' => 'active',
            'branding' => ['name' => 'Test'],
            'modules' => [],
            'fare_config' => [
                'currency' => 'ETB',
                'baseFare' => 130,
                'perKm' => 40,
                'perMinute' => 3,
                'commissionPercent' => 15,
            ],
            'stats' => [],
        ]);
        Role::create([
            'key' => 'dispatcher',
            'name' => 'Dispatcher',
            'permissions' => ['dispatch' => ['view', 'create', 'edit', 'assign', 'manage']],
            'default_route' => '/dispatch',
        ]);
        $this->dispatcher = User::create([
            'id' => 'usr_test_dispatcher',
            'company_id' => $this->company->id,
            'name' => 'Dispatcher Test',
            'email' => 'dispatcher@test.local',
            'phone' => '+251911000000',
            'role' => 'dispatcher',
            'status' => 'active',
            'password' => 'password',
        ]);
        Sanctum::actingAs($this->dispatcher);
    }

    public function test_dispatcher_can_lookup_register_and_deduplicate_passenger(): void
    {
        $this->getJson('/api/v1/dispatch/passengers/lookup?phone=0912345678')
            ->assertOk()
            ->assertJson(['exists' => false]);

        $create = $this->postJson('/api/v1/dispatch/passengers', [
            'firstName' => 'Abel',
            'lastName' => 'Tesfay',
            'phone' => '0912345678',
        ]);
        $create->assertCreated()->assertJsonPath('data.name', 'Abel Tesfay');

        $this->postJson('/api/v1/dispatch/passengers', [
            'firstName' => 'Abel',
            'lastName' => 'Tesfay',
            'phone' => '+251912345678',
        ])->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, Passenger::where('phone', '+251912345678')->count());
    }

    public function test_passenger_registration_requires_names_and_valid_phone(): void
    {
        $this->postJson('/api/v1/dispatch/passengers', [
            'firstName' => 'Abel',
            'phone' => '0912345678',
        ])->assertUnprocessable()->assertJsonValidationErrors(['lastName']);

        $this->postJson('/api/v1/dispatch/passengers', [
            'firstName' => 'Abel',
            'lastName' => 'Tesfay',
            'phone' => '1234',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    }

    public function test_booking_creation_persists_normalized_passenger_and_fare(): void
    {
        $payload = $this->bookingPayload([
            'clientRequestId' => 'telephone-request-1',
        ]);
        unset($payload['paymentMethod']);
        $response = $this->postJson('/api/v1/dispatch/bookings', $payload);

        $response->assertCreated()
            ->assertJsonPath('passengerPhone', '+251912345678')
            ->assertJsonPath('source', 'dispatcher')
            ->assertJsonPath('paymentMethod', 'cash')
            ->assertJsonPath('status', 'searching');

        $ride = Ride::where('client_request_id', 'telephone-request-1')->firstOrFail();
        $this->assertSame('+251912345678', $ride->passenger_phone);
        $this->assertSame('Abel Tesfay', $ride->passenger_name);
        $this->assertSame(130.0, (float) $ride->fare_breakdown['baseFare']);
        $this->assertSame(40.0, (float) $ride->fare_breakdown['perKm']);
        $this->assertSame(3.0, (float) $ride->fare_breakdown['perMinute']);
        $this->assertSame(15.0, (float) $ride->fare_breakdown['commissionPercent']);
        $this->assertSame($ride->fare_amount, $ride->fare_breakdown['fareAmount']);

        $this->postJson('/api/v1/dispatch/bookings', $this->bookingPayload([
            'clientRequestId' => 'telephone-request-1',
        ]))->assertOk()->assertJsonPath('id', $ride->id);
    }

    public function test_booking_rejects_invalid_place_and_phone(): void
    {
        $payload = $this->bookingPayload();
        $payload['pickup'] = ['placeId' => 'missing-place'];
        $payload['destination'] = ['lat' => 13.5, 'lng' => 39.48];

        $this->postJson('/api/v1/dispatch/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Pickup and destination must include valid coordinates or a valid place ID.');

        $payload = $this->bookingPayload(['passengerPhone' => '1234']);
        $this->postJson('/api/v1/dispatch/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['passengerPhone']);
    }

    public function test_nearby_driver_matrix_returns_only_eligible_driver(): void
    {
        $eligible = $this->createDriver('drv_eligible', [
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_location_at' => now(),
            'last_heartbeat_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        $this->createDriver('drv_offline', ['availability' => 'offline', 'connection_status' => 'disconnected']);
        $this->createDriver('drv_busy', ['availability' => 'busy', 'active_trip_id' => 'ride_active']);
        $this->createDriver('drv_unapproved', ['verification_status' => 'pending']);
        $this->createDriver('drv_stale', ['last_heartbeat_at' => now()->subMinutes(10)]);
        $this->createDriver('drv_far', ['location' => ['lat' => 14.0, 'lng' => 40.0]]);
        $this->createDriver('drv_low_wallet', ['wallet_balance' => 10]);

        $response = $this->getJson('/api/v1/dispatch/drivers/nearby?lat=13.4967&lng=39.4753&radiusKm=8');
        $response->assertOk()->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $eligible->id);
    }

    public function test_offer_reject_retries_next_driver_and_accept_is_single_winner(): void
    {
        $first = $this->createDriver('drv_first', [
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        $second = $this->createDriver('drv_second', [
            'location' => ['lat' => 13.4980, 'lng' => 39.4760],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);

        $ride = $this->createBookingAndRide();
        $firstOffer = DispatchOffer::where('ride_id', $ride->id)->where('driver_id', $first->id)->firstOrFail();

        $this->withToken($first->api_token_hash ? 'token_first' : 'token_first')
            ->postJson("/api/v1/driver/dispatch/offers/{$ride->id}/reject", ['reason' => 'busy'])
            ->assertOk();

        $secondOffer = DispatchOffer::where('ride_id', $ride->id)->where('driver_id', $second->id)->firstOrFail();
        $this->assertSame('pending', $secondOffer->status);

        $this->withToken('token_second')
            ->postJson("/api/v1/driver/dispatch/offers/{$ride->id}/accept")
            ->assertOk()
            ->assertJsonPath('ride.status', 'accepted');

        $this->withToken('token_second')
            ->postJson("/api/v1/driver/dispatch/offers/{$ride->id}/accept")
            ->assertStatus(409);

        $this->assertSame('rejected', $firstOffer->fresh()->status);
        $this->assertSame('accepted', $secondOffer->fresh()->status);
        $this->assertSame($second->id, $ride->fresh()->driver_id);
    }

    public function test_expired_offer_is_retried_and_manual_expire_endpoint_works(): void
    {
        $first = $this->createDriver('drv_expiring', [
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        $second = $this->createDriver('drv_next', [
            'location' => ['lat' => 13.4980, 'lng' => 39.4760],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        $ride = $this->createBookingAndRide();
        $offer = DispatchOffer::where('ride_id', $ride->id)->firstOrFail();
        $offer->update(['expires_at' => now()->subSecond()]);

        $this->postJson('/api/v1/dispatch/offers/expire')
            ->assertOk()
            ->assertJsonPath('expired', 1);

        $this->assertSame('expired', $offer->fresh()->status);
        $this->assertTrue(DispatchOffer::where('ride_id', $ride->id)->where('driver_id', $second->id)->where('status', 'pending')->exists());
        $this->assertNotSame($first->id, DispatchOffer::where('ride_id', $ride->id)->where('status', 'pending')->value('driver_id'));
    }

    public function test_dispatch_trip_lifecycle_and_wallet_commission(): void
    {
        $driver = $this->createDriver('drv_lifecycle', [
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        WalletSetting::create([
            'id' => 'wset_test',
            'company_id' => $this->company->id,
            'minimum_recharge_amount' => 100,
            'minimum_trip_wallet_balance' => 200,
            'company_commission_percentage' => 15,
            'wallet_enabled' => true,
            'automatic_commission_deduction' => true,
            'low_balance_warning' => 300,
            'allow_receipt_upload' => true,
        ]);
        DriverWallet::create([
            'id' => 'wal_test',
            'driver_id' => $driver->id,
            'company_id' => $this->company->id,
            'available_balance' => 500,
            'currency' => 'ETB',
            'status' => 'active',
        ]);

        $ride = $this->createBookingAndRide();
        $this->withToken('token_lifecycle')
            ->postJson("/api/v1/driver/dispatch/offers/{$ride->id}/accept")
            ->assertOk();

        $this->withToken('token_lifecycle')->postJson("/api/v1/driver/trips/{$ride->id}/arriving")->assertOk()->assertJsonPath('data.status', 'driver_arriving');
        $this->withToken('token_lifecycle')->postJson("/api/v1/driver/trips/{$ride->id}/arrived")->assertOk()->assertJsonPath('data.status', 'arrived');
        $this->withToken('token_lifecycle')->postJson("/api/v1/driver/trips/{$ride->id}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->withToken('token_lifecycle')->postJson("/api/v1/driver/trips/{$ride->id}/complete", [
            'distanceKm' => 2.5,
            'durationSec' => 300,
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $ride = $ride->fresh();
        $this->assertSame('completed', $ride->status);
        $this->assertSame(15.0, (float) $ride->fare_breakdown['commissionPercent']);
        $this->assertEqualsWithDelta((float) $ride->fare_amount * 0.15, (float) $ride->commission_amount, 0.01);
        $this->assertEqualsWithDelta((float) $ride->fare_amount - (float) $ride->commission_amount, (float) $ride->driver_earnings, 0.01);
        $this->assertTrue(WalletTransaction::where('reference_type', 'ride')->where('reference_id', $ride->id)->exists());
        $this->assertEqualsWithDelta(500 - (float) $ride->commission_amount, (float) DriverWallet::where('driver_id', $driver->id)->value('available_balance'), 0.01);
    }

    public function test_dispatcher_cancellation_cancels_offers_and_frees_driver(): void
    {
        $driver = $this->createDriver('drv_cancel', [
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'connection_status' => 'connected',
            'availability' => 'online',
            'verification_status' => 'approved',
            'wallet_balance' => 500,
        ]);
        $ride = $this->createBookingAndRide();
        $this->withToken('token_cancel')->postJson("/api/v1/driver/dispatch/offers/{$ride->id}/accept")->assertOk();

        $this->postJson("/api/v1/dispatch/bookings/{$ride->id}/cancel", ['reason' => 'Passenger cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', $ride->fresh()->status);
        $this->assertSame(0, DispatchOffer::where('ride_id', $ride->id)->where('status', 'pending')->count());
        $this->assertNull($driver->fresh()->active_trip_id);
        $this->assertSame('online', $driver->fresh()->availability);
    }

    public function test_dispatcher_can_load_the_live_rides_board(): void
    {
        $this->postJson('/api/v1/dispatch/bookings', $this->bookingPayload([
            'clientRequestId' => 'board-request',
        ]))->assertCreated();

        $this->getJson('/api/v1/rides')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.clientRequestId', 'board-request')
            ->assertJsonPath('data.0.pendingOffers', 0);
    }

    public function test_dispatch_permission_is_enforced(): void
    {
        Role::where('key', 'dispatcher')->update(['permissions' => ['dispatch' => ['view']]]);

        $this->postJson('/api/v1/dispatch/passengers', [
            'firstName' => 'Abel',
            'lastName' => 'Tesfay',
            'phone' => '0912345678',
        ])->assertForbidden();
    }

    private function bookingPayload(array $overrides = []): array
    {
        return array_replace([
            'passengerName' => 'Abel Tesfay',
            'passengerPhone' => '0912345678',
            'pickup' => ['name' => 'Mekelle', 'lat' => 13.4967, 'lng' => 39.4753],
            'destination' => ['name' => 'Ayder', 'lat' => 13.4932, 'lng' => 39.4692],
            'paymentMethod' => 'cash',
            'source' => 'dispatcher',
            'notes' => 'Telephone booking',
        ], $overrides);
    }

    private function createBookingAndRide(): Ride
    {
        $response = $this->postJson('/api/v1/dispatch/bookings', $this->bookingPayload([
            'clientRequestId' => 'request_' . Str::lower(Str::random(8)),
        ]));
        $response->assertCreated();
        return Ride::findOrFail($response->json('id'));
    }

    private function createDriver(string $id, array $overrides = []): Driver
    {
        $token = 'token_' . Str::after($id, 'drv_');
        return Driver::create(array_replace([
            'id' => $id,
            'company_id' => $this->company->id,
            'name' => 'Driver ' . $id,
            'phone' => '+2519' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
            'api_token_hash' => hash('sha256', $token),
            'vehicle_model' => 'Toyota',
            'vehicle_color' => 'White',
            'plate_number' => 'AA-' . substr($id, -4),
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'connection_status' => 'connected',
            'verification_status' => 'approved',
            'location' => ['lat' => 13.4970, 'lng' => 39.4755],
            'last_location_at' => now(),
            'last_heartbeat_at' => now(),
            'wallet_balance' => 500,
        ], $overrides));
    }
}
