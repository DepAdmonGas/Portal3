<?php

declare(strict_types=1);

$moduleNavigation = is_array($moduleNavigation ?? null) ? $moduleNavigation : [];
$systemsAdministrativeReadOnly = !empty($systemsAdministrativeReadOnly);
$moduleNavigation = array_values(array_filter($moduleNavigation, static function (mixed $module) use ($systemsAdministrativeReadOnly): bool {
    if (!is_array($module) || ($module['available'] ?? false) !== true) {
        return false;
    }
    $href = is_string($module['href'] ?? null) ? trim($module['href']) : '';
    if ($href === '') {
        return false;
    }
    // Configuración de periodos se centraliza dentro de Configuración (Periodos laborales).
    if (str_ends_with($href, '/configuracion-periodos') && !$systemsAdministrativeReadOnly) {
        return false;
    }
    return true;
}));

$isModuleDirectory = ($isModuleDirectory ?? false) === true;
$requiresExplicitWorkplaceSelection = ($requiresExplicitWorkplaceSelection ?? false) === true;
$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

$featuredModule = null;
$secondaryModules = [];
foreach ($moduleNavigation as $idx => $module) {
    $href = (string) ($module['href'] ?? '');
    if ($featuredModule === null && (str_ends_with($href, '/asistencia') || $idx === 0)) {
        $featuredModule = $module;
        continue;
    }
    $secondaryModules[] = $module;
}

$groupDefinitions = [
    'operacion' => [
        'title' => 'Operación',
        'subtitle' => 'Seguimiento diario de personal, programación de turnos, jornadas e incidencias.',
        'icon' => 'ti-calendar-time',
        'accent' => 'bg-primary-subtle text-primary',
        'items' => [],
    ],
    'supervision' => [
        'title' => 'Supervisión y reportes',
        'subtitle' => 'Consolidación de horas, nómina, ajustes documentados, planeación y auditoría.',
        'icon' => 'ti-chart-bar',
        'accent' => 'bg-info-subtle text-info',
        'items' => [],
    ],
    'administracion' => [
        'title' => 'Configuración',
        'subtitle' => 'Catálogos permanentes, reglas de asistencia, responsabilidades, permisos y lectores.',
        'icon' => 'ti-settings',
        'accent' => 'bg-secondary-subtle text-secondary',
        'items' => [],
    ],
];

foreach ($secondaryModules as $module) {
    $href = (string) ($module['href'] ?? '');
    $path = parse_url($href, PHP_URL_PATH) ?: '';
    $groupKey = match (true) {
        str_ends_with($href, '/reporte'),
        str_ends_with($href, '/comparacion-nomina'),
        str_ends_with($href, '/ajustes'),
        str_ends_with($href, '/planeacion-cobertura'),
        str_ends_with($href, '/auditoria') => 'supervision',
        str_ends_with($path, '/configuracion'),
        str_ends_with($path, '/configuracion-periodos'),
        str_ends_with($path, '/permisos-capacidades'),
        str_ends_with($path, '/horarios-turnos') => 'administracion',
        default => 'operacion',
    };

    if (str_ends_with($href, '/configuracion')) {
        $module['description'] = 'Centraliza periodos laborales, horarios, reglas de asistencia, responsabilidades, permisos y lectores biométricos.';
        $module['utility'] = 'Periodos · Horarios · Reglas · Responsabilidades · Permisos · Lectores';
    } elseif (str_ends_with($href, '/horarios-turnos')) {
        $module['description'] = 'Catálogo permanente de plantillas de turnos, segmentos y vigencias institucionales por localidad.';
        $module['utility'] = 'Plantillas · Segmentos · Catálogo permanente';
    }

    $groupDefinitions[$groupKey]['items'][] = $module;
}

$visibleGroups = array_filter(
    $groupDefinitions,
    static fn(array $group): bool => $group['items'] !== []
);
?>
<?php if ($isModuleDirectory && $requiresExplicitWorkplaceSelection && empty($selectedWorkplaceId)): ?>
    <div class="alert alert-info mt-3" role="status">
        Selecciona una estación o departamento en el selector superior para consultar los módulos de Checador.
    </div>
<?php endif; ?>
<?php if ($isModuleDirectory && !empty($selectedWorkplaceId) && $moduleNavigation === []): ?>
    <div class="alert alert-info mt-3" role="status">No hay módulos disponibles para esta localidad.</div>
