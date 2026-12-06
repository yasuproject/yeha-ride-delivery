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

        return round(6371 * $c * 1.28, 2);
    }

    public static function estimateDurationMin(float $distanceKm): int
    {
        return max(4, (int) round(($distanceKm / 24) * 60));
    }

    /**
     * @return array{fareAmount: float, commissionAmount: float, driverEarnings: float}
     */
    public static function calculate(float $distanceKm, int $durationMin, array $config): array
    {
        $raw = (float) ($config['baseFare'] ?? 0)
            + $distanceKm * (float) ($config['perKm'] ?? 0)
            + $durationMin * (float) ($config['perMinute'] ?? 0);

        $fareAmount = max((float) ($config['minimumFare'] ?? 0), round($raw));
        $commissionAmount = round($fareAmount * (float) ($config['commissionPercent'] ?? 0) / 100, 2);
        $driverEarnings = round($fareAmount - $commissionAmount, 2);

        return [
            'fareAmount' => $fareAmount,
            'commissionAmount' => $commissionAmount,
            'driverEarnings' => $driverEarnings,
        ];
    }

    public static function deliveryFee(float $distanceKm, array $config): float
    {
        return round((float) ($config['deliveryBaseFare'] ?? 0) + $distanceKm * (float) ($config['deliveryPerKm'] ?? 0));
    }
}
