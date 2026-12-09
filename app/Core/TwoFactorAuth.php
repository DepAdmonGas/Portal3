<?php

declare(strict_types=1);

namespace App\Core;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;
use RuntimeException;

final class TwoFactorAuth
{
    private const STEP_SECONDS = 30;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const BACKUP_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const SECRET_PREFIX = 'v1:';
    private const SECRET_CONTEXT = 'portal3:totp:v1';

    public static function generateSecret(): string
    {
        $bytes = random_bytes(20);
        $secret = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $secret .= self::BASE32[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }

        return $secret;
    }

    public static function formatSecret(string $secret): string
    {
        return implode('-', str_split($secret, 4));
    }

    public static function getCode(#[\SensitiveParameter] string $secret, ?int $time = null): string
    {
        $secret = self::reveal($secret);
        $key = $secret === null ? null : self::decodeBase32($secret);
        $time ??= time();
        if ($key === null || $time < 0) {
            throw new InvalidArgumentException('Secreto TOTP inválido.');
        }

        return self::forStep($key, intdiv($time, self::STEP_SECONDS));
    }

    public static function verifyCode(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): bool
    {
        return self::matchingStep($secret, $code) !== null;
    }

    public static function matchingStep(
        #[\SensitiveParameter] string $secret,
        #[\SensitiveParameter] string $code,
        ?int $time = null
    ): ?int {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return null;
        }

        $secret = self::reveal($secret);
        $key = $secret === null ? null : self::decodeBase32($secret);
        $time ??= time();
        if ($key === null || $time < 0) {
            return null;
        }

        $step = intdiv($time, self::STEP_SECONDS);
        foreach ([$step + 1, $step, $step - 1] as $candidate) {
            if ($candidate >= 0 && hash_equals(self::forStep($key, $candidate), $code)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function forStep(#[\SensitiveParameter] string $key, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 15;
        $value = unpack('Nvalue', substr($hash, $offset, 4))['value'] & 0x7fffffff;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private static function decodeBase32(#[\SensitiveParameter] string $secret): ?string
    {
        $secret = strtoupper(preg_replace('/[\s-]/', '', $secret));
        if (preg_match('/\A[A-Z2-7]+=*\z/', $secret) !== 1) {
            return null;
        }

        $data = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split(rtrim($secret, '=')) as $char) {
            $buffer = ($buffer << 5) | strpos(self::BASE32, $char);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $data .= chr($buffer >> $bits);
                $buffer &= (1 << $bits) - 1;
            }
        }

        return $data !== '' && $buffer === 0 && $bits < 5 ? $data : null;
    }

    public static function hasEncryptionKey(): bool
    {
        return self::encryptionKey() !== null;
    }

    public static function seal(#[\SensitiveParameter] string $secret): string
    {
        $key = self::encryptionKey();
        if ($key === null || self::decodeBase32($secret) === null) {
            throw new InvalidArgumentException('Falta la llave de 2FA o el secreto es inválido.');
        }

        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::SECRET_CONTEXT);
        if ($encrypted === false) {
            throw new RuntimeException('No fue posible proteger el secreto de 2FA.');
        }

        return self::SECRET_PREFIX . base64_encode($nonce . $tag . $encrypted);
    }

    private static function reveal(#[\SensitiveParameter] string $secret): ?string
    {
        if (!str_starts_with($secret, self::SECRET_PREFIX)) {
            return $secret; // Secretos Base32 de instalaciones anteriores.
        }

        $key = self::encryptionKey();
        $data = base64_decode(substr($secret, strlen(self::SECRET_PREFIX)), true);
        if ($key === null || $data === false || strlen($data) <= 28) {
            return null;
        }

        $plain = openssl_decrypt(
            substr($data, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16), self::SECRET_CONTEXT
        );
        return $plain === false ? null : $plain;
    }

    private static function encryptionKey(): ?string
    {
        $value = $_ENV['TOTP_ENCRYPTION_KEY'] ?? (getenv('TOTP_ENCRYPTION_KEY') ?: '');
        $key = base64_decode(trim($value), true);

        return function_exists('openssl_encrypt') && $key !== false && strlen($key) === 32 ? $key : null;
    }

    public static function setupKey(#[\SensitiveParameter] string $secret): string
    {
        $plain = self::reveal($secret);
        if ($plain === null || self::decodeBase32($plain) === null) {
            throw new InvalidArgumentException('Secreto TOTP inválido.');
        }

        return strtoupper(rtrim(preg_replace('/[\s-]/', '', $plain), '='));
    }

    public static function getQrCodeUrl(#[\SensitiveParameter] string $secret, string $issuer, string $account): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => self::setupKey($secret),
            'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::STEP_SECONDS,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function getQrCodeImage(#[\SensitiveParameter] string $secret, string $issuer, string $account): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220), new SvgImageBackEnd()));

        return $writer->writeString(self::getQrCodeUrl($secret, $issuer, $account));
    }

    public static function generateBackupCodes(): array
    {
        $codes = [];
        while (count($codes) < 10) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
            }
            $formatted = substr($code, 0, 4) . '-' . substr($code, 4);
            $codes[$formatted] ??= ['code' => $formatted, 'hash' => password_hash($formatted, PASSWORD_DEFAULT), 'used' => false];
        }

        return array_values($codes);
    }

    public static function verifyBackupCode(#[\SensitiveParameter] string $code, array $storedCodes): ?int
    {
        $unusedCodes = array_filter($storedCodes, static fn ($entry): bool => is_array($entry) && empty($entry['used']));
        return self::matchStoredBackupCode($code, $unusedCodes);
    }

    public static function matchStoredBackupCode(#[\SensitiveParameter] string $code, array $storedCodes): ?int
    {
        if (preg_match('/\A([A-Za-z0-9]{4})-?([A-Za-z0-9]{4})\z/', $code, $groups) !== 1) {
            return null;
        }

        $normalized = strtoupper($groups[1] . '-' . $groups[2]);
        foreach ($storedCodes as $index => $stored) {
            if (is_array($stored) && is_string($stored['hash'] ?? null) && password_verify($normalized, $stored['hash'])) {
                return (int) $index;
            }
        }

        return null;
    }
}
