# YEHA Redis (Shared Hosting / cPanel)

This implementation adds **safe, optional Redis caching** without removing Ably, without changing Flutter API contracts, and without requiring VPS/root access.

## What was implemented
- `config/yeha.php` cache TTL/key config (env-tunable).
- `App\Services\YehaCacheService`:
  - driver status cache (`driver:{id}:status`)
  - latest driver location cache (`driver:{id}:location`)
  - online driver id set per company (`drivers:online:{companyId}`)
  - dashboard stats cache (`dashboard:stats:{companyId}`)
  - fare settings cache (`settings:fare:{companyId}:{category}`)
  - safe fallback (logs warning and continues) if cache store fails.
- `DriverAvailabilityController`: write-through cache on availability/heartbeat changes; dashboard stats invalidated on presence transitions.
- `DispatchController`: dashboard stats cached (short TTL), fare config cached.
- `FareController`: fare cache invalidation on update.
- `.env.example`: Redis/shared-hosting settings + YEHA cache tuning.
- `php artisan yeha:redis-check` health command.
- `predis/predis` added to `composer.json` for hosts without PHP Redis extension.

## Shared-hosting setup (cPanel)
1. Enable Redis in cPanel / hosting panel (provider-managed). Note host/port/password.
2. Confirm PHP extension or use Predis:
   - Preferred on shared hosting: `REDIS_CLIENT=predis` + `composer install` (or `composer require predis/predis`).
   - If host provides `phpredis` extension, you may use `REDIS_CLIENT=phpredis`.
3. Update `.env`:
   ```env
   CACHE_STORE=redis
   REDIS_CLIENT=predis
   REDIS_HOST=127.0.0.1
   REDIS_PASSWORD=your_redis_password_if_any
   REDIS_PORT=6379
   REDIS_DB=0
   REDIS_CACHE_DB=1
   REDIS_PREFIX=yeha_

   YEHA_CACHE_ENABLED=true
   YEHA_CACHE_STORE=redis
   YEHA_DRIVER_STATUS_TTL_SECONDS=300
   YEHA_DRIVER_LOCATION_TTL_SECONDS=120
   YEHA_DASHBOARD_STATS_TTL_SECONDS=30
   YEHA_FARE_SETTINGS_TTL_SECONDS=1800
   YEHA_ONLINE_DRIVERS_TTL_SECONDS=60
   ```
4. Do **not** expose Redis credentials to Vue/Flutter.
5. Clear/rebuild Laravel caches:
   ```bash
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   ```
6. Test:
   ```bash
   php artisan yeha:redis-check
   ```

## Queue recommendation (shared hosting)
- Default remains safe: `QUEUE_CONNECTION=database`.
- Use Redis queue only if provider supports reliable worker/cron execution.
- No Supervisor required. If needed, use cPanel cron (every minute):
  ```bash
  /usr/local/bin/php /home/USER/ride.sebrisat.com/artisan queue:work --stop-when-empty --tries=1 --timeout=90 >> /home/USER/laravel-queue.log 2>&1
  ```
- Keep financial/wallet/trip-source-of-truth in MySQL.

## Cache invalidation rules
- Driver availability/heartbeat: updates driver status/location cache.
- Presence transition (online/offline): invalidates dashboard stats cache.
- Fare setting update: invalidates fare cache key.
- Dashboard stats TTL is short (default 30s) to avoid stale admin data.

## Safety / source of truth
- **MySQL remains authoritative** for rides, assignments, wallet balances/transactions, commissions, and completed trip history.
- Redis is used for temporary state/cache only.
- Driver online status still expires by stale heartbeat (`ABLY_STALE_TIMEOUT_SECONDS`) and DB is updated by existing stale-handling logic.
- Active-trip GPS is not published to general availability channel (existing behavior preserved).

## Performance measurement (before/after)
Record before and after on the same endpoint/load:
- DB queries/request (Laravel Debugbar/Telescope/local query log)
- average response time (browser devtools or `curl`)
- CPU/RAM/DB connections (cPanel metrics)
- Redis memory/hit ratio (`INFO memory`, `INFO stats` via hosting Redis tool)
- Ably event volume (Ably dashboard)

Suggested endpoints to compare:
- `GET /api/v1/dispatch/stats`
- `GET /api/v1/dispatch/rides/{id}/drivers`
- driver heartbeat/availability endpoints

## Rollback
1. Set:
   ```env
   CACHE_STORE=database
   QUEUE_CONNECTION=database
   YEHA_CACHE_ENABLED=false
   ```
2. Run:
   ```bash
   php artisan optimize:clear
   php artisan config:cache
   ```
3. (Optional) remove Redis keys with prefix `yeha_` / `yeha:`.
4. If code rollback is needed, revert the Redis-related commit(s). No DB schema/data rollback required.

## Files changed (this implementation)
- `app/Services/YehaCacheService.php` (new)
- `app/Console/Commands/YehaRedisCheck.php` (new)
- `config/yeha.php` (new)
- `app/Http/Controllers/Api/V1/DriverAvailabilityController.php`
- `app/Http/Controllers/Api/V1/DispatchController.php`
- `app/Http/Controllers/Api/V1/FareController.php`
- `.env.example`
- `composer.json`
- `docs/REDIS_SHARED_HOSTING.md` (new)
