<?php

namespace App\Services;

use App\Core\Session;
use App\Core\Auth;
use App\Models\Estacion;
use App\Models\Operativo\RhLocalidad;
use App\Models\ModuloConfig;

class ModuleStationService
{

public static bool $isBlocked = false;

/**
 * Módulos que deben excluir "Autolavado" (op_rh_localidades.id = 9).
 *
 * Existe un bloque legacy que siempre ofrece Autolavado al usuario con
 * id_gas = 2 cuando el módulo trabaja en el espacio de localidades. Es el
 * comportamiento histórico y se conserva para todos los módulos salvo los
 * que se registren aquí, de modo que esta excepción no altera a los demás.
 *
 * @var array<int, string>
 */
public static array $sinAutoLavado = [];

/**
 * Un módulo excluye Autolavado del selector.
 */
public static function excluirAutoLavado(string $moduleKey): void
{
if (!in_array($moduleKey, self::$sinAutoLavado, true)) {
self::$sinAutoLavado[] = $moduleKey;
}
}

/**
 * Config de módulos memoizada por request (tb_modulos_config es casi estática).
 */
private static array $configCache = [];

public static function getConfig(string $moduleKey): ?array
{
if (isset(self::$configCache[$moduleKey])) {
    return self::$configCache[$moduleKey];
}

// Reportes usa el catálogo y las estaciones autorizadas de Gestoría, pero
// conserva su propio contexto de selección para no alterar ese módulo.
$configModuleKey = $moduleKey === 'reportes' ? 'gestoria' : $moduleKey;
$mc = ModuloConfig::where('modulo_key', $configModuleKey)->where('activo', true)->first();
if (!$mc) return null;

return self::$configCache[$moduleKey] = [
'type'              => $mc->tipo,
'allow_all'         => (bool)$mc->allow_all,
'placeholder'       => $mc->placeholder,
'tipo_departamento' => $mc->tipo_departamento,
'estaciones_soportadas' => $mc->estaciones_soportadas ?? [],
'departamentos_soportados' => $mc->departamentos_soportados ?? [],
];
}

public static function getContext(string $moduleKey): array
{
$cfg = self::getConfig($moduleKey);
if (!$cfg) return ['id_estacion' => null, 'id_depto' => null, 'nombre' => ''];

$allCtx = Session::get('module_context') ?? [];
$hasExplicit = array_key_exists($moduleKey, $allCtx);

$ctx = $allCtx[$moduleKey] ?? [];
$idEstacion = $ctx['id_estacion'] ?? null;
$idDepto = $ctx['id_depto'] ?? null;

// Checador stores its selected context in canonical op_rh_localidades IDs.
// Its authoritative scope is narrower than the shared multi-station config,
// so never infer a Checador context from id_gas or a global station context.
if ($moduleKey === ChecadorAccessService::MODULE_KEY) {
    $access = ChecadorAccessService::authorizeAdministrativeConsultation(null, 'module-context');
    if (!($access['allowed'] ?? false)) {
        return ['id_estacion' => null, 'id_depto' => null, 'nombre' => ''];
    }

    $stationById = self::indexWorkplaces($access['station_workplaces'] ?? []);
    $departmentById = self::indexWorkplaces($access['department_workplaces'] ?? []);

    if (($idEstacion !== null && $idDepto !== null)
        || ($idEstacion !== null && !array_key_exists((int) $idEstacion, $stationById))
        || ($idDepto !== null && !array_key_exists((int) $idDepto, $departmentById))) {
        $idEstacion = null;
        $idDepto = null;
    }
    if ($idEstacion === null && $idDepto === null && count($stationById) + count($departmentById) === 1) {
        if ($stationById !== []) {
            $idEstacion = (int) array_key_first($stationById);
        } else {
            $idDepto = (int) array_key_first($departmentById);
        }
    }

    $selectedId = $idDepto ?? $idEstacion;
    $selectedGroup = $idDepto !== null ? $departmentById : $stationById;
    return [
        'id_estacion' => $idEstacion === null ? null : (int) $idEstacion,
        'id_depto' => $idDepto === null ? null : (int) $idDepto,
        'nombre' => $selectedId === null ? '' : ($selectedGroup[(int) $selectedId] ?? ''),
    ];
}

if (!$hasExplicit && !$idEstacion && !$idDepto) {
$multiestacion = MultiestacionService::isEnabled();
if (!$multiestacion) {
$idGas = self::getIdGas();
if ($idGas) {
$idSpace = MultiestacionService::getIdSpaceForModule($moduleKey);
if ($idSpace === MultiestacionService::TABLA_ESTACIONES) {
$idEstacion = $idGas;
} else {
$converted = MultiestacionService::convertIds(
[$idGas],
MultiestacionService::TABLA_ESTACIONES,
MultiestacionService::TABLA_RH_LOCALIDADES
);
$idEstacion = !empty($converted) ? $converted[0] : null;
}
}
}
}


        return [
            'id_estacion' => $idEstacion,
            'id_depto' => $idDepto,
            'nombre' => self::resolveName($moduleKey, $idEstacion, $idDepto),
        ];
    }

