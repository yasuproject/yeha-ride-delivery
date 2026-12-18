<?php

namespace App\Services;

use App\Models\Driver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class YehaCacheService
{
    public function enabled(): bool
    {
        return (bool) config('yeha.cache.enabled', true);
    }

    public function ttl(string $key): int
    {
        return max(5, (int) config("yeha.cache.{$key}", 60));
    }

    public function store()
    {
        return Cache::store(config('yeha.cache.store', config('cache.default')));
    }

    public function key(string $suffix): string
    {
        $prefix = trim((string) config('yeha.cache.prefix', 'yeha'), ':');
        return $prefix.':'.$suffix;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->enabled()) return $default;
        try {
            return $this->store()->get($key, $default);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache get failed', ['key' => $key, 'error' => $e->getMessage()]);
            return $default;
        }
    }

    public function put(string $key, mixed $value, ?int $ttlSeconds = null): void
    {
        if (! $this->enabled()) return;
        try {
            $this->store()->put($key, $value, now()->addSeconds($ttlSeconds ?? 60));
        } catch (\Throwable $e) {
            Log::warning('Yeha cache put failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    public function forget(string $key): void
    {
        if (! $this->enabled()) return;
        try {
            $this->store()->forget($key);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache forget failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    public function remember(string $key, int $ttlSeconds, callable $callback): mixed
    {
        if (! $this->enabled()) return $callback();
        try {
            return $this->store()->remember($key, now()->addSeconds($ttlSeconds), $callback);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache remember failed', ['key' => $key, 'error' => $e->getMessage()]);
            return $callback();
        }
    }

    public function increment(string $key, int $by = 1): ?int
    {
        if (! $this->enabled()) return null;
        try {
            return (int) $this->store()->increment($key, $by);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ---- Driver state ----

    public function driverStatusKey(string $driverId): string { return $this->key("driver:{$driverId}:status"); }
    public function driverLocationKey(string $driverId): string { return $this->key("driver:{$driverId}:location"); }
    public function driversOnlineKey(?string $companyId = null): string { return $this->key('drivers:online:'.($companyId ?: 'all')); }
    public function dashboardStatsKey(?string $companyId = null): string { return $this->key('dashboard:stats:'.($companyId ?: 'all')); }
    public function fareSettingsKey(?string $companyId, string $category): string { return $this->key('settings:fare:'.($companyId ?: 'default').':'.$category); }

    public function cacheDriverState(Driver $driver): void
    {
        $status = [
            'driver_id' => $driver->id,
            'availability' => $driver->availability,
            'connection_status' => $driver->connection_status,
            'active_trip_id' => $driver->active_trip_id,
            'last_heartbeat_at' => optional($driver->last_heartbeat_at)->toIso8601String(),
            'last_seen_at' => optional($driver->last_seen_at)->toIso8601String(),
            'verification_status' => $driver->verification_status,
            'company_id' => $driver->company_id,
            'updated_at' => now()->toIso8601String(),
        ];
        $this->put($this->driverStatusKey($driver->id), $status, $this->ttl('driver_status_ttl'));

        $location = is_array($driver->location) ? $driver->location : null;
        if ($location && isset($location['lat'], $location['lng'])) {
            $this->put($this->driverLocationKey($driver->id), [
                'driver_id' => $driver->id,
                'latitude' => (float) $location['lat'],
                'longitude' => (float) $location['lng'],
                'updated_at' => optional($driver->last_location_at)->toIso8601String() ?? now()->toIso8601String(),
            ], $this->ttl('driver_location_ttl'));
        }

        $this->syncOnlineSet($driver);
    }

    public function syncOnlineSet(Driver $driver): void
    {
        if (! $this->enabled()) return;
        $key = $this->driversOnlineKey($driver->company_id);
        $allKey = $this->driversOnlineKey(null);
        try {
            $store = $this->store();
            $onlineIds = (array) $store->get($key, []);
            $allIds = (array) $store->get($allKey, []);
            $isOnline = ($driver->availability === 'online');
            $id = $driver->id;
            if ($isOnline) {
                if (!in_array($id, $onlineIds, true)) $onlineIds[] = $id;
                if (!in_array($id, $allIds, true)) $allIds[] = $id;
            } else {
                $onlineIds = array_values(array_filter($onlineIds, fn($v) => $v !== $id));
                $allIds = array_values(array_filter($allIds, fn($v) => $v !== $id));
            }
            $ttl = $this->ttl('online_drivers_ttl');
            $store->put($key, $onlineIds, now()->addSeconds($ttl));
            $store->put($allKey, $allIds, now()->addSeconds($ttl));
        } catch (\Throwable $e) {
            // non-fatal
        }
    }

    public function forgetDriverState(string $driverId, ?string $companyId = null): void
    {
        $this->forget($this->driverStatusKey($driverId));
        $this->forget($this->driverLocationKey($driverId));
    }

    public function invalidateDashboardStats(?string $companyId = null): void
    {
        $this->forget($this->dashboardStatsKey(null));
        if ($companyId) $this->forget($this->dashboardStatsKey($companyId));
    }

    public function invalidateFareSettings(?string $companyId = null): void
    {
        // category-specific keys are short-lived; bump a version key for simplicity
        $this->forget($this->key('settings:fare:version:'.($companyId ?: 'default')));
        $this->forget($this->key('settings:fare:version:all'));
    }
}
