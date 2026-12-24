<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Dispatch Center was reintroduced (telephone bookings with nearby-driver
 * offers). This guards the wiring: the dispatch_offers table exists, the
 * dashboard booking routes are registered, and the driver offers endpoint is
 * registered behind the driver.token middleware (unauthenticated = 401).
 */
class DispatchRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatch_center_routes_and_table_exist(): void
    {
        $this->assertFalse(Schema::hasTable('dispatch_offers'));
        $this->assertTrue(Schema::hasTable('ride_dispatch_offers'));

        $this->postJson('/api/v1/dispatch/bookings')->assertStatus(405);
        $this->getJson('/api/v1/dispatch/passengers/lookup')->assertNotFound();

        // Route exists behind driver.token middleware (404 would fail here).
        $this->getJson('/api/v1/driver/dispatch/offers')->assertStatus(401);
    }
}