    public static function setContext(string $moduleKey, $idEstacion, $idDepto = null): void
    {
        $cfg = self::getConfig($moduleKey);
        if (!$cfg) return;

        if ($moduleKey === ChecadorAccessService::MODULE_KEY) {
            if ($idEstacion !== null && $idDepto !== null) return;
            if ($idEstacion !== null
                && !in_array((int) $idEstacion, array_column(self::getAvailableStations($moduleKey), 'id'), true)) return;
            if ($idDepto !== null
                && !in_array((int) $idDepto, array_column(self::getAvailableDepartments($moduleKey), 'id'), true)) return;

            $ctx = Session::get('module_context') ?? [];
            $ctx[$moduleKey] = [
                'id_estacion' => $idEstacion !== null ? (int) $idEstacion : null,
                'id_depto' => $idDepto !== null ? (int) $idDepto : null,
            ];
            Session::set('module_context', $ctx);
            return;
        }

        if ($idEstacion !== null) {
            $available = self::getAvailableStations($moduleKey);
            if (!empty($available) && !in_array((int)$idEstacion, array_column($available, 'id'))) {
                return;
            }
        }

        if ($idDepto !== null) {
            $available = self::getAvailableDepartments($moduleKey);
            if (!empty($available) && !in_array((int)$idDepto, array_column($available, 'id'))) {
                return;
            }
        }

        $ctx = Session::get('module_context') ?? [];
        $ctx[$moduleKey] = [
            'id_estacion' => $idEstacion !== null ? (int)$idEstacion : null,
            'id_depto' => $idDepto !== null ? (int)$idDepto : null,
        ];
        Session::set('module_context', $ctx);
    }


public static function getAvailableStations(string $moduleKey): array
{
if ($moduleKey === ChecadorAccessService::MODULE_KEY) {
    $access = ChecadorAccessService::authorizeAdministrativeConsultation(null, 'module-context');
    return !empty($access['allowed']) ? ($access['station_workplaces'] ?? []) : [];
}

$cfg = self::getConfig($moduleKey);
if (!$cfg) return [];


        $supported = $cfg['estaciones_soportadas'] ?? [];
        if (empty($supported)) return [];


$useRhLocalidades = (MultiestacionService::getIdSpaceForModule($moduleKey) === MultiestacionService::TABLA_RH_LOCALIDADES);
$user = Auth::user();
$config = MultiestacionService::getConfig($user);


        if ($config !== null) {
            $allowed = $config['estaciones'];
            // En corte diario, null representa acceso a las estaciones
            // soportadas por el módulo, según MultiestacionService.
            if ($allowed === null && $moduleKey === 'corte-diario') {
                $allowed = $supported;
            }
            if ($allowed === null || empty($allowed)) return [];

            $ids = array_values(array_intersect($supported, $allowed));
            if (empty($ids)) return [];

            if ($useRhLocalidades) {
                $converted = MultiestacionService::convertIds(
                    $ids,
                    MultiestacionService::TABLA_ESTACIONES,
                    MultiestacionService::TABLA_RH_LOCALIDADES
                );
                if (empty($converted)) return [];
                return RhLocalidad::whereIn('id', $converted)
                    ->orderBy('numlista')
                    ->get(['id', 'localidad as nombre'])
                    ->toArray();
            }

            return Estacion::whereIn('id', $ids)
                ->orderBy('id')
                ->get(['id', 'nombre'])
                ->toArray();
        }

        $idGas = self::getIdGas();
        if ($idGas === null) return [];

        if ($useRhLocalidades) {
            $converted = MultiestacionService::convertIds(
                [$idGas],
                MultiestacionService::TABLA_ESTACIONES,
                MultiestacionService::TABLA_RH_LOCALIDADES
            );
            if (empty($converted)) return [];
            return RhLocalidad::whereIn('id', $converted)
                ->orderBy('numlista')
                ->get(['id', 'localidad as nombre'])
                ->toArray();
        }

        if (in_array($idGas, $supported)) {
            return Estacion::where('id', $idGas)
                ->get(['id', 'nombre'])
                ->toArray();
        }

        return [];
    }


