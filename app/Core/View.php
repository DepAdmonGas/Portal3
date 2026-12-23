<?php

namespace App\Core;

use App\Core\Auth;
use App\Models\Estacion;
use App\Core\Session;
use App\Services\CalendarioService;
use App\Services\MultiestacionService;
use App\Services\SolicitudesFirmaDoService;
use App\Services\ModuleStationService;
use App\Controllers\DocumentoController;

class View
{
    protected static function globals(): array
    {

        $authenticatedUser = Auth::user();
        $profilePhotoUrl = \App\Services\PerfilFotoService::url($authenticatedUser);
        $portalIdentity = self::identityFor($authenticatedUser, $profilePhotoUrl);

        $filtro_usuario = Session::get('usuario') ?? null;

        // Obtener listado de estaciones
        $estaciones = [];

        $allowedStations = MultiestacionService::getAllowedStations(Auth::user());
        if ($allowedStations !== null) {
            $estaciones = Estacion::whereIn('id', $allowedStations)
                ->orderBy('numlista', 'ASC')
                ->get();
        } elseif (($filtro_usuario['multiestacion'] ?? false)) {
            $estaciones = Estacion::where('numlista', '<=', 8)
                ->orderBy('numlista', 'ASC')
                ->get();
        }

        $DOC_SGM = '';
        $DOC_MPSGM = '';

        if ($filtro_usuario) {

            $DOC_SGM = DocumentoController::validaDocumento(
                'Sistema de Gestion de Medicion',
                $filtro_usuario['id_estacion']
            );

            $DOC_MPSGM = DocumentoController::validaDocumento(
                'Manual de procedimientos del Sistema de Gestión de Medición',
                $filtro_usuario['id_estacion']
            );
        }

        $solicitudesFirmaAutorizado = SolicitudesFirmaDoService::autorizado();
        $solicitudesFirmaPendientes = $solicitudesFirmaAutorizado
            ? SolicitudesFirmaDoService::contarParaUsuarioActual()
            : 0;

        return [
            'title'           => 'Portal3',
            'user'            => $authenticatedUser,
            'portalIdentity'  => $portalIdentity,
            'foto_perfil_url' => $profilePhotoUrl,
            'filtro_usuario'  => $filtro_usuario,
            'estaciones'      => $estaciones,
            'pendientes'     => CalendarioService::pendientes(),
            'doc_sgm' => $DOC_SGM,
            'doc_mpsgm' => $DOC_MPSGM,
            'solicitudesFirmaAutorizado' => $solicitudesFirmaAutorizado,
            'solicitudesFirmaPendientes' => $solicitudesFirmaPendientes,
        ];
    }

    /**
     * Build the shared presentation identity exclusively from the authenticated Usuario model.
     * This is presentation data, not an authorization decision.
     *
     * @return array{id:?int,full_name:string,position_name:string,email:string,avatar_url:string,state:string}
     */
    private static function identityFor(?\App\Models\Usuario $user, string $avatarUrl): array
    {
        $userId = $user !== null && (int) $user->id > 0 ? (int) $user->id : null;
        $name = trim((string) ($user?->nombre ?? ''));
        $position = trim((string) ($user?->puesto?->tipo_puesto ?? ''));
        $email = trim((string) ($user?->email ?? ''));

        return [
            'id' => $userId,
            'full_name' => $name,
            'position_name' => $position,
            'email' => $email,
            'avatar_url' => trim($avatarUrl),
            'state' => $userId === null ? 'unavailable' : 'authenticated',
        ];
    }

    /** Render a page template in its own scope so its local variables cannot replace layout data. */
    private static function renderTemplateContent(string $viewPath, array $viewData, string $moduleStationSelector): string
    {
        $viewData['moduleStationSelector'] = $moduleStationSelector;
        $render = static function () use ($viewPath, $viewData): void {
            extract($viewData, EXTR_SKIP);
            require $viewPath;
        };

        ob_start();
        try {
            $render();
            return (string) ob_get_clean();
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }
    }

