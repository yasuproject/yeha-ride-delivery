<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\DispatchController;
use App\Models\Company;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\RideDispatchOffer;
use App\Models\User;
use App\Services\AblyService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guards single-winner dispatch acceptance, eligibility, expiry, cancellation,
 * post-commit event emission, and duplicate active passenger phone checks.
 */
class DispatchAcceptanceTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * In-memory SQLite is recreated per process; avoid full migrate:rollback
     * because legacy down() migrations are not SQLite-safe.
     */
    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    private RecordingAblyService $ably;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ably = new RecordingAblyService();
        $this->app->instance(AblyService::class, $this->ably);
        config([
            'services.dispatch.offer_expiry_seconds' => 40,
            'services.dispatch.default_max_drivers' => 3,
            'services.ably.key' => '',
        ]);
    }

    private function seedCompany(): Company
    {
        return Company::create([
            'id' => 'comp_yeha',
            'name' => 'Yeha Test',
            'slug' => 'yeha-test',
            'status' => 'active',
            'branding' => [],
            'modules' => [],
            'fare_config' => [],
            'stats' => [],
        ]);
    }

    private function staff(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'cc@test.local'],
            [
                'id' => 'usr_cc',
                'name' => 'Call Center',
                'company_id' => 'comp_yeha',
                'role' => 'call_center',
                'password' => bcrypt('password'),
            ]
        );
        Sanctum::actingAs($user);
    }

    private function driver(string $token, array $overrides = []): Driver
    {
        return Driver::create(array_merge([
            'id' => 'drv_' . $token,
            'company_id' => 'comp_yeha',
            'name' => 'Driver ' . $token,
            'first_name' => 'Driver',
            'last_name' => $token,
            'phone' => '+251911' . str_pad((string) abs(crc32($token) % 1000000), 6, '0', STR_PAD_LEFT),
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-' . substr(md5($token), 0, 5),
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', $token),
            'wallet_balance' => 500,
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'active_trip_id' => null,
        ], $overrides));
    }

    private function bookingPayload(array $overrides = []): array
    {
        return array_merge([
            'clientRequestId' => 'cr-' . uniqid(),
            'firstName' => 'Hana',
            'lastName' => 'Tesfay',
            'phone' => '0912345678',
            'pickup' => ['name' => 'Mekelle University', 'lat' => 13.4967, 'lng' => 39.4753],
            'destination' => ['name' => 'Romanat Hotel', 'lat' => 13.5050, 'lng' => 39.4850],
            'distanceKm' => 1.5,
            'durationMin' => 6,
            'serviceType' => 'ride',
            'paymentMethod' => 'cash',
        ], $overrides);
    }

    private function book(array $overrides = []): Ride
    {
        $this->staff();
        $response = $this->postJson('/api/v1/rides', $this->bookingPayload($overrides));
        $this->assertSame(201, $response->status(), $response->getContent());
        $rideId = $response->json('data.id') ?? $response->json('ride.id');
        $this->assertNotNull($rideId, 'Booking response must include a ride ID.');
        return Ride::findOrFail($rideId);
    }

    private function offer(Ride $ride, Driver $driver, ?Carbon $expiresAt = null): RideDispatchOffer
    {
        return RideDispatchOffer::create([
            'id' => 'rdo_' . $ride->id . '_' . $driver->id,
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'company_id' => 'comp_yeha',
            'status' => 'pending',
            'sent_at' => now(),
            'expires_at' => $expiresAt ?: now()->addSeconds(20),
        ]);
    }

    private function accept(string $token, string $rideId)
    {
        return $this->withToken($token)
            ->postJson("/api/v1/driver/dispatch/offers/{$rideId}/accept");
    }

    public function test_twenty_simultaneous_accepts_produce_exactly_one_winner(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $drivers = [];
        for ($i = 1; $i <= 20; $i++) {
            $token = "race-$i";
            $drivers[$token] = $this->driver($token);
            $this->offer($ride, $drivers[$token]);
        }

        $responses = [];
        foreach (array_keys($drivers) as $token) {
            $responses[$token] = $this->accept($token, $ride->id);
        }

        $winners = array_filter($responses, fn ($r) => $r->status() === 200);
        $this->assertCount(1, $winners, 'Exactly one driver must win.');
        foreach ($responses as $token => $response) {
            if ($response->status() !== 200) {
                $response->assertStatus(409)->assertJsonPath('code', 'RIDE_TAKEN');
            }
        }

        $winnerToken = array_key_first($winners);
        $this->assertSame($drivers[$winnerToken]->id, $ride->fresh()->driver_id);
        $this->assertSame('accepted', $ride->fresh()->status);
        $this->assertSame(1, RideDispatchOffer::where('ride_id', $ride->id)->where('status', 'accepted')->count());
        $this->assertSame(19, RideDispatchOffer::where('ride_id', $ride->id)->where('status', 'cancelled')->count());
        $this->assertSame($ride->id, $drivers[$winnerToken]->fresh()->active_trip_id);
        $this->assertSame('busy', $drivers[$winnerToken]->fresh()->availability);

        // Every losing driver receives ride.unavailable + trip.cancelled + FCM cancel.
        $unavailable = array_values(array_filter(
            $this->ably->messages,
            fn ($m) => $m['name'] === 'ride.unavailable' && ($m['payload']['reason'] ?? '') === 'RIDE_TAKEN'
        ));
        $this->assertCount(19, $unavailable);
        $this->assertSame(1, count(array_filter($this->ably->messages, fn ($m) => $m['name'] === 'trip.assigned')));
    }

    public function test_events_are_only_published_after_database_commit(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d1 = $this->driver('commit-1');
        $d2 = $this->driver('commit-2');
        $this->offer($ride, $d1);
        $this->offer($ride, $d2);

        $this->ably->messages = [];
        $this->accept('commit-1', $ride->id)->assertOk();

        $acceptanceMessages = array_values(array_filter(
            $this->ably->messages,
            fn ($m) => in_array($m['name'], ['trip.assigned', 'ride.unavailable', 'trip.cancelled'], true)
        ));
        $this->assertNotEmpty($acceptanceMessages);
        $this->assertSame([], array_values(array_filter(
            $acceptanceMessages,
            fn ($m) => $m['transactionLevel'] > 0
        )), 'Events must be published only after the DB transaction commits.');
    }

    public function test_one_driver_cannot_accept_two_rides(): void
    {
        $this->seedCompany();
        $d = $this->driver('two-rides');
        $rideA = $this->book(['clientRequestId' => 'cr-a', 'phone' => '0911111111']);
        $rideB = $this->book(['clientRequestId' => 'cr-b', 'phone' => '0922222222']);
        $this->offer($rideA, $d);
        $this->offer($rideB, $d);

        $this->accept('two-rides', $rideA->id)->assertOk();
        $this->accept('two-rides', $rideB->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'DRIVER_ON_TRIP');

        $this->assertSame($d->id, $rideA->fresh()->driver_id);
        $this->assertNull($rideB->fresh()->driver_id);
        $this->assertSame('pending', RideDispatchOffer::where('ride_id', $rideB->id)->where('driver_id', $d->id)->value('status'));
    }

    public function test_double_click_is_idempotent_and_does_not_close_other_offers_twice(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d1 = $this->driver('double-1');
        $d2 = $this->driver('double-2');
        $this->offer($ride, $d1);
        $this->offer($ride, $d2);

        $this->accept('double-1', $ride->id)->assertOk();
        $this->accept('double-1', $ride->id)->assertOk();

        $this->assertSame(1, RideDispatchOffer::where('ride_id', $ride->id)->where('status', 'accepted')->count());
        $this->assertSame(1, count(array_filter($this->ably->messages, fn ($m) => $m['name'] === 'trip.assigned')));
        $this->assertSame(1, count(array_filter($this->ably->messages, fn ($m) => $m['name'] === 'ride.unavailable')));
    }

    public function test_expired_offer_cannot_be_accepted(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d = $this->driver('expired');
        $this->offer($ride, $d, now()->subSecond());

        $this->accept('expired', $ride->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'OFFER_EXPIRED');
        $this->assertNull($ride->fresh()->driver_id);
        $this->assertSame('expired', RideDispatchOffer::where('ride_id', $ride->id)->value('status'));
    }

    public function test_cancellation_racing_with_acceptance_keeps_exactly_one_outcome(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d = $this->driver('cancel-race');
        $this->offer($ride, $d);

        $this->postJson("/api/v1/rides/{$ride->id}/cancel-dispatch", ['reason' => 'Passenger cancelled'])->assertOk();
        $this->accept('cancel-race', $ride->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'RIDE_CANCELLED');
        $this->assertTrue(in_array($ride->fresh()->status, ['cancelled'], true));
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_cancel_dispatch_cannot_steal_an_already_accepted_ride(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d = $this->driver('cancel-late');
        $this->offer($ride, $d);

        $this->accept('cancel-late', $ride->id)->assertOk();
        $this->postJson("/api/v1/rides/{$ride->id}/cancel-dispatch", [])
            ->assertStatus(409)
            ->assertJsonPath('code', 'RIDE_ALREADY_ACCEPTED');
        $this->assertSame('accepted', $ride->fresh()->status);
    }

    public function test_dispatch_defaults_to_three_nearest_eligible_drivers_and_forty_second_timeout(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        for ($i = 1; $i <= 6; $i++) {
            $token = "near-$i";
            $this->driver($token, [
                'last_location_at' => now(),
                'location' => ['lat' => 13.4967 + ($i * 0.0002), 'lng' => 39.4753],
            ]);
        }
        // Ineligible drivers must never be offered the ride.
        $this->driver('offline', [
            'availability' => 'offline',
            'location' => ['lat' => 13.4967, 'lng' => 39.4753],
        ]);
        $this->driver('suspended', ['verification_status' => 'suspended']);
        $this->driver('poor', ['wallet_balance' => 10]);
        $busy = $this->driver('busy');
        $busy->update(['active_trip_id' => 'ride_other']);

        $dispatch = $this->postJson("/api/v1/rides/{$ride->id}/dispatch", []);
        $this->assertSame(200, $dispatch->status(), $dispatch->getContent());

        $this->assertSame(3, RideDispatchOffer::where('ride_id', $ride->id)->where('status', 'pending')->count());
        $offer = RideDispatchOffer::where('ride_id', $ride->id)->firstOrFail();
        $remaining = $offer->expires_at->getTimestamp() - now()->getTimestamp();
        $this->assertLessThanOrEqual(45, $remaining);
        $this->assertGreaterThanOrEqual(35, $remaining);
    }

    public function test_driver_offers_hide_offers_closed_by_another_driver_on_reconnect(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d1 = $this->driver('reconnect-win');
        $d2 = $this->driver('reconnect-lose');
        $this->offer($ride, $d1);
        $this->offer($ride, $d2);

        $this->accept('reconnect-win', $ride->id)->assertOk();

        $this->withToken('reconnect-lose')
            ->getJson('/api/v1/driver/dispatch/offers')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_duplicate_active_passenger_phone_is_rejected(): void
    {
        $this->seedCompany();
        $this->book(['clientRequestId' => 'cr-first', 'phone' => '0912345678']);

        $this->staff();
        $this->postJson('/api/v1/rides', $this->bookingPayload(['clientRequestId' => 'cr-second']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'ACTIVE_RIDE_EXISTS');
        $this->assertSame(1, Ride::where('passenger_phone', '+251912345678')->count());
    }

    public function test_unanswered_ride_with_expired_offers_does_not_block_new_booking(): void
    {
        $this->seedCompany();
        $ride = $this->book(['clientRequestId' => 'cr-expired-first', 'phone' => '0912345678']);
        $d = $this->driver('no-answer');
        $this->offer($ride, $d, now()->subSecond());

        $this->staff();
        $second = $this->postJson('/api/v1/rides', $this->bookingPayload([
            'clientRequestId' => 'cr-expired-second',
            'phone' => '0912345678',
        ]));
        $second->assertStatus(201, $second->getContent());
        $this->assertSame('cancelled', $ride->fresh()->status);
        $this->assertSame('expired', RideDispatchOffer::where('ride_id', $ride->id)->value('status'));
    }

    public function test_dispatch_status_cancels_ride_after_all_offers_expire(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d = $this->driver('stale-status');
        $this->offer($ride, $d, now()->subSecond());

        $this->staff();
        $this->getJson("/api/v1/rides/{$ride->id}/dispatch-status")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_ineligible_driver_cannot_accept_even_with_a_pending_offer(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $poor = $this->driver('poor-accept', ['wallet_balance' => 0]);
        $this->offer($ride, $poor);

        $this->accept('poor-accept', $ride->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_WALLET_BALANCE');
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_accepted_ride_status_and_driver_assignment_are_wired_to_call_center(): void
    {
        $this->seedCompany();
        $ride = $this->book();
        $d = $this->driver('assigned');
        $this->offer($ride, $d);

        $this->accept('assigned', $ride->id)
            ->assertOk()
            ->assertJsonPath('data.driverId', $d->id)
            ->assertJsonPath('data.status', 'accepted');

        $this->staff();
        $this->getJson("/api/v1/rides/{$ride->id}/dispatch-status")
            ->assertOk()
            ->assertJsonPath('data.driverId', $d->id)
            ->assertJsonPath('data.status', 'accepted');
    }
}

class RecordingAblyService extends AblyService
{
    /** @var array<int,array{channel:string,name:string,payload:array<string,mixed>}> */
    public array $messages = [];

    public function enabled(): bool
    {
        return true;
    }

    public function publish(string $channel, string $name, array $data): bool
    {
        $this->messages[] = [
            'channel' => $channel,
            'name' => $name,
            'payload' => $data,
            'transactionLevel' => DB::transactionLevel(),
        ];
        return true;
    }
}