    public static function getAvailableDepartments(string $moduleKey): array
    {
        if ($moduleKey === ChecadorAccessService::MODULE_KEY) {
    $access = ChecadorAccessService::authorizeAdministrativeConsultation(null, 'module-context');
            return !empty($access['allowed']) ? ($access['department_workplaces'] ?? []) : [];
        }

        $mc = ModuloConfig::where('modulo_key', $moduleKey)->where('activo', true)->first();
        if (!$mc || $mc->tipo !== 'stations_and_departments') return [];


$tipoDept = $mc->tipo_departamento;

$user = Auth::user();
$config = MultiestacionService::getConfig($user);

if ($config !== null) {
$supported = $mc->departamentos_soportados ?? [];
if (empty($supported)) return [];

$column = ($tipoDept === 'localidades') ? 'departamentos_localidades' : 'departamentos_puestos';
$allowed = $config[$column];
if ($allowed === null || empty($allowed)) return [];


            $ids = array_values(array_intersect($supported, $allowed));
            if (empty($ids)) return [];

            if ($tipoDept === 'localidades') {
                return RhLocalidad::whereIn('id', $ids)
                    ->orderBy('numlista')
                    ->get(['id', 'localidad as nombre'])
                    ->toArray();
            }

            return self::buildPuestos($ids);
        }


// Legacy: no multiestacion config
if (self::getIdGas() === 2
&& $tipoDept === 'localidades'
&& !in_array($moduleKey, self::$sinAutoLavado, true)
) {
$autoLavado = RhLocalidad::where('id', 9)->first(['id', 'localidad as nombre']);
return $autoLavado ? [$autoLavado->toArray()] : [];
}


        return [];
    }

    public static function isAvailable(string $moduleKey): bool
    {
        $stations = self::getAvailableStations($moduleKey);
        $depts = self::getAvailableDepartments($moduleKey);
        return !empty($stations) || !empty($depts);
    }

