<?php

declare(strict_types=1);

namespace App\Core;

/** Resolve runtime environment values consistently for CLI and HTTP requests. */
final class RuntimeEnvironment
{
    /** @return array{value:string,source:string} */
    public static function resolve(string $key): array
    {
        if ($key === '') {
            return ['value' => '', 'source' => 'missing'];
        }

        foreach ([
            'server' => $_SERVER[$key] ?? null,
            'env' => $_ENV[$key] ?? null,
            'process' => getenv($key),
        ] as $source => $value) {
            if (is_string($value) && trim($value) !== '') {
                return ['value' => trim($value), 'source' => $source];
            }
        }

        $dotenvValue = self::dotenvValues()[$key] ?? null;
        if (is_string($dotenvValue) && trim($dotenvValue) !== '') {
            return ['value' => trim($dotenvValue), 'source' => 'dotenv'];
        }

        return ['value' => '', 'source' => 'missing'];
    }

    public static function value(string $key): string
    {
        return self::resolve($key)['value'];
    }

    /** @return array<string,mixed> */
    private static function dotenvValues(): array
    {
        static $values = null;
        if ($values !== null) {
            return $values;
        }

        $values = [];
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        if (!is_readable($path) || !class_exists(\Dotenv\Dotenv::class)) {
            return $values;
        }

        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            return $values;
        }

        try {
            $values = \Dotenv\Dotenv::parse($contents);
        } catch (\Throwable) {
            $values = [];
        }

        return $values;
    }
}
