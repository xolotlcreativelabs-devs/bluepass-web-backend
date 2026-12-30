<?php

declare(strict_types=1);

namespace App\Services;

final class EventLocationFormatter
{
    public static function format(mixed $location): ?array
    {
        if (!is_array($location)) {
            return null;
        }

        $address = self::safeString(
            $location['address'] ?? null,
            500
        );

        $placeId = self::safeString(
            $location['placeId'] ?? null,
            512
        );

        if ($address === null && $placeId === null) {
            return null;
        }

        return [
            'address' => $address,
            'placeId' => $placeId,
        ];
    }

    private static function safeString(
        mixed $value,
        int $maxLength
    ): ?string {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || mb_strlen($value) > $maxLength) {
            return null;
        }

        return $value;
    }
}