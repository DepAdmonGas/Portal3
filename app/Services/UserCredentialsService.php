<?php

namespace App\Services;

use App\Core\PasswordService;
use App\Core\PasswordValidator;
use App\Models\Usuario;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;

final class UserCredentialsService
{
    public static function isValidUsername(string $username): bool
    {
        $username = trim($username);
        return mb_strlen($username, 'UTF-8') >= 3
            && mb_strlen($username, 'UTF-8') <= 50
            && preg_match('/^[\pL\pN._-]+$/u', $username) === 1;
    }

    /** Serialize every application username writer, including legacy accounts without a unique DB index.
     *
     * A single lock is intentional: the production username collation may consider Unicode spellings
     * equivalent even when PHP's lowercase strings differ (for example, accented characters).
     */
    public static function withUsernameLock(string $username, callable $operation, int $timeoutSeconds = 10): mixed
    {
        if (trim($username) === '' || $timeoutSeconds < 0 || $timeoutSeconds > 60) {
            throw new RuntimeException('username_lock_invalid');
        }

        $connection = Capsule::connection('default');
        $lockName = 'portal3:user:write';
        $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, $timeoutSeconds]);
        if ((int) ($row->acquired ?? 0) !== 1) {
            throw new RuntimeException('username_lock_unavailable');
        }

        try {
            return $operation();
        } finally {
            $released = $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            if ((int) ($released->released ?? 0) !== 1) {
                // Do not mask an application exception, but make a silent lock leak visible.
                error_log('Portal3: no se pudo liberar el bloqueo temporal de nombre de usuario.');
            }
        }
    }

    /** Valida las credenciales dentro de la transacción que guarda al usuario. */
    public static function validate(array $data, ?Usuario $usuario = null): array
    {
        $errores = [];
        if ($usuario === null || array_key_exists('usuario', $data)) {
            $nombreUsuario = is_string($data['usuario'] ?? null) ? trim($data['usuario']) : null;
            if ($nombreUsuario === null || $usuario === null || $nombreUsuario !== trim((string) $usuario->usuario)) {
                if ($nombreUsuario === null || !self::isValidUsername($nombreUsuario)) {
                    $errores['usuario'] = 'Escribe un usuario de 3 a 50 caracteres. Usa letras, números, punto, guion o guion bajo.';
                } elseif (self::isDuplicate('usuario', mb_strtolower($nombreUsuario, 'UTF-8'), $usuario)) {
                    $errores['usuario'] = 'Ese nombre de usuario ya está registrado.';
                }
            }
        }

        if (array_key_exists('email', $data)) {
            if (!is_string($data['email'])) {
                $errores['email'] = 'Escribe un correo electrónico válido.';
            } elseif (($email = trim($data['email'])) !== trim((string) $usuario?->email)) {
                if ($usuario !== null && RecoveryEmailService::verifiedAddress($usuario) !== null) {
                    $errores['email'] = 'El correo electrónico ya está verificado y está bloqueado.';
                } elseif ($email !== '' && (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                    $errores['email'] = 'Escribe un correo electrónico válido.';
                } elseif ($email !== '' && self::isDuplicate('email', strtolower($email), $usuario)) {
                    $errores['email'] = 'Ese correo electrónico ya está registrado por otro usuario.';
                }
            }
        }

        $password = array_key_exists('password', $data) ? $data['password'] : '';
        $confirmacion = array_key_exists('password_confirmacion', $data) ? $data['password_confirmacion'] : '';
        if (!is_string($password)) {
            $errores['password'] = 'La contraseña debe ser texto.';
        } elseif ($usuario === null || $password !== '' || $confirmacion !== '') {
            $validacion = PasswordValidator::validate($password);
            if (!$validacion['valid']) {
                $errores['password'] = $validacion['errors'][0];
            } elseif ($password !== $confirmacion) {
                $errores['password_confirmacion'] = 'La confirmación de la contraseña no coincide.';
            }
        }

        return $errores;
    }

    /** Aplica los cambios validados al registro bloqueado por el controlador. */
    public static function applyUpdate(Usuario $usuario, array $data): void
    {
        foreach (['usuario', 'email'] as $campo) {
            if (isset($data[$campo]) && trim($data[$campo]) !== trim((string) $usuario->$campo)) {
                $usuario->$campo = trim($data[$campo]);
            }
        }

        if (($data['password'] ?? '') !== '') {
            PasswordService::assign($usuario, $data['password']);
        }
    }

    private static function isDuplicate(string $campo, string $valor, ?Usuario $usuario): bool
    {
        return Usuario::query()->whereRaw("LOWER(TRIM($campo)) = ?", [$valor])
            ->when($usuario !== null, fn ($query) => $query->where('id', '!=', $usuario->id))
            ->lockForUpdate()->first(['id']) !== null;
    }
}
