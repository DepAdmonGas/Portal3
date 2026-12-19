<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorIntegralExcelExporter;
use App\Services\ChecadorIntegralReportSqlReadService;
use App\Services\ChecadorPayrollComparisonReadService;
use App\Services\ModuleStationService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Dedicated strictly read-only controller for REP-01 (Integral Reports in hours + 7-sheet XLSX)
 * and NOM-01 (Payroll & Attendance Consolidation + Payroll XLSX).
 */
final class ChecadorReportController
{
    /**
     * POST /departamento-operativo/recursos-humanos/checador/reporte/integral/datos
     * JSON preview for REP-01 integral report (weekly Thu–Wed, fortnightly 1-15/16-end, monthly, custom).
     */
    public function integralData(): void
    {
        $payload = self::readPayload();
        $user = self::requireAuthenticatedCsrf($payload, true);
        if ($user === null) {
            return;
        }

        $localityId = self::resolveLocalityFromRequest($payload);
        $access = $localityId !== null ? ChecadorAccessService::authorize($localityId) : ['allowed' => false, 'reason' => 'station_required'];
        if (empty($access['allowed']) || $localityId === null) {
            JsonResponse::send(['ok' => false, 'error' => 'forbidden', 'message' => 'No tienes autorización para consultar la estación seleccionada.'], 403, self::noStoreHeaders());
            return;
        }

        $workplaceName = self::workplaceNameFromAccess($access, $localityId);
        $workerId = self::parseOptionalPositiveInt($payload['worker_id'] ?? null);
        if (array_key_exists('worker_id', $payload) && trim((string) ($payload['worker_id'] ?? '')) !== '' && $workerId === null) {
            JsonResponse::send(['ok' => false, 'error' => 'invalid_worker', 'message' => 'El colaborador seleccionado no es válido.'], 400, self::noStoreHeaders());
            return;
        }
        if ($workerId !== null && !self::workerBelongsToLocalityScope($workerId, $localityId)) {
            JsonResponse::send(['ok' => false, 'error' => 'worker_out_of_scope', 'message' => 'El colaborador seleccionado no pertenece al alcance de la estación autorizada.'], 403, self::noStoreHeaders());
            return;
        }

        $service = new ChecadorIntegralReportSqlReadService();
        $period = $service->resolvePeriod($localityId, $payload);
        if ($period === null) {
            JsonResponse::send(['ok' => false, 'error' => 'invalid_period', 'message' => 'El periodo seleccionado no es válido o excede el máximo de 31 días.'], 400, self::noStoreHeaders());
            return;
        }

        $result = $service->buildIntegralDataset($localityId, $period, [
            'worker_id' => $workerId,
            'workplace_name' => $workplaceName,
            'actor_name' => self::actorDisplayName($user),
            'include_payroll_references' => false,
        ]);

        if (empty($result['ok'])) {
            $status = ($result['error'] ?? '') === 'result_limit_exceeded' ? 422 : 500;
            JsonResponse::send($result, $status, self::noStoreHeaders());
            return;
        }

        $data = $result['data'];
        // Limit raw punches preview payload in JSON while preserving full count (XLSX exports all up to safe cap)
        $data['raw_punches_preview'] = array_slice($data['raw_punches_rows'], 0, 200);
        unset($data['raw_punches_rows']);
        $data['can_download'] = !empty($access['descargar']);

        JsonResponse::send(['ok' => true, 'data' => $data], 200, self::noStoreHeaders());
    }

    /**
     * POST /departamento-operativo/recursos-humanos/checador/reporte/exportar-xlsx
     * Streams the 7-sheet REP-01C Integral Report XLSX file.
     */
    public function exportIntegralXlsx(): void
    {
        $payload = self::readPayload();
        $user = self::requireAuthenticatedCsrf($payload, false);
        if ($user === null) {
            return;
        }

        $localityId = self::resolveLocalityFromRequest($payload);
        $access = $localityId !== null ? ChecadorAccessService::authorize($localityId) : ['allowed' => false, 'reason' => 'station_required'];
        if (empty($access['allowed']) || $localityId === null || empty($access['descargar'])) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'No cuentas con permiso de descarga autorizado para esta estación.';
            return;
        }

