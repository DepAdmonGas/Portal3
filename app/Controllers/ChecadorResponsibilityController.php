<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Breadcrumb;
use App\Core\CsrfToken;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\View;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorResponsibilityUiService;
use App\Services\ModuleStationService;

/**
 * Native Portal3 controller for Responsabilidades administrativas del Checador.
 *
 * Strictly reuses certified AUTH-02/AUTH-03 services and Portal3 ChecadorAccessService:
 * - Never implements a second authorization resolver.
 * - Never writes directly to responsibility tables (delegates 100% to PublicationService).
 * - Validates authentication, CSRF, locality scope, and INCIDENCE_CONFIGURE capability on the server.
 */
final class ChecadorResponsibilityController extends BaseController
{
    private const BASE_URL = '/departamento-operativo/recursos-humanos/checador/configuracion/responsabilidades';

    /**
     * Evaluate base authenticated access to the Checador Responsibilities workspace.
     *
     * @param callable():?object|null $userResolver
     * @param callable(?int):array<string,mixed>|null $accessResolver
     * @return array{allowed:bool,status:int,reason:string,user:?object,access:array<string,mixed>,workplaces:array<int,array<string,mixed>>}
     */
    public static function evaluateAccess(
        ?int $requestedWorkplaceId = null,
        ?callable $userResolver = null,
        ?callable $accessResolver = null
    ): array {
        $deny = static fn(int $status, string $reason): array => [
            'allowed' => false,
            'status' => $status,
            'reason' => $reason,
            'user' => null,
            'access' => [],
            'workplaces' => [],
        ];

        $user = $userResolver !== null ? $userResolver() : Auth::user();
        if ($user === null || (int) ($user->id ?? 0) < 1) {
            return $deny(401, 'unauthenticated');
        }

        $access = $accessResolver !== null
            ? $accessResolver($requestedWorkplaceId)
            : ChecadorAccessService::authorize($requestedWorkplaceId);

        if (empty($access['allowed'])) {
            $reason = is_string($access['reason'] ?? null) ? $access['reason'] : 'checador_access_denied';
            return $deny(403, $reason);
        }

        $workplaces = is_array($access['workplaces'] ?? null) ? $access['workplaces'] : [];
        if ($workplaces === []) {
            return $deny(403, 'empty_station_scope');
        }

        if ($requestedWorkplaceId !== null) {
            $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
            if (!in_array($requestedWorkplaceId, $authorizedIds, true)) {
                return $deny(403, 'requested_station_out_of_scope');
            }
        }

        return [
            'allowed' => true,
            'status' => 200,
            'reason' => 'ok',
            'user' => $user,
            'access' => $access,
            'workplaces' => $workplaces,
        ];
    }

