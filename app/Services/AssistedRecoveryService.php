<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\PasswordService;
use App\Core\PasswordValidator;
use App\Core\PhoneValidator;
use App\Core\RateLimiter;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Throwable;

final class AssistedRecoveryService
{
    private const REQUESTS = 'usuarios_recuperacion_asistida';
    private const AUDIT = 'usuarios_recuperacion_auditoria';
    public const ADMIN_POSITION = 25;
    private const PRIVILEGED_POSITIONS = [1, 2, 3, 13, 14, 25];
    private const CODE_MINUTES = 15;
    private const LOGIN_RETRY_SECONDS = 120;
    // En la columna de emisor, cero identifica una solicitud iniciada desde Login.
    private const LOGIN_ISSUER = 0;

    public static function redemptionUrl(): ?string
    {
        return self::recoveryUrl('/recuperacion-asistida');
    }

    private static function recoveryUrl(string $path): ?string
    {
        $base = base_url();
        $parts = parse_url($base);
        $allowedSchemes = in_array($_ENV['APP_ENV'] ?? 'prod', ['local', 'dev', 'test'], true)
            ? ['http', 'https']
            : ['https'];

        if (
            !filter_var($base, FILTER_VALIDATE_URL) || !in_array($parts['scheme'] ?? '', $allowedSchemes, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }

        return $base . $path;
    }

    public function status(int $administratorId, int $userId): array
    {
        $user = $this->eligibleTarget($administratorId, $userId);

        return ['nombre' => $user->nombre];
    }

    public function request(int $administratorId, int $userId): array
    {
        return Capsule::connection()->transaction(function () use ($administratorId, $userId): array {
            $user = $this->eligibleTarget($administratorId, $userId, true);
            $now = time();

            foreach ($this->requestsFor($userId)->where('solicitado_por', '>', 0)
                ->whereIn('estado', ['pendiente', 'emitida'])->lockForUpdate()->get() as $old) {
                $this->requestsFor($userId)->where('id', $old->id)->update(['estado' => 'reemplazada']);
                $this->audit((int) $old->id, $userId, $administratorId, 'reemplazada', $now);
            }

            $code = bin2hex(random_bytes(16));
            $id = $this->issue($user, $administratorId, hash('sha256', $code), $now);
            $this->audit($id, $userId, $administratorId, 'identidad_confirmada', $now);
            $this->audit($id, $userId, $administratorId, 'emitida', $now);

            return ['estado' => 'emitida', 'codigo' => $code, 'vigencia_minutos' => self::CODE_MINUTES];
        }, 3);
    }

    public function sendLoginCode(string $username, TelegramService $telegram, ?EmailService $mailer = null): void
    {
        $url = self::recoveryUrl('/recuperar-contrasena/restablecer');
        if ($url === null) {
            return;
        }

        $issuance = Capsule::connection()->transaction(function () use ($username): ?array {
            $user = $this->uniqueActiveUser($username);
            if ($user === null) {
                return null;
            }

            $userId = (int) $user->id;
            $telegramBinding = TokenTelegram::verifiedBindingForUser($userId, true);
            $email = RecoveryEmailService::verifiedAddress($user);
            $emailBinding = $email !== null ? $user->recovery_email_binding : null;
            if ($telegramBinding === null && $emailBinding === null) {
                return null;
            }

            $now = time();
            // Permitir reintentos sin invalidar el código anterior si el mensaje tarda en llegar.
            $recent = $this->requestsFor($userId)->where('solicitado_por', self::LOGIN_ISSUER)
                ->where('estado', 'emitida')->where('auth_version', (int) $user->auth_version)
                ->where('vence_utc', '>', $now + self::CODE_MINUTES * 60 - self::LOGIN_RETRY_SECONDS)
                ->lockForUpdate()->first(['id']);
            if ($recent) {
                return null;
            }

            $limit = RateLimiter::consume('login-recovery-account', (string) $userId, 'cuenta');
            if (!$limit['allowed'] || $limit['storage_failed']) {
                return null;
            }

            $code = bin2hex(random_bytes(16));
            $digest = $this->loginDigest($telegramBinding, $emailBinding, $code);
            $id = $this->issue($user, self::LOGIN_ISSUER, $digest, $now);
            $this->audit($id, $userId, null, 'login_emitida', $now);

            return ['id' => $id, 'user' => $userId, 'chat' => $telegramBinding?->chat_id, 'email' => $email, 'code' => $code];
        }, 3);

        if ($issuance === null) {
            return;
        }

        $code = $issuance['code'];
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $minutes = self::CODE_MINUTES;
        $results = [];
        if ($issuance['chat'] !== null) {
            $results['telegram'] = $this->tryDelivery(fn (): bool => $telegram->sendMessage(
                $issuance['chat'],
                "🔐 <b>Restablece tu contraseña de Portal3</b>\n\n"
                    . "👉 Abre <a href=\"{$safeUrl}\">Portal3</a>, escribe tu usuario y pega el código.\n\n"
                    . "🔑 <b>Código de recuperación</b>\n<code>{$code}</code>\n\n"
                    . "⏳ Vence en <b>{$minutes} minutos</b> y es de un solo uso. No compartas el código."
            ));
        }
        if ($issuance['email'] !== null) {
            $results['correo'] = $this->tryDelivery(fn (): bool => ($mailer ?? new EmailService())->sendHtml(
                $issuance['email'],
                'Restablece tu contraseña | Portal3',
                '<h2>🔐 Restablece tu contraseña de Portal3</h2>'
                    . '<p>Hola,</p>'
                    . "<p>Abre <a href=\"{$safeUrl}\">Portal3</a>, escribe tu usuario e ingresa el código para elegir una contraseña nueva.</p>"
                    . '<p><strong>🔑 Código de recuperación</strong><br>'
                    . "<code style=\"display:inline-block;margin-top:8px;padding:8px 12px;background:#edf2ff;color:#1e3a8a;"
                    . "border-radius:6px;font-family:monospace;font-size:18px;word-break:break-all\">{$code}</code></p>"
                    . "<p>⏳ El código es de un solo uso y vence en <strong>{$minutes} minutos</strong>. No lo compartas.</p>"
                    . '<p>Equipo de Portal3 · AdmonGas</p>',
                "🔐 Restablece tu contraseña de Portal3\n\nHola,\n\n"
                    . "Abre Portal3 ({$url}), escribe tu usuario e ingresa el código para elegir una contraseña nueva.\n\n"
                    . "🔑 Código de recuperación\n{$code}\n\n"
                    . "⏳ El código es de un solo uso y vence en {$minutes} minutos. No lo compartas.\n\n"
                    . 'Equipo de Portal3 · AdmonGas',
                verifyTls: true
            ));
        }

        Capsule::connection()->transaction(function () use ($issuance, $results): void {
            if (!in_array(true, $results, true)) {
                $this->requestsFor($issuance['user'])->where('id', $issuance['id'])
                    ->where('estado', 'emitida')->update(['estado' => 'envio_fallido', 'codigo_digest' => null]);
            }

            $now = time();
            foreach ($results as $channel => $sent) {
                $this->audit($issuance['id'], $issuance['user'], null, $channel . ($sent ? '_enviado' : '_fallido'), $now);
            }
        }, 3);
    }

    public function redeemLoginCode(
        string $username,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $password
    ): bool {
        $code = strtolower(trim($code));
        if (!$this->validRedemption($code, $password)) {
            return false;
        }

        return Capsule::connection()->transaction(function () use ($username, $code, $password): bool {
            $user = $this->uniqueActiveUser($username);
            if ($user === null) {
                return false;
            }
            $telegramBinding = TokenTelegram::verifiedBindingForUser((int) $user->id, true);
            $emailBinding = RecoveryEmailService::verifiedAddress($user) !== null ? $user->recovery_email_binding : null;
            if ($telegramBinding === null && $emailBinding === null) {
                return false;
            }

            $request = $this->requestsFor((int) $user->id)->where('solicitado_por', self::LOGIN_ISSUER)
                ->where('codigo_digest', $this->loginDigest($telegramBinding, $emailBinding, $code))->lockForUpdate()->first();
            $now = time();
            if (!$request || $request->estado !== 'emitida' || !$this->isCurrent($request, $user, $now)) {
                return false;
            }

            return $this->resetPassword($request, $user, $password, $now);
        }, 3);
    }

    public function sendCodeByEmail(
        int $administratorId,
        int $userId,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $email,
        EmailService $mailer
    ): bool {
        $email = trim($email);
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Escribe un correo electrónico válido.');
        }

        $url = self::redemptionUrl();
        if ($url === null) {
            throw new DomainException('La URL pública para enviar el código no está configurada.');
        }

        if (preg_match('/\A[0-9a-f]{32}\z/', $code) !== 1) {
            throw new DomainException('El código ya no está disponible para envío.');
        }

        $requestId = Capsule::connection()->transaction(function () use ($administratorId, $userId, $code): int {
            $user = $this->eligibleTarget($administratorId, $userId, true);
            $request = $this->requestsFor($userId)
                ->where('codigo_digest', hash('sha256', $code))
                ->lockForUpdate()
                ->first();
            $now = time();
            if (
                !$request || $request->estado !== 'emitida' || !$this->isCurrent($request, $user, $now)
                || (int) ($request->aprobado_por ?? $request->solicitado_por) !== $administratorId
            ) {
                throw new DomainException('Solo quien generó el código vigente puede enviarlo.');
            }

            $id = (int) $request->id;
            $alreadyAttempted = Capsule::table(self::AUDIT)->where('solicitud_id', $id)
                ->where('evento', 'correo_intentado')->exists();
            if ($alreadyAttempted) {
                throw new DomainException('Ya se intentó enviar este código por correo. Puedes compartir la URL y el código directamente.');
            }

            $this->audit($id, $userId, $administratorId, 'correo_intentado', $now);
            return $id;
        }, 3);

        $link = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $minutes = self::CODE_MINUTES;
        $sent = false;
        try {
            $sent = $mailer->sendHtml(
                $email,
                'Código de recuperación de Portal3',
                '<h2>🔐 Restablece tu contraseña de Portal3</h2>'
                    . '<p>Hola,</p>'
                    . "<p>Abre <a href=\"{$link}\">Recuperación asistida de Portal3</a>, ingresa el código y elige una contraseña nueva.</p>"
                    . '<p><strong>🔑 Código de recuperación</strong><br>'
                    . "<code style=\"display:inline-block;margin-top:8px;padding:8px 12px;background:#edf2ff;color:#1e3a8a;"
                    . "border-radius:6px;font-family:monospace;font-size:18px;word-break:break-all\">{$code}</code></p>"
                    . "<p>⏳ El código es de un solo uso y vence <strong>{$minutes} minutos</strong> después de generarse. No lo compartas.</p>"
                    . '<p>Equipo de Portal3 · AdmonGas</p>',
                "🔐 Restablece tu contraseña de Portal3\n\nHola,\n\n"
                    . "Abre Recuperación asistida de Portal3 ({$url}), ingresa el código y elige una contraseña nueva.\n\n"
                    . "🔑 Código de recuperación\n{$code}\n\n"
                    . "⏳ El código es de un solo uso y vence {$minutes} minutos después de generarse. No lo compartas.\n\n"
                    . 'Equipo de Portal3 · AdmonGas',
                verifyTls: true
            );
        } catch (Throwable) {
            // El intento ya está registrado; el código sigue disponible para entrega manual.
        }

        $this->audit($requestId, $userId, $administratorId, $sent ? 'correo_enviado' : 'correo_fallido', time());
        return $sent;
    }

