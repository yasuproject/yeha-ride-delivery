<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PlaceSeeder extends Seeder
{
    /**
     * Imports the curated Mekelle places dataset (2,959 records) that powers
     * destination suggestions and the in-app Places management screen.
     *
     * The import is idempotent: existing ids are updated, new ids inserted.
     */
    public function run(): void
    {
        $path = database_path('data/places.json');
        if (! is_file($path)) {
            $this->command?->warn('places.json not found; skipping place import.');
            return;
        }

        $rows = json_decode((string) file_get_contents($path), true);
        if (! is_array($rows) || $rows === []) {
            $this->command?->warn('places.json is empty or invalid; skipping.');
            return;
        }

        $now = now();
        $imported = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $payload = [];
            foreach ($chunk as $row) {
                if (! isset($row['id'], $row['name'], $row['latitude'], $row['longitude'])) {
                    continue;
                }
                $payload[] = [
                    'id' => (string) $row['id'],
                    'name' => trim((string) $row['name']),
                    'name_tig' => $this->nullable($row['name_tig'] ?? null),
                    'category' => $this->nullable($row['category'] ?? null) ?? 'place',
                    'subcategory' => $this->nullable($row['subcategory'] ?? null),
                    'latitude' => (float) $row['latitude'],
                    'longitude' => (float) $row['longitude'],
                    'is_suggested' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($payload === []) {
                continue;
            }

            DB::table('places')->upsert(
                $payload,
                ['id'],
                ['name', 'name_tig', 'category', 'subcategory', 'latitude', 'longitude', 'updated_at'],
            );
            $imported += count($payload);
        }

        $this->command?->info("Imported {$imported} places.");
        Cache::forget('places:categories');
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
