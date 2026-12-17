<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RouteApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_route_is_returned_from_the_configured_osrm_service(): void
    {
        Http::fake([
            '*/route/v1/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [
                    ['distance' => 4200, 'duration' => 540],
                ],
            ]),
        ]);

        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 13.4967, 'lng' => 39.4753],
            'destination' => ['lat' => 13.5200, 'lng' => 39.5000],
        ])
            ->assertOk()
            ->assertJsonPath('data.distanceKm', 4.2)
            ->assertJsonPath('data.durationMin', 9)
            ->assertJsonPath('data.source', 'osrm')
            ->assertJsonPath('data.approximate', false);
    }

    public function test_invalid_coordinates_are_rejected(): void
    {
        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 120, 'lng' => 39.4753],
            'destination' => ['lat' => 13.5200, 'lng' => 39.5000],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pickup.lat');
    }

    public function test_pickup_and_dropoff_cannot_be_the_same_point(): void
    {
        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 13.4967, 'lng' => 39.4753],
            'destination' => ['lat' => 13.4967, 'lng' => 39.4753],
        ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_an_osrm_outage_returns_a_clearly_labelled_fallback(): void
    {
        Http::fake([
            '*/route/v1/driving/*' => Http::response('upstream error', 500),
        ]);

        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 13.4100, 'lng' => 39.4100],
            'destination' => ['lat' => 13.5600, 'lng' => 39.5600],
        ])
            ->assertOk()
            ->assertJsonPath('data.source', 'fallback')
            ->assertJsonPath('data.approximate', true)
            ->assertJsonPath('data.warning', fn ($value) => is_string($value) && $value !== '')
            ->assertJsonPath('data.distanceKm', fn ($value) => $value > 0);
    }

    public function test_osrm_timeout_returns_fallback_estimate(): void
    {
        Http::fake([
            '*/route/v1/driving/*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            },
        ]);

        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 13.4100, 'lng' => 39.4100],
            'destination' => ['lat' => 13.5600, 'lng' => 39.5600],
        ])
            ->assertOk()
            ->assertJsonPath('data.source', 'fallback')
            ->assertJsonPath('data.approximate', true);
    }

    public function test_osrm_invalid_payload_returns_fallback_estimate(): void
    {
        Http::fake([
            '*/route/v1/driving/*' => Http::response(['code' => 'Ok', 'routes' => []]),
        ]);

        $this->postJson('/api/v1/public/routes/estimate', [
            'pickup' => ['lat' => 13.4100, 'lng' => 39.4100],
            'destination' => ['lat' => 13.5600, 'lng' => 39.5600],
        ])
            ->assertOk()
            ->assertJsonPath('data.source', 'fallback')
            ->assertJsonPath('data.approximate', true);
    }
}
