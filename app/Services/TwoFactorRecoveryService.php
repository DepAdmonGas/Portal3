<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\PasswordService;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\TwoFactorAuth;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;
use Throwable;

final class TwoFactorRecoveryService
{
    private const SESSION_KEY = 'login_two_factor_recovery';
    private const REVOCATION_KEY = 'profile_two_factor_revocation';
    private const RESEND_SECONDS = 60;
    private const ATTEMPTS = 5;

    public static function discard(): void
    {
        Session::remove(self::SESSION_KEY);
        Session::remove(self::REVOCATION_KEY);
    }

    /** @param array{user: Usuario, id: string, expires: int}|null $context */
    public function progress(?array $context): array
    {
        $user = $context['user'] ?? null;
        $reason = $this->unavailability($user);
        $defaults = [
            'correo' => ['Correo Verificado', 'Requiere un correo previamente verificado.'],
            'telegram' => ['Telegram vinculado', 'Requiere un chat vinculado y verificado.'],
        ];
        $result = [
            'canales' => [],
            'motivo' => $reason,
            'autenticador' => $user?->hasAuthenticator() ?? true,
            'respaldo' => $user !== null && $this->hasUnusedBackup($user),
        ];
        foreach ($defaults as $channel => [$label, $detail]) {
            $contact = $reason === null ? $this->contact($user, $channel) : null;
            $result['canales'][] = [
                'id' => $channel,
                'label' => $label,
                'disponible' => $contact !== null,
                'detalle' => $reason === null && $contact === null ? $detail : null,
            ];
        }
        if ($reason !== null) {
            return $result;
        }

        $state = $this->state($context);
        if (isset($state['digest']) && $state['remaining'] > 0
            && $this->bindingMatches($context, $user, $state)) {
            $result['canal'] = $state['channel'];
        }
        return $result;
    }

    public function sendCode(
        array $context,
        string $channel,
        ?EmailService $mailer = null,
        ?TelegramService $telegram = null,
        #[\SensitiveParameter] ?string $password = null
    ): void {
        $user = $context['user'];
        $revoking = !empty($context['revocation']);
        if ($revoking && ($password === null || !PasswordService::verify($password, $user->password, $user->password_hash))) {
            throw new DomainException('La contraseña actual es incorrecta.', 422);
        }
        $contact = $this->allowedContact($context, $user, $channel);
        if ($contact === null) {
            throw new DomainException('Ese método de verificación no está disponible para esta acción.', 403);
        }

        $state = $this->state($context);
        if ($state['remaining'] <= 0) {
            throw new DomainException('Vuelve a iniciar sesión para solicitar otro código.', 429);
        }
        if (($state['resend_at'] ?? 0) > time()) {
            throw new DomainException('Espera un minuto antes de solicitar otro código.', 429);
        }
        $this->limit('two-factor-recovery-send', $user);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $digest = $this->digest($context['id'], $channel, $code);
        $state['resend_at'] = time() + self::RESEND_SECONDS;
        unset($state['digest']);
        Session::set($this->sessionKey($context), $state);

        $title = $revoking ? 'Confirma la revocación de tu autenticador' : 'Verifica tu inicio de sesión en Portal3';
        $instructions = $revoking
            ? 'Ingresa el código en Perfil para revocar tu autenticador.'
            : 'Regresa a la pantalla de verificación e ingresa el código para iniciar sesión.';
        $expiry = 'Es de un solo uso y vence en un máximo de 5 minutos. No compartas este código.';
        $security = 'Si no solicitaste este código, ignora el mensaje.';
        try {
            $sent = $channel === 'correo'
                ? ($mailer ?? new EmailService())->sendHtml(
                    $contact['destination'], "{$title} | Portal3",
                    "<h2>🔐 {$title}</h2>"
                        . '<p>Hola,</p>'
                        . "<p>👉 {$instructions}</p>"
                        . '<p><strong>🔑 Código de verificación</strong><br>'
                        . '<code style="display:inline-block;margin-top:8px;padding:8px 16px;background:#edf2ff;color:#1e3a8a;'
                        . 'border-radius:6px;font-family:monospace;font-size:22px;letter-spacing:3px">'
                        . $code . '</code></p>'
                        . "<p>⏳ {$expiry}</p><p>🛡️ {$security}</p>"
                        . '<p>Equipo de Portal3 · AdmonGas</p>',
                    "🔐 {$title}\n\nHola,\n\n👉 {$instructions}\n\n"
                        . "🔑 Código de verificación\n{$code}\n\n⏳ {$expiry}\n\n🛡️ {$security}\n\nEquipo de Portal3 · AdmonGas",
                    verifyTls: true
                )
                : ($telegram ?? new TelegramService())->sendMessage(
                    $contact['destination'],
                    "🔐 <b>{$title}</b>\n\n👉 {$instructions}\n\n"
                        . "🔑 <b>Código de verificación</b>\n<code>{$code}</code>\n\n⏳ {$expiry}\n\n🛡️ {$security}"
                );
        } catch (Throwable) {
            $sent = false;
        }
        if (!$sent) {
            throw new DomainException('No pudimos enviar el código por ese medio. Intenta con otro método o espera antes de reenviar.', 503);
        }

        $this->checkExpiry($context);
        Session::set($this->sessionKey($context), array_replace($state, [
            'channel' => $channel,
            'binding' => $contact['binding'],
            'digest' => $digest,
        ]));
        Logger::info('Código de verificación enviado', ['user_id' => $user->id, 'canal' => $channel, 'revocacion' => $revoking]);
    }

