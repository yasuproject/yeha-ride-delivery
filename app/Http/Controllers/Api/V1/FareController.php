<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FareSetting;
use App\Services\FareCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FareController extends Controller
{
    /**
     * Public fare categories. Only active categories are exposed; the driver
     * app uses the first one as its default vehicle category.
     */
    public function index(): JsonResponse
    {
        $settings = FareSetting::query()
            ->where('is_active', true)
            ->orderBy('label')
            ->get();

        return response()->json([
            'data' => $settings->map(fn (FareSetting $setting) => $this->serialize($setting))->values(),
        ]);
    }

    /**
     * Server-side fare calculation. The app may show its own copy of the
     * numbers, but the booking endpoint recalculates again before saving.
     */
    public function estimate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'distanceKm' => ['required', 'numeric', 'min:0', 'max:2000'],
            'durationMin' => ['required', 'integer', 'min:0', 'max:1440'],
            'category' => ['nullable', 'string', 'max:80'],
        ]);

        $setting = $this->setting($data['category'] ?? null);
        if (! $setting) {
            return response()->json([
                'ok' => false,
                'message' => 'Fare settings are not available yet.',
            ], 503);
        }

        $breakdown = FareCalculator::breakdown(
            (float) $data['distanceKm'],
            (int) $data['durationMin'],
            $setting->toFareConfig(),
        );

        return response()->json(['data' => $breakdown]);
    }

    /**
     * Admin-only pricing update. Guarded by the staff sanctum session.
     */
    public function update(Request $request, string $category): JsonResponse
    {
        $category = trim($category);
        $setting = FareSetting::where('category', $category)->first();
        if (! $setting && $category === 'ride_standard') {
            $setting = FareSetting::where('is_active', true)
                ->orderByRaw("CASE WHEN category = 'ride_standard' THEN 0 ELSE 1 END")
                ->orderBy('label')
                ->first();
        }
        if (! $setting) {
            return response()->json(['ok' => false, 'message' => 'Fare category not found.'], 404);
        }

        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'baseFare' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'perKm' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'perMinute' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'minimumFare' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'commissionPercent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'isActive' => ['sometimes', 'boolean'],
        ]);

        $map = [
            'label' => 'label',
            'baseFare' => 'base_fare',
            'perKm' => 'per_km',
            'perMinute' => 'per_minute',
            'minimumFare' => 'minimum_fare',
            'commissionPercent' => 'commission_percent',
            'currency' => 'currency',
            'isActive' => 'is_active',
        ];

        foreach ($map as $input => $column) {
            if (! array_key_exists($input, $data)) {
                continue;
            }
            $setting->{$column} = $data[$input];
        }
        $setting->save();
        try { $c = app(\App\Services\YehaCacheService::class); $c->forget($c->fareSettingsKey(null, $setting->category)); $c->forget($c->fareSettingsKey($setting->company_id ?? null, $setting->category)); } catch (\Throwable $e) {}

        return response()->json(['data' => $this->serialize($setting->fresh())]);
    }

    private function setting(?string $category): ?FareSetting
    {
        if ($category !== null && $category !== '') {
            $setting = FareSetting::where('category', $category)->where('is_active', true)->first();
            if ($setting) {
                return $setting;
            }
        }

        return FareSetting::where('is_active', true)
            ->orderByRaw("CASE WHEN category = 'ride_standard' THEN 0 ELSE 1 END")
            ->orderBy('label')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(FareSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'category' => $setting->category,
            'label' => $setting->label,
            'baseFare' => $setting->base_fare,
            'perKm' => $setting->per_km,
            'perMinute' => $setting->per_minute,
            'minimumFare' => $setting->minimum_fare,
            'commissionPercent' => $setting->commission_percent,
            'currency' => $setting->currency,
            'isActive' => $setting->is_active,
        ];
    }
}
