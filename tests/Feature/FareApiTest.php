<?php

namespace Tests\Feature;

use App\Models\FareSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FareApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_fare_categories_use_the_specified_defaults(): void
    {
        $this->getJson('/api/v1/public/fares')
            ->assertOk()
            ->assertJsonPath('data.0.category', 'ride_standard')
            ->assertJsonPath('data.0.baseFare', 130)
            ->assertJsonPath('data.0.perKm', 40)
            ->assertJsonPath('data.0.perMinute', 3)
            ->assertJsonPath('data.0.commissionPercent', 15);
    }

    public function test_fare_estimate_returns_the_full_breakdown_and_driver_split(): void
    {
        $this->postJson('/api/v1/public/fares/estimate', [
            'distanceKm' => 5,
            'durationMin' => 12,
            'category' => 'ride_standard',
        ])
            ->assertOk()
            ->assertJsonPath('data.baseFare', 130)
            ->assertJsonPath('data.distanceFare', 200)
            ->assertJsonPath('data.timeFare', 36)
            ->assertJsonPath('data.fareAmount', 366)
            ->assertJsonPath('data.commissionAmount', 54.9)
            ->assertJsonPath('data.driverEarnings', 311.1)
            ->assertJsonPath('data.currency', 'ETB');
    }

    public function test_fare_estimate_validates_its_input(): void
    {
        $this->postJson('/api/v1/public/fares/estimate', [
            'distanceKm' => -1,
            'durationMin' => 0,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('distanceKm');
    }

    public function test_only_authenticated_staff_can_change_fares(): void
    {
        $payload = ['baseFare' => 150, 'commissionPercent' => 12];

        $this->patchJson('/api/v1/fares/ride_standard', $payload)->assertStatus(401);

        Sanctum::actingAs(User::create([
            'id' => 'usr_fare_admin',
            'name' => 'Fare Admin',
            'email' => 'fare-admin@example.test',
            'role' => 'company_admin',
            'password' => bcrypt('secret-password'),
        ]));

        $this->patchJson('/api/v1/fares/ride_standard', $payload)
            ->assertOk()
            ->assertJsonPath('data.baseFare', 150)
            ->assertJsonPath('data.commissionPercent', 12);

        $this->assertSame(150.0, FareSetting::where('category', 'ride_standard')->first()->base_fare);
        $this->assertSame(12.0, FareSetting::where('category', 'ride_standard')->first()->commission_percent);
    }
}
