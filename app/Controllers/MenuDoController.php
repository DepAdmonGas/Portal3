<?php

namespace App\Controllers;

use App\Services\MenuDptoOperativoService;
use App\Services\MenuBadgeService;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorV2PermissionService;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\ModuloService;
use App\Core\Auth;

/**
 * Menú lateral de Departamento Operativo.
 *
 * Espejo de MenuController, pero para /departamento-operativo: devuelve los
 * grupos del sidebar en JSON. Los permisos los resuelve
 * ModuloDptoOperativoService a través de MenuDptoOperativoService.
 */
class MenuDoController
{
    public function index(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');

        try {

            $user = Auth::user();

            if (!$user || empty($user->id)) {

                echo json_encode([
                    'success' => false,
                    'message' => 'No autenticado',
                    'data'    => [],
                ]);

                return;
            }

            $menus = ModuloService::puedeLeerModulo((int)$user->id, 'departamento-operativo')
                ? MenuDptoOperativoService::paraUsuario((int)$user->id)
                : [];
            $remoteScope = ChecadorAccessService::authorizeRemoteAttendance();
            $menus = self::appendRemoteAttendanceShortcut($menus, $remoteScope);
            if (!empty((new ChecadorEmployeeRemoteAttendanceService())->homeCard((int) $user->id)['eligible'])) {
                $menus = self::appendEmployeeAttendanceShortcut($menus);
            }
            $menus = MenuBadgeService::aplicarContadores($menus, (int)$user->id, 'badge_count');

            echo json_encode([
                'success' => true,
                'data'    => $menus,
            ]);

        } catch (\Throwable $e) {

            http_response_code(500);

            echo json_encode([
                'success' => false,
                'message' => 'Error al obtener el menú',
                'error'   => $e->getMessage(),
                'data'    => [],
            ]);
        }
    }

    /** Add the feature-specific Checador entry without exposing the RH menu. */
    private static function appendRemoteAttendanceShortcut(array $groups, array $authorization): array
    {
        $route = '/departamento-operativo/recursos-humanos/checador/asistencia-remota';
        $permission = ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE;
        $groups = array_values(array_filter(array_map(static function (array $group) use ($route, $permission): array {
            $items = is_array($group['items'] ?? null) ? $group['items'] : [];
            $group['items'] = array_values(array_filter($items, static fn(array $item): bool =>
                ($item['ruta'] ?? null) !== $route && ($item['clave'] ?? null) !== $permission
            ));
            return $group;
        }, $groups), static fn(array $group): bool => ($group['items'] ?? []) !== []));

        if (empty($authorization['allowed']) || empty($authorization['workplaces'])) return $groups;
        $groups[] = ['nombre' => 'CHECADOR', 'items' => [[
            'id' => 'checador-asistencia-remota', 'nombre' => 'Asistencia remota', 'ruta' => $route,
            'icono' => 'ti ti-device-mobile-message', 'clave' => $permission, 'tipo' => 'submodulo', 'padre' => 'Checador',
        ]]];
        return $groups;
    }

    private static function appendEmployeeAttendanceShortcut(array $groups): array
    {
        foreach ($groups as $group) {
            foreach (is_array($group['items'] ?? null) ? $group['items'] : [] as $item) {
                if (($item['ruta'] ?? '') === '/mi-asistencia') return $groups;
            }
        }
        $groups[] = ['nombre' => 'CHECADOR', 'items' => [[
            'id' => 'checador-mi-asistencia', 'nombre' => 'Mi asistencia', 'ruta' => '/mi-asistencia',
            'icono' => 'ti ti-clock-check', 'clave' => 'checador.mi_asistencia', 'tipo' => 'submodulo', 'padre' => 'Checador',
        ]]];
        return $groups;
    }
}
