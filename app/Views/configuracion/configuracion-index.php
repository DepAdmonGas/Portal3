<?php
$grupos = [
    'Portal AdmonGas' => [
        ['/configuracion/modulos', 'ti-box', 'Módulos de Home', 'Da de alta y edita los módulos del portal.'],
        ['/configuracion/modulos-puestos', 'ti-users', 'Permisos por puesto', 'Define qué puede hacer cada puesto en Home.'],
        ['/configuracion/modulos-usuarios', 'ti-user', 'Permisos por usuario', 'Ajusta el acceso individual a los módulos de Home.'],
    ],
    'Departamento Operativo' => [
        ['/configuracion/modulos-operativo', 'ti-sitemap', 'Módulos y submódulos', 'Administra la estructura de Departamento Operativo.'],
        ['/configuracion/modulos-operativo-puestos', 'ti-users', 'Permisos por puesto', 'Asigna módulos y submódulos a los puestos.'],
        ['/configuracion/modulos-operativo-usuarios', 'ti-user', 'Permisos por usuario', 'Configura accesos individuales y submódulos heredados.'],
    ],
    'Navegación y ubicaciones' => [
        ['/configuracion/administracion/sidebar', 'ti-layout-sidebar', 'Menús laterales', 'Edita el menú de Home, el sidebar operativo y sus excepciones.'],
        ['/configuracion/administracion/multiestacion', 'ti-buildings', 'Multiestación', 'Define el alcance de puestos y usuarios por ubicación.'],
        ['/configuracion/administracion/selectores', 'ti-adjustments', 'Selectores por módulo', 'Elige las estaciones y departamentos que ofrece cada módulo.'],
    ],
];
$checadorOpciones = [];
if (!empty($canAccessChecadorConfiguration)) {
    $checadorOpciones[] = [
        '/departamento-operativo/recursos-humanos/checador/configuracion',
        'ti-settings',
        'Configuración del Checador',
        'Consulta y administra opciones técnicas únicamente con capacidades y alcance vigentes.',
    ];
}
if (!empty($checadorCapabilityAdminAccess['can_read'])) {
    $checadorOpciones[] = [
        '/configuracion/checador/permisos-capacidades',
        'ti-shield-lock',
        'Permisos y capacidades',
        !empty($checadorCapabilityAdminAccess['can_write'])
            ? 'Administra capacidades del Checador por puesto y usuario, con vigencias e historial.'
            : 'Consulta capacidades del Checador por puesto y usuario y su historial.',
    ];
}
if ($checadorOpciones !== []) {
    $grupos['Checador'] = $checadorOpciones;
}
?>
<div id="container" class="mt-4 mb-4">
    <?php foreach ($grupos as $grupo => $opciones): ?>
        <section class="mb-4">
            <h2 class="h5 mb-3"><?= $grupo ?></h2>
            <div class="row">
                <?php foreach ($opciones as [$ruta, $icono, $titulo, $descripcion]): ?>
                    <div class="col-lg-4 col-md-6 col-12 d-flex">
                        <a href="<?= $ruta ?>" class="text-decoration-none d-flex flex-column w-100">
                            <div class="card body-container-do overflow-hidden card-hover shadow-sm flex-grow-1">
                                <div class="d-flex align-items-center flex-grow-1">
                                    <div class="icon-container-do">
                                        <span class="h3 text-white mb-0"><i class="ti <?= $icono ?> fs-9" aria-hidden="true"></i></span>
                                    </div>
                                    <div class="p-3 p-xl-4 flex-grow-1">
                                        <h3 class="h5 text-white mb-0"><?= $titulo ?></h3>
                                        <p class="text-white small mt-1 mb-0"><?= $descripcion ?></p>
                                    </div>
                                    <i class="ti ti-arrow-right fs-8 text-white me-3" aria-hidden="true"></i>
                                </div>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
