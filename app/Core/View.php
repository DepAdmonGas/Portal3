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
            'user'            => Auth::user(),
            'foto_perfil_url' => \App\Services\PerfilFotoService::url(Auth::user()),
            'filtro_usuario'  => $filtro_usuario,
            'estaciones'      => $estaciones,
            'pendientes'     => CalendarioService::pendientes(),
            'doc_sgm' => $DOC_SGM,
            'doc_mpsgm' => $DOC_MPSGM,
            'solicitudesFirmaAutorizado' => $solicitudesFirmaAutorizado,
            'solicitudesFirmaPendientes' => $solicitudesFirmaPendientes,
        ];
    }

    public static function render(string $view, array $data = [], string $layout = 'main'): void
    {

        // Variables globales + datos de la vista

        $viewData = array_merge(self::globals(), $data);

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

        extract($viewData, EXTR_SKIP);

        $viewPath   = __DIR__ . "/../Views/{$view}.php";
        $layoutPath = __DIR__ . "/../Views/layouts/{$layout}.php";

        $moduleStationSelector = '';

        ob_start();

        // Obtiene la clave del módulo enviada por el controlador (si existe).
        $moduleKey = $viewData['moduleStationKey'] ?? null;

        // Si la vista pertenece a un módulo con selector de estación/departamento.
        if ($moduleKey) {

            // Obtiene la información de pendientes del módulo.
            $pendientesData = $viewData['pendientesData'] ?? [];

            // Indica si el selector de estación debe ocultarse.
            $ocultarSelector = !empty($viewData['ocultarSelectorEstacion']);

            // Texto opcional del badge (por ejemplo, la estación o
            // departamento del ticket que se está viendo).
            $nombreBadge = (string)($viewData['nombreBadgeEstacion'] ?? '');

            // Genera el HTML del selector y valida si el módulo está disponible.
            $placeholder = $viewData['moduleStationPlaceholder'] ?? null;
            $stationLabelOverrides = $viewData['moduleStationLabelOverrides'] ?? [];
            $extraDepartments = $viewData['moduleStationExtraDepartments'] ?? [];
            $html = ModuleStationService::render(
                $moduleKey,
                $pendientesData,
                !$ocultarSelector,
                $nombreBadge,
                $placeholder,
                $stationLabelOverrides,
                $extraDepartments
            );

            // Si el módulo está bloqueado (Para id_gas = 8), solo muestra el mensaje de bloqueo.
            if (ModuleStationService::$isBlocked) {
                echo $html;
            } else {

                // Guarda el selector para mostrarlo en el layout y carga la vista.
                $moduleStationSelector = $html;
                require $viewPath;
            }
        } else {

            // Si la vista no utiliza el sistema de multiestacion, se carga normalmente.
            require $viewPath;
        }

        $content = ob_get_clean();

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
