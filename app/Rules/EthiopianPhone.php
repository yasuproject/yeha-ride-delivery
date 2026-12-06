<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class EthiopianPhone implements ValidationRule
{
    public static function normalize(string $value): string
    {
        $phone = preg_replace('/[\s\-\(\)]+/', '', trim($value));

        if ($phone === '') {
            return '';
        }

        // +251 / 251 prefix
        if (str_starts_with($phone, '+251')) {
            $phone = substr($phone, 4);
        } elseif (str_starts_with($phone, '251') && strlen($phone) > 9) {
            $phone = substr($phone, 3);
        }

        // Remove leading 0 (09..., 07...)
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }

        // If user included +2510... or 0 somehow remains in wrong place, keep only digits
        $phone = preg_replace('/\D+/', '', $phone);

        // If 9 digits starting with 9/7, return full E.164
        if (preg_match('/^[97]\d{8}$/', $phone)) {
            return '+251' . $phone;
        }

        return '+251' . $phone;
    }

    public static function isValid(string $value): bool
    {
        $normalized = self::normalize($value);
        return (bool) preg_match('/^\+251[97]\d{8}$/', $normalized);
    }

    /**
     * @param  Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || !self::isValid($value)) {
            $fail('The :attribute must be a valid Ethiopian phone number (+251 followed by 9 or 7 and 8 digits).');
        }
    }
}
