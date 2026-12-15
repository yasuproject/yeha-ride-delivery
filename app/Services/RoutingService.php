<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class RoutingService
{
    /**
     * @param  array{lat: float|int, lng: float|int}  $pickup
     * @param  array{lat: float|int, lng: float|int}  $destination
     * @return array<string, mixed>
     */
    public function estimate(array $pickup, array $destination): array
    {
        $straightKm = FareCalculator::straightLineKm($pickup, $destination);

        if ($straightKm < 0.05) {
            throw new \RuntimeException('Pickup and drop-off are too close to calculate a route.');
        }

        $cacheKey = sprintf(
            'route:%s,%s:%s,%s',
            number_format((float) $pickup['lat'], 3, '.', ''),
            number_format((float) $pickup['lng'], 3, '.', ''),
            number_format((float) $destination['lat'], 3, '.', ''),
            number_format((float) $destination['lng'], 3, '.', ''),
        );

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($pickup, $destination) {
            return $this->fetchRoute($pickup, $destination);
        });
    }

    /**
     * @param  array{lat: float|int, lng: float|int}  $pickup
     * @param  array{lat: float|int, lng: float|int}  $destination
     * @return array<string, mixed>
     */
    private function fetchRoute(array $pickup, array $destination): array
    {
        $base = rtrim((string) config('services.osrm.base_url', ''), '/');
        $timeout = max(2, (int) config('services.osrm.timeout', 8));

        if ($base === '') {
            return $this->fallback($pickup, $destination, 'Routing service is not configured.');
        }

        $coordinates = implode(';', [
            $pickup['lng'] . ',' . $pickup['lat'],
            $destination['lng'] . ',' . $destination['lat'],
        ]);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['User-Agent' => 'YEHA-Ride/1.0'])
                ->acceptJson()
                ->get($base . '/route/v1/driving/' . $coordinates, [
                    'overview' => 'false',
                    'alternatives' => 'false',
                    'steps' => 'false',
                    'geometries' => 'geojson',
                ]);
        } catch (\Throwable $e) {
            return $this->fallback($pickup, $destination, 'Routing service is unreachable.');
        }

        if (! $response->successful()) {
            return $this->fallback($pickup, $destination, 'Routing service returned an error.');
        }

        $route = $response->json('routes.0');
        if (! is_array($route) || ! isset($route['distance'], $route['duration'])) {
            return $this->fallback($pickup, $destination, 'Routing service returned no route.');
        }

        $distanceKm = round(((float) $route['distance']) / 1000, 2);
        $durationMin = max(1, (int) ceil(((float) $route['duration']) / 60));

        if ($distanceKm <= 0) {
            return $this->fallback($pickup, $destination, 'Routing service returned an invalid route.');
        }

        return [
            'distanceKm' => $distanceKm,
            'durationMin' => $durationMin,
            'source' => 'osrm',
            'approximate' => false,
            'cacheMinutes' => 10,
        ];
    }

    private function fallback(array $pickup, array $destination, string $warning): array
    {
        $distanceKm = round(FareCalculator::distanceKm($pickup, $destination), 2);

        return [
            'distanceKm' => max(0.1, $distanceKm),
            'durationMin' => FareCalculator::estimateDurationMin($distanceKm),
            'source' => 'fallback',
            'approximate' => true,
            'warning' => $warning,
            'cacheMinutes' => 2,
        ];
    }
}