    public function index(): void
    {
        $gate = self::evaluateAccess();
        if (!$gate['allowed']) {
            http_response_code($gate['status'] === 401 ? 401 : 403);
            View::renderPartial('errors/403');
            return;
        }

        $workplaces = $gate['workplaces'];
        $selectedWorkplaceId = $this->resolveSelectedWorkplaceId($workplaces);
        $selectedWorkplaceName = '';
        foreach ($workplaces as $wp) {
            if ((int) ($wp['id'] ?? 0) === $selectedWorkplaceId) {
                $selectedWorkplaceName = (string) ($wp['nombre'] ?? '');
                break;
            }
        }

        $user = $gate['user'];
        $uiService = new ChecadorResponsibilityUiService();
        $initialPayload = $selectedWorkplaceId !== null && $user !== null
            ? $uiService->loadWorkspace($user, $selectedWorkplaceId, $workplaces)
            : [
                'ok' => false,
                'state' => 'out_of_scope',
                'message' => 'Selecciona una localidad autorizada en el selector superior.',
            ];

        Breadcrumb::add('Home', '/home');
        Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
        Breadcrumb::add('Recursos Humanos', '/departamento-operativo/recursos-humanos');
        Breadcrumb::add('Checador', '/departamento-operativo/recursos-humanos/checador');
        Breadcrumb::add('Configuración', '/departamento-operativo/recursos-humanos/checador/configuracion');
        Breadcrumb::add('Responsabilidades administrativas', '');

        $cssPath = PUBLIC_PATH . '/assets/css/departamento-operativo/2-recursos-humanos/checador-responsibilities.css';
        $cssVersion = @filemtime($cssPath) ?: 1;
        $jsPath = PUBLIC_PATH . '/assets/js/departamento-operativo/2-recursos-humanos/checador.responsibilities.init.js';
        $jsVersion = @filemtime($jsPath) ?: 1;

        View::render(
            'departamento-operativo/2-recursos-humanos/checador/configuration-responsibilities',
            [
                'title' => 'Responsabilidades administrativas',
                'selectedWorkplaceId' => $selectedWorkplaceId,
                'selectedWorkplaceName' => $selectedWorkplaceName,
                'workplaces' => $workplaces,
                'initialPayload' => $initialPayload,
                'dataUrl' => self::BASE_URL . '/datos',
                'previewUrl' => self::BASE_URL . '/revisar',
                'publishUrl' => self::BASE_URL . '/publicar',
                'configurationUrl' => '/departamento-operativo/recursos-humanos/checador/configuracion',
                'csrfToken' => CsrfToken::token(),
                'moduleStationKey' => ChecadorAccessService::MODULE_KEY,
                'links' => [
                    asset('css/departamento-operativo/2-recursos-humanos/checador-responsibilities.css') . '?v=' . $cssVersion,
                ],
                'scripts' => [
                    asset('js/core/module-station-selector.js'),
                    asset('js/departamento-operativo/2-recursos-humanos/checador.responsibilities.init.js') . '?v=' . $jsVersion,
                ],
                'help' => false,
            ],
            'departamento-operativo'
        );
    }

