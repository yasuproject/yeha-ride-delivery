<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_root_redirect_uses_the_configured_frontend_url(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'app.frontend_url' => 'https://app.example.test',
        ]);

        $response = $this->get('/');

        $response->assertRedirect('https://app.example.test');
    }

    public function test_same_origin_root_does_not_redirect_loop(): void
    {
        config([
            'app.url' => 'https://ride.sebrisat.com',
            'app.frontend_url' => 'https://ride.sebrisat.com',
        ]);

        $response = $this->get('/');

        $response->assertOk();
    }

    public function test_spa_fallback_serves_the_built_app(): void
    {
        if (! is_file(public_path('index.html'))) {
            $this->markTestSkipped('SPA build not present in public/.');
        }

        $this->get('/dashboard')->assertOk();
    }

    public function test_unknown_api_route_is_not_served_the_spa(): void
    {
        $this->getJson('/api/v1/does-not-exist')->assertNotFound();
    }
}
