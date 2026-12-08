<?php

namespace App\Services;

use App\Core\Session;
use App\Core\CsrfToken;

class SessionService
{
    private const RECENT_PASSWORD_SECONDS = 300;

    public static function start(array $data): void
    {
        Session::regenerate();

        // A post-authentication session must not retain an anonymous CSRF token.
        CsrfToken::refresh();

        Session::set('usuario', $data);
        Session::set('PASSWORD_VERIFIED_AT', time());

        Session::set(
            'LAST_ACTIVITY',
            time()
        );
    }

    public static function hasRecentPasswordVerification(): bool
    {
        $verifiedAt = Session::get('PASSWORD_VERIFIED_AT');
        if (!is_int($verifiedAt)) {
            return false;
        }

        $age = time() - $verifiedAt;
        return $age >= 0 && $age < self::RECENT_PASSWORD_SECONDS;
    }

    public static function touch(): void
    {
        Session::set(
            'LAST_ACTIVITY',
            time()
        );
    }

    public static function usedAlternativeTwoFactor(): bool
    {
        return in_array(Session::get('two_factor_verification')['channel'] ?? null, ['correo', 'telegram'], true);
    }

    public static function logout(): void
    {
        Session::destroy();
    }

    public static function restartAsGuest(): void
    {
        $_SESSION = [];
        Session::regenerate();
        CsrfToken::refresh();
    }
}