    public static function render(string $moduleKey, array $pendientes = [], bool $showSelector = true, string $nombreBadge = '', ?string $placeholderOverride = null, array $stationLabelOverrides = [], array $extraDepartments = [], bool $forceSelector = false, bool $requireExplicitSelection = false): string
    {
        $cfg = self::getConfig($moduleKey);
        if (!$cfg) {
            self::$isBlocked = false;
            return '';
        }

        $ctx = self::getContext($moduleKey);
        $idEstacion = $ctx['id_estacion'];
        $idDepto = $ctx['id_depto'];
        $currentName = $ctx['nombre'];
        if ($moduleKey === ChecadorAccessService::MODULE_KEY && $requireExplicitSelection) {
            $savedContexts = Session::get('module_context') ?? [];
            $savedChecador = $savedContexts[$moduleKey] ?? [];
            if (empty($savedChecador['id_estacion']) && empty($savedChecador['id_depto'])) {
                $idEstacion = null;
                $idDepto = null;
                $currentName = '';
            }
        }
        if ($idEstacion !== null && isset($stationLabelOverrides[(int)$idEstacion])) {
            $currentName = $stationLabelOverrides[(int)$idEstacion];
        }

        $multiestacion = MultiestacionService::isEnabled();
        $stations = self::getAvailableStations($moduleKey);
        $depts = self::getAvailableDepartments($moduleKey);
        $departmentIds = array_map(static fn(array $department): int => (int) ($department['id'] ?? 0), $depts);
        foreach ($extraDepartments as $department) {
            $departmentId = (int) ($department['id'] ?? 0);
            $departmentName = trim((string) ($department['nombre'] ?? ''));
            if ($departmentId > 0 && $departmentName !== '' && !in_array($departmentId, $departmentIds, true)) {
                $depts[] = ['id' => $departmentId, 'nombre' => $departmentName];
                $departmentIds[] = $departmentId;
                if ($idDepto !== null && (int) $idDepto === $departmentId) {
                    $currentName = $departmentName;
                }
            }
        }
        if ($moduleKey === ChecadorAccessService::MODULE_KEY) {
            $rawContext = Session::get('module_context') ?? [];
            $savedDepartmentId = (int) ($rawContext[$moduleKey]['id_depto'] ?? 0);
            $hasNoStationContext = ($rawContext[$moduleKey]['id_estacion'] ?? null) === null;
            $isAuthorizedExtraDepartment = in_array($savedDepartmentId, $departmentIds, true)
                && array_reduce($extraDepartments, static fn(bool $found, array $department): bool =>
                    $found || (int) ($department['id'] ?? 0) === $savedDepartmentId, false)
                && (ChecadorAccessService::authorizeStationTemplateAdministration($savedDepartmentId)['allowed'] ?? false);
            if ($hasNoStationContext && $savedDepartmentId > 0 && $isAuthorizedExtraDepartment) {
                $idEstacion = null;
                $idDepto = $savedDepartmentId;
                $currentName = self::resolveName($moduleKey, null, $idDepto);
            }
        }

        if (empty($stations) && empty($depts)) {
            self::$isBlocked = true;
            $label = ucwords(str_replace('-', ' ', $moduleKey));
            return '<div class="alert p-4 alert-warning text-center mt-4" role="alert" id="module-station-wrapper-' . $moduleKey . '">

<div>La estación asignada a tu usuario no está disponible para el módulo <strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</strong>. Contacta al administrador para configurar tu acceso.</div>
</div>';

}

        self::$isBlocked = false;

        // Se puede forzar el texto del badge (por ejemplo, con la estación
        // o departamento del ticket que se está viendo) sin el selector.
        $hasSelection = $nombreBadge !== '' || $idEstacion !== null || $idDepto !== null;
        $hasChoices = (count($stations) > 1) || (!empty($depts) && !empty($stations));
        $showSelector = $moduleKey === ChecadorAccessService::MODULE_KEY
            ? ($showSelector && ($forceSelector || count($stations) + count($depts) > 1))
            : ($showSelector && ($multiestacion || $hasChoices));

        $html = '<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 w-100 module-station-top-controls" id="module-station-wrapper-' . $moduleKey . '">';

        $badgeHidden = $hasSelection ? '' : ' style="display:none"';
        $badgeText = $nombreBadge !== '' ? $nombreBadge : ($hasSelection ? ($currentName ?: "\u{2014}") : '');
        $html .= '<span id="module-station-badge-' . $moduleKey . '" class="badge rounded-pill text-bg-info flex-shrink-0"' . $badgeHidden . '>' . htmlspecialchars($badgeText, ENT_QUOTES, 'UTF-8') . '</span>';

if ($showSelector) {
$placeholder = $placeholderOverride ?? ($cfg['placeholder'] ?? 'Selecciona una estación...');
if ($moduleKey === ChecadorAccessService::MODULE_KEY && !empty($depts) && $placeholderOverride === null) {
    $placeholder = 'Selecciona una estación o departamento...';
}
if (empty($depts) && $cfg['type'] === 'stations_and_departments') {
$placeholder = $cfg['allow_all'] ? 'Todas las estaciones y departamentos' : 'Selecciona una estación...';
}
$allowAll = $cfg['allow_all'] ?? false;

$html .= '<div class="ms-auto module-station-select-wrap">';
$html .= '<select id="module-station-selector-' . $moduleKey . '" class="form-select form-select-sm w-100" data-module-key="' . htmlspecialchars($moduleKey, ENT_QUOTES, 'UTF-8') . '" data-load-empty="true">';

if ($allowAll) {
$totalPendientes = $pendientes['total'] ?? 0;
$allLabel = $totalPendientes > 0 ? $placeholder . ' (' . $totalPendientes . ')' : $placeholder;
$html .= '<option value="" ' . ((!$idEstacion && !$idDepto) ? 'selected' : '') . '>' . htmlspecialchars($allLabel, ENT_QUOTES, 'UTF-8') . '</option>';
} else {
$html .= '<option value="" ' . ((!$idEstacion && !$idDepto) ? 'selected' : '') . '>' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '</option>';
}

if (!empty($stations)) {
$estLabel = 'Estaciones';

$html .= '<optgroup label="' . $estLabel . '">';
foreach ($stations as $s) {
$sel = ($s['id'] == $idEstacion && !$idDepto) ? ' selected' : '';
$pend = isset($pendientes['estacion_' . $s['id']]) ? ' (' . $pendientes['estacion_' . $s['id']] . ')' : '';
$stationName = $stationLabelOverrides[(int)$s['id']] ?? $s['nombre'];
$html .= '<option value="estacion_' . $s['id'] . '"' . $sel . '>' . htmlspecialchars($stationName, ENT_QUOTES, 'UTF-8') . $pend . '</option>';
}
$html .= '</optgroup>';
}

if (!empty($depts)) {
$deptLabel = 'Departamentos';
$html .= '<optgroup label="' . $deptLabel . '">';
foreach ($depts as $d) {
$sel = ($d['id'] == $idDepto) ? ' selected' : '';
$pend = isset($pendientes['depto_' . $d['id']]) ? ' (' . $pendientes['depto_' . $d['id']] . ')' : '';
$html .= '<option value="depto_' . $d['id'] . '"' . $sel . '>' . htmlspecialchars($d['nombre'], ENT_QUOTES, 'UTF-8') . $pend . '</option>';
}

$html .= '</optgroup>';
}

$html .= '</select></div>';
}

$html .= '</div>';

return $html;
}

/** Persist the canonical Checador workplace using the selector's correct group. */
public static function setChecadorWorkplaceContext(int $localityId): bool
{
    $access = ChecadorAccessService::authorizeAdministrativeConsultation($localityId, 'module-context');
    if (empty($access['allowed'])) return false;

    $stationIds = array_map('intval', array_column($access['station_workplaces'] ?? [], 'id'));
    $departmentIds = array_map('intval', array_column($access['department_workplaces'] ?? [], 'id'));

    if (in_array($localityId, $stationIds, true)) {
        self::setContext(ChecadorAccessService::MODULE_KEY, $localityId, null);
        return true;
    }
    if (in_array($localityId, $departmentIds, true)) {
        self::setContext(ChecadorAccessService::MODULE_KEY, null, $localityId);
        return true;
    }
    return false;
}

/** Persist Autolavado context only for the approved M04 template-admin exception. */
public static function setChecadorM04TemplateWorkplaceContext(int $localityId): bool
{
    if ($localityId !== ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
        || !(ChecadorAccessService::authorizeStationTemplateAdministration($localityId)['allowed'] ?? false)) {
        return false;
    }

    $context = Session::get('module_context') ?? [];
    $context[ChecadorAccessService::MODULE_KEY] = ['id_estacion' => null, 'id_depto' => $localityId];
    Session::set('module_context', $context);
    return true;
}

/** Return the M04-only Autolavado context without widening generic Checador/M03 context validation. */
public static function getChecadorM04TemplateWorkplaceContext(): ?int
{
    $context = Session::get('module_context') ?? [];
    $checador = $context[ChecadorAccessService::MODULE_KEY] ?? [];
    if ((int) ($checador['id_depto'] ?? 0) !== ChecadorAccessService::AUTOLAVADO_LOCALITY_ID
        || ($checador['id_estacion'] ?? null) !== null
        || !(ChecadorAccessService::authorizeStationTemplateAdministration(ChecadorAccessService::AUTOLAVADO_LOCALITY_ID)['allowed'] ?? false)) {
        return null;
    }
    return ChecadorAccessService::AUTOLAVADO_LOCALITY_ID;
}

/** @param array<int,array{id:int,nombre:string}> $workplaces @return array<int,string> */
private static function indexWorkplaces(array $workplaces): array
{
    $indexed = [];
    foreach ($workplaces as $workplace) {
        $id = (int) ($workplace['id'] ?? 0);
        if ($id > 0) $indexed[$id] = (string) ($workplace['nombre'] ?? '');
    }
    return $indexed;
}

public static function resetAllContexts(): void
{
Session::set('module_context', []);
}

private static function getIdGas(): ?int
{
$sessionUsuario = Session::get('usuario');
$idGas = $sessionUsuario['id_estacion'] ?? null;
if ($idGas === null) {
$userObj = Auth::user();
$idGas = $userObj ? (int)$userObj->id_gas : null;
}
return $idGas;
}