    public function redeem(
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $password
    ): bool {
        $code = strtolower(trim($code));
        if (!$this->validRedemption($code, $password)) {
            return false;
        }

        $digest = hash('sha256', $code);
        $candidate = Capsule::table(self::REQUESTS)->where('solicitado_por', '>', 0)
            ->where('codigo_digest', $digest)->first(['id', 'usuario_id']);
        if (!$candidate) {
            return false;
        }

        return Capsule::connection()->transaction(function () use ($candidate, $password): bool {
            // Emisión y canje comparten el bloqueo de la cuenta a recuperar.
            $userId = (int) $candidate->usuario_id;
            $user = Usuario::query()->lockForUpdate()->find($userId);
            $request = $this->requestsFor($userId)->where('id', $candidate->id)->lockForUpdate()->first();
            $now = time();
            if (!$request) {
                return false;
            }

            // Conservar el emisor real de los códigos generados en el flujo anterior.
            $issuerId = (int) ($request->aprobado_por ?? $request->solicitado_por);
            if (
                !$user || $request->estado !== 'emitida' || !$this->isCurrent($request, $user, $now)
                || (int) $user->estatus !== 0
                || !self::isAdministrator($issuerId, true)
            ) {
                $this->audit((int) $request->id, $userId, null, 'canje_rechazado', $now);
                return false;
            }

            return $this->resetPassword($request, $user, $password, $now);
        }, 3);
    }

