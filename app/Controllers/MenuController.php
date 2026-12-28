<?php

namespace App\Controllers;

use App\Services\MenuService;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\LimitedPortalAccountAccessService;
use App\Core\Auth;

class MenuController
{
    public function index()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');

        try {

            // Usuario autenticado
            $user = Auth::user();

            if (!$user || empty($user->id)) {
                echo json_encode([
                    'success' => false,
                    'message' => 'No autenticado',
                    'data' => []
                ]);
                return;
            }

            // Módulo (limpio)
            $modulo = isset($_GET['modulo'])
                ? trim($_GET['modulo'])
                : null;

            if ($modulo === '') {
                $modulo = null;
            }

            $userId = (int) $user->id;
            if (LimitedPortalAccountAccessService::isLimited($userId)) {
                $menus = [];
                if (!empty((new ChecadorEmployeeRemoteAttendanceService())->homeCard($userId)['eligible'])) {
                    $menus[] = self::attendanceGroup();
                }
            } else {
                // Existing module ACL remains authoritative for every standard account.
                $menus = MenuService::getMenuByUsuario($user->id, $modulo);
                if (!empty((new ChecadorEmployeeRemoteAttendanceService())->homeCard($userId)['eligible'])) {
                    $menus = self::appendAttendanceShortcut($menus);
                }
            }

            echo json_encode([
                'success' => true,
                'data' => $menus
            ]);
        } catch (\Throwable $e) {

            http_response_code(500);

            echo json_encode([
                'success' => false,
                'message' => 'Error al obtener menú',
                'error' => $e->getMessage(),
                'data' => []
            ]);
        }
    }

    private static function appendAttendanceShortcut(array $groups): array
    {
        foreach ($groups as $group) {
            foreach (is_array($group['items'] ?? null) ? $group['items'] : [] as $item) {
                if (($item['ruta'] ?? '') === '/mi-asistencia') return $groups;
            }
        }
        $groups[] = self::attendanceGroup();
        return $groups;
    }

    private static function attendanceGroup(): array
    {
        return ['nombre' => 'CHECADOR', 'icono' => 'ti ti-clock-check', 'items' => [[
            'id' => 'checador-mi-asistencia', 'nombre' => 'Mi asistencia', 'ruta' => '/mi-asistencia',
            'icono' => 'ti ti-clock-check', 'clave' => 'checador.mi_asistencia', 'tipo' => 'submodulo',
            'padre' => 'Checador',
        ]]];
    }
}