        $workplaceName = self::workplaceNameFromAccess($access, $localityId);
        $workerId = self::parseOptionalPositiveInt($payload['worker_id'] ?? null);
        if ($workerId !== null && !self::workerBelongsToLocalityScope($workerId, $localityId)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'El colaborador solicitado está fuera del alcance autorizado.';
            return;
        }

        $service = new ChecadorIntegralReportSqlReadService();
        $period = $service->resolvePeriod($localityId, $payload);
        if ($period === null) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Periodo no válido o superior a 31 días.';
            return;
        }

        $result = $service->buildIntegralDataset($localityId, $period, [
            'worker_id' => $workerId,
            'workplace_name' => $workplaceName,
            'actor_name' => self::actorDisplayName($user),
            'include_payroll_references' => false,
        ]);

        if (empty($result['ok'])) {
            http_response_code(($result['error'] ?? '') === 'result_limit_exceeded' ? 422 : 500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo (string) ($result['message'] ?? 'No fue posible generar el archivo Excel.');
            return;
        }

        $format = strtolower(trim((string) ($payload['format'] ?? 'corporate')));
        $isTechnical = $format === 'technical';
        $spreadsheet = $isTechnical
            ? ChecadorIntegralExcelExporter::buildIntegralWorkbook($result['data'])
            : ChecadorIntegralExcelExporter::buildCorporateIntegralWorkbook($result['data']);
        $bytes = ChecadorIntegralExcelExporter::toBinary($spreadsheet);
        $slug = self::safeFilenameSlug($workplaceName);
        $filename = $isTechnical
            ? sprintf('reporte_tecnico_asistencia_%s_%s_a_%s.xlsx', $slug, $period['start_date'], $period['end_date'])
            : sprintf('reporte_asistencia_%s_%s_a_%s.xlsx', $slug, $period['start_date'], $period['end_date']);
        self::sendXlsxDownload($bytes, $filename);
    }

    /**
     * POST /departamento-operativo/recursos-humanos/checador/comparacion-nomina/consolidado
     * JSON consolidated dataset for NOM-01 (automatic station payroll periodicity + double ACL).
     */
    public function payrollConsolidatedData(): void
    {
        $payload = self::readPayload();
        $user = self::requireAuthenticatedCsrf($payload, true);
        if ($user === null) {
            return;
        }

        $localityId = self::resolveLocalityFromRequest($payload);
        $payrollAuth = (new ChecadorPayrollComparisonReadService())->authorization($localityId);
        if (empty($payrollAuth['allowed']) || $localityId === null) {
            JsonResponse::send(['ok' => false, 'error' => 'forbidden', 'message' => 'No se pudo autorizar la consulta simultáneamente para Checador y Nómina.'], 403, self::noStoreHeaders());
            return;
        }

        $checadorAccess = ChecadorAccessService::authorize($localityId);
        $workplaceName = self::workplaceNameFromAccess($payrollAuth, $localityId);
        $workerId = self::parseOptionalPositiveInt($payload['worker_id'] ?? null);
        if ($workerId !== null && !self::workerBelongsToLocalityScope($workerId, $localityId)) {
            JsonResponse::send(['ok' => false, 'error' => 'worker_out_of_scope', 'message' => 'El colaborador seleccionado no pertenece al alcance autorizado.'], 403, self::noStoreHeaders());
            return;
        }

        $service = new ChecadorIntegralReportSqlReadService();
        // NOM-01 always resolves automatic payroll periodicity for the station
        $periodParams = array_merge($payload, ['mode' => 'auto_payroll']);
        $period = $service->resolvePeriod($localityId, $periodParams);
        if ($period === null) {
            JsonResponse::send(['ok' => false, 'error' => 'invalid_period', 'message' => 'No fue posible resolver el periodo de nómina para esta estación.'], 400, self::noStoreHeaders());
            return;
        }

        $result = $service->buildIntegralDataset($localityId, $period, [
            'worker_id' => $workerId,
            'workplace_name' => $workplaceName,
            'actor_name' => self::actorDisplayName($user),
            'include_payroll_references' => true,
        ]);

        if (empty($result['ok'])) {
            $status = ($result['error'] ?? '') === 'result_limit_exceeded' ? 422 : 500;
            JsonResponse::send($result, $status, self::noStoreHeaders());
            return;
        }

        $data = $result['data'];
        unset($data['raw_punches_rows']);
        $data['can_download'] = !empty($checadorAccess['descargar']);

        JsonResponse::send(['ok' => true, 'data' => $data], 200, self::noStoreHeaders());
    }

    /**
     * POST /departamento-operativo/recursos-humanos/checador/comparacion-nomina/exportar-xlsx
     * Streams the NOM-01 Payroll Consolidation XLSX (enforces double ACL + download permission).
     */
    public function exportPayrollXlsx(): void
    {
        $payload = self::readPayload();
        $user = self::requireAuthenticatedCsrf($payload, false);
        if ($user === null) {
            return;
        }

        $localityId = self::resolveLocalityFromRequest($payload);
        $payrollAuth = (new ChecadorPayrollComparisonReadService())->authorization($localityId);
        $checadorAccess = $localityId !== null ? ChecadorAccessService::authorize($localityId) : ['allowed' => false];
        if (empty($payrollAuth['allowed']) || $localityId === null || empty($checadorAccess['descargar'])) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'No cuentas con autorización de Checador, Nómina y descarga para esta estación.';
            return;
        }

        $workplaceName = self::workplaceNameFromAccess($payrollAuth, $localityId);
        $workerId = self::parseOptionalPositiveInt($payload['worker_id'] ?? null);
        if ($workerId !== null && !self::workerBelongsToLocalityScope($workerId, $localityId)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'El colaborador solicitado está fuera del alcance autorizado.';
            return;
        }

        $service = new ChecadorIntegralReportSqlReadService();
        $period = $service->resolvePeriod($localityId, array_merge($payload, ['mode' => 'auto_payroll']));
        if ($period === null) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'No fue posible resolver el periodo de nómina solicitado.';
            return;
        }

        $result = $service->buildIntegralDataset($localityId, $period, [
            'worker_id' => $workerId,
            'workplace_name' => $workplaceName,
            'actor_name' => self::actorDisplayName($user),
            'include_payroll_references' => true,
        ]);

        if (empty($result['ok'])) {
            http_response_code(($result['error'] ?? '') === 'result_limit_exceeded' ? 422 : 500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo (string) ($result['message'] ?? 'No fue posible generar el Excel para Nómina.');
            return;
        }

        $format = strtolower(trim((string) ($payload['format'] ?? 'corporate')));
        $isTechnical = $format === 'technical';
        $spreadsheet = $isTechnical
            ? ChecadorIntegralExcelExporter::buildTechnicalPayrollWorkbook($result['data'])
            : ChecadorIntegralExcelExporter::buildPayrollWorkbook($result['data']);
        $bytes = ChecadorIntegralExcelExporter::toBinary($spreadsheet);
        $slug = self::safeFilenameSlug($workplaceName);
        $pTag = ($period['period_type'] ?? '') === 'week' ? 'sem' : 'qna';
        $filename = $isTechnical
            ? sprintf('nomina_asistencia_tecnico_%s_%s%d_%d.xlsx', $slug, $pTag, (int) ($period['number'] ?? 0), (int) ($period['year'] ?? 0))
            : sprintf('nomina_asistencia_%s_%s%d_%d.xlsx', $slug, $pTag, (int) ($period['number'] ?? 0), (int) ($period['year'] ?? 0));
        self::sendXlsxDownload($bytes, $filename);
    }

    /** @return array<string,mixed> */
    private static function readPayload(): array
    {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '' && str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return Request::all();
    }

    /** @param array<string,mixed> $payload */
    private static function requireAuthenticatedCsrf(array $payload, bool $asJson): ?object
    {
        if (!Auth::check() || Auth::user() === null) {
            if ($asJson) {
                JsonResponse::send(['ok' => false, 'error' => 'unauthenticated', 'message' => 'Tu sesión expiró. Inicia sesión nuevamente.'], 401, self::noStoreHeaders());
            } else {
                http_response_code(401);
                header('Content-Type: text/plain; charset=UTF-8');
                echo 'Sesión no autenticada.';
            }
            return null;
        }
        $csrf = trim((string) ($payload['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!CsrfToken::validate($csrf)) {
            if ($asJson) {
                JsonResponse::send(['ok' => false, 'error' => 'csrf_invalid', 'message' => 'Token de seguridad expirado. Recarga la página e inténtalo de nuevo.'], 403, self::noStoreHeaders());
            } else {
                http_response_code(403);
                header('Content-Type: text/plain; charset=UTF-8');
                echo 'Token CSRF inválido.';
            }
            return null;
        }
        return Auth::user();
    }

    /** @param array<string,mixed> $payload */
    private static function resolveLocalityFromRequest(array $payload): ?int
    {
        $explicit = self::parseOptionalPositiveInt($payload['workplace_id'] ?? null);
        if ($explicit !== null) {
            return $explicit;
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        return self::parseOptionalPositiveInt($context['id_depto'] ?? $context['id_estacion'] ?? null);
    }

    /** @param array<string,mixed> $access */
    private static function workplaceNameFromAccess(array $access, int $localityId): string
    {
        foreach ($access['workplaces'] ?? [] as $wp) {
            if ((int) ($wp['id'] ?? 0) === $localityId) {
                return trim((string) ($wp['nombre'] ?? 'Estación autorizada'));
            }
        }
        return 'Estación autorizada';
    }

    private static function parseOptionalPositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]*\z/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }

    /** Confirm worker belongs to the authorized locality (adscription, coverage, journey, or incidence). */
    private static function workerBelongsToLocalityScope(int $workerId, int $localityId): bool
    {
        try {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if ($schema->hasTable('op_rh_personal')
                && $c->table('op_rh_personal')->where('id', $workerId)->where('id_estacion', $localityId)->exists()) {
                return true;
            }
            if ($schema->hasTable('op_rh_v2_jornadas_programadas')
                && $c->table('op_rh_v2_jornadas_programadas')->where('id_personal', $workerId)->where('id_estacion', $localityId)->exists()) {
                return true;
            }
            if ($schema->hasTable('op_rh_v2_worker_workplace_coverage_versions')
                && $c->table('op_rh_v2_worker_workplace_coverage_versions')->where('id_personal', $workerId)->where('id_estacion', $localityId)->exists()) {
                return true;
            }
            if ($schema->hasTable('op_rh_v2_incidencias_maestro')
                && $c->table('op_rh_v2_incidencias_maestro')->where('id_personal', $workerId)->where('id_localidad', $localityId)->exists()) {
                return true;
            }
            return false;
        } catch (Throwable) {
            return false;
        }
    }

    private static function actorDisplayName(object $user): string
    {
        $name = trim((string) ($user->nombre ?? ''));
        if ($name !== '') {
            return $name;
        }
        $uname = trim((string) ($user->usuario ?? ''));
        return $uname !== '' ? $uname : 'Usuario autorizado';
    }

    private static function safeFilenameSlug(string $text): string
    {
        $slug = preg_replace('/[^a-zA-Z0-9]+/', '_', strtolower($text)) ?? 'estacion';
        $slug = trim($slug, '_');
        return $slug !== '' ? substr($slug, 0, 40) : 'estacion';
    }

    private static function sendXlsxDownload(string $bytes, string $filename): void
    {
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
    }

    /** @return array<string,string> */
    private static function noStoreHeaders(): array
    {
        return [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
    }
}