    private function uniqueActiveUser(string $username): ?Usuario
    {
        if ($username === '' || strlen($username) > 255) {
            return null;
        }

        $users = Usuario::activo()->where('usuario', $username)->limit(2)->lockForUpdate()->get();
        return $users->count() === 1 ? $users->first() : null;
    }

    private function loginDigest(
        ?TokenTelegram $telegram,
        ?string $emailBinding,
        #[\SensitiveParameter] string $code
    ): string
    {
        $telegramBinding = $telegram ? "{$telegram->id}:{$telegram->chat_id}:{$telegram->token}" : '';
        if ($emailBinding === null) {
            // Conserva el canje de códigos emitidos antes del soporte de correo.
            return hash('sha256', "login-telegram:{$telegramBinding}:{$code}");
        }
        // Cambiar cualquiera de los destinos invalida todas las copias del código.
        return hash('sha256', "login-email:{$emailBinding}:{$telegramBinding}:{$code}");
    }

    private function tryDelivery(callable $send): bool
    {
        try {
            return $send();
        } catch (Throwable) {
            return false;
        }
    }

    private function issue(Usuario $user, int $issuer, string $digest, int $now): int
    {
        return (int) Capsule::table(self::REQUESTS)->insertGetId([
            'usuario_id' => (int) $user->id,
            'solicitado_por' => $issuer,
            'auth_version' => (int) $user->auth_version,
            'estado' => 'emitida',
            'codigo_digest' => $digest,
            'vence_utc' => $now + self::CODE_MINUTES * 60,
        ]);
    }

