<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\View;
use App\Services\ChecadorPayrollPeriodConfigurationService;
use App\Services\ChecadorPayrollPeriodService;
use DateTimeImmutable;
use DateTimeZone;

/** Period configuration UI; read and write recheck the effective Checador locality scope. */
final class ChecadorPayrollPeriodConfigurationController extends BaseController
{
    private const BASE = '/departamento-operativo/recursos-humanos/checador/configuracion-periodos';

    public function index(): void
    {
        $authorization = ChecadorPayrollPeriodConfigurationService::authorizeConfiguration(null, 'leer');
        if (empty($authorization['allowed'])) {
            http_response_code(($authorization['reason'] ?? '') === 'unauthenticated' ? 401 : 403);
            View::renderPartial('errors/403');
            return;
        }

        $today = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
        $availability = ChecadorPayrollPeriodConfigurationService::tableAvailability();
        $items = [];
        foreach ($authorization['workplaces'] as $workplace) {
            $localityId = (int) ($workplace['id'] ?? 0);
            $name = trim((string) ($workplace['nombre'] ?? ''));
            if ($localityId < 1 || $name === '') continue;
            $configuration = ChecadorPayrollPeriodConfigurationService::resolveForDate($localityId, $today);
            $history = ChecadorPayrollPeriodConfigurationService::historyForLocality($localityId);
            $versions = $history['items'] ?? [];
            $latest = $versions === [] ? null : $versions[count($versions) - 1];
            $cadence = (string) ($configuration['cadence'] ?? '');
            $nextCompatible = $cadence !== ''
                ? ChecadorPayrollPeriodService::nextCompatibleTransitionDate($today)
                : null;
            $items[] = [
                'locality_id' => $localityId,
                'name' => $name,
                'status' => (string) ($configuration['status'] ?? 'unavailable'),
                'source' => (string) ($configuration['source'] ?? 'none'),
                'cadence' => $cadence,
                'revision_no' => (int) ($latest['revision_no'] ?? 0),
                'effective_from' => (string) ($configuration['effective_from'] ?? ''),
                'effective_to_exclusive' => (string) ($configuration['effective_to_exclusive'] ?? ''),
                'next_compatible_date' => $nextCompatible ?? '',
                'can_edit' => !empty(ChecadorPayrollPeriodConfigurationService::authorizeConfiguration($localityId)['allowed']),
                'history_status' => (string) ($history['status'] ?? 'unavailable'),
            ];
        }
        usort($items, static fn(array $left, array $right): int => strnatcasecmp($left['name'], $right['name']));

        Breadcrumb::add('Home', '/home');
        $roleLabel = (int) (Auth::user()?->id_puesto ?? 0) === 25 ? 'Departamento Sistemas' : 'Dirección de Operaciones';
        Breadcrumb::add($roleLabel, '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');
        Breadcrumb::add('Periodos laborales', '');
        View::render(
            'departamento-operativo/2-recursos-humanos/checador/payroll-period-configuration',
            [
                'title' => 'Configuración de periodos',
                'roleLabel' => $roleLabel,
                'items' => $items,
                'todayLocal' => $today,
                'schemaAvailability' => $availability,
                'csrfToken' => CsrfToken::token(),
                'saveUrl' => self::BASE . '/guardar',
                'historyUrl' => self::BASE . '/historial',
                'moduleStationKey' => 'checador',
                'links' => [],
                'scripts' => [
                    '/assets/js/departamento-operativo/2-recursos-humanos/checador.period-configuration.init.js',
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    public function save(): void
    {
        $payload = self::payload();
        $localityId = self::positiveInteger($payload['locality_id'] ?? null);
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? ''));
        if ($csrf === '' || !CsrfToken::validate($csrf)) {
            JsonResponse::send(['success' => false, 'code' => 'csrf_invalid', 'message' => 'La sesión del formulario venció. Actualiza la página.'], 419, ['Cache-Control' => 'private, no-store']);
        }
        if ($localityId === null) JsonResponse::send(['success' => false, 'code' => 'invalid_locality', 'message' => 'Selecciona una localidad válida.'], 422, ['Cache-Control' => 'private, no-store']);

        $authorization = ChecadorPayrollPeriodConfigurationService::authorizeConfiguration($localityId);
        if (empty($authorization['allowed'])) {
            JsonResponse::send(['success' => false, 'code' => 'locality_out_of_scope', 'message' => 'No tienes autorización para configurar esa localidad.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $actor = $authorization['user'] ?? Auth::user();
        if ($actor === null || (int) ($actor->id ?? 0) < 1) {
            JsonResponse::send(['success' => false, 'code' => 'period_configuration_permission_denied', 'message' => 'No tienes permiso para configurar periodos.'], 403, ['Cache-Control' => 'private, no-store']);
        }

        $result = ChecadorPayrollPeriodConfigurationService::appendConfiguration(
            $localityId,
            is_string($payload['periodicity'] ?? null) ? $payload['periodicity'] : '',
            is_string($payload['effective_from'] ?? null) ? $payload['effective_from'] : '',
            is_string($payload['reason'] ?? null) ? $payload['reason'] : '',
            is_string($payload['idempotency_key'] ?? null) ? $payload['idempotency_key'] : '',
            self::nonNegativeInteger($payload['expected_revision'] ?? null) ?? -1,
            (int) $actor->id
        );
        if (empty($result['ok'])) {
            $status = match ($result['error'] ?? '') {
                'stale_revision', 'idempotency_conflict', 'retroactive_configuration', 'incompatible_transition' => 409,
                'migration_required', 'period_configuration_write_unavailable' => 503,
                default => 422,
            };
            JsonResponse::send(['success' => false, 'code' => $result['error'] ?? 'save_failed', 'message' => $result['message'] ?? 'No se confirmó la configuración.'], $status, ['Cache-Control' => 'private, no-store']);
        }
        JsonResponse::send(['success' => true, 'message' => $result['message'] ?? 'Periodicidad guardada.', 'configuration' => $result['configuration'] ?? []], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function history(): void
    {
        $payload = self::payload();
        $localityId = self::positiveInteger($payload['locality_id'] ?? null);
        $csrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? ''));
        if ($csrf === '' || !CsrfToken::validate($csrf)) {
            JsonResponse::send(['success' => false, 'code' => 'csrf_invalid', 'message' => 'La sesión venció. Actualiza la página.'], 419, ['Cache-Control' => 'private, no-store']);
        }
        if ($localityId === null || empty(ChecadorPayrollPeriodConfigurationService::authorizeConfiguration($localityId, 'leer')['allowed'])) {
            JsonResponse::send(['success' => false, 'code' => 'locality_out_of_scope', 'message' => 'No tienes autorización para consultar esa localidad.'], 403, ['Cache-Control' => 'private, no-store']);
        }
        $history = ChecadorPayrollPeriodConfigurationService::historyForLocality($localityId);
        if (empty($history['ok'])) {
            JsonResponse::send(['success' => false, 'code' => $history['status'] ?? 'history_unavailable', 'message' => $history['message'] ?? 'No fue posible consultar el historial.'], 503, ['Cache-Control' => 'private, no-store']);
        }
        JsonResponse::send(['success' => true, 'status' => $history['status'], 'items' => $history['items'], 'message' => $history['message']], 200, ['Cache-Control' => 'private, no-store']);
    }

    private static function payload(): array
    {
        $json = Request::json();
        return $json !== [] ? $json : Request::all();
    }

    private static function positiveInteger(mixed $value): ?int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? null : (int) $parsed;
    }

    private static function nonNegativeInteger(mixed $value): ?int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? null : (int) $parsed;
    }
}