<?php endif; ?>
<?php if ($moduleNavigation !== []): ?>
    <section class="<?= $isModuleDirectory ? 'mt-3 mb-4' : 'mt-4' ?>" aria-label="Directorio de módulos de Checador">
        <nav aria-label="Módulos de Checador" class="d-grid gap-4">
            <?php if (is_array($featuredModule)): ?>
                <?php
                $featuredLabel = (string) ($featuredModule['label'] ?? 'Asistencia del día');
                $featuredDescription = (string) ($featuredModule['description'] ?? 'Consulta las checadas, horarios y estado de asistencia del personal.');
                $featuredUtilities = array_values(array_filter(array_map('trim', explode('·', (string) ($featuredModule['utility'] ?? ''))), static fn(string $item): bool => $item !== ''));
                $featuredIcon = (string) ($featuredModule['icon'] ?? 'ti-calendar-check');
                $featuredHref = is_string($featuredModule['href'] ?? null) ? $featuredModule['href'] : '';
                $featuredAvailable = ($featuredModule['available'] ?? false) === true && $featuredHref !== '';
                ?>
                <div>
                    <?php if ($featuredAvailable): ?>
                        <a href="<?= $esc($featuredHref) ?>" class="d-block text-decoration-none focus-ring focus-ring-primary rounded-3">
                    <?php endif; ?>
                    <article class="card body-container-do overflow-hidden card-hover shadow-sm rounded-3 mb-0" data-checador-featured-card<?= $featuredAvailable ? '' : ' aria-disabled="true"' ?>>
                        <div class="row g-0 align-items-stretch">
                            <div class="col-12 col-md-3 col-lg-2 icon-container-do text-center">
                                <span class="rounded-3 bg-primary text-white p-3 p-lg-4 d-inline-flex align-items-center justify-content-center">
                                    <i class="ti <?= $esc($featuredIcon) ?> fs-12 text-white" aria-hidden="true"></i>
                                </span>
                            </div>
                            <div class="col p-3 p-lg-4 d-flex align-items-center">
                                <div class="flex-grow-1">
                                    <div class="small text-white-50 text-uppercase fw-semibold mb-1">Acceso principal</div>
                                    <h2 class="fs-7 fw-bolder text-white mb-2"><?= $esc($featuredLabel) ?></h2>
                                    <p class="fs-4 text-white mb-3"><?= $esc($featuredDescription) ?></p>
                                    <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0" aria-label="Contenido incluido">
                                        <?php foreach ($featuredUtilities as $item): ?>
                                            <li><span class="badge rounded-pill bg-white text-primary fw-semibold px-3 py-1"><?= $esc($item) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if (!$featuredAvailable): ?>
                                        <small class="d-block mt-2 text-white"><i class="ti ti-lock me-1" aria-hidden="true"></i>Acceso según permisos del perfil.</small>
                                    <?php endif; ?>
                                </div>
                                <?php if ($featuredAvailable): ?>
                                    <i class="ti ti-chevron-right fs-9 text-white ms-3 d-none d-md-inline-block" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                    <?php if ($featuredAvailable): ?>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($visibleGroups as $groupKey => $group): ?>
                <div class="d-grid gap-3" data-checador-menu-group="<?= $esc($groupKey) ?>">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-2 border-bottom">
                        <div class="d-flex align-items-center gap-2">
                            <span class="rounded-2 <?= $esc($group['accent']) ?> p-2 d-inline-flex align-items-center justify-content-center">
                                <i class="ti <?= $esc($group['icon']) ?> fs-5" aria-hidden="true"></i>
                            </span>
                            <div>
                                <div class="fw-semibold fs-5 text-body lh-sm"><?= $esc($group['title']) ?></div>
                                <div class="small text-body-secondary"><?= $esc($group['subtitle']) ?></div>
                            </div>
                        </div>
                        <span class="small fw-semibold text-body-secondary"><?= count($group['items']) ?> <?= count($group['items']) === 1 ? 'módulo' : 'módulos' ?></span>
                    </div>

                    <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                        <?php foreach ($group['items'] as $module): ?>
                            <?php
                            $label = (string) ($module['label'] ?? 'Módulo');
                            $description = (string) ($module['description'] ?? 'Consulta información disponible.');
                            $utilities = array_values(array_filter(array_map('trim', explode('·', (string) ($module['utility'] ?? ''))), static fn(string $item): bool => $item !== ''));
                            $icon = (string) ($module['icon'] ?? 'ti-layout-grid');
                            $href = is_string($module['href'] ?? null) ? $module['href'] : '';
                            $available = ($module['available'] ?? false) === true && $href !== '';
                            $unavailableText = (string) ($module['unavailable'] ?? 'Acceso según permisos del perfil.');
                            ?>
                            <div class="col" data-checador-module-card>
                                <?php if ($available): ?>
                                    <a href="<?= $esc($href) ?>" class="d-block h-100 text-decoration-none focus-ring focus-ring-primary rounded-3">
                                <?php endif; ?>
                                <article class="card bg-body border rounded-3 shadow-sm card-hover h-100 mb-0"<?= $available ? '' : ' aria-disabled="true"' ?>>
                                    <div class="card-body d-flex align-items-start gap-3 p-3">
                                        <span class="rounded-3 bg-primary-subtle text-primary p-3 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                            <i class="ti <?= $esc($icon) ?> fs-7" aria-hidden="true"></i>
                                        </span>
                                        <div class="d-flex flex-column flex-grow-1 h-100 min-w-0">
                                            <h3 class="card-title fs-5 fw-bolder mb-1"><?= $esc($label) ?></h3>
                                            <p class="small text-body-secondary mb-3"><?= $esc($description) ?></p>
                                            <ul class="list-unstyled d-flex flex-wrap gap-1 mt-auto mb-0" aria-label="Contenido incluido">
                                                <?php foreach ($utilities as $item): ?>
                                                    <li><span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold px-2 py-1"><?= $esc($item) ?></span></li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <?php if (!$available): ?>
                                                <small class="mt-2 text-secondary"><i class="ti ti-lock me-1" aria-hidden="true"></i><?= $esc($unavailableText) ?></small>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($available): ?>
                                            <i class="ti ti-chevron-right fs-6 text-primary align-self-center flex-shrink-0" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </div>
                                </article>
                                <?php if ($available): ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </nav>
    </section>
<?php endif; ?>
