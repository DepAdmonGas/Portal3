<?php
// Global station badge shown on all layouts (partial)
// Hidden when a migrated module (ModuleStationService) handles its own context
// Station 8 and puesto 21 → show the user's role; other stations → station name
// NOT hidden by ocultarSelectorEstacion (that flag only hides the old <select>)
$fu = $filtro_usuario ?? [];
if (empty($moduleStationKey) || !empty($mostrarBadgeGlobal)):
$idEstacion = $fu['id_estacion'] ?? null;
$mostrarPuesto = (int)$idEstacion === 8 || (int)($user->id_puesto ?? 0) === 21;
$badgeText  = '';
if ($mostrarPuesto):
$badgeText = $user->puesto->tipo_puesto ?? '';
else:
$badgeText = $user->estacion->nombre ?? '';
endif;
$badgeText = trim($badgeText);
if ($badgeText !== ''):
?>
<span class="mb-1 badge rounded-pill text-bg-info"><?= htmlspecialchars($badgeText, ENT_QUOTES, 'UTF-8') ?></span>
<?php
endif;
endif;
