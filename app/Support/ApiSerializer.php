<?php

namespace App\Support;

class ApiSerializer
{
    /**
     * Recursively convert snake_case array keys to camelCase so that the
     * Laravel API contract matches the Vue/TypeScript client types.
     */
    public static function camelize(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $newKey = is_string($key) ? self::camelKey($key) : $key;

            if (is_array($value)) {
                $value = self::camelize($value);
            }

            $result[$newKey] = $value;
        }

        return $result;
    }

    private static function camelKey(string $key): string
    {
        if (! str_contains($key, '_')) {
            return $key;
        }

        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $key))));
    }
}
