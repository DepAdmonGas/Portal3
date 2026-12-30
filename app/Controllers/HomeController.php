<?php

namespace App\Controllers;

use App\Core\View;
use App\Core\Session;
use App\Core\Auth;
use App\Services\ModuleStationService;
use App\Services\SolicitudGafetesService;
use App\Services\SolicitudTarjetasService;
use App\Services\SoporteEstacionesService;
use App\Services\SoporteActividadesService;
use App\Services\SoporteService;
use App\Services\TutorialBienvenidaService;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorV2PermissionService;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\ChecadorRemoteAttendanceService;
use App\Services\LimitedPortalAccountAccessService;

class HomeController extends BaseController
{

    public function index()
    {
        // Resetear contextos de estaciones al salir de módulos
        ModuleStationService::resetAllContexts();

        $userId = (int) (Auth::id() ?? 0);
        if (LimitedPortalAccountAccessService::isLimited($userId)) {
            $attendanceCard = (new ChecadorEmployeeRemoteAttendanceService())->homeCard($userId);
            if (!empty($attendanceCard['eligible'])) {
                header('Location: /mi-asistencia', true, 303);
                exit;
            }
            $modules = [];
            if (!empty($attendanceCard['eligible'])) {
                $modules['checador.mi_asistencia'] = [
                    'nombre' => 'Mi asistencia', 'ruta' => '/mi-asistencia', 'icono' => 'ti-clock-check',
                    'leer' => 1, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0,
                ];
            }
            View::render('home/index', [
                'title' => 'Home', 'modulo' => '', 'modulousuario' => $modules,
                'attendanceHomeCard' => $attendanceCard,
                'passwordCumpleRequisitos' => $this->filtro_usuario['password_cumple_requisitos'] ?? null,
                'conteoSolicitudesHome' => [], 'tutorialDisponible' => false,
                'tutorialPendiente' => false, 'mostrarNovedades' => false,
            ], 'main');
            return;
        }

        // Obtener módulos con permisos
        $modulos = Session::get('permisos');
        if (isset($modulos[SoporteEstacionesService::MODULE_KEY])) {
            $modulos[SoporteEstacionesService::MODULE_KEY]['ruta'] = SoporteEstacionesService::RUTA;
        }
        if (isset($modulos[SoporteActividadesService::MODULE_KEY])) {
            $modulos[SoporteActividadesService::MODULE_KEY]['ruta'] = SoporteActividadesService::RUTA;
        }
        if (isset($modulos[SoporteService::MODULE_KEY])) {
            $modulos[SoporteService::MODULE_KEY]['ruta'] = SoporteService::RUTA;
        }
        $puesto = (int) (Auth::user()?->id_puesto ?? 0);
        $conteoSolicitudes = [];
        if (in_array($puesto, [1, 13], true)) {
            $conteoSolicitudes = [
                '/solicitud-gafetes' => SolicitudGafetesService::contarSolicitudesPorEstatus([1]),
                '/solicitud-tarjetas' => SolicitudTarjetasService::contarSolicitudesPorEstatus([1]),
            ];
        } elseif (in_array($puesto, [6, 7], true)) {
            $conteoSolicitudes = [
                '/solicitud-gafetes' => SolicitudGafetesService::contarSolicitudesPorEstatus([2, 3]),
                '/solicitud-tarjetas' => SolicitudTarjetasService::contarSolicitudesPorEstatus([2, 3]),
            ];
        }
        if (isset($modulos[SoporteEstacionesService::MODULE_KEY]) && !empty($modulos[SoporteEstacionesService::MODULE_KEY]['leer'])) {
            $conteoSolicitudes[SoporteEstacionesService::RUTA] = SoporteEstacionesService::getContadorHome();
        }
        if ($puesto === SoporteActividadesService::PUESTO_SISTEMAS
            && isset($modulos[SoporteActividadesService::MODULE_KEY])
            && !empty($modulos[SoporteActividadesService::MODULE_KEY]['leer'])) {
            $conteoSolicitudes[SoporteActividadesService::RUTA] = SoporteActividadesService::getPendientes(null, (int) date('Y'));
        }
        if (isset($modulos[SoporteService::MODULE_KEY]) && !empty($modulos[SoporteService::MODULE_KEY]['leer'])) {
            $conteoSolicitudes[SoporteService::RUTA] = SoporteService::getContadorHome();
        }

        // This feature is granted through the Checador capability resolver,
        // not the general Home module ACL. Resolve it afresh for this request
        // and render it through the same institutional Home card collection.
        $modulos = is_array($modulos) ? $modulos : [];
        $modulos = self::withRemoteAttendanceCard(
            $modulos,
            (new ChecadorRemoteAttendanceService())->pageContext($userId)
        );
        $modulos = self::withSystemsChecadorCard(
            $modulos,
            ChecadorAccessService::authorizeSystemsAdministrativeRead()
        );
        $attendanceCard = (new ChecadorEmployeeRemoteAttendanceService())->homeCard((int) (Auth::id() ?? 0));
        if (!empty($attendanceCard['eligible'])) {
            $modulos['checador.mi_asistencia'] = [
                'nombre' => 'Mi asistencia',
                'ruta' => '/mi-asistencia',
                'icono' => 'ti-clock-check',
                'leer' => 1,
                'crear' => 0,
                'editar' => 0,
                'eliminar' => 0,
                'descargar' => 0,
            ];
        } else {
            unset($modulos['checador.mi_asistencia']);
        }

        $tutorialEstado = TutorialBienvenidaService::estado((int) (Auth::id() ?? 0));
        $tutorialPendiente = $tutorialEstado === 'pending';
        $tutorialDisponible = in_array($tutorialEstado, ['pending', 'completed'], true);
        $tutorialUsuario = Session::get('usuario') ?? [];
        $tutorialMultiestacion = !empty($tutorialUsuario['multiestacion'])
            || (int) (Auth::user()?->id_gas ?? 0) === 2;

        $data = [
            'title'   => 'Home',
            'modulo' => '',
            'modulousuario' => $modulos,
            'attendanceHomeCard' => $attendanceCard,
            'passwordCumpleRequisitos' => $this->filtro_usuario['password_cumple_requisitos'] ?? null,
            'conteoSolicitudesHome' => $conteoSolicitudes,
            'tutorialPendiente' => $tutorialPendiente,
            'tutorialDisponible' => $tutorialDisponible,
            'mostrarNovedades' => true,
            'tutorialMultiestacion' => $tutorialMultiestacion,
            'tutorialCapturasDisponibles' => $tutorialDisponible
                ? TutorialBienvenidaService::capturasDisponibles()
                : [],
            'tutorialCapturasAnimadas' => $tutorialDisponible
                ? TutorialBienvenidaService::capturasAnimadas()
                : [],
            'tutorialCapturasAnimadasAltaCalidad' => $tutorialDisponible
                ? TutorialBienvenidaService::capturasAnimadasAltaCalidad()
                : [],
            'scripts' => $tutorialDisponible ? [
                '/js/home/tutorial-bienvenida.init.js?v=1.0.19',
            ] : [],
            'links' => $tutorialDisponible ? [
                '/css/home/tutorial-bienvenida.css?v=1.0.3',
            ] : [],
        ];

        View::render('home/index', $data, 'main');
    }

