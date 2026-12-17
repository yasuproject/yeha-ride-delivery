<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RoutingService
{
    /**
     * @param  array{lat: float|int, lng: float|int}  $pickup
     * @param  array{lat: float|int, lng: float|int}  $destination
     * @return array<string, mixed>
     */
    public function estimate(array $pickup, array $destination): array
    {
        if (! $this->validPoint($pickup) || ! $this->validPoint($destination)) {
            throw new \RuntimeException('Invalid pickup or drop-off coordinates.');
        }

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

        // Cache OSRM successes longer than fallbacks so a transient outage does
        // not pin a trip to the approximate estimate for the full TTL.
        $fallbackMinutes = 2;
        $osrmMinutes = max(1, (int) config('services.osrm.cache_minutes', 10));

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && (($cached['source'] ?? '') === 'osrm')) {
            return $cached;
        }

        $result = $this->fetchRoute($pickup, $destination);
        $ttl = (($result['source'] ?? '') === 'osrm') ? $osrmMinutes : $fallbackMinutes;
        Cache::put($cacheKey, $result, now()->addMinutes($ttl));

        return $result;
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
            $response = Http::connectTimeout(min(5, $timeout))
                ->timeout($timeout)
                ->withHeaders(['User-Agent' => 'YEHA-Ride/1.0'])
                ->acceptJson()
                ->get($base . '/route/v1/driving/' . $coordinates, [
                    // Keep false by default (cheaper/faster). The client already
                    // supports geometry when the server opts in.
                    'overview' => 'false',
                    'alternatives' => 'false',
                    'steps' => 'false',
                    'geometries' => 'geojson',
                ]);
        } catch (\Throwable $e) {
            Log::notice('OSRM routing unavailable; using fallback estimate.', [
                'reason' => $e->getMessage(),
            ]);

            return $this->fallback($pickup, $destination, 'Routing service is unreachable.');
        }

        if (! $response->successful()) {
            Log::notice('OSRM routing error; using fallback estimate.', [
                'status' => $response->status(),
            ]);

            return $this->fallback($pickup, $destination, 'Routing service returned an error.');
        }

        $route = $response->json('routes.0');
        if (! is_array($route) || ! isset($route['distance'], $route['duration'])) {
            return $this->fallback($pickup, $destination, 'Routing service returned no route.');
        }

        $distanceKm = round(((float) $route['distance']) / 1000, 2);
        $durationMin = max(1, (int) ceil(((float) $route['duration']) / 60));

        if ($distanceKm <= 0 || ! is_finite($distanceKm) || ! is_finite((float) $route['duration'])) {
            return $this->fallback($pickup, $destination, 'Routing service returned an invalid route.');
        }

        return [
            'distanceKm' => $distanceKm,
            'durationMin' => $durationMin,
            'source' => 'osrm',
            'approximate' => false,
            'cacheMinutes' => max(1, (int) config('services.osrm.cache_minutes', 10)),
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

    /**
     * @param  array{lat?: mixed, lng?: mixed}  $point
     */
    private function validPoint(array $point): bool
    {
        if (! isset($point['lat'], $point['lng']) || ! is_numeric($point['lat']) || ! is_numeric($point['lng'])) {
            return false;
        }

        $lat = (float) $point['lat'];
        $lng = (float) $point['lng'];

        return $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180
            && is_finite($lat) && is_finite($lng);
    }
}
