<?php

namespace Tests\Feature;

use App\Models\Driver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DriverProfileApiTest extends TestCase
{
    use RefreshDatabase;

    private function driver(array $overrides = []): Driver
    {
        return Driver::create(array_merge([
            'id' => 'drv_test_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Test Driver',
            'phone' => '+251911000001',
            'email' => 'driver@example.test',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-T00001',
            'vehicle_type' => 'sedan',
            'availability' => 'offline',
            'verification_status' => 'approved',
            'rating' => 4.75,
            'total_rides' => 42,
            'earnings_today' => 350,
            'wallet_balance' => 1200,
            'password' => Hash::make('secret123'),
            'first_login_verified_at' => now(),
        ], $overrides));
    }

    public function test_profile_requires_the_matching_phone_number(): void
    {
        $driver = $this->driver();

        $this->postJson('/api/v1/public/drivers/profile', [
            'driver_id' => $driver->id,
            'phone' => '+251911999999',
        ])->assertStatus(404);

        $this->postJson('/api/v1/public/drivers/profile', [
            'driver_id' => $driver->id,
            'phone' => '+251911000001',
        ])->assertOk()
            ->assertJsonPath('driver.id', $driver->id)
            ->assertJsonPath('driver.rating', 4.75)
            ->assertJsonPath('driver.totalRides', 42)
            ->assertJsonMissingPath('driver.bankName')
            ->assertJsonMissingPath('driver.payoutMethod');
    }

    public function test_emergency_contact_is_saved_with_name_phone_and_relationship(): void
    {
        $driver = $this->driver();

        $this->postJson('/api/v1/public/drivers/profile/update', [
            'driver_id' => $driver->id,
            'phone' => '+251911000001',
            'emergencyContactName' => 'Sara Doe',
            'emergencyContactPhone' => '0911223344',
            'emergencyContactRelation' => 'Sister',
            // Legacy payout fields must be ignored, never written.
            'payoutMethod' => 'bank',
            'bankName' => 'Was Here',
        ])->assertOk()
            ->assertJsonPath('driver.emergencyContactName', 'Sara Doe')
            ->assertJsonPath('driver.emergencyContactPhone', '+251911223344')
            ->assertJsonPath('driver.emergencyContactRelation', 'Sister');

        $driver->refresh();
        $this->assertSame('Sara Doe', $driver->emergency_contact_name);
        $this->assertSame('+251911223344', $driver->emergency_contact_phone);
        $this->assertSame('Sister', $driver->emergency_contact_relation);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('drivers', 'bank_name'));
    }

    public function test_change_password_verifies_current_password_and_hashes_the_new_one(): void
    {
        $driver = $this->driver();

        $this->postJson('/api/v1/public/auth/change-password', [
            'driver_id' => $driver->id,
            'phone' => '+251911000001',
            'current_password' => 'wrong-password',
            'password' => 'new-secret',
            'password_confirmation' => 'new-secret',
        ])->assertStatus(422);

        $this->postJson('/api/v1/public/auth/change-password', [
            'driver_id' => $driver->id,
            'phone' => '+251911000001',
            'current_password' => 'secret123',
            'password' => 'new-secret',
            'password_confirmation' => 'new-secret',
        ])->assertOk();

        $driver->refresh();
        $this->assertTrue(Hash::check('new-secret', $driver->password));
        $this->assertNotSame('new-secret', $driver->password);
    }

    public function test_bearer_tokens_cannot_read_another_drivers_profile(): void
    {
        $owner = $this->driver(['phone' => '+251911000001']);
        $other = $this->driver(['phone' => '+251911000002']);

        $login = $this->postJson('/api/v1/public/auth/login', [
            'phone' => '+251911000001',
            'password' => 'secret123',
        ])->assertOk();

        $token = $login->json('token');
        $this->assertNotEmpty($token);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/public/drivers/profile', [
                'driver_id' => $other->id,
                'phone' => '+251911000002',
            ])->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/public/drivers/profile', [
                'driver_id' => $owner->id,
                'phone' => '+251911000001',
            ])->assertOk()
            ->assertJsonPath('driver.id', $owner->id);
    }
}