    public function confirmLogin(array $context, #[\SensitiveParameter] string $code): array
    {
        $state = $this->verifyCode($context, $code);
        $user = Capsule::connection()->transaction(function () use ($context, $state): Usuario {
            $current = $this->currentAccount($context);
            $this->requireBinding($context, $current, $state);
            return $current;
        }, 3);
        return ['user' => $user, 'channel' => $state['channel']];
    }

    public function channelBindings(Usuario $user, bool $lock = false): array
    {
        $bindings = [];
        foreach (['correo', 'telegram'] as $channel) {
            $contact = $this->contact($user, $channel, $lock);
            if ($contact !== null) {
                $bindings[$channel] = $contact['binding'];
            }
        }
        return $bindings;
    }

    public function revocationContext(Usuario $user, array $verification): array
    {
        if (!$user->hasAuthenticator()) {
            throw new DomainException('Esta cuenta no tiene un autenticador activo.', 403);
        }
        $state = Session::get(self::REVOCATION_KEY, []);
        if (($state['user_id'] ?? null) !== (int) $user->id
            || ($state['version'] ?? null) !== (int) $user->auth_version
            || ($state['expires'] ?? 0) <= time()) {
            $state = [
                'id' => bin2hex(random_bytes(16)),
                'user_id' => (int) $user->id,
                'version' => (int) $user->auth_version,
                'expires' => time() + 300,
                'remaining' => self::ATTEMPTS,
            ];
            Session::set(self::REVOCATION_KEY, $state);
        }
        return [
            'user' => $user, 'id' => $state['id'], 'expires' => $state['expires'], 'revocation' => true,
            'bindings' => $verification['bindings'] ?? [],
        ];
    }

    public function revocationMethods(array $context): array
    {
        $hasBackup = $this->hasUnusedBackup($context['user']);
        $methods = [[
            'id' => 'respaldo',
            'label' => 'Código de respaldo',
            'disponible' => $hasBackup,
            'detalle' => $hasBackup ? null : 'No quedan códigos de respaldo sin usar.',
        ]];
        foreach (['correo' => 'Correo verificado', 'telegram' => 'Telegram vinculado'] as $channel => $label) {
            $contact = $this->contact($context['user'], $channel);
            $reason = $this->revocationChannelIssue($context, $channel, $contact);
            $methods[] = [
                'id' => $channel,
                'label' => $label,
                'disponible' => $reason === null,
                'detalle' => $reason,
            ];
        }
        return $methods;
    }

    public function revokeAuthenticator(
        array $context,
        string $channel,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code
    ): Usuario {
        if (empty($context['revocation'])) {
            throw new DomainException('Abre la revocación desde Perfil.', 403);
        }
        if (!PasswordService::verify($password, $context['user']->password, $context['user']->password_hash)) {
            throw new DomainException('La contraseña actual es incorrecta.', 422);
        }
        $state = $channel === 'respaldo' ? null : $this->verifyCode($context, $code, $channel);
        $user = Capsule::connection()->transaction(function () use ($context, $password, $code, $state): Usuario {
            $current = $this->currentAccount($context);
            if (!$current->hasAuthenticator() || !PasswordService::verify($password, $current->password, $current->password_hash)) {
                throw new DomainException('La contraseña actual es incorrecta o el autenticador cambió.', 422);
            }
            $codes = $current->two_factor_backup_codes ?? [];
            if ($state === null) {
                $index = TwoFactorAuth::verifyBackupCode($code, $codes);
                if ($index === null) {
                    throw new DomainException('El código de respaldo es incorrecto o ya se usó.', 422);
                }
                $codes[$index]['used'] = true;
                if (array_filter($codes, static fn (array $entry): bool => empty($entry['used'])) === []
                    && $this->channelBindings($current, true) === []) {
                    throw new DomainException('Es tu último respaldo y no hay otro medio de acceso. Contacta a soporte.', 422);
                }
            } else {
                $this->requireBinding($context, $current, $state);
            }
            $current->revokeAuthenticator($codes);
            return $current;
        }, 3);

        Session::remove(self::REVOCATION_KEY);
        Logger::info('Autenticador revocado desde Perfil', ['user_id' => $user->id, 'canal' => $channel]);
        return $user;
    }

    public function notifyRevocation(Usuario $user): void
    {
        $title = 'Autenticador revocado en Portal3';
        $message = 'Tu aplicación anterior ya no puede generar códigos válidos para Portal3. Si no hiciste este cambio, contacta a soporte.';
        foreach (['correo', 'telegram'] as $channel) {
            try {
                $contact = $this->contact($user, $channel);
                if ($contact === null) {
                    continue;
                }
                $sent = $channel === 'correo'
                    ? (new EmailService())->sendHtml($contact['destination'], $title, "<h2>🔐 {$title}</h2><p>{$message}</p>", "🔐 {$title}\n\n{$message}", verifyTls: true)
                    : (new TelegramService())->sendMessage($contact['destination'], "🔐 <b>{$title}</b>\n\n{$message}");
                if ($sent) {
                    continue;
                }
            } catch (Throwable) {
                // La revocación ya se confirmó en la base de datos.
            }
            Logger::warning('No se pudo avisar de la revocación del autenticador.', ['user_id' => $user->id, 'canal' => $channel]);
        }
    }

    public function revokeTelegram(Usuario $requestingUser, #[\SensitiveParameter] string $password): void
    {
        $userId = (int) $requestingUser->id;
        $revoked = Capsule::connection()->transaction(function () use ($requestingUser, $userId, $password): bool {
            $user = Usuario::activo()->lockForUpdate()->find($userId);
            if (!$user || (int) $user->auth_version !== (int) $requestingUser->auth_version) {
                throw new DomainException('Tu sesión cambió. Vuelve a iniciar sesión.', 409);
            }
            if ($password === '' || !PasswordService::verify($password, $user->password, $user->password_hash)) {
                throw new DomainException('La contraseña actual es incorrecta.', 422);
            }
            if (!TokenTelegram::forUser($userId)->lockForUpdate()->first(['id'])) {
                return false;
            }
            if ($user->hasTwoFactorEnabled() && !$this->canSignInWithoutTelegram($user)) {
                throw new DomainException('Telegram es tu último método de verificación. Configura otro método de acceso o contacta a soporte antes de revocarlo.', 409);
            }
            TokenTelegram::revokeAccess($userId);
            return true;
        }, 3);

        if ($revoked) {
            Logger::info('Telegram desvinculado desde Perfil', ['user_id' => $userId]);
        }
    }

    private function canSignInWithoutTelegram(Usuario $user): bool
    {
        if (RecoveryEmailService::verifiedAddress($user) !== null || $this->hasUnusedBackup($user)) {
            return true;
        }
        if ($user->hasAuthenticator()) {
            try {
                TwoFactorAuth::setupKey($user->two_factor_secret);
                return true;
            } catch (\InvalidArgumentException) {
                return false;
            }
        }
        return false;
    }

    private function hasUnusedBackup(Usuario $user): bool
    {
        foreach ($user->two_factor_backup_codes ?? [] as $entry) {
            if (empty($entry['used']) && is_string($entry['hash'] ?? null) && PasswordService::isHash($entry['hash'])) {
                return true;
            }
        }
        return false;
    }

    private function verifyCode(array $context, #[\SensitiveParameter] string $code, ?string $channel = null): array
    {
        $state = $this->state($context);
        if (!isset($state['digest']) || ($channel !== null && $state['channel'] !== $channel)
            || !$this->bindingMatches($context, $context['user'], $state)) {
            throw new DomainException('Solicita un código a un medio de verificación vigente.', 422);
        }
        $state = $this->takeAttempt($context, $state);
        if (!preg_match('/\A[0-9]{6}\z/', $code) || !hash_equals($state['digest'], $this->digest($context['id'], $state['channel'], $code))) {
            $this->invalidCode($state['remaining'], 'El código de verificación es incorrecto.');
        }

        unset($state['digest']);
        Session::set($this->sessionKey($context), $state);
        return $state;
    }

    private function currentAccount(array $context): Usuario
    {
        $this->checkExpiry($context);
        $expected = $context['user'];
        $current = Usuario::activo()->lockForUpdate()->find($expected->id);
        if (!$current || !$current->hasTwoFactorEnabled() || (int) $current->auth_version !== (int) $expected->auth_version
            || $current->password_hash !== $expected->password_hash || $current->password !== $expected->password) {
            throw new DomainException('La cuenta cambió. Vuelve a iniciar sesión.', 410);
        }
        return $current;
    }

    private function requireBinding(array $context, Usuario $user, array $state): void
    {
        if (!$this->bindingMatches($context, $user, $state, true)) {
            throw new DomainException('El medio de verificación cambió. Solicita un código nuevo.', 410);
        }
    }

    private function unavailability(?Usuario $user): ?string
    {
        return $user && $user->hasTwoFactorEnabled() ? null : 'La verificación por correo y Telegram no está disponible en este momento.';
    }

    private function allowedContact(array $context, Usuario $user, string $channel, bool $lock = false): ?array
    {
        if ($this->unavailability($user) !== null) {
            return null;
        }
        $contact = $this->contact($user, $channel, $lock);
        if (!empty($context['revocation']) && $this->revocationChannelIssue($context, $channel, $contact) !== null) {
            return null;
        }
        return $contact;
    }

    private function revocationChannelIssue(array $context, string $channel, ?array $contact): ?string
    {
        if ($contact === null) {
            return $channel === 'telegram'
                ? 'Requiere un chat vinculado y verificado.'
                : 'Requiere un correo previamente verificado.';
        }
        if (!hash_equals($context['bindings'][$channel] ?? '', $contact['binding'])) {
            return 'Vuelve a iniciar sesión para usar el vínculo vigente de este medio.';
        }
        return null;
    }

    private function contact(Usuario $user, string $channel, bool $lock = false): ?array
    {
        if ($channel === 'correo') {
            $address = RecoveryEmailService::verifiedAddress($user);
            return $address === null ? null : [
                'binding' => $user->recovery_email_binding,
                'destination' => $address,
            ];
        }
        if ($channel === 'telegram') {
            $binding = TokenTelegram::verifiedBindingForUser((int) $user->id, $lock);
            return $binding === null ? null : [
                'binding' => hash('sha256', "{$binding->id}:{$binding->chat_id}:{$binding->token}"),
                'destination' => (int) $binding->chat_id,
            ];
        }
        return null;
    }

    private function bindingMatches(array $context, Usuario $user, array $state, bool $lock = false): bool
    {
        $contact = $this->allowedContact($context, $user, $state['channel'], $lock);
        return $contact !== null && hash_equals($state['binding'], $contact['binding']);
    }

    private function state(array $context): array
    {
        $this->checkExpiry($context);
        $state = Session::get($this->sessionKey($context), []);
        return ($state['id'] ?? null) === $context['id'] ? $state : ['id' => $context['id'], 'remaining' => self::ATTEMPTS];
    }

    private function checkExpiry(array $context): void
    {
        if ($context['expires'] <= time()) {
            throw new DomainException('La verificación caducó. Vuelve a iniciar sesión.', 410);
        }
    }

    private function limit(string $type, Usuario $user): void
    {
        $limit = RateLimiter::consume($type, (string) $user->id, 'cuenta');
        if ($limit['storage_failed']) {
            throw new DomainException('La recuperación no está disponible en este momento.', 503);
        }
        if (!$limit['allowed']) {
            throw new DomainException('Llegaste al límite de recuperación. Espera unos minutos e inténtalo de nuevo.', 429);
        }
    }

    private function takeAttempt(array $context, array $state): array
    {
        if ($state['remaining'] <= 0) {
            $this->invalidCode(0, '');
        }
        $this->limit('two-factor-recovery-check', $context['user']);
        $state['remaining']--;
        Session::set($this->sessionKey($context), $state);
        return $state;
    }

    private function invalidCode(int $remaining, string $message): never
    {
        if ($remaining === 0) {
            throw new DomainException('Llegaste al límite de intentos. Vuelve a iniciar sesión.', 410);
        }
        throw new DomainException($message, 422);
    }

    private function digest(string $id, string $channel, #[\SensitiveParameter] string $code): string
    {
        $key = (string) ($_ENV['JWT_SECRET'] ?? getenv('JWT_SECRET'));
        if ($key === '') {
            throw new RuntimeException('Falta la llave de autenticación.');
        }
        return hash_hmac('sha256', "portal3:recover-authenticator:{$id}:{$channel}:{$code}", $key);
    }

    private function sessionKey(array $context): string
    {
        return empty($context['revocation']) ? self::SESSION_KEY : self::REVOCATION_KEY;
    }
}
