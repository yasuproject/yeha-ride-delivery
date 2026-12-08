<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Place;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_place_management_requires_a_driver_token(): void
    {
        $this->postJson('/api/v1/public/places', [
            'name' => 'Unauthorized place',
            'category' => 'shop',
            'latitude' => 13.49,
            'longitude' => 39.47,
        ])->assertStatus(401);
    }

    public function test_a_driver_can_create_update_and_delete_a_place(): void
    {
        $this->driver();

        $create = $this->withHeader('Authorization', 'Bearer places-test-token')
            ->postJson('/api/v1/public/places', [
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

        $this->withHeader('Authorization', 'Bearer places-test-token')
            ->patchJson('/api/v1/public/places/' . $id, [
                'name' => 'Renamed Place',
                'is_suggested' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed Place')
            ->assertJsonPath('data.isSuggested', false);

        $this->withHeader('Authorization', 'Bearer places-test-token')
            ->deleteJson('/api/v1/public/places/' . $id)
            ->assertOk();

        $this->assertDatabaseMissing('places', ['id' => $id]);
    }

    public function test_place_validation_rejects_invalid_coordinates(): void
    {
        $this->driver();

        $this->withHeader('Authorization', 'Bearer places-test-token')
            ->postJson('/api/v1/public/places', [
                'name' => 'Bad coordinates',
                'category' => 'shop',
                'latitude' => 120,
                'longitude' => 39.47,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('latitude');
    }
}
