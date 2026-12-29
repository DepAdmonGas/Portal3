<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Persistence and authorization for institutional Checador cadence versions. */
final class ChecadorPayrollPeriodConfigurationService
{
    public const TABLE = 'op_rh_checador_periodicidad_version';
    public const WEEKLY = 'SEMANAL';
    public const FORTNIGHTLY = 'QUINCENAL';
    private const OPERATIONS_DIRECTOR_POSITION = 13;

    /** Catalog IDs present at the PER-02B cutoff; later IDs must be configured explicitly. */
    private const LEGACY_LOCALITY_IDS = [
        1, 2, 3, 4, 5, 6, 7, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23,
    ];
    private const LEGACY_EXCLUDED_LOCALITY_IDS = [8, 999];

    public static function tableAvailability(): string
    {
        try {
            return Capsule::connection()->getSchemaBuilder()->hasTable(self::TABLE) ? 'ready' : 'missing';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    public static function nextCadenceBoundaryDate(string $afterDate, string $cadence, int $maxDays = 400): ?string
    {
        $date = self::parseDate($afterDate);
        if ($date === null || $maxDays < 1 || $maxDays > 800
            || !in_array($cadence, [self::WEEKLY, self::FORTNIGHTLY], true)) return null;
        for ($offset = 1; $offset <= $maxDays; $offset++) {
            $candidate = $date->modify('+' . $offset . ' days');
            if (self::isCadenceBoundary($cadence, $candidate->format('Y-m-d'))) return $candidate->format('Y-m-d');
        }
        return null;
    }

    /**
     * Resolve the cadence record in force on a civil date.
     * Missing schema uses the verified legacy catalog only; SQL failures do not fall back.
     *
     * @return array{status:string,source:string,cadence:?string,revision_no:?int,effective_from:?string,effective_to_exclusive:?string,message:string}
     */
    public static function resolveForDate(int $localityId, string $date): array
    {
        if ($localityId < 1 || self::parseDate($date) === null) {
            return self::result('invalid_request', 'none', null, null, null, null, 'La localidad o fecha no es válida.');
        }

        try {
            $schema = Capsule::connection()->getSchemaBuilder();
            if (!$schema->hasTable(self::TABLE)) {
                return self::legacyOrUnconfigured($localityId, 'table_missing');
            }
            $rows = Capsule::connection()->table(self::TABLE)
                ->where('localidad_id', $localityId)
                ->orderBy('revision_no')
                ->get(['id', 'revision_no', 'periodicidad', 'vigencia_desde', 'supersedes_id']);
        } catch (Throwable) {
            return self::result('unavailable', 'none', null, null, null, null, 'No fue posible leer la configuración institucional de periodos.');
        }

        $history = array_map(static fn(object $row): array => [
            'id' => (int) $row->id,
            'revision_no' => (int) $row->revision_no,
            'periodicidad' => (string) $row->periodicidad,
            'vigencia_desde' => (string) $row->vigencia_desde,
            'supersedes_id' => $row->supersedes_id === null ? null : (int) $row->supersedes_id,
        ], $rows->all());
        if (!self::validHistory($history)) {
            return self::result('history_invalid', 'none', null, null, null, null, 'El historial de periodicidad no forma una cadena válida.');
        }

        $activeIndex = null;
        foreach ($history as $index => $row) {
            if ($row['vigencia_desde'] <= $date) $activeIndex = $index;
            else break;
        }
        if ($activeIndex === null) {
            $fallback = self::legacyOrUnconfigured($localityId, 'no_version_for_date');
            if ($fallback['status'] === 'legacy_compatibility' && $history !== []) {
                $fallback['effective_to_exclusive'] = $history[0]['vigencia_desde'];
            }
            return $fallback;
        }

        $row = $history[$activeIndex];
        return self::result(
            'configured',
            'institutional',
            $row['periodicidad'],
            $row['revision_no'],
            $row['vigencia_desde'],
            $history[$activeIndex + 1]['vigencia_desde'] ?? null,
            'Configuración institucional vigente.'
        );
    }

    /** @return array{status:string,source:string,cadence:?string,revision_no:?int,effective_from:?string,effective_to_exclusive:?string,message:string} */
    public static function legacyOrUnconfigured(int $localityId, string $reason = 'table_missing'): array
    {
        if (in_array($localityId, self::LEGACY_LOCALITY_IDS, true)
            && !in_array($localityId, self::LEGACY_EXCLUDED_LOCALITY_IDS, true)) {
            $cadence = RecibosNominaService::esSemanal($localityId) ? self::WEEKLY : self::FORTNIGHTLY;
            return self::result(
                'legacy_compatibility',
                'legacy_compatibility',
                $cadence,
                null,
                null,
                null,
                $reason === 'table_missing'
                    ? 'Compatibilidad heredada; falta instalar la configuración institucional.'
                    : 'Compatibilidad heredada; la localidad aún no tiene una versión con vigencia para esta fecha.'
            );
        }
        return self::result('unconfigured', 'none', null, null, null, null, 'Sin configurar.');
    }

    /** @return array{ok:bool,error?:string,message?:string,configuration?:array<string,mixed>} */
    public static function appendConfiguration(
        int $localityId,
        string $cadence,
        string $effectiveFrom,
        string $reason,
        string $idempotencyKey,
        int $expectedRevision,
        int $actorUserId
    ): array {
        $cadence = strtoupper(trim($cadence));
        $reason = trim($reason);
        if ($localityId < 1 || !in_array($cadence, [self::WEEKLY, self::FORTNIGHTLY], true)
            || self::parseDate($effectiveFrom) === null || $reason === '' || mb_strlen($reason, 'UTF-8') > 500
            || !preg_match('/\A[A-Za-z0-9_-]{32,96}\z/D', $idempotencyKey)
            || $expectedRevision < 0 || $actorUserId < 1) {
            return ['ok' => false, 'error' => 'invalid_request', 'message' => 'Verifica la periodicidad, vigencia y motivo.'];
        }
        if (!self::isCadenceBoundary($cadence, $effectiveFrom)) {
            return ['ok' => false, 'error' => 'invalid_cadence_boundary', 'message' => 'La fecha debe coincidir con el inicio de un periodo de la periodicidad seleccionada.'];
        }

        try {
            $connection = Capsule::connection();
            if (!$connection->getSchemaBuilder()->hasTable(self::TABLE)) {
                return ['ok' => false, 'error' => 'migration_required', 'message' => 'La configuración institucional requiere instalar primero su migración.'];
            }
            $keyHash = hash('sha256', $idempotencyKey);
            $fingerprint = hash('sha256', json_encode([
                $localityId, $cadence, $effectiveFrom, $reason, $expectedRevision, $actorUserId,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $connection->transaction(function () use (
                $connection, $localityId, $cadence, $effectiveFrom, $reason, $actorUserId,
                $expectedRevision, $keyHash, $fingerprint
            ): array {
                $locality = $connection->table('op_rh_localidades')->where('id', $localityId)->lockForUpdate()->first(['id']);
                if ($locality === null) return ['ok' => false, 'error' => 'locality_not_found', 'message' => 'La localidad ya no está disponible.'];

                $duplicate = $connection->table(self::TABLE)->where('idempotency_key_sha256', $keyHash)->first();
                if ($duplicate !== null) {
                    if (!hash_equals((string) $duplicate->payload_fingerprint, $fingerprint)) {
                        return ['ok' => false, 'error' => 'idempotency_conflict', 'message' => 'La solicitud repetida no coincide con la versión ya registrada.'];
                    }
                    return ['ok' => true, 'configuration' => self::rowToConfiguration($duplicate, null), 'message' => 'La configuración ya estaba registrada.'];
                }

                $rows = $connection->table(self::TABLE)->where('localidad_id', $localityId)
                    ->orderBy('revision_no')->lockForUpdate()->get()->all();
                $history = array_map(static fn(object $row): array => [
                    'id' => (int) $row->id,
                    'revision_no' => (int) $row->revision_no,
                    'periodicidad' => (string) $row->periodicidad,
                    'vigencia_desde' => (string) $row->vigencia_desde,
                    'supersedes_id' => $row->supersedes_id === null ? null : (int) $row->supersedes_id,
                ], $rows);
                if (!self::validHistory($history)) {
                    return ['ok' => false, 'error' => 'history_invalid', 'message' => 'El historial actual requiere revisión; no se agregó una versión.'];
                }
                $latest = $history === [] ? null : $history[count($history) - 1];
                $actualRevision = $latest['revision_no'] ?? 0;
                if ($actualRevision !== $expectedRevision) {
                    return ['ok' => false, 'error' => 'stale_revision', 'message' => 'La configuración cambió en otra sesión. Actualiza el historial e inténtalo de nuevo.'];
                }
                if ($latest !== null && $effectiveFrom <= $latest['vigencia_desde']) {
                    return ['ok' => false, 'error' => 'retroactive_configuration', 'message' => 'La nueva vigencia debe ser posterior a todas las versiones registradas.'];
                }

                $previousConfig = self::resolveForDate($localityId, self::previousDate($effectiveFrom));
                $previousCadence = $previousConfig['cadence'] ?? null;
                if ($previousCadence !== null && $previousCadence !== $cadence
                    && !self::isCompatibleTransitionBoundary($effectiveFrom)) {
                    return ['ok' => false, 'error' => 'incompatible_transition', 'message' => 'La fecha no coincide con un límite compatible de ambos periodos.'];
                }
                $today = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
                if ($effectiveFrom < $today) {
                    return ['ok' => false, 'error' => 'retroactive_configuration', 'message' => 'No se permiten configuraciones retroactivas.'];
                }

                $insert = [
                    'localidad_id' => $localityId,
                    'revision_no' => $actualRevision + 1,
                    'periodicidad' => $cadence,
                    'vigencia_desde' => $effectiveFrom,
                    'supersedes_id' => $latest['id'] ?? null,
                    'responsable_usuario_id' => $actorUserId,
                    'registrada_en_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
                    'motivo' => $reason,
                    'idempotency_key_sha256' => $keyHash,
                    'payload_fingerprint' => $fingerprint,
                ];
                $id = (int) $connection->table(self::TABLE)->insertGetId($insert);
                $readback = $connection->table(self::TABLE)->where('id', $id)->where('localidad_id', $localityId)->first();
                if ($readback === null || !hash_equals($fingerprint, (string) $readback->payload_fingerprint)) {
                    throw new \RuntimeException('PERIOD_CONFIGURATION_READBACK_FAILED');
                }
                return ['ok' => true, 'configuration' => self::rowToConfiguration($readback, null), 'message' => 'Periodicidad guardada y comprobada.'];
            }, 3);
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'period_configuration_write_unavailable', 'message' => 'No fue posible guardar y comprobar la configuración. No se confirmó ningún cambio.'];
        }
    }

    /** @return array{ok:bool,status:string,items:list<array<string,mixed>>,message:string} */
    public static function historyForLocality(int $localityId): array
    {
        if ($localityId < 1) return ['ok' => false, 'status' => 'invalid_request', 'items' => [], 'message' => 'Localidad no válida.'];
        try {
            $schema = Capsule::connection()->getSchemaBuilder();
            if (!$schema->hasTable(self::TABLE)) return ['ok' => true, 'status' => 'migration_required', 'items' => [], 'message' => 'La migración de configuración aún no está instalada.'];
            $rows = Capsule::connection()->table(self::TABLE)->where('localidad_id', $localityId)
                ->orderBy('revision_no')->get()->all();
            $responsibleNames = [];
            $responsibleIds = array_values(array_unique(array_filter(array_map(
                static fn(object $row): int => (int) ($row->responsable_usuario_id ?? 0),
                $rows
            ), static fn(int $id): bool => $id > 0)));
            if ($responsibleIds !== [] && $schema->hasTable('tb_usuarios') && $schema->hasColumns('tb_usuarios', ['id', 'nombre'])) {
                try {
                    foreach (Capsule::connection()->table('tb_usuarios')->whereIn('id', $responsibleIds)->get(['id', 'nombre']) as $user) {
                        $name = trim((string) ($user->nombre ?? ''));
                        if ($name !== '') $responsibleNames[(int) $user->id] = $name;
                    }
                } catch (Throwable) {
                    // Keep the historical revision readable when the optional directory lookup is unavailable.
                }
            }
            $items = [];
            foreach ($rows as $index => $row) {
                $next = $rows[$index + 1]->vigencia_desde ?? null;
                $item = self::rowToConfiguration($row, is_string($next) ? $next : null);
                $item['responsable_nombre'] = $responsibleNames[(int) ($row->responsable_usuario_id ?? 0)] ?? null;
                $items[] = $item;
            }
            $history = array_map(static fn(array $row): array => [
                'id' => (int) $row['id'], 'revision_no' => (int) $row['revision_no'],
                'periodicidad' => (string) $row['periodicidad'], 'vigencia_desde' => (string) $row['vigencia_desde'],
                'supersedes_id' => $row['supersedes_id'] === null ? null : (int) $row['supersedes_id'],
            ], $items);
            if (!self::validHistory($history)) return ['ok' => false, 'status' => 'history_invalid', 'items' => [], 'message' => 'El historial requiere revisión.'];
            return ['ok' => true, 'status' => 'ready', 'items' => $items, 'message' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'status' => 'unavailable', 'items' => [], 'message' => 'No fue posible consultar el historial de periodicidad.'];
        }
    }

    /** Direction retains its legacy path; Systems needs an explicit temporal grant and the same locality scope. */
    public static function authorizeConfiguration(?int $localityId = null, string $action = 'editar'): array
    {
        $user = \App\Core\Auth::user();
        if ($user === null || (int) ($user->id ?? 0) < 1) return ['allowed' => false, 'reason' => 'unauthenticated', 'workplaces' => []];
        if ((int) ($user->id_puesto ?? 0) === ChecadorAccessService::SYSTEMS_PUESTO_ID) {
            $scope = $action === 'leer'
                ? ChecadorAccessService::authorizeSystemsAdministrativeRead($localityId)
                : ChecadorAccessService::authorizeSystemsTechnicalCapability(
                    $localityId, ChecadorV2PermissionService::PERIOD_CONFIGURATION_EDIT
                );
            if (empty($scope['allowed'])) {
                return ['allowed' => false, 'reason' => (string) ($scope['reason'] ?? 'period_configuration_permission_denied'), 'workplaces' => []];
            }
            return ['allowed' => true, 'reason' => 'authorized_systems_period_configuration', 'user' => $user,
                'access' => $scope, 'workplaces' => is_array($scope['workplaces'] ?? null) ? $scope['workplaces'] : []];
        }
        if ((int) ($user->id_puesto ?? 0) !== self::OPERATIONS_DIRECTOR_POSITION) {
            return ['allowed' => false, 'reason' => 'period_configuration_permission_denied', 'workplaces' => []];
        }
        $scope = ChecadorAccessService::authorize($localityId);
        if (empty($scope['allowed'])) return ['allowed' => false, 'reason' => (string) ($scope['reason'] ?? 'checador_access_denied'), 'workplaces' => []];
        return ['allowed' => true, 'reason' => 'authorized', 'user' => $user, 'access' => $scope,
            'workplaces' => is_array($scope['workplaces'] ?? null) ? $scope['workplaces'] : []];
    }

    /** @return array<string,mixed> */
    private static function rowToConfiguration(object $row, ?string $effectiveTo): array
    {
        return [
            'id' => (int) ($row->id ?? 0), 'localidad_id' => (int) ($row->localidad_id ?? 0),
            'revision_no' => (int) ($row->revision_no ?? 0), 'periodicidad' => (string) ($row->periodicidad ?? ''),
            'vigencia_desde' => (string) ($row->vigencia_desde ?? ''), 'vigencia_hasta_exclusiva' => $effectiveTo,
            'supersedes_id' => $row->supersedes_id === null ? null : (int) $row->supersedes_id,
            'responsable_usuario_id' => (int) ($row->responsable_usuario_id ?? 0),
            'registrada_en_utc' => (string) ($row->registrada_en_utc ?? ''), 'motivo' => (string) ($row->motivo ?? ''),
        ];
    }

    /** @param list<array<string,mixed>> $history */
    private static function validHistory(array $history): bool
    {
        $previous = null;
        foreach ($history as $index => $row) {
            if (!in_array($row['periodicidad'] ?? null, [self::WEEKLY, self::FORTNIGHTLY], true)
                || self::parseDate((string) ($row['vigencia_desde'] ?? '')) === null
                || (int) ($row['revision_no'] ?? 0) !== $index + 1) return false;
            if ($index === 0) {
                if (($row['supersedes_id'] ?? null) !== null) return false;
            } elseif ($previous === null
                || (int) ($row['supersedes_id'] ?? 0) !== (int) $previous['id']
                || (string) $row['vigencia_desde'] <= (string) $previous['vigencia_desde']) return false;
            $previous = $row;
        }
        return true;
    }

    private static function isCompatibleTransitionBoundary(string $date): bool
    {
        $parsed = self::parseDate($date);
        return $parsed !== null && (int) $parsed->format('N') === 4
            && in_array((int) $parsed->format('j'), [1, 16], true);
    }

    private static function isCadenceBoundary(string $cadence, string $date): bool
    {
        $parsed = self::parseDate($date);
        if ($parsed === null) return false;
        return $cadence === self::WEEKLY
            ? (int) $parsed->format('N') === 4
            : in_array((int) $parsed->format('j'), [1, 16], true);
    }

    private static function previousDate(string $date): string
    {
        return (self::parseDate($date) ?? new DateTimeImmutable('1970-01-02'))->modify('-1 day')->format('Y-m-d');
    }

    private static function parseDate(string $date): ?DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) return null;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []) ? $parsed : null;
    }

    /** @return array{status:string,source:string,cadence:?string,revision_no:?int,effective_from:?string,effective_to_exclusive:?string,message:string} */
    private static function result(string $status, string $source, ?string $cadence, ?int $revision, ?string $from, ?string $to, string $message): array
    {
        return ['status' => $status, 'source' => $source, 'cadence' => $cadence, 'revision_no' => $revision,
            'effective_from' => $from, 'effective_to_exclusive' => $to, 'message' => $message];
    }
}
