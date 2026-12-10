<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Place;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlaceApiTest extends TestCase
{
    use RefreshDatabase;

    private function driver(): Driver
    {
        return Driver::create([
            'id' => 'drv_places_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Places Manager',
            'phone' => '+251911000010',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-P00010',
            'vehicle_type' => 'sedan',
            'availability' => 'offline',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', 'places-test-token'),
        ]);
    }

    private function place(array $overrides = []): Place
    {
        return Place::create(array_merge([
            'id' => 'place_test_' . uniqid(),
            'name' => 'Mekelle Airport',
            'name_tig' => 'Alula Aba Nega Tigrinya',
            'category' => 'airport',
            'subcategory' => 'aeroway',
            'latitude' => 13.471003,
            'longitude' => 39.53318,
            'is_suggested' => true,
            'is_active' => true,
        ], $overrides));
    }

    public function test_places_are_listed_and_searchable(): void
    {
        $this->place(['name' => 'Mekelle Airport']);
        $this->place(['name' => 'Romanat Hotel', 'category' => 'hotel', 'name_tig' => null]);

        $this->getJson('/api/v1/public/places?q=airport')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Mekelle Airport')
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/public/places?category=hotel')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Romanat Hotel');

        $this->getJson('/api/v1/public/places?q=tigrinya')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_nearest_places_are_ordered_by_distance(): void
    {
        $this->place(['name' => 'Far place', 'latitude' => 13.60, 'longitude' => 39.60]);
        $this->place(['name' => 'Middle place', 'latitude' => 13.55, 'longitude' => 39.55]);
        $this->place(['name' => 'Near place', 'latitude' => 13.4968, 'longitude' => 39.4754]);

        $this->getJson('/api/v1/public/places?near=1&lat=13.4967&lng=39.4753&per_page=2')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Near place')
            ->assertJsonPath('data.1.name', 'Middle place');

        $this->getJson('/api/v1/public/places?near=1&lat=13.4967&lng=39.4753&radius_km=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Near place');
    }

    public function test_place_categories_are_aggregated(): void
    {
        $this->place(['category' => 'hotel']);
        $this->place(['category' => 'hotel']);
        $this->place(['category' => 'airport']);

        $this->getJson('/api/v1/public/places/categories')
            ->assertOk()
            ->assertJsonPath('data.0.key', 'airport')
            ->assertJsonPath('data.1.key', 'hotel')
            ->assertJsonPath('data.1.count', 2);
    }

    public function test_hidden_places_are_not_suggested(): void
    {
        $this->place(['name' => 'Visible place']);
        $this->place([
            'name' => 'Hidden place',
            'is_suggested' => true,
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/public/places?suggested=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Visible place');
    }

    public function test_place_write_routes_require_authentication(): void
    {
        $this->postJson('/api/v1/places', [
            'name' => 'Unauthorized place',
            'category' => 'shop',
            'latitude' => 13.49,
            'longitude' => 39.47,
        ])->assertStatus(401);
    }

    public function test_a_staff_user_can_create_update_and_delete_a_place(): void
    {
        Sanctum::actingAs(User::create([
            'id' => 'usr_places_mgr',
            'name' => 'Places Manager',
            'email' => 'places-manager@example.test',
            'role' => 'company_admin',
            'password' => bcrypt('secret-password'),
        ]));

        $create = $this->postJson('/api/v1/places', [
            'name' => 'New Place',
            'name_tig' => 'ሓድሽ ቦታ',
            'category' => 'shop',
            'subcategory' => 'retail',
            'latitude' => 13.4967,
            'longitude' => 39.4753,
            'is_suggested' => true,
            'is_active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'New Place')
            ->assertJsonPath('data.isSuggested', true);

        $id = $create->json('data.id');
        $this->assertNotEmpty($id);

        $this->patchJson('/api/v1/places/' . $id, [
            'name' => 'Renamed Place',
            'is_suggested' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed Place')
            ->assertJsonPath('data.isSuggested', false);

        $this->deleteJson('/api/v1/places/' . $id)
            ->assertOk();

        $this->assertDatabaseMissing('places', ['id' => $id]);
    }

    public function test_place_validation_rejects_invalid_coordinates(): void
    {
        Sanctum::actingAs(User::create([
            'id' => 'usr_places_val',
            'name' => 'Places Validator',
            'email' => 'places-validator@example.test',
            'role' => 'company_admin',
            'password' => bcrypt('secret-password'),
        ]));

        $this->postJson('/api/v1/places', [
            'name' => 'Bad coordinates',
            'category' => 'shop',
            'latitude' => 120,
            'longitude' => 39.47,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('latitude');
    }

    public function test_place_reads_are_public_but_writes_require_a_staff_session(): void
    {
        $this->place(['name' => 'Public read place']);

        $this->getJson('/api/v1/places')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Public read place');

        $this->postJson('/api/v1/places', [
            'name' => 'Staff only place',
            'category' => 'shop',
            'latitude' => 13.49,
            'longitude' => 39.47,
        ])->assertStatus(401);
    }

    public function test_staff_can_manage_places_from_the_dashboard(): void
    {
        Sanctum::actingAs(User::create([
            'id' => 'usr_places_test',
            'name' => 'Places Admin',
            'email' => 'places-admin@example.test',
            'role' => 'company_admin',
            'password' => bcrypt('secret-password'),
        ]));

        $create = $this->postJson('/api/v1/places', [
            'name' => 'Dashboard Place',
            'name_tig' => 'ዳሽቦርድ ቦታ',
            'category' => 'shop',
            'subcategory' => 'retail',
            'latitude' => 13.4967,
            'longitude' => 39.4753,
            'is_suggested' => true,
            'is_active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Dashboard Place');

        $id = $create->json('data.id');

        $this->patchJson('/api/v1/places/' . $id, [
            'is_suggested' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.isSuggested', false);

        $this->deleteJson('/api/v1/places/' . $id)
            ->assertOk();

        $this->assertDatabaseMissing('places', ['id' => $id]);
    }
}
