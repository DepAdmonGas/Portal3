<div x-data="actions()">
<section class="mt-4" data-portal3-novedades x-data="novedadesSistemas()" x-cloak
    data-aviso="<?= htmlspecialchars($avisoNovedades, ENT_QUOTES, 'UTF-8') ?>">
    <div class="d-flex justify-content-end mb-3">
        <a class="btn bg-primary-subtle text-primary" x-show="borradorPendiente"
            :href="borradorPendiente ? rutaPublicacionNovedades(borradorPendiente) : null">
            <i class="ti ti-edit me-1" aria-hidden="true"></i>Continuar borrador
        </a>
        <button type="button" class="btn bg-primary-subtle text-primary" @click="crear()"
            x-show="!borradorPendiente" :disabled="ocupado || !listadoCargado">
            <i class="ti ti-plus me-1" aria-hidden="true"></i>Nueva publicación
        </button>
    </div>
    <?php $tablaAdministrativa = true; require __DIR__ . '/_tabla.php'; ?>
</section>
</div>
<?php $detalleAdministrativo = true; require __DIR__ . '/_detalle.php'; ?>
