<?php

namespace App\Support;

/**
 * Normalisasi nomor telepon Indonesia ke satu format konsisten (08xxxxxxxxxx).
 */
class PhoneNormalizer
{
    public const REGEX = '/^(\+62|62|0)8[1-9][0-9]{6,11}$/';

    /**
     * Bersihkan spasi/tanda hubung lalu normalisasi awalan +62 / 62 menjadi 0.
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $cleaned = preg_replace('/[\s\-\(\)\.]+/', '', trim($phone));
        if ($cleaned === '' || $cleaned === null) {
            return null;
        }

        if (str_starts_with($cleaned, '+62')) {
            return '0'.substr($cleaned, 3);
        }

        if (str_starts_with($cleaned, '62')) {
            return '0'.substr($cleaned, 2);
        }

        return $cleaned;
    }

    public static function isValid(?string $phone): bool
    {
        if ($phone === null || trim($phone) === '') {
            return false;
        }

        $normalized = self::normalize($phone);

        return $normalized !== null && preg_match(self::REGEX, $normalized) === 1;
    }
}