    private static function buildPuestos(array $ids): array
    {
        $nombres = self::nombresPuestos();
        $result = [];
        foreach ($ids as $id) {
            if (isset($nombres[$id])) {
                $result[] = ['id' => $id, 'nombre' => $nombres[$id]];
            }
        }
        return $result;
    }

    /**
     * Catálogo de nombres de los puestos (departamentos) del selector.
     * Es aditivo: los ids que no estén aquí no se muestran como
     * departamento en los módulos configurados con tipo_departamento
     * 'puestos' (hoy sólo solicitud-cheques y sistemas-estaciones).
     */
    private static function nombresPuestos(): array
    {
        return [
            3 => 'Dirección',
            4 => 'Comercializadora',
            5 => 'Gestoría',
            13 => 'Dirección de operaciones',
            18 => 'Quitarga',
            19 => 'Operación servicio y mantenimiento de personal',
            23 => 'BANCAMIFEL, SOCIEDAD ANÓNIMA, FIDEICOMISO 2176/2016',
        ];
    }


private static function resolveName(string $moduleKey, $idEstacion, $idDepto): string
{
$stationSpace = MultiestacionService::getIdSpaceForModule($moduleKey);

// Módulos localidades (seguros, organigrama, control-documentos-personal):
// tanto estaciones como departamentos son ids de op_rh_localidades.
if ($stationSpace === MultiestacionService::TABLA_RH_LOCALIDADES) {
$id = $idEstacion ?? $idDepto;
if ($id) {
    $loc = RhLocalidad::find($id);
    return $loc ? $loc->localidad : "#$id";
}
return '';
}


// Default: estaciones en tb_estaciones + departamentos tipo puestos.
if ($idEstacion !== null && $idDepto === null) {

$est = Estacion::find($idEstacion);
return $est ? $est->nombre : 'Estación #' . $idEstacion;
}
        if ($idDepto !== null) {
            $deptNames = self::nombresPuestos();
            return $deptNames[$idDepto] ?? 'Depto #' . $idDepto;
        }
        return '';
    }

}
