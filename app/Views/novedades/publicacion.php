<div x-data="actions()">
<section class="mt-4" data-portal3-novedades x-data="novedadesSistemas()" x-cloak
    data-publicacion="<?= htmlspecialchars(json_encode($configuracionNovedad, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') ?>">
    <div class="d-flex justify-content-end flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-outline-danger" :disabled="ocupado || modalAbierto" @click="eliminarPublicacion(vista)">
            <i class="ti ti-trash me-1" aria-hidden="true"></i><span x-text="vista?.publicado_en ? 'Eliminar publicación' : 'Eliminar borrador'"></span>
        </button>
        <button type="button" class="btn bg-primary-subtle text-primary" x-show="puedeAgregar"
            :disabled="ocupado || modalAbierto" @click="editar()" aria-label="Nuevo módulo">
            <i class="ti ti-plus me-1" aria-hidden="true"></i>Nuevo
        </button>
    </div>
    <div x-show="vista?.secciones.length === 0">
        <?php $puedeCrearSeccion = true; require __DIR__ . '/_sin-secciones.php'; ?>
    </div>
    <div class="card" x-show="vista?.secciones.length > 0 && (!modalAbierto || !regresarAVista)">
        <?php require __DIR__ . '/_vista-publicacion.php'; ?>
    </div>
    <?php require __DIR__ . '/_editor.php'; ?>
</section>
</div>
