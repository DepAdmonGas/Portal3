<?php
declare(strict_types=1);

$moduleNavigation = is_array($moduleNavigation ?? null) ? $moduleNavigation : [];
$requiresExplicitWorkplaceSelection = ($requiresExplicitWorkplaceSelection ?? false) === true;
?>
<?php if ($requiresExplicitWorkplaceSelection && empty($selectedWorkplaceId)): ?>
    <div class="alert alert-info mt-3" role="status">Selecciona una estación o departamento para consultar los módulos de Checador.</div>
<?php elseif ($moduleNavigation === []): ?>
    <div class="alert alert-info mt-3" role="status">No hay módulos disponibles para esta localidad.</div>
<?php else: ?>
    <nav class="row mt-3" aria-label="Módulos de Checador">
        <?php foreach ($moduleNavigation as $module):
            $href = (string) ($module['href'] ?? '');
            if (($module['available'] ?? false) !== true || $href === '') continue;
            $label = (string) ($module['label'] ?? 'Módulo');
            $icon = (string) ($module['icon'] ?? 'ti-layout-grid');
        ?>
            <div class="col-lg-4 col-md-6 col-12" data-checador-module-card>
                <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="d-block text-decoration-none focus-ring focus-ring-primary rounded-3">
                    <div class="card body-container-do overflow-hidden card-hover shadow-sm">
                        <div class="d-flex flex-row align-items-center">
                            <div class="icon-container-do"><span class="text-white"><i class="ti <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?> fs-9" aria-hidden="true"></i></span></div>
                            <div class="p-4 flex-grow-1"><h2 class="h5 text-white mb-0"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></h2></div>
                            <div class="align-self-center me-4 ms-auto text-end"><i class="ti ti-arrow-right fs-8 text-white" aria-hidden="true"></i></div>
                        </div>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>