    /**
     * Authenticated read-only JSON endpoint returning current responsibilities, policies, catalogs, and history.
     */
    public function data(): void
    {
        $payload = self::payload();
        if (!self::validCsrf($payload)) {
            JsonResponse::send([
                'ok' => false,
                'code' => 'csrf_invalid',
                'message' => 'La sesión del formulario venció. Actualiza la página e inténtalo de nuevo.',
            ], 419, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $workplaceId = self::resolveRequestedWorkplaceId($payload);
        if ($workplaceId === null) {
            JsonResponse::send([
                'ok' => false,
                'state' => 'out_of_scope',
                'code' => 'invalid_workplace',
                'message' => 'Selecciona una localidad válida dentro de tu alcance autorizado.',
            ], 422, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $gate = self::evaluateAccess($workplaceId);
        if (!$gate['allowed']) {
            JsonResponse::send([
                'ok' => false,
                'state' => 'out_of_scope',
                'code' => $gate['reason'],
                'message' => 'No tienes autorización para consultar las responsabilidades de esa localidad.',
            ], $gate['status'], ['Cache-Control' => 'private, no-store']);
            return;
        }

        ModuleStationService::setChecadorWorkplaceContext($workplaceId);
        $uiService = new ChecadorResponsibilityUiService();
        $result = $uiService->loadWorkspace($gate['user'], $workplaceId, $gate['workplaces']);

        $status = ($result['state'] ?? '') === 'load_error' ? 503 : 200;
        JsonResponse::send($result, $status, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Authenticated read-only server review endpoint before publication.
     */
    public function preview(): void
    {
        $payload = self::payload();
        if (!self::validCsrf($payload)) {
            JsonResponse::send([
                'ok' => false,
                'code' => 'csrf_invalid',
                'message' => 'La sesión del formulario venció. Actualiza la página e inténtalo de nuevo.',
            ], 419, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $workplaceId = self::resolveRequestedWorkplaceId($payload);
        if ($workplaceId === null) {
            JsonResponse::send([
                'ok' => false,
                'code' => 'invalid_workplace',
                'message' => 'Localidad no válida.',
            ], 422, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $gate = self::evaluateAccess($workplaceId);
        if (!$gate['allowed']) {
            JsonResponse::send([
                'ok' => false,
                'code' => $gate['reason'],
                'message' => 'No tienes autorización para configurar esta localidad.',
            ], $gate['status'], ['Cache-Control' => 'private, no-store']);
            return;
        }

        $uiService = new ChecadorResponsibilityUiService();
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $effectiveFromLocal = is_string($payload['effective_from_local'] ?? null) ? $payload['effective_from_local'] : '';
        $effectiveUntilLocal = is_string($payload['effective_until_local'] ?? null) ? $payload['effective_until_local'] : null;
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';
        $expectedVersion = self::nonNegativeInteger($payload['expected_version'] ?? null) ?? 0;

        $result = $uiService->buildReviewPreview(
            $gate['user'],
            $workplaceId,
            $rules,
            $effectiveFromLocal,
            $effectiveUntilLocal,
            $reason,
            $expectedVersion,
            $gate['workplaces']
        );

        $status = !empty($result['ok'])
            ? 200
            : (in_array((string) ($result['code'] ?? ''), ['out_of_scope', 'configuration_capability_denied'], true) ? 403 : 422);

        JsonResponse::send($result, $status, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Authenticated atomic publication endpoint delegating exclusively to AUTH-02D PublicationService.
     */
    public function publish(): void
    {
        $payload = self::payload();
        if (!self::validCsrf($payload)) {
            JsonResponse::send([
                'ok' => false,
                'code' => 'csrf_invalid',
                'message' => 'La sesión del formulario venció. Actualiza la página e inténtalo de nuevo.',
            ], 419, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $workplaceId = self::resolveRequestedWorkplaceId($payload);
        if ($workplaceId === null) {
            JsonResponse::send([
                'ok' => false,
                'code' => 'invalid_workplace',
                'message' => 'Localidad no válida.',
            ], 422, ['Cache-Control' => 'private, no-store']);
            return;
        }

        $gate = self::evaluateAccess($workplaceId);
        if (!$gate['allowed']) {
            JsonResponse::send([
                'ok' => false,
                'code' => $gate['reason'],
                'message' => 'No tienes autorización para publicar en esta localidad.',
            ], $gate['status'], ['Cache-Control' => 'private, no-store']);
            return;
        }

        $uiService = new ChecadorResponsibilityUiService();
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $effectiveFromLocal = is_string($payload['effective_from_local'] ?? null) ? $payload['effective_from_local'] : '';
        $effectiveUntilLocal = is_string($payload['effective_until_local'] ?? null) ? $payload['effective_until_local'] : null;
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';
        $expectedVersion = self::nonNegativeInteger($payload['expected_version'] ?? null) ?? 0;
        $idempotencyKey = is_string($payload['idempotency_key'] ?? null) ? $payload['idempotency_key'] : '';

        $result = $uiService->publishConfiguration(
            $gate['user'],
            $workplaceId,
            $rules,
            $effectiveFromLocal,
            $effectiveUntilLocal,
            $reason,
            $expectedVersion,
            $idempotencyKey,
            $gate['workplaces']
        );

        $status = (int) ($result['http_status'] ?? (!empty($result['ok']) ? 200 : 422));
        unset($result['http_status']);

        if (!empty($result['ok'])) {
            $result['workspace'] = $uiService->loadWorkspace($gate['user'], $workplaceId, $gate['workplaces']);
        }

        JsonResponse::send($result, $status, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @param array<int,array<string,mixed>> $workplaces
     */
    private function resolveSelectedWorkplaceId(array $workplaces): ?int
    {
        $authorizedIds = array_map('intval', array_column($workplaces, 'id'));
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        $contextId = self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
        if ($contextId !== null && in_array($contextId, $authorizedIds, true)) {
            return $contextId;
        }
        if ($workplaces !== []) {
            $firstId = (int) ($workplaces[0]['id'] ?? 0);
            if ($firstId > 0) {
                ModuleStationService::setChecadorWorkplaceContext($firstId);
                return $firstId;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function resolveRequestedWorkplaceId(array $payload): ?int
    {
        $explicit = self::positiveInteger($payload['workplace_id'] ?? null);
        if ($explicit !== null) {
            return $explicit;
        }
        $context = ModuleStationService::getContext(ChecadorAccessService::MODULE_KEY);
        return self::positiveInteger($context['id_depto'] ?? $context['id_estacion'] ?? null);
    }

    /** @return array<string,mixed> */
    private static function payload(): array
    {
        $json = Request::json();
        return $json !== [] ? $json : Request::all();
    }

    /** @param array<string,mixed> $payload */
    private static function validCsrf(array $payload): bool
    {
        $token = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['_csrf_token'] ?? ''));
        return $token !== '' && CsrfToken::validate($token);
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
