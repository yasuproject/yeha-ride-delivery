<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DispatchRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatch_database_table_and_api_routes_are_removed(): void
    {
        $this->assertFalse(Schema::hasTable('dispatch_offers'));

        $this->postJson('/api/v1/dispatch/bookings')->assertStatus(405);
        $this->getJson('/api/v1/dispatch/passengers/lookup')->assertNotFound();
        $this->getJson('/api/v1/driver/dispatch/offers')->assertNotFound();
    }
}
