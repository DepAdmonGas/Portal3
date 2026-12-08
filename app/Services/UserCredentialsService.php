<?php

namespace App\Services;

use App\Core\PasswordService;
use App\Core\PasswordValidator;
use App\Models\Usuario;

final class UserCredentialsService
{
    /** Valida las credenciales dentro de la transacción que guarda al usuario. */
    public static function validate(array $data, ?Usuario $usuario = null): array
    {
        $errores = [];
        if ($usuario === null || array_key_exists('usuario', $data)) {
            $nombreUsuario = is_string($data['usuario'] ?? null) ? trim($data['usuario']) : null;
            if ($nombreUsuario === null || $usuario === null || $nombreUsuario !== trim((string) $usuario->usuario)) {
                if ($nombreUsuario === null || mb_strlen($nombreUsuario, 'UTF-8') < 3
                    || mb_strlen($nombreUsuario, 'UTF-8') > 50 || !preg_match('/^[\pL\pN._-]+$/u', $nombreUsuario)) {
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
