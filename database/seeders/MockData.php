<?php

namespace Database\Seeders;

use Illuminate\Support\Carbon;

/**
 * Loads the exported frontend mock database (database/seeders/data/mock.json)
 * so the Laravel seeders stay byte-for-byte aligned with the Vue demo data.
 */
class MockData
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $path = database_path('seeders/data/mock.json');
            self::$cache = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$cache;
    }

    public static function get(string $key): array
    {
        return self::all()[$key] ?? [];
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public static function ts(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        return Carbon::parse($value)->utc()->format('Y-m-d H:i:s');
    }
}
