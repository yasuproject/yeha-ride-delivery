<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Place;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        $query = Place::query()
            ->when($data['q'] ?? null, function ($query, string $term) {
                $term = trim($term);
                if ($term === '') {
                    return;
                }
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
                $query->where(function ($inner) use ($like) {
                    $inner->where('name', 'like', $like)
                        ->orWhere('name_tig', 'like', $like);
                });
            })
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
            if (isset($data['radius_km'])) {
                // Coarse bounding box first so the database never has to scan
                // the whole table for a nearby lookup.
                $radius = (float) $data['radius_km'];
                $latDelta = $radius / 111.0;
                $cos = cos(deg2rad($lat));
                $lngDelta = $cos > 0.00001 ? $radius / (111.0 * $cos) : 180.0;
                $query->whereBetween('latitude', [$lat - $latDelta, $lat + $latDelta])
                    ->whereBetween('longitude', [$lng - $lngDelta, $lng + $lngDelta]);
            }

            // Planar squared distance is accurate enough to rank places within
            // a city and works on both SQLite and MySQL without requiring the
            // optional math extension for trigonometry functions.
            $query->select('places.*')
                ->selectRaw(
                    '((latitude - ?) * (latitude - ?) + (longitude - ?) * (longitude - ?)) as distance_score',
                    [$lat, $lat, $lng, $lng],
                )
                ->orderBy('distance_score');
        } else {
            $query->orderByDesc('is_suggested')
                ->orderBy('name');
        }

        $places = $query->paginate($data['per_page'] ?? 30);

        return response()->json([
            'data' => collect($places->items())->map(fn (Place $place) => $place->toApiArray())->values(),
            'meta' => [
                'total' => $places->total(),
                'page' => $places->currentPage(),
                'perPage' => $places->perPage(),
                'lastPage' => $places->lastPage(),
            ],
        ]);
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
