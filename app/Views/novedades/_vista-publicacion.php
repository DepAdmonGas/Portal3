<div class="card-body p-0" tabindex="-1" x-ref="previewTitulo">
    <ul class="list-group list-group-flush">
        <template x-for="(parte, posicion) in vista?.secciones || []" :key="parte.modulo_id">
            <li class="list-group-item bg-transparent px-3 px-md-4 py-4 novedades-seccion-editor">
                <span class="novedades-icono bg-primary-subtle text-primary" aria-hidden="true"><i class="ti ti-speakerphone"></i></span>
                <div class="novedades-seccion-editor-contenido">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
                        <div class="novedades-seccion-editor-titulo">
                            <h2 class="h5 fw-semibold text-body-emphasis mb-1" x-text="parte.titulo"></h2>
                            <p class="d-flex flex-wrap align-items-center gap-2 small text-body-secondary mb-0">
                                <span x-text="parte.modulo"></span>
                                <span class="badge bg-primary-subtle text-primary" x-show="parte.version" x-text="parte.version"></span>
                            </p>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <button type="button" class="btn btn-sm btn-outline-primary" @click="editar(posicion)" :disabled="ocupado || modalAbierto"
                                :aria-label="'Editar ' + parte.modulo"><i class="ti ti-edit me-1" aria-hidden="true"></i>Editar</button>
                            <button type="button" class="btn btn-sm bg-danger-subtle text-danger"
                                :disabled="ocupado || modalAbierto" @click="eliminarNovedad(vista, parte)" :aria-label="'Eliminar ' + parte.modulo"><i class="ti ti-trash me-1" aria-hidden="true"></i>Eliminar</button>
                        </div>
                    </div>
                    <?php require __DIR__ . '/_cambios.php'; ?>
                </div>
            </li>
        </template>
    </ul>
</div>

<div class="card-footer bg-body-tertiary border-top" x-show="vista && !vista.publicado_en">
    <div class="d-flex flex-wrap justify-content-end align-items-center gap-3">
        <p class="small text-body-secondary me-auto mb-0" x-show="vista?.secciones.length">Se publicarán todas las secciones del borrador.</p>
        <button type="button" class="btn btn-success" :disabled="!vista?.secciones.length || ocupado || modalAbierto" @click="publicar()">
            <span class="spinner-border spinner-border-sm me-1" x-show="ocupado" aria-hidden="true"></span>
            <i class="ti ti-check me-1" x-show="!ocupado" aria-hidden="true"></i>
            Publicar
        </button>
    </div>
</div>

