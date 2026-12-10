<?php

namespace App\Support;

/**
 * Normalizes Ethiopian mobile numbers to the canonical +2519XXXXXXXX /
 * +2517XXXXXXXX shape. Landlines, letters and impossible lengths are rejected.
 */
class EthiopianPhone
{
    public static function normalize(?string $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        // Letters or other symbols are never valid in a phone number.
        if (preg_match('/[^0-9+\s().-]/u', $value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (str_starts_with($digits, '251')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = ltrim($digits, '0');
        }

        if (strlen($digits) !== 9) {
            return null;
        }

        if (! preg_match('/^[79]\d{8}$/', $digits)) {
            return null;
        }

        return '+251' . $digits;
    }

    public static function isValid(?string $raw): bool
    {
        return self::normalize($raw) !== null;
    }
}
