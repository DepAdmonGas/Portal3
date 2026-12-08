<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Usuario;

final class PasswordService
{
    private const HASH_OPTIONS = [
        'memory_cost' => 19456,
        'time_cost' => 2,
        'threads' => 1,
    ];

    /**
     * Verifica una contraseña.
     *
     * Compatible con:
     *  - Texto plano (legacy)
     *  - bcrypt
     *  - Argon2i
     *  - Argon2id
     */
    public static function verify(
        string $plainPassword,
        ?string $storedPassword,
        ?string $passwordHash = null
    ): bool {

        if ($passwordHash !== null) {
            return self::isHash($passwordHash) && password_verify($plainPassword, $passwordHash);
        }

        if ($storedPassword === null || $storedPassword === '') {
            return false;
        }

        // Hash moderno
        if (self::isHash($storedPassword)) {
            return password_verify(
                $plainPassword,
                $storedPassword
            );
        }

        // Legacy
        return hash_equals(
            $storedPassword,
            $plainPassword
        );
    }

    /**
     * Genera un hash.
     */
    public static function hash(
        string $password
    ): string {

        return password_hash(
            $password,
            PASSWORD_ARGON2ID,
            self::HASH_OPTIONS
        );
    }

    public static function assign(Usuario $usuario, string $password): void
    {
        $usuario->password_hash = self::hash($password);

        if (!$usuario->exists) {
            // La columna anterior es obligatoria en el esquema actual.
            $usuario->password = '';
        } else {
            $usuario->auth_version = $usuario->getConnection()->raw('auth_version + 1');
        }
    }

    public static function isPilotUser(int $id): bool
    {
        $configuredIds = $_ENV['PASSWORD_HASH_PILOT_USER_IDS']
            ?? (getenv('PASSWORD_HASH_PILOT_USER_IDS') ?: '');
        $ids = array_map('trim', explode(',', $configuredIds));

        return $id > 0 && in_array((string) $id, $ids, true);
    }

    /**
     * Indica si un hash necesita actualizarse.
     */
    public static function needsRehash(
        string $hash
    ): bool {

        if (!self::isHash($hash)) {
            return true;
        }

        return password_needs_rehash(
            $hash,
            PASSWORD_ARGON2ID,
            self::HASH_OPTIONS
        );
    }

    /**
     * Detecta si el valor almacenado ya es un hash.
     */
    public static function isHash(
        string $password
    ): bool {

        return password_get_info($password)['algo'] !== null;
    }

    /**
     * Indica si la contraseña almacenada
     * sigue siendo texto plano.
     */
    public static function isLegacy(
        ?string $password
    ): bool {

        if ($password === null || $password === '') {
            return false;
        }

        return !self::isHash($password);
    }
}
