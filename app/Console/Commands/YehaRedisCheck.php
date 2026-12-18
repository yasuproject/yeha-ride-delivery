<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class YehaRedisCheck extends Command
{
    protected $signature = 'yeha:redis-check';
    protected $description = 'Check Redis/cache connectivity and show YEHA cache configuration';

    public function handle(): int
    {
        $this->info('YEHA cache config');
        $this->line('CACHE_STORE='.(string) config('cache.default'));
        $this->line('YEHA_CACHE_STORE='.(string) config('yeha.cache.store'));
        $this->line('REDIS_CLIENT='.(string) config('database.redis.client'));
        $this->line('REDIS_HOST='.(string) config('database.redis.default.host'));
        $this->line('REDIS_DB='.(string) config('database.redis.default.database'));
        $this->line('REDIS_CACHE_DB='.(string) config('database.redis.cache.database'));

        try {
            $store = Cache::store(config('yeha.cache.store', config('cache.default')));
            $key = 'yeha:health:'.time();
            $store->put($key, 'ok', now()->addSeconds(30));
            $val = $store->get($key);
            $store->forget($key);
            $this->info('Cache store read/write: '.($val === 'ok' ? 'OK' : 'FAILED'));
        } catch (\Throwable $e) {
            $this->error('Cache store failed: '.$e->getMessage());
        }

        try {
            if (config('cache.default') === 'redis' || config('database.redis.client')) {
                $pong = Redis::connection()->ping();
                $this->info('Redis ping: '.json_encode($pong));
            }
        } catch (\Throwable $e) {
            $this->warn('Redis ping skipped/failed: '.$e->getMessage());
        }

        $this->line('Tip: on shared hosting set REDIS_CLIENT=predis and install predis/predis.');
        return self::SUCCESS;
    }
}
