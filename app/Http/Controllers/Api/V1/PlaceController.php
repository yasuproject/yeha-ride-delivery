<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Place;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PlaceController extends Controller
{
    /**
     * Public, paginated place lookup. The driver app uses it for destination
     * autocomplete and the management screen uses the same endpoint with
     * filters. Only active places are exposed to suggestions.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80'],
            'subcategory' => ['nullable', 'string', 'max:80'],
            'suggested' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'near' => ['nullable', 'boolean'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:500'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $term = trim((string) ($data['q'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? 30);
        $page = (int) ($data['page'] ?? 1);

        $query = Place::query();

        if ($term !== '') {
            $tokens = array_values(array_filter(
                preg_split('/\s+/u', $term) ?: [],
                static fn (string $token): bool => $token !== '',
            ));

            // Every word must match somewhere (name, local name or category),
            // which makes multi-word partial searches behave predictably.
            $query->where(function ($inner) use ($tokens) {
                foreach ($tokens as $token) {
                    $like = '%' . $this->escapeLike($token) . '%';
                    $inner->where(function ($match) use ($like) {
                        $match->where('name', 'like', $like)
                            ->orWhere('name_tig', 'like', $like)
                            ->orWhere('category', 'like', $like)
                            ->orWhere('subcategory', 'like', $like);
                    });
                }
            });
        }

        $query
            ->when($data['category'] ?? null, fn ($query, $value) => $query->where('category', $value))
            ->when($data['subcategory'] ?? null, fn ($query, $value) => $query->where('subcategory', $value))
            ->when(array_key_exists('suggested', $data) && $data['suggested'] !== null, function ($query) use ($data) {
                $query->where('is_suggested', (bool) $data['suggested']);
                if ((bool) $data['suggested']) {
                    // Hidden places must never reach the driver suggestions.
                    $query->where('is_active', true);
                }
            })
            ->when(array_key_exists('active', $data) && $data['active'] !== null, fn ($query) => $query->where('is_active', (bool) $data['active']));

        $lat = isset($data['lat']) ? (float) $data['lat'] : null;
        $lng = isset($data['lng']) ? (float) $data['lng'] : null;
        $byDistance = $lat !== null && $lng !== null && ! empty($data['near']);

        if ($byDistance) {
            // Coarse bounding box limits candidates before exact Haversine ranking.
            $radius = isset($data['radius_km']) ? (float) $data['radius_km'] : 500.0;
            $latDelta = $radius / 111.0;
            $cos = cos(deg2rad($lat));
            $lngDelta = $cos > 0.00001 ? $radius / (111.0 * $cos) : 180.0;
            $query->whereBetween('latitude', [$lat - $latDelta, $lat + $latDelta])
                ->whereBetween('longitude', [$lng - $lngDelta, $lng + $lngDelta]);

            if ($term === '') {
                $candidates = $query->get();
                $ranked = $candidates
                    ->map(function (Place $place) use ($lat, $lng) {
                        return [
                            'place' => $place,
                            'distance_km' => self::distanceBetween(
                                $lat,
                                $lng,
                                (float) $place->latitude,
                                (float) $place->longitude,
                            ),
                        ];
                    })
                    ->filter(fn (array $entry): bool => $entry['distance_km'] <= $radius)
                    ->sortBy('distance_km')
                    ->values();

                $total = $ranked->count();
                $offset = ($page - 1) * $perPage;
                $pageItems = $ranked->slice($offset, $perPage)
                    ->pluck('place')
                    ->values();

                $paginator = new LengthAwarePaginator(
                    $pageItems,
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()],
                );

                $items = $this->serializePlaces(
                    collect($paginator->items()),
                    $lat,
                    $lng,
                );

                return response()->json([
                    'data' => $items,
                    'meta' => [
                        'total' => $paginator->total(),
                        'page' => $paginator->currentPage(),
                        'perPage' => $paginator->perPage(),
                        'lastPage' => max(1, $paginator->lastPage()),
                    ],
                ]);
            }

            // Planar squared distance is accurate enough to rank places within
            // a city and works on both SQLite and MySQL without requiring the
            // optional math extension for trigonometry functions.
            $query->select('places.*')
                ->selectRaw(
                    '((latitude - ?) * (latitude - ?) + (longitude - ?) * (longitude - ?)) as distance_score',
                    [$lat, $lat, $lng, $lng],
                );

            if ($term !== '') {
                $query->orderByDesc('is_suggested');
                $query->orderByRaw(
                    'CASE WHEN LOWER(name) = LOWER(?) THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END',
                    [$term, $this->escapeLike($term) . '%'],
                );
            }
            if ($term === '') {
                // Curated dashboard suggestions lead the empty-state list,
                // while distance breaks ties for the nearest pickup/drop-off.
                $query->orderByDesc('is_suggested')
                    ->orderBy('distance_score');
            } else {
                $query->orderBy('distance_score');
            }
        } else {
            if ($term !== '') {
                $query->orderByRaw(
                    'CASE WHEN LOWER(name) = LOWER(?) THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END',
                    [$term, $this->escapeLike($term) . '%'],
                );
            }

            $query->orderByDesc('is_suggested')
                ->orderBy('name');
        }

        $places = $query->paginate($perPage, ['*'], 'page', $page);

        if ($term !== '' && $places->total() === 0) {
            // No literal match (common for misspelled or differently
            // transliterated names). Rank a bounded candidate set in PHP.
            $fuzzy = $this->fuzzySearch($term, $lat, $lng, $perPage, $page);

            return response()->json([
                'data' => $fuzzy['data'],
                'meta' => $fuzzy['meta'],
                'fuzzy' => true,
            ]);
        }

        $items = $this->serializePlaces(collect($places->items()), $lat, $lng);

        return response()->json([
            'data' => $items,
            'meta' => [
                'total' => $places->total(),
                'page' => $places->currentPage(),
                'perPage' => $places->perPage(),
                'lastPage' => $places->lastPage(),
            ],
        ]);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, int>}
     */
    private function fuzzySearch(string $term, ?float $lat, ?float $lng, int $perPage, int $page): array
    {
        $needle = $this->normalizeSearchText($term);
        $needleLength = max(3, mb_strlen($needle));

        $candidates = Place::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(400)
            ->get()
            ->map(function (Place $place) use ($needle, $needleLength) {
                $name = $this->normalizeSearchText($place->name . ' ' . ($place->name_tig ?? ''));

                $score = 2.0;
                if ($needle !== '' && str_contains($name, $needle)) {
                    $score = 0.0;
                } else {
                    $percent = 0.0;
                    similar_text($needle, $name, $percent);
                    $bestWord = 99;
                    foreach (preg_split('/\s+/u', $name) ?: [] as $word) {
                        if ($word === '') {
                            continue;
                        }
                        $bestWord = min($bestWord, levenshtein($needle, $word));
                    }
                    $score = (1 - $percent / 100) + ($bestWord / $needleLength);
                }

                return ['place' => $place, 'score' => $score];
            })
            ->filter(fn (array $row): bool => $row['score'] <= 1.35)
            ->sortBy([
                fn (array $a, array $b) => $a['score'] <=> $b['score'],
                fn (array $a, array $b) => $a['place']->name <=> $b['place']->name,
            ])
            ->values();

        $total = $candidates->count();
        $pageItems = $candidates
            ->forPage($page, $perPage)
            ->pluck('place')
            ->values();

        return [
            'data' => $this->serializePlaces($pageItems, $lat, $lng),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'perPage' => $perPage,
                'lastPage' => max(1, (int) ceil($total / max(1, $perPage))),
            ],
        ];
    }

    /**
     * Normalizes common Ethiopic homophones so spelling variants such as
     * Häger/Selam still match each other.
     */
    private function normalizeSearchText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $map = [
            'ሃ' => 'ሀ', 'ሓ' => 'ሀ', 'ሐ' => 'ሀ', 'ኀ' => 'ሀ', 'ኃ' => 'ሀ', 'ኻ' => 'ሀ',
            'ሠ' => 'ሰ', 'ሡ' => 'ሰ', 'ሢ' => 'ሰ', 'ሣ' => 'ሰ', 'ሤ' => 'ሰ', 'ሥ' => 'ሰ', 'ሦ' => 'ሰ', 'ሧ' => 'ሰ',
            'ዐ' => 'አ', 'ዑ' => 'አ', 'ዒ' => 'አ', 'ዓ' => 'አ', 'ዔ' => 'አ', 'ዕ' => 'አ', 'ዖ' => 'አ',
            'ጸ' => 'ፀ', 'ጹ' => 'ፀ', 'ጺ' => 'ፀ', 'ጻ' => 'ፀ', 'ጼ' => 'ፀ', 'ጽ' => 'ፀ', 'ጾ' => 'ፀ', 'ጿ' => 'ፀ',
        ];

        return strtr($value, $map);
    }

    /**
     * Serializes places and removes duplicates caused by the same physical
     * place appearing twice in the imported dataset.
     *
     * @param  Collection<int, Place>  $places
     * @return array<int, array<string, mixed>>
     */
    private function serializePlaces(Collection $places, ?float $lat, ?float $lng): array
    {
        $seen = [];
        $items = [];

        foreach ($places as $place) {
            $payload = $place->toApiArray();

            if ($lat !== null && $lng !== null) {
                $payload['distanceKm'] = round(self::distanceBetween(
                    $lat,
                    $lng,
                    (float) $place->latitude,
                    (float) $place->longitude,
                ), 2);
            }

            $key = mb_strtolower(trim((string) $place->name))
                . '|' . round((float) $place->latitude, 5)
                . '|' . round((float) $place->longitude, 5);

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = $payload;
        }

        return $items;
    }

    private static function distanceBetween(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $toRad = static fn (float $deg): float => $deg * M_PI / 180;
        $dLat = $toRad($lat2 - $lat1);
        $dLng = $toRad($lng2 - $lng1);
        $sinLat = sin($dLat / 2);
        $sinLng = sin($dLng / 2);
        $h = $sinLat * $sinLat + cos($toRad($lat1)) * cos($toRad($lat2)) * $sinLng * $sinLng;

        return 6371 * 2 * atan2(sqrt($h), sqrt(1 - $h));
    }

    /**
     * Distinct categories with counts, used to build management filters.
     */
    public function categories(): JsonResponse
    {
        $categories = Cache::remember('places:categories', now()->addMinutes(10), function () {
            return Place::query()
                ->select('category')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('category')
                ->orderBy('category')
                ->get()
                ->map(fn (Place $place) => [
                    'key' => $place->category,
                    'count' => (int) $place->total,
                ])
                ->values();
        });

        return response()->json(['data' => $categories]);
    }

    public function show(string $id): JsonResponse
    {
        $place = Place::find($id);
        if (! $place) {
            return response()->json(['ok' => false, 'message' => 'Place not found.'], 404);
        }

        return response()->json(['data' => $place->toApiArray()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);

        $place = Place::create([
            'id' => $data['id'] ?? 'place_' . Str::lower(Str::random(10)),
            'name' => trim($data['name']),
            'name_tig' => $this->nullableString($data['name_tig'] ?? null),
            'category' => trim($data['category']),
            'subcategory' => $this->nullableString($data['subcategory'] ?? null),
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'is_suggested' => (bool) ($data['is_suggested'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        Cache::forget('places:categories');

        return response()->json(['data' => $place->fresh()->toApiArray()], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $place = Place::find($id);
        if (! $place) {
            return response()->json(['ok' => false, 'message' => 'Place not found.'], 404);
        }

        $data = $this->validated($request, false);

        $map = [
            'name' => 'name',
            'name_tig' => 'name_tig',
            'category' => 'category',
            'subcategory' => 'subcategory',
            'latitude' => 'latitude',
            'longitude' => 'longitude',
            'is_suggested' => 'is_suggested',
            'is_active' => 'is_active',
        ];

        foreach ($map as $input => $column) {
            if (! array_key_exists($input, $data)) {
                continue;
            }
            $value = $data[$input];
            if (in_array($input, ['name_tig', 'subcategory'], true)) {
                $value = $this->nullableString($value);
            } elseif (in_array($input, ['name', 'category'], true)) {
                $value = trim((string) $value);
            } elseif (in_array($input, ['latitude', 'longitude'], true)) {
                $value = (float) $value;
            } elseif (in_array($input, ['is_suggested', 'is_active'], true)) {
                $value = (bool) $value;
            }
            $place->{$column} = $value;
        }

        $place->save();
        Cache::forget('places:categories');

        return response()->json(['data' => $place->fresh()->toApiArray()]);
    }

    public function destroy(string $id): JsonResponse
    {
        $place = Place::find($id);
        if (! $place) {
            return response()->json(['ok' => false, 'message' => 'Place not found.'], 404);
        }

        $place->delete();
        Cache::forget('places:categories');

        return response()->json(['ok' => true, 'message' => 'Place deleted.']);
    }

    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'id' => ['nullable', 'string', 'max:40', 'unique:places,id'],
            'name' => [$required, 'string', 'max:200'],
            'name_tig' => ['nullable', 'string', 'max:200'],
            'category' => [$required, 'string', 'max:80'],
            'subcategory' => ['nullable', 'string', 'max:80'],
            'latitude' => [$required, 'numeric', 'between:-90,90'],
            'longitude' => [$required, 'numeric', 'between:-180,180'],
            'is_suggested' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
