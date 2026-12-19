<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Ride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverTripApiTest extends TestCase
{
    use RefreshDatabase;

    private function driver(string $token = 'driver-trip-token'): Driver
    {
        return Driver::create([
            'id' => 'drv_trip_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Trip Driver',
            'first_name' => 'Trip',
            'last_name' => 'Driver',
            'phone' => '+251911000099',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-T0099',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', $token),
            'wallet_balance' => 500,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'requestId' => 'req-' . uniqid(),
            'passengerName' => 'Hana Tesfay',
            'passengerPhone' => '0912345678',
            'pickup' => [
                'name' => 'Mekelle University',
                'nameTig' => 'መቐለ ዩኒቨርሲቲ',
                'lat' => 13.4967,
                'lng' => 39.4753,
            ],
            'destination' => [
                'name' => 'Romanat Hotel',
                'nameTig' => 'ሮማናት ሆቴል',
                'lat' => 13.5050,
                'lng' => 39.4850,
            ],
            'distanceKm' => 1.5,
            'durationMin' => 6,
            'category' => 'ride_standard',
            'paymentMethod' => 'cash',
        ], $overrides);
    }

    public function test_a_driver_can_create_a_booking_and_the_server_recalculates_the_fare(): void
    {
        $driver = $this->driver();

        $response = $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.passengerName', 'Hana Tesfay')
            ->assertJsonPath('data.passengerPhone', '+251912345678')
            ->assertJsonPath('data.driverId', $driver->id)
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.distanceKm', 1.5)
            ->assertJsonPath('data.fareAmount', 208)
            ->assertJsonPath('data.commissionAmount', 31.2)
            ->assertJsonPath('data.driverEarnings', 176.8)
            ->assertJsonPath('fare.baseFare', 130)
            ->assertJsonPath('fare.distanceFare', 60)
            ->assertJsonPath('fare.timeFare', 18);

        $ride = Ride::first();
        $this->assertNotNull($ride);
        $this->assertSame('driver_app', $ride->source);
        $this->assertSame(15.0, (float) $ride->fare_breakdown['commissionPercent']);
        $this->assertNotEmpty($response->json('data.reference'));
    }

    public function test_the_same_request_id_never_creates_a_duplicate_booking(): void
    {
        $this->driver();
        $payload = $this->payload(['requestId' => 'req-stable-123']);

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $payload)
            ->assertCreated();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1, Ride::count());
    }

    public function test_booking_requires_a_driver_token(): void
    {
        $this->postJson('/api/v1/driver/trips', $this->payload())->assertStatus(401);
    }

    public function test_invalid_ethiopian_phone_numbers_are_rejected(): void
    {
        $this->driver();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $this->payload(['passengerPhone' => '12345']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('passengerPhone');
    }

    public function test_a_tampered_distance_is_rejected(): void
    {
        $this->driver();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $this->payload([
                'distanceKm' => 0.1,
                'destination' => ['name' => 'Far away', 'lat' => 13.90, 'lng' => 39.90],
            ]))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    private function booking(string $token = 'driver-trip-token'): Ride
    {
        $id = $this->withToken($token)
            ->postJson('/api/v1/driver/trips', $this->payload())
            ->assertCreated()
            ->json('data.id');

        return Ride::findOrFail($id);
    }

    public function test_start_track_and_complete_are_idempotent_and_server_authoritative(): void
    {
        $this->driver();

        $ride = $this->booking();

        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        $startedAt = $ride->fresh()->started_at;
        $this->assertNotNull($startedAt);

        // A repeated start never resets the real start clock.
        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertEquals($startedAt, $ride->fresh()->started_at);

        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/trips/active')
            ->assertOk()
            ->assertJsonPath('data.id', $ride->id);

        $points = [
            [
                'id' => 'pt-one',
                'lat' => 13.4968,
                'lng' => 39.4754,
                'accuracy' => 8,
                'recordedAt' => now()->toISOString(),
            ],
            [
                'id' => 'pt-two',
                'lat' => 13.4972,
                'lng' => 39.4759,
                'accuracy' => 9,
                'recordedAt' => now()->addSeconds(5)->toISOString(),
            ],
        ];

        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/track", [
                'points' => $points,
                'distanceKm' => 1.7,
                'durationSec' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('received', 2)
            ->assertJsonPath('totalPoints', 2)
            ->assertJsonPath('distanceKm', 1.7);

        // Replaying the exact same batch must not duplicate the route.
        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/track", [
                'points' => $points,
                'distanceKm' => 1.7,
                'durationSec' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('totalPoints', 2);

        // Pretend the trip really lasted ~6 minutes; the server guard trusts
        // the wall clock but never a wildly larger device timer.
        $ride->started_at = now()->subMinutes(6);
        $ride->save();

        $completion = $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/complete", [
                'distanceKm' => 1.7,
                'durationSec' => 350,
                'finalPoint' => ['lat' => 13.4973, 'lng' => 39.4760],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('fare.fareAmount', 216)
            ->assertJsonPath('fare.commissionAmount', 32.4)
            ->assertJsonPath('fare.driverEarnings', 183.6);

        $this->assertSame(216.0, (float) $completion->json('data.fareAmount'));
        $this->assertNotNull($ride->fresh()->completed_at);
        $this->assertSame(1.7, (float) $ride->fresh()->actual_distance_km);

        // Completing twice returns the stored breakdown, never charges again.
        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/complete", [
                'distanceKm' => 99,
                'durationSec' => 99999,
            ])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('fare.fareAmount', 216);

        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/trips/active')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_a_second_trip_cannot_start_while_one_is_in_progress(): void
    {
        $this->driver();
        $first = $this->booking();

        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$first->id}/start")
            ->assertOk();

        $second = $this->booking();

        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$second->id}/start")
            ->assertStatus(409);
    }

    public function test_trip_endpoints_require_the_owning_driver(): void
    {
        $this->driver();
        $ride = $this->booking();

        $other = Driver::create([
            'id' => 'drv_trip_other_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Other Driver',
            'first_name' => 'Other',
            'last_name' => 'Driver',
            'phone' => '+251911000098',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-T0098',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', 'other-token'),
        ]);

        $this->withToken('other-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/start")
            ->assertNotFound();

        $this->assertNotNull($other);
        $this->assertNull($ride->fresh()->started_at);
    }

    private function passenger(array $overrides = []): \App\Models\Passenger
    {
        return \App\Models\Passenger::create(array_merge([
            'id' => 'pas_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Hana Tesfay',
            'phone' => '+251912345678',
            'email' => 'hana@example.test',
            'avatar_url' => 'https://cdn.example.test/hana.jpg',
            'status' => 'active',
            'total_rides' => 12,
            'wallet_balance' => 0,
            'rating' => 4.9,
            'complaints_count' => 0,
            'notes' => '',
        ], $overrides));
    }

    public function test_a_driver_can_look_up_a_passenger_by_phone_or_name(): void
    {
        $this->driver();
        $passenger = $this->passenger();

        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/passengers/lookup?phone=0912345678')
            ->assertOk()
            ->assertJsonPath('data.0.id', $passenger->id)
            ->assertJsonPath('data.0.name', 'Hana Tesfay')
            ->assertJsonPath('data.0.avatarUrl', 'https://cdn.example.test/hana.jpg')
            ->assertJsonPath('data.0.rating', 4.9);

        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/passengers/lookup?search=Hana')
            ->assertOk()
            ->assertJsonPath('data.0.id', $passenger->id);
    }

    public function test_passenger_lookup_requires_a_driver_token(): void
    {
        $this->getJson('/api/v1/driver/passengers/lookup?phone=0912345678')
            ->assertStatus(401);
    }

    public function test_a_new_passenger_phone_is_saved_and_reused(): void
    {
        $this->driver();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/passengers', [
                'name' => 'Selam Girma',
                'phone' => '0922334455',
            ])
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('data.name', 'Selam Girma')
            ->assertJsonPath('data.phone', '+251922334455');

        $this->assertDatabaseHas('passengers', [
            'name' => 'Selam Girma',
            'phone' => '+251922334455',
        ]);

        // Saving the same number again returns the stored record, no duplicate.
        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/passengers', [
                'name' => 'Selam Girma',
                'phone' => '+251 922 33 44 55',
            ])
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertSame(
            1,
            \App\Models\Passenger::where('phone', '+251922334455')->count()
        );

        // The saved passenger is instantly findable on the next trip.
        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/passengers/lookup?phone=0922334455')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Selam Girma');
    }

    public function test_saving_an_existing_phone_updates_the_typed_name(): void
    {
        $this->driver();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/passengers', [
                'name' => 'Selam G',
                'phone' => '0922334455',
            ])
            ->assertCreated();

        $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/passengers', [
                'name' => 'Selam Girma',
                'phone' => '0922334455',
            ])
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('data.name', 'Selam Girma');

        $this->assertSame(
            1,
            \App\Models\Passenger::where('phone', '+251922334455')->count()
        );
        $this->assertSame(
            'Selam Girma',
            \App\Models\Passenger::where('phone', '+251922334455')->value('name')
        );
    }

    public function test_saving_a_passenger_requires_a_driver_token(): void
    {
        $this->postJson('/api/v1/driver/passengers', [
            'name' => 'Selam Girma',
            'phone' => '0922334455',
        ])->assertStatus(401);
    }

    public function test_a_booking_saves_a_new_passenger_when_the_phone_is_unknown(): void
    {
        $this->driver();

        $response = $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $this->payload([
                'passengerName' => 'New Rider',
                'passengerPhone' => '0933445566',
            ]))
            ->assertCreated()
            ->assertJsonPath('passenger.name', 'New Rider')
            ->assertJsonPath('passenger.phone', '+251933445566');

        $this->assertNotEmpty($response->json('passenger.id'));
        $this->assertSame(
            $response->json('passenger.id'),
            Ride::firstWhere('passenger_phone', '+251933445566')->passenger_id
        );
        $this->assertDatabaseHas('passengers', [
            'name' => 'New Rider',
            'phone' => '+251933445566',
        ]);
    }

    public function test_a_booking_links_to_the_matching_passenger_record(): void
    {
        $this->driver();
        $passenger = $this->passenger();

        $response = $this->withToken('driver-trip-token')
            ->postJson('/api/v1/driver/trips', $this->payload())
            ->assertCreated()
            ->assertJsonPath('passenger.id', $passenger->id)
            ->assertJsonPath('passenger.name', 'Hana Tesfay');

        $this->assertSame($passenger->id, $response->json('data.passengerId'));
        $this->assertSame($passenger->id, Ride::firstWhere('passenger_phone', '+251912345678')->passenger_id);
    }

    public function test_an_offline_completed_trip_syncs_once_even_when_sent_five_times(): void
    {
        $this->driver();
        $ride = $this->booking();
        $this->assertSame('accepted', $ride->status);
        $passengerId = $ride->passenger_id;
        $ridesBefore = Ride::count();

        $startedAt = now()->subMinutes(9)->toISOString();
        $completedAt = now()->subMinute()->toISOString();
        $body = [
            'distanceKm' => 2.4,
            'durationSec' => 480,
            'startedAt' => $startedAt,
            'completedAt' => $completedAt,
            'idempotencyKey' => 'trip-uuid-1234',
            'clientTripUuid' => 'trip-uuid-1234',
            'finalPoint' => ['lat' => 13.5051, 'lng' => 39.4851],
        ];

        // The trip started while offline: Laravel never saw /start. The offline
        // upload still completes it in one step with server-side fare rules.
        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/complete", $body)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.actualDistanceKm', 2.4)
            ->assertJsonPath('fare.fareAmount', 250)
            ->assertJsonPath('fare.commissionAmount', 37.5)
            ->assertJsonPath('fare.driverEarnings', 212.5);

        // Replaying the same synchronization request 4 more times returns the
        // stored result and never creates a second completion or charge.
        for ($i = 0; $i < 4; $i++) {
            $this->withToken('driver-trip-token')
                ->postJson("/api/v1/driver/trips/{$ride->id}/complete", $body)
                ->assertOk()
                ->assertJsonPath('duplicate', true)
                ->assertJsonPath('fare.fareAmount', 250);
        }

        $this->assertSame($ridesBefore, Ride::count());
        $this->assertSame(1, Ride::where('status', 'completed')->count());
        $this->assertEquals(250.0, (float) $ride->fresh()->fare_amount);
        $this->assertEquals(1, (int) \App\Models\Passenger::find($passengerId)->total_rides);
        $this->assertSame(
            1,
            \Illuminate\Support\Facades\DB::table('ride_sync_keys')
                ->where('idempotency_key', 'trip-uuid-1234')
                ->count()
        );
        $this->assertLessThanOrEqual(
            1,
            \App\Models\WalletTransaction::where('reference_type', 'ride')
                ->where('reference_id', $ride->id)
                ->count()
        );

        // A late GPS batch after completion is stored but never changes the
        // final distance or fare.
        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/track", [
                'points' => [[
                    'id' => 'late-pt-1',
                    'lat' => 13.4970,
                    'lng' => 39.4755,
                    'recordedAt' => $startedAt,
                ]],
                'distanceKm' => 99,
                'durationSec' => 99999,
            ])
            ->assertOk()
            ->assertJsonPath('received', 1);
        $this->assertSame(2.4, (float) $ride->fresh()->actual_distance_km);

        $this->withToken('driver-trip-token')
            ->getJson('/api/v1/driver/trips/active')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_a_trip_that_never_started_cannot_complete_without_offline_timestamps(): void
    {
        $this->driver();
        $ride = $this->booking();

        $this->withToken('driver-trip-token')
            ->postJson("/api/v1/driver/trips/{$ride->id}/complete", [
                'distanceKm' => 1,
                'durationSec' => 60,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_TRIP_STATE');

        $this->assertNull($ride->fresh()->completed_at);
    }
}
