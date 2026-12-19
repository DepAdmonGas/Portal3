<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** Presentation-only labels for the two persisted temporary-access PIN histories. */
final class ChecadorTemporaryAccessPresentation
{
    public static function deviceName(mixed $value): string
    {
        $name = trim((string) $value);
        $name = preg_replace('/\b(?:Checador\s+V2|V2|Piloto|Preprod)\b/iu', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $name = trim($name, " \t\n\r\0\x0B-–—|·");
        return $name !== '' ? $name : 'Dispositivo';
    }

    public static function reasonLabel(mixed $value): string
    {
        return match ((string) $value) {
            'FINGERPRINT_NOT_RECOGNIZED' => 'Huella no reconocida',
            'FINGERPRINT_INJURY' => 'Lesión en el dedo',
            'FINGERPRINT_NOT_ENROLLED' => 'Huella no registrada',
            'OTHER' => 'Otro motivo',
            default => 'Motivo no identificado',
        };
    }

    /** @return array{label:string,tone:string,registered_label:?string} */
    public static function attendanceStatus(mixed $status, mixed $pinExpiresAtUtc, string $nowUtc): array
    {
        $status = (string) $status;
        if ($status === 'AUTHORIZED') {
            $expires = trim((string) $pinExpiresAtUtc);
            if ($expires === '') return ['label'=>'Autorizado','tone'=>'secondary','registered_label'=>'Vigencia no disponible'];
            if ($expires > $nowUtc) return ['label'=>'Vigente','tone'=>'primary','registered_label'=>null];
            return ['label'=>'Vencido','tone'=>'secondary','registered_label'=>'Registro: autorizado'];
        }
        return match ($status) {
            'USED' => ['label'=>'Utilizado','tone'=>'success','registered_label'=>null],
            'EXPIRED' => ['label'=>'Vencido','tone'=>'secondary','registered_label'=>null],
            'PENDING' => ['label'=>'Pendiente','tone'=>'warning','registered_label'=>null],
            'CANCELLED' => ['label'=>'Cancelado','tone'=>'danger','registered_label'=>null],
            'REJECTED' => ['label'=>'Rechazado','tone'=>'danger','registered_label'=>null],
            'LOCKED' => ['label'=>'Bloqueado','tone'=>'danger','registered_label'=>null],
            default => ['label'=>'Estado no identificado','tone'=>'secondary','registered_label'=>null],
        };
    }

    /** @return array{label:string,tone:string} */
    public static function administrativePinStatus(mixed $status, mixed $expiresAtUtc, string $nowUtc): array
    {
        $status = (string) $status;
        if ($status === 'PENDING') {
            $expires = trim((string) $expiresAtUtc);
            if ($expires !== '' && $expires <= $nowUtc) return ['label'=>'Vencido','tone'=>'secondary'];
            if ($expires !== '') return ['label'=>'Vigente','tone'=>'primary'];
            return ['label'=>'Vigencia no disponible','tone'=>'secondary'];
        }
        return match ($status) {
            'CONSUMED' => ['label'=>'Utilizado','tone'=>'success'],
            'EXPIRED' => ['label'=>'Vencido','tone'=>'secondary'],
            'REVOKED' => ['label'=>'Revocado','tone'=>'danger'],
            'LOCKED' => ['label'=>'Bloqueado','tone'=>'danger'],
            default => ['label'=>'Estado no identificado','tone'=>'secondary'],
        };
    }

    /** @return array{label:string,tone:string} */
    public static function administrativeSessionStatus(mixed $status): array
    {
        return match ((string) $status) {
            '' => ['label'=>'Sin sesión','tone'=>'secondary'],
            'ACTIVE' => ['label'=>'Activa','tone'=>'success'],
            'EXPIRED' => ['label'=>'Vencida','tone'=>'secondary'],
            'REVOKED' => ['label'=>'Revocada','tone'=>'danger'],
            'CLOSED' => ['label'=>'Cerrada','tone'=>'secondary'],
            default => ['label'=>'Estado no identificado','tone'=>'secondary'],
        };
    }

    /** @param list<array{timezone_iana:string,valido_desde:string,valido_hasta:?string}> $timezoneVersions
     *  @return array{display:string,timezone:string,local:bool}
     */
    public static function dateTime(mixed $value, array $timezoneVersions = []): array
    {
        $utc = trim((string) $value);
        try {
            if (!preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\z/D', $utc)) {
                return ['display'=>'No disponible','timezone'=>'UTC','local'=>false];
            }
            $projection = $timezoneVersions === []
                ? ['status'=>'unavailable']
                : ChecadorPunchReportProjection::localCapture($utc, $timezoneVersions);
            if (($projection['status'] ?? '') === 'resolved') {
                $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $projection['local_datetime'], new DateTimeZone('UTC'));
                if ($local !== false) {
                    return ['display'=>$local->format('d/m/Y H:i:s'),'timezone'=>(string) $projection['timezone'],'local'=>true];
                }
            }
            $normalized = substr($utc, 0, 19);
            $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, new DateTimeZone('UTC'));
            if ($instant === false) return ['display'=>'No disponible','timezone'=>'UTC','local'=>false];
            return ['display'=>$instant->format('d/m/Y H:i:s') . ' UTC','timezone'=>'UTC','local'=>false];
        } catch (Throwable) {
            return ['display'=>'No disponible','timezone'=>'UTC','local'=>false];
        }
    }
}
