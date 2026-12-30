<?php
$esDetalleAdministrativo = !empty($detalleAdministrativo);
$idDetalle = $esDetalleAdministrativo ? 'portal3NovedadDetalleAdmin' : 'portal3NovedadDetalle';
?>
<div class="modal fade" data-portal3-novedades id="<?= $idDetalle ?>"
    x-data="novedadesDetalle(<?= $esDetalleAdministrativo ? 'true' : 'false' ?>)"
    <?php if ($esDetalleAdministrativo): ?>
        @abrir-novedad-admin.window="abrir($event.detail.id)"
    <?php else: ?>
        @abrir-novedad.window="abrir($event.detail.id)"
        @abrir-notificacion.window="abrirNotificacion($event.detail.notificacion)"
    <?php endif; ?>
    tabindex="-1" aria-labelledby="<?= $idDetalle ?>Titulo" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-colored-header bg-primary text-white">
                <h2 class="modal-title fs-5 text-white" id="<?= $idDetalle ?>Titulo">
                    <i class="ti ti-speakerphone me-1" aria-hidden="true"></i><span x-text="notificacion ? 'Detalle de la notificación' : 'Detalle de la novedad'"></span>
                </h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p x-show="cargando" role="status">Cargando novedad…</p>
                <p x-show="error" class="alert alert-danger" role="alert" x-text="error"></p>
                <article x-show="notificacion" x-cloak>
                    <p class="small text-body-secondary" x-text="fechaNovedad(notificacion?.fecha)"></p>
                    <h3 class="h5" x-text="notificacion?.titulo"></h3>
                    <div class="novedades-nota mt-3" style="white-space:pre-line" x-text="notificacion?.mensaje"></div>
                </article>
                <div x-show="novedad" x-cloak>
                    <p class="small text-body-secondary" x-text="fechaNovedad(novedad?.fecha)"></p>
                    <div x-show="novedad && !novedad.secciones.length">
                        <?php $puedeCrearSeccion = false; require __DIR__ . '/_sin-secciones.php'; ?>
                    </div>
                    <template x-for="parte in novedad?.secciones || []" :key="parte.modulo_id">
                        <article class="novedades-nota mb-3">
                            <div class="novedades-nota-cabecera">
                                <span class="novedades-icono bg-primary-subtle text-primary" aria-hidden="true"><i class="ti ti-speakerphone"></i></span>
                                <div>
                                    <p class="small fw-semibold text-primary mb-1">
                                        <span x-text="parte.modulo"></span>
                                        <span x-show="parte.version" x-text="' · ' + parte.version"></span>
                                    </p>
                                    <h3 class="h5 mb-0" x-text="parte.titulo"></h3>
                                </div>
                            </div>
                            <?php require __DIR__ . '/_cambios.php'; ?>
                            <div class="mt-3 clearfix" x-show="parte.ruta">
                                <a class="btn btn-outline-primary float-end" :href="parte.ruta || null" :aria-label="'Ir a ' + parte.modulo">
                                    Ir al módulo <i class="ti ti-arrow-right ms-1" aria-hidden="true"></i>
                                </a>
                            </div>
                        </article>
                    </template>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar
                </button>
            </div>
        </div>
    </div>
</div>