    /**
     * Keep the shared layout identity canonical while allowing controllers to supply page data.
     *
     * @param array<string,mixed> $globalData
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function layoutData(array $globalData, array $data, string $moduleStationSelector): array
    {
        $layoutData = array_merge($globalData, $data);
        $layoutData['user'] = $globalData['user'] ?? null;
        $layoutData['portalIdentity'] = $globalData['portalIdentity'] ?? [];
        $layoutData['foto_perfil_url'] = $globalData['foto_perfil_url'] ?? '';
        $layoutData['moduleStationSelector'] = $moduleStationSelector;

        return $layoutData;
    }

    public static function render(string $view, array $data = [], string $layout = 'main'): void
    {

        // Keep the authenticated identity separate from page-specific view data.
        $globalData = self::globals();
        $viewData = array_merge($globalData, $data);

        if ($layout === 'sgm') {
            $contextoSgm = ModuleStationService::getContext('sgm');
            $idEstacionSgm = (int) ($viewData['estacionId'] ?? $contextoSgm['id_estacion'] ?? 0);

            $viewData['doc_sgm'] = DocumentoController::validaDocumento(
                'Sistema de Gestion de Medicion',
                $idEstacionSgm
            );
            $viewData['doc_mpsgm'] = DocumentoController::validaDocumento(
                'Manual de procedimientos del Sistema de Gestión de Medición',
                $idEstacionSgm
            );
        }

        $viewPath   = __DIR__ . "/../Views/{$view}.php";
        $layoutPath = __DIR__ . "/../Views/layouts/{$layout}.php";

        $moduleStationSelector = '';
        $content = '';

        // Obtiene la clave del módulo enviada por el controlador (si existe).
        $moduleKey = $viewData['moduleStationKey'] ?? null;

        // Si la vista pertenece a un módulo con selector de estación/departamento.
        if ($moduleKey) {

            // Obtiene la información de pendientes del módulo.
            $viewData['pendientesData'] = $viewData['pendientesData'] ?? [];
            $pendientesData = $viewData['pendientesData'];

            // Indica si el selector de estación debe ocultarse.
            $ocultarSelector = !empty($viewData['ocultarSelectorEstacion']);

            // Texto opcional del badge (por ejemplo, la estación o
            // departamento del ticket que se está viendo).
            $nombreBadge = (string)($viewData['nombreBadgeEstacion'] ?? '');

            // Genera el HTML del selector y valida si el módulo está disponible.
            $placeholder = $viewData['moduleStationPlaceholder'] ?? null;
            $stationLabelOverrides = $viewData['moduleStationLabelOverrides'] ?? [];
            $extraDepartments = $viewData['moduleStationExtraDepartments'] ?? [];
            $forceSelector = !empty($viewData['moduleStationForceSelector']);
            $requireExplicitSelection = !empty($viewData['moduleStationRequireExplicitSelection']);
            $html = ModuleStationService::render(
                $moduleKey,
                $pendientesData,
                !$ocultarSelector,
                $nombreBadge,
                $placeholder,
                $stationLabelOverrides,
                $extraDepartments,
                $forceSelector,
                $requireExplicitSelection
            );

            // Si el módulo está bloqueado (Para id_gas = 8), solo muestra el mensaje de bloqueo.
            if (ModuleStationService::$isBlocked) {
                $content = $html;
            } else {

                // Guarda el selector para mostrarlo en el layout y carga la vista.
                $moduleStationSelector = $html;
                $content = self::renderTemplateContent($viewPath, $viewData, $moduleStationSelector);
            }
        } else {

            // Si la vista no utiliza el sistema de multiestacion, se carga normalmente.
            $content = self::renderTemplateContent($viewPath, $viewData, $moduleStationSelector);
        }

        // The layout always receives the authenticated account, never a page-local or
        // controller-supplied target user. Page templates render in an isolated scope.
        $user = $globalData['user'] ?? null;
        $portalIdentity = $globalData['portalIdentity'] ?? [];
        $foto_perfil_url = $globalData['foto_perfil_url'] ?? '';
        $layoutData = self::layoutData($globalData, $data, $moduleStationSelector);
        extract($layoutData, EXTR_SKIP);

        require $layoutPath;
    }

    public static function renderPartial(string $view, array $data = []): void
    {
        extract($data, EXTR_SKIP);
        $viewPath = __DIR__ . "/../Views/{$view}.php";
        if (!file_exists($viewPath)) {
            http_response_code(404);
            return;
        }
        require $viewPath;
    }
}
