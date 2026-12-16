<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Ride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverPresenceApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'driver-presence-token';

    private function driver(array $overrides = []): Driver
    {
        return Driver::create(array_merge([
            'id' => 'drv_presence_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Presence Driver',
            'phone' => '+251911000077',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-P00077',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'connection_status' => 'connected',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', self::TOKEN),
            'last_heartbeat_at' => now(),
            'wallet_balance' => 500,
        ], $overrides));
    }

    public function test_manual_offline_is_immediate_sticky_and_only_the_driver_can_undo_it(): void
    {
        $driver = $this->driver();

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'offline'])
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline');

        $driver->refresh();
        $this->assertSame('offline', $driver->availability);
        $this->assertSame('manual', $driver->offline_reason);

        // A heartbeat from a still-installed app must not resurrect manual offline.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability/heartbeat', [])
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline');

        $driver->refresh();
        $this->assertSame('offline', $driver->availability);
        $this->assertSame('manual', $driver->offline_reason);

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online'])
            ->assertOk()
            ->assertJsonPath('data.availability', 'online');

        $driver->refresh();
        $this->assertSame('online', $driver->availability);
        $this->assertNull($driver->offline_reason);
    }

    public function test_heartbeat_timeout_auto_offlines_after_three_minutes_and_reconnect_restores_online(): void
    {
        $driver = $this->driver(['last_heartbeat_at' => now()->subMinutes(4)]);

        // Reading presence (as the dispatch dashboard polling does) resolves the timeout.
        $this->withToken(self::TOKEN)
            ->getJson('/api/v1/driver/availability')
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline');

        $driver->refresh();
        $this->assertSame('offline', $driver->availability);
        $this->assertSame('heartbeat_timeout', $driver->offline_reason);

        // Internet returns: the first heartbeat restores the driver to online.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability/heartbeat', [])
            ->assertOk()
            ->assertJsonPath('data.availability', 'online');

        $driver->refresh();
        $this->assertSame('online', $driver->availability);
        $this->assertNull($driver->offline_reason);
        $this->assertSame('connected', $driver->connection_status);
    }

    public function test_active_trip_stays_on_trip_when_connection_is_lost_and_gps_is_not_shared(): void
    {
        $driver = $this->driver();

        $rideId = $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/trips', [
                'requestId' => 'req-presence-' . uniqid(),
                'passengerName' => 'Hana Tesfay',
                'passengerPhone' => '0912345678',
                'pickup' => ['name' => 'Mekelle University', 'lat' => 13.4967, 'lng' => 39.4753],
                'destination' => ['name' => 'Romanat Hotel', 'lat' => 13.5050, 'lng' => 39.4850],
                'distanceKm' => 1.5,
                'durationMin' => 6,
                'category' => 'ride_standard',
                'paymentMethod' => 'cash',
            ])
            ->assertCreated()
            ->json('data.id');

        $ride = Ride::findOrFail($rideId);
        $ride->driver_id = $driver->id;
        $ride->save();

        $driver->last_heartbeat_at = now()->subMinutes(4);
        $driver->active_trip_id = $ride->id;
        $driver->availability = 'busy';
        $driver->save();

        $this->withToken(self::TOKEN)
            ->getJson('/api/v1/driver/availability')
            ->assertOk()
            ->assertJsonPath('data.availability', 'on_trip')
            ->assertJsonPath('data.onTrip', true)
            ->assertJsonPath('data.connectionStatus', 'disconnected');

        $driver->refresh();
        $this->assertSame('busy', $driver->availability);
        $this->assertSame($ride->id, $driver->active_trip_id);

        // No live GPS is accepted while a trip is active.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/location', [
                'latitude' => 13.4967,
                'longitude' => 39.4753,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ON_TRIP');

        // Going offline during an unfinished trip is refused.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'offline'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ACTIVE_TRIP');

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability/heartbeat', [])
            ->assertOk()
            ->assertJsonPath('data.availability', 'on_trip')
            ->assertJsonPath('data.onTrip', true);

        $driver->refresh();
        $this->assertSame('busy', $driver->availability);
    }
}
