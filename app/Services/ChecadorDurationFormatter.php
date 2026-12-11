<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Canonical time-unit conversion and presentation helper for Checador reports and payroll exports.
 *
 * Internal calculation unit: integer seconds (never accumulates pre-rounded values).
 * Portal3 UI display: HH:mm supporting accumulated durations above 24 hours (e.g. 48:00, 96:00).
 * Excel duration cells: numeric day fraction (seconds / 86400) formatted with [h]:mm so SUM() works natively.
 * Payroll decimal hours: exact seconds / 3600 (rounded only on final display/export to 2 decimals).
 */
final class ChecadorDurationFormatter
{
    public const EXCEL_DURATION_FORMAT = '[h]:mm';
    public const EXCEL_DECIMAL_HOURS_FORMAT = '0.00';
    public const NOT_DETERMINED_LABEL = 'No determinado';

    public const DOCUMENTED_ROUNDING_CRITERION = 'Unidad interna de cálculo: segundos enteros persistidos. Todos los acumulados suman primero segundos efectivos sin redondear y convierten únicamente en la presentación final: HH:mm en Portal3 (redondeo mitad arriba al minuto más cercano, admitiendo totales > 24:00), fracción numérica de día (segundos / 86400) con formato [h]:mm en Excel para sumatorias nativas, y horas decimales (segundos / 3600, 2 decimales) para referencia de Nómina.';

    /**
     * Format accumulated integer seconds as HH:mm (supports >24h and signed deltas).
     * Returns "No determinado" when input is null (never converts unknown/NULL to 00:00).
     */
    public static function formatHoursMinutes(?int $seconds, bool $signed = false): string
    {
        if ($seconds === null) {
            return self::NOT_DETERMINED_LABEL;
        }
        $negative = $seconds < 0;
        $absSeconds = abs($seconds);
        $totalMinutes = (int) round($absSeconds / 60, 0, PHP_ROUND_HALF_UP);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        $prefix = '';
        if ($negative && $totalMinutes > 0) {
            $prefix = '-';
        } elseif ($signed && $seconds > 0 && $totalMinutes > 0) {
            $prefix = '+';
        }

        return sprintf('%s%02d:%02d', $prefix, $hours, $minutes);
    }

    /**
     * Convert accumulated seconds to Excel numeric duration (fraction of a 24h day: seconds / 86400).
     * Must be written as a numeric cell value with format [h]:mm (never as text).
     */
    public static function toExcelDuration(?int $seconds): ?float
    {
        if ($seconds === null) {
            return null;
        }
        return $seconds / 86400.0;
    }

    /**
     * Convert accumulated seconds to decimal hours (seconds / 3600).
     */
    public static function toDecimalHours(?int $seconds, int $precision = 2): ?float
    {
        if ($seconds === null) {
            return null;
        }
        return round($seconds / 3600.0, $precision);
    }

    /**
     * Format decimal hours for Portal3 display (returns "No determinado" for null).
     */
    public static function formatDecimalHours(?int $seconds, int $precision = 2): string
    {
        $val = self::toDecimalHours($seconds, $precision);
        if ($val === null) {
            return self::NOT_DETERMINED_LABEL;
        }
        return number_format($val, $precision, '.', '');
    }

    /**
     * Neutralize spreadsheet formula injection (=, +, -, @, tab, CR, LF) on untrusted text cells.
     * Numeric values and intentional system formulas must not be passed through this text sanitizer.
     */
    public static function sanitizeSpreadsheetText(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return '';
        }
        $first = $text[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            return "'" . $text;
        }
        return $text;
    }
}
