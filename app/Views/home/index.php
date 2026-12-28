<div id="container" class="mt-4">

    <?php if (($passwordCumpleRequisitos ?? null) === false): ?>
        <div class="home-aviso-contrasena rounded-3 p-3 p-md-4 mb-4" role="alert" aria-labelledby="aviso-contrasena-titulo">
            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 gap-md-4">
                <div class="d-flex align-items-start align-items-md-center gap-3">
                    <span class="home-aviso-contrasena-icono d-inline-flex align-items-center justify-content-center flex-shrink-0 rounded-3" aria-hidden="true">
                        <i class="ti ti-shield-lock fs-8 lh-1"></i>
                    </span>
                    <div>
                        <h2 id="aviso-contrasena-titulo" class="h5 fw-semibold text-body-emphasis mb-1">Actualiza tu contraseña</h2>
                        <p class="mb-0">Elige una nueva contraseña de al menos <strong>8 caracteres</strong> con mayúsculas, minúsculas, números y símbolos.</p>
                    </div>
                </div>
                <div class="d-grid d-md-block flex-shrink-0">
                    <a class="btn d-inline-flex align-items-center justify-content-center gap-2 fw-semibold px-3 py-2" href="/perfil#seguridad-cuenta">
                        Actualizar en Perfil <i class="ti ti-arrow-right" aria-hidden="true"></i>
                    </a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row">
        <?php foreach ($modulousuario as $clave => $mimodulo): ?>

            <?php if ($mimodulo['leer']): ?>

                <div class="col-lg-4 col-md-6 col-12">
                    <a href="<?= $mimodulo['ruta'] ?>" class="text-decoration-none">
                        <div class="card body-container-do overflow-hidden card-hover shadow-sm">
                            <?php $rutaModuloHome = rtrim((string) ($mimodulo['ruta'] ?? ''), '/'); ?>
                            <?php $conteoBadge = $clave === 'checador.mi_asistencia' ? 0 : (int) ($conteoSolicitudesHome[$rutaModuloHome] ?? 0); ?>

                            <div class="d-flex flex-row align-items-center">

                                <div class="icon-container-do">
                                    <h3 class="text-white mb-0">
                                        <i class="ti <?= $mimodulo['icono'] ?> fs-9"></i>
                                    </h3>
                                </div>

                                <div class="p-4 flex-grow-1">
                                    <h5 class="text-white mb-0">
                                        <?= $mimodulo['nombre'] ?>
                                    </h5>
                                </div>

                                <div class="align-self-center me-4 ms-auto text-end">
                                    <h4 class="text-white mb-0 d-flex justify-content-end">
                                        <?php if ($conteoBadge > 0): ?>
                                            <span class="badge-historico badge-solicitud-home"><?= $conteoBadge ?></span>
                                        <?php else: ?>
                                        <i class="ti ti-arrow-right fs-8"></i>
                                        <?php endif; ?>
                                    </h4>
                                </div>

                            </div>
                        </div>
                    </a>
                </div>

            <?php endif; ?>
        <?php endforeach; ?>

    </div>
</div>

<?php if (!empty($tutorialDisponible)): ?>
    <?php include __DIR__ . '/_tutorial-bienvenida.php'; ?>
<?php endif; ?>