    private function validRedemption(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $code) === 1 && PasswordValidator::validate($password)['valid'];
    }

    private function resetPassword(object $request, Usuario $user, #[\SensitiveParameter] string $password, int $now): bool
    {
        $userId = (int) $user->id;
        if (PasswordService::verify($password, $user->password, $user->password_hash)
            || PasswordService::verify($password, $user->password)) {
            $this->audit((int) $request->id, $userId, null, 'password_repetido', $now);
            return false;
        }

        PasswordService::assign($user, $password);
        $user->save();
        $this->requestsFor($userId)->where('id', $request->id)->update(['estado' => 'canjeada']);
        $this->audit((int) $request->id, $userId, null, 'canjeada', $now);

        return true;
    }

    private function eligibleTarget(int $administratorId, int $userId, bool $lock = false): Usuario
    {
        if ($administratorId === $userId || !self::isAdministrator($administratorId, $lock)) {
            throw new DomainException('No tienes autorización para recuperar esta cuenta.');
        }

        $query = Usuario::query();
        $user = ($lock ? $query->lockForUpdate() : $query)->find($userId);
        if (!$user) {
            throw new DomainException('No se encontró la cuenta seleccionada.');
        }

        if ((int) $user->estatus !== 0) {
            throw new DomainException('La cuenta está eliminada. La recuperación asistida está disponible para cuentas activas.');
        }

        return $user;
    }

    public static function isAdministrator(int $userId, bool $lock = false): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $query = Usuario::activo()->whereKey($userId)->where('id_puesto', self::ADMIN_POSITION);
        return ($lock ? $query->lockForUpdate() : $query)->first(['id']) !== null;
    }

    public static function hasNoContact(Usuario $user, ?bool $hasTelegram = null): bool
    {
        return trim((string) $user->email) === ''
            && !PhoneValidator::isValid($user->telefono)
            && !($hasTelegram ?? TokenTelegram::forUser($user->id)->where('chat_id', '>', 0)->exists());
    }

    public static function blocksAdministrativePasswordChange(Usuario $user): bool
    {
        return PasswordService::isPilotUser($user->id)
            || self::isPrivilegedAccount($user)
            || self::hasNoContact($user);
    }

    private static function isPrivilegedAccount(Usuario $user): bool
    {
        return $user->hasTwoFactorEnabled() || self::isPrivilegedPosition((int) $user->id_puesto);
    }

    public static function isPrivilegedPosition(int $position): bool
    {
        $configured = $_ENV['PASSWORD_RECOVERY_PRIVILEGED_POSITION_IDS']
            ?? (getenv('PASSWORD_RECOVERY_PRIVILEGED_POSITION_IDS') ?: '');
        $extraPositions = array_map('trim', explode(',', $configured));

        return in_array($position, self::PRIVILEGED_POSITIONS, true)
            || in_array((string) $position, $extraPositions, true);
    }

    private function isCurrent(object $request, Usuario $user, int $now): bool
    {
        return (int) $request->vence_utc > $now && (int) $request->auth_version === (int) $user->auth_version;
    }

    private function requestsFor(int $userId): Builder
    {
        return Capsule::table(self::REQUESTS)->where('usuario_id', $userId);
    }

    private function audit(int $id, int $userId, ?int $administratorId, string $event, int $now): void
    {
        Capsule::table(self::AUDIT)->insert([
            'solicitud_id' => $id,
            'usuario_id' => $userId,
            'administrador_id' => $administratorId,
            'evento' => $event,
            'creado_utc' => $now,
        ]);
    }
}
