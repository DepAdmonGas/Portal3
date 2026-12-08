<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;

final class TwoFactorService
{
    public const SUCCESS = 'success';
    public const REQUIRED = 'required';
    public const INVALID = 'invalid';

    public static function validate(Usuario $user, #[\SensitiveParameter] ?string $code): string
    {
        if (!$user->hasTwoFactorEnabled()) {
            return self::SUCCESS;
        }

        if ($code === null || trim($code) === '') {
            return self::REQUIRED;
        }

        return Capsule::connection()->transaction(function () use ($user, $code): string {
            $current = Usuario::activo()->lockForUpdate()->find($user->id);
            if (!$current || !$current->hasTwoFactorEnabled() || $current->auth_version !== $user->auth_version) {
                return self::INVALID;
            }

            return self::acceptCode($current, trim($code), true) ? self::SUCCESS : self::INVALID;
        }, 3);
    }

    public static function isAvailable(): bool
    {
        return Capsule::schema()->hasColumns('tb_usuarios', [
            'two_factor_enabled', 'two_factor_secret', 'two_factor_backup_codes', 'two_factor_last_step', 'auth_version',
        ]);
    }

    public static function activate(
        int $userId,
        int $version,
        #[\SensitiveParameter] string $sealedSecret,
        #[\SensitiveParameter] string $code
    ): array {
        return Capsule::connection()->transaction(function () use ($userId, $version, $sealedSecret, $code): array {
            $user = Usuario::activo()->lockForUpdate()->find($userId);
            if (!$user || $user->hasAuthenticator() || (int) $user->auth_version !== $version) {
                throw new DomainException('La configuración ya no está vigente. Vuelve a iniciar el proceso.');
            }

            $step = TwoFactorAuth::matchingStep($sealedSecret, trim($code));
            if ($step === null) {
                throw new DomainException('Revisa que el código esté vigente y corresponda a la cuenta que aparece junto a este QR.');
            }

            $codes = TwoFactorAuth::generateBackupCodes();
            $user->setTwoFactorConfiguration($sealedSecret, $codes, $step);
            return array_column($codes, 'code');
        }, 3);
    }

    public static function deactivate(
        int $userId,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code
    ): void {
        Capsule::connection()->transaction(function () use ($userId, $password, $code): void {
            $user = self::withCurrentPassword($userId, $password);
            if (!$user->hasTwoFactorEnabled() || !self::acceptCode($user, trim($code), false)) {
                throw new DomainException('Escribe un código válido de tu aplicación o un código de respaldo disponible.');
            }

            $user->setTwoFactorConfiguration(null);
        }, 3);
    }

    private static function withCurrentPassword(int $userId, #[\SensitiveParameter] string $password): Usuario
    {
        $user = Usuario::activo()->lockForUpdate()->find($userId);
        if (!$user || !PasswordService::verify($password, $user->password, $user->password_hash)) {
            throw new DomainException('La contraseña actual es incorrecta.');
        }

        return $user;
    }

    private static function acceptCode(Usuario $user, #[\SensitiveParameter] string $code, bool $consume): bool
    {
        $step = TwoFactorAuth::matchingStep((string) $user->two_factor_secret, $code);
        if ($step !== null) {
            if ($user->two_factor_last_step !== null && $step <= (int) $user->two_factor_last_step) {
                return false;
            }

            if ($consume) {
                $user->two_factor_last_step = $step;
                $user->save();
            }

            return true;
        }

        $codes = $user->two_factor_backup_codes ?? [];
        $index = TwoFactorAuth::verifyBackupCode($code, $codes);
        if ($index === null) {
            return false;
        }

        if ($consume) {
            $codes[$index]['used'] = true;
            $user->two_factor_backup_codes = array_map(static fn (array $entry) => [
                'hash' => $entry['hash'],
                'used' => (bool) ($entry['used'] ?? false),
            ], $codes);
            $user->save();
        }

        return true;
    }
}