    /** Add a Home card only for a capability grant with a non-empty authorized locality scope. */
    private static function withRemoteAttendanceCard(array $modules, array $authorization): array
    {
        $permission = ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE;
        $route = '/departamento-operativo/recursos-humanos/checador/asistencia-remota';
        foreach ($modules as $key => $module) {
            if ((string) $key === $permission
                || (is_array($module) && ($module['ruta'] ?? null) === $route)) {
                unset($modules[$key]);
            }
        }

        if (empty($authorization['ok']) || empty($authorization['workplaces'])) {
            return $modules;
        }

        // Deliberately omit workplace_id: the destination renders the canonical
        // selector from its freshly resolved authorized scope.
        $modules[$permission] = [
            'nombre' => 'Asistencia remota',
            'ruta' => $route,
            'icono' => 'ti-device-mobile-message',
            'leer' => 1,
            'crear' => 0,
            'editar' => 0,
            'eliminar' => 0,
            'descargar' => 0,
        ];

        return $modules;
    }

    /** Add the dedicated Home entry only while the effective Checador ACL and locality scope allow it. */
    private static function withSystemsChecadorCard(array $modules, array $authorization): array
    {
        $key = \App\Services\ChecadorV2PermissionService::SYSTEMS_ADMIN_READ;
        $route = '/departamento-operativo/recursos-humanos/checador';
        unset($modules[$key]);
        foreach ($modules as $moduleKey => $module) {
            if (is_array($module) && rtrim((string) ($module['ruta'] ?? ''), '/') === $route) {
                unset($modules[$moduleKey]);
            }
        }
        if (empty($authorization['allowed']) || empty($authorization['read_only'])
            || empty($authorization['workplaces'])) {
            return $modules;
        }

        $modules[$key] = [
            'nombre' => 'Checador',
            'ruta' => $route,
            'icono' => 'ti-clock-check',
            'leer' => 1,
            'crear' => 0,
            'editar' => 0,
            'eliminar' => 0,
            'descargar' => 0,
        ];
        return $modules;
    }
}
