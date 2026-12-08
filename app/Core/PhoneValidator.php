<?php

declare(strict_types=1);

namespace App\Core;

final class PhoneValidator
{
    public static function isValid(?string $phone): bool
    {
        $phone = trim((string) $phone);

        return preg_match('/\A[0-9+() .-]{7,25}\z/', $phone) === 1
            && strlen(preg_replace('/[^0-9]/', '', $phone)) >= 7;
    }
}
