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
}
