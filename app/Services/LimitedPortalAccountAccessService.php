<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Server-side route boundary for accounts provisioned exclusively for employee attendance. */
final class LimitedPortalAccountAccessService
{
    /** @return 'standard'|'limited'|'unavailable' */
    public static function accountKind(int $userId): string
    {
        if ($userId < 1) return 'unavailable';
        try {
            $connection = Capsule::connection('default');
            $schema = $connection->getSchemaBuilder();
            // Check the column before selecting it: selecting an absent column
            // fails at parse time and would block every ordinary account.
            if (!$schema->hasColumn('tb_usuarios', 'portal_access_profile')) return 'standard';
            $row = $connection->table('tb_usuarios')->where('id', $userId)->first(['portal_access_profile']);
            if ($row === null) return 'unavailable';
            return match ((string) ($row->portal_access_profile ?? '')) {
                'STANDARD' => 'standard',
                'ATTENDANCE_LIMITED' => 'limited',
                default => 'unavailable',
            };
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    public static function isLimited(int $userId): bool
    {
        return self::accountKind($userId) === 'limited';
    }

    public static function allowsRequest(int $userId, string $method, string $requestUri): bool
    {
        $kind = self::accountKind($userId);
        if ($kind === 'standard') return true;
        if ($kind !== 'limited') return false;

        return self::allowsLimitedPath($userId, $method, $requestUri);
    }

    /** Pure route policy used after middleware has resolved the account profile once. */
    public static function allowsLimitedPath(int $userId, string $method, string $requestUri): bool
    {
        if ($userId < 1) return false;
        $method = strtoupper(trim($method));
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || str_contains(rawurldecode($path), "\0")) return false;
        $path = '/' . trim(rawurldecode($path), '/');
        $exact = [
            'GET' => ['/home', '/menu', '/mi-asistencia', '/perfil'],
            'POST' => [
                '/logout', '/refresh-token',
                '/mi-asistencia/operacion', '/mi-asistencia/desafio',
                '/mi-asistencia/confirmar', '/mi-asistencia/resultado',
                '/perfil/cambiar-password', '/perfil/actualizar-datos',
                '/perfil/actualizar-informacion-personal', '/perfil/actualizar-foto',
                '/perfil/eliminar-foto', '/perfil/actualizar-firma', '/perfil/eliminar-firma',
                '/perfil/2fa/preparar', '/perfil/2fa/activar', '/perfil/2fa/desactivar',
                '/perfil/correo-recuperacion/enviar', '/perfil/correo-recuperacion/verificar',
                '/perfil/correo-recuperacion/revocar',
                '/token-telegram/status', '/token-telegram/generate',
                '/token-telegram/revoke', '/token-telegram/test-notification',
            ],
        ];
        if (in_array($path, $exact[$method] ?? [], true)) return true;

        return $method === 'GET'
            && preg_match('#\A/perfil/avatar/' . preg_quote((string) $userId, '#') . '\z#D', $path) === 1;
    }
}
