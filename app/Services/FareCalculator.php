<?php

namespace App\Services;

class FareCalculator
{
    /**
     * Haversine distance in kilometres with the same 1.28 urban road factor
     * used by the frontend (Mekelle street routing estimate).
     */
    public static function distanceKm(array $a, array $b): float
    {
        return round(self::straightLineKm($a, $b) * 1.28, 2);
    }

    /**
     * Raw great-circle distance between two coordinate arrays.
     *
     * @param  array{lat?: float|int, lng?: float|int}  $a
     * @param  array{lat?: float|int, lng?: float|int}  $b
     */
    public static function straightLineKm(array $a, array $b): float
    {
        $toRad = static fn (float $deg): float => $deg * M_PI / 180;

        $lat1 = (float) ($a['lat'] ?? 0);
        $lng1 = (float) ($a['lng'] ?? 0);
        $lat2 = (float) ($b['lat'] ?? 0);
        $lng2 = (float) ($b['lng'] ?? 0);

        $dLat = $toRad($lat2 - $lat1);
        $dLng = $toRad($lng2 - $lng1);
        $sinLat = sin($dLat / 2);
        $sinLng = sin($dLng / 2);
        $h = $sinLat * $sinLat + cos($toRad($lat1)) * cos($toRad($lat2)) * $sinLng * $sinLng;
        $c = 2 * atan2(sqrt($h), sqrt(1 - $h));

        return 6371 * $c;
    }

    public static function estimateDurationMin(float $distanceKm): int
    {
        return max(4, (int) round(($distanceKm / 24) * 60));
    }

    /**
     * Full, auditable fare breakdown so the API and the app can show the same
     * numbers: base fare + distance + time, then the company/driver split.
     *
     * @return array<string, float|int|string>
     */
    public static function breakdown(float $distanceKm, int $durationMin, array $config): array
    {
        $distanceKm = max(0.0, round($distanceKm, 2));
        $durationMin = max(0, $durationMin);

        $base = round((float) ($config['baseFare'] ?? $config['base_fare'] ?? 130), 2);
        $perKm = round((float) ($config['perKm'] ?? $config['per_km'] ?? 40), 2);
        $perMinute = round((float) ($config['perMinute'] ?? $config['per_minute'] ?? 3), 2);
        $minimum = round((float) ($config['minimumFare'] ?? $config['minimum_fare'] ?? 130), 2);
        $commissionPercent = round((float) ($config['commissionPercent'] ?? $config['commission_percent'] ?? 15), 2);

        $distanceFare = round($distanceKm * $perKm, 2);
        $timeFare = round($durationMin * $perMinute, 2);
        $subtotal = round($base + $distanceFare + $timeFare, 2);
        $total = round(max($minimum, $subtotal), 2);
        $commission = round($total * $commissionPercent / 100, 2);
        $driverEarnings = round($total - $commission, 2);

        return [
            'currency' => (string) ($config['currency'] ?? 'ETB'),
            'category' => (string) ($config['category'] ?? 'ride_standard'),
            'label' => (string) ($config['label'] ?? 'Standard ride'),
            'distanceKm' => $distanceKm,
            'durationMin' => $durationMin,
            'baseFare' => $base,
            'perKm' => $perKm,
            'perMinute' => $perMinute,
            'distanceFare' => $distanceFare,
            'timeFare' => $timeFare,
            'subtotal' => $subtotal,
            'minimumFare' => $minimum,
            'fareAmount' => $total,
            'commissionPercent' => $commissionPercent,
            'commissionAmount' => $commission,
            'driverEarnings' => $driverEarnings,
        ];
    }

    /**
     * @return array{fareAmount: float, commissionAmount: float, driverEarnings: float}
     */
    public static function calculate(float $distanceKm, int $durationMin, array $config): array
    {
        $breakdown = self::breakdown($distanceKm, $durationMin, $config);

        return [
            'fareAmount' => $breakdown['fareAmount'],
            'commissionAmount' => $breakdown['commissionAmount'],
            'driverEarnings' => $breakdown['driverEarnings'],
        ];
    }

    public static function deliveryFee(float $distanceKm, array $config): float
    {
        return round((float) ($config['deliveryBaseFare'] ?? 0) + $distanceKm * (float) ($config['deliveryPerKm'] ?? 0));
    }
}
