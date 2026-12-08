<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\PasswordService;
use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;

final class RecoveryEmailService
{
    public const VERIFICATION_MINUTES = 10;
    private const MAX_ADDRESS_BYTES = 190;

    public static function isAvailable(?Usuario $user): bool
    {
        return $user !== null && array_key_exists('recovery_email_binding', $user->getAttributes());
    }

    public static function address(Usuario $user): ?string
    {
        $address = trim((string) $user->email);
        return strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    public static function verifiedAddress(Usuario $user): ?string
    {
        $address = self::address($user);
        $binding = (string) $user->recovery_email_binding;
        if ($address === null || preg_match('/\A[a-f0-9]{96}\z/', $binding) !== 1) {
            return null;
        }

        $expected = self::binding($address, substr($binding, 0, 32));
        return hash_equals($expected, $binding) ? $address : null;
    }

    public function prepare(
        Usuario $user,
        #[\SensitiveParameter] string $address,
        #[\SensitiveParameter] string $password,
        EmailService $mailer
    ): array {
        if (!self::isAvailable($user) || (int) $user->estatus !== 0) {
            throw new DomainException('La cuenta no puede verificar un correo de recuperación en este momento.');
        }

        self::verifyPassword($user, $password);
        if (self::verifiedAddress($user) !== null) {
            throw new DomainException('Revoca tu correo de recuperación actual para poder configurar otro.');
        }
        $address = trim($address);
        if (strlen($address) > self::MAX_ADDRESS_BYTES || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Escribe un correo electrónico válido.');
        }
        if (self::addressInUse((int) $user->id, $address)) {
            throw new DomainException('Ese correo electrónico ya está registrado por otro usuario.');
        }

        $code = bin2hex(random_bytes(16));
        $minutes = self::VERIFICATION_MINUTES;
        $sent = $mailer->sendHtml(
            $address,
            'Código para verificar tu correo | Portal3',
            '<h2>🔐 Confirma tu correo de recuperación</h2>'
                . '<p>Hola,</p>'
                . '<p>Para usar este correo si olvidas tu contraseña, vuelve a <strong>Perfil → Seguridad → Correo de recuperación</strong>. '
                . 'Ingresa el código y pulsa <strong>Confirmar correo</strong>.</p>'
                . '<p><strong>🔑 Código de verificación</strong><br>'
                . "<code style=\"display:inline-block;margin-top:8px;padding:8px 12px;background:#edf2ff;color:#1e3a8a;"
                . "border-radius:6px;font-family:monospace;font-size:18px;word-break:break-all\">{$code}</code></p>"
                . "<p>⏳ El código vence en <strong>{$minutes} minutos</strong>. No lo compartas.</p>"
                . '<p>Equipo de Portal3 · AdmonGas</p>',
            "🔐 Confirma tu correo de recuperación\n\nHola,\n\n"
                . "Para usar este correo si olvidas tu contraseña, vuelve a Perfil → Seguridad → Correo de recuperación. "
                . "Ingresa el código y pulsa Confirmar correo.\n\n"
                . "🔑 Código de verificación\n{$code}\n\n"
                . "⏳ El código vence en {$minutes} minutos. No lo compartas.\n\n"
                . 'Equipo de Portal3 · AdmonGas',
            verifyTls: true
        );
        if (!$sent) {
            throw new DomainException('No pudimos enviar el código de verificación. Inténtalo más tarde.');
        }

        return [
            'user' => (int) $user->id,
            'auth_version' => (int) $user->auth_version,
            'address' => $address,
            'previous_address' => (string) $user->email,
            'previous_binding' => (string) $user->recovery_email_binding,
            'code_digest' => hash('sha256', $code),
            'expires' => time() + $minutes * 60,
        ];
    }

    public function confirm(int $userId, array $pending, #[\SensitiveParameter] string $code): bool
    {
        $code = strtolower(trim($code));
        $address = $pending['address'] ?? null;
        if (($pending['user'] ?? null) !== $userId || ($pending['expires'] ?? 0) <= time()
            || !is_string($address) || !is_string($pending['code_digest'] ?? null)
            || preg_match('/\A[a-f0-9]{32}\z/', $code) !== 1
            || !hash_equals($pending['code_digest'], hash('sha256', $code))) {
            return false;
        }

        return Capsule::connection()->transaction(static function () use ($userId, $pending, $address): bool {
            $user = Usuario::activo()->lockForUpdate()->find($userId);
            if (!self::isAvailable($user) || self::verifiedAddress($user) !== null
                || (int) $user->auth_version !== $pending['auth_version']
                || (string) $user->email !== $pending['previous_address']
                || (string) $user->recovery_email_binding !== $pending['previous_binding']) {
                return false;
            }
            if (self::addressInUse($userId, $address)) {
                throw new DomainException('Ese correo electrónico ya está registrado por otro usuario.');
            }

            // Esta escritura reúne la dirección y la prueba de posesión que acaba de superar.
            return Usuario::query()->whereKey($userId)->update([
                'email' => $address,
                'recovery_email_binding' => self::binding($address, bin2hex(random_bytes(16))),
            ]) === 1;
        }, 3);
    }

    public function revoke(Usuario $requestingUser, #[\SensitiveParameter] string $password): void
    {
        Capsule::connection()->transaction(static function () use ($requestingUser, $password): void {
            $user = Usuario::activo()->lockForUpdate()->find($requestingUser->id);
            if (!self::isAvailable($user) || self::verifiedAddress($user) === null
                || (int) $user->auth_version !== (int) $requestingUser->auth_version
                || $user->recovery_email_binding !== $requestingUser->recovery_email_binding) {
                throw new DomainException('El correo de recuperación cambió o ya está revocado. Actualiza el perfil.');
            }
            self::verifyPassword($user, $password);

            // La marca invalida retos anteriores, incluso los abiertos en otra sesión.
            $user->recovery_email_binding = 'revoked:' . bin2hex(random_bytes(16));
            $user->save();
        }, 3);
    }

    private static function verifyPassword(Usuario $user, #[\SensitiveParameter] string $password): void
    {
        if ($password === '' || !PasswordService::verify($password, $user->password, $user->password_hash)) {
            throw new DomainException('La contraseña actual es incorrecta.');
        }
    }

    private static function addressInUse(int $userId, string $address): bool
    {
        return Usuario::query()->where('id', '!=', $userId)
            ->whereRaw('LOWER(TRIM(email)) = ?', [strtolower($address)])->exists();
    }

    private static function binding(string $address, string $nonce): string
    {
        return $nonce . hash('sha256', $nonce . ':' . $address);
    }
}
