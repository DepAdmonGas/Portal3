<li class="nav-item dropdown nav-icon-hover-bg rounded-circle" data-portal3-novedades x-data="novedadesCampana()" @novedad-leida.window="cargar()">
    <button type="button" class="nav-link position-relative border-0 bg-transparent"
        data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
        :aria-label="pendientes ? 'Novedades, ' + pendientes + ' pendientes' : 'Novedades de Portal3'">
        <i class="ti ti-bell" aria-hidden="true"></i>
        <span class="badge-historico position-absolute m-0 novedades-indicador" x-cloak
            x-show="pendientes" aria-hidden="true" x-text="pendientes > 99 ? '99+' : pendientes"></span>
    </button>
    <div class="dropdown-menu dropdown-menu-end shadow p-0 novedades-menu">
        <div class="d-flex justify-content-between align-items-center gap-2 px-3 py-3 border-bottom">
            <h2 class="h6 mb-0">Novedades de Portal3</h2>
            <span class="badge rounded-pill bg-primary-subtle text-primary" x-show="pendientes" x-text="pendientes + ' pendientes'"></span>
        </div>
        <div class="list-group list-group-flush overflow-auto novedades-lista">
            <p class="px-3 py-3 mb-0 text-body-secondary" x-show="cargando">Consultando novedades…</p>
            <p class="px-3 py-3 mb-0 text-body-secondary" x-show="!cargando && !error && !avisos.length">Todavía no hay novedades disponibles.</p>
            <div class="px-3 py-3" x-show="error" role="status">
                <p class="small text-danger mb-2" x-text="error"></p>
                <button type="button" class="btn btn-sm btn-outline-primary" @click="cargar()">Volver a intentar</button>
            </div>
            <template x-for="aviso in avisos" :key="aviso.id">
                <button type="button" class="list-group-item list-group-item-action d-flex align-items-start gap-2 px-3 py-3 text-start"
                    @click="abrir(aviso.id)">
                    <span class="rounded-circle bg-primary-subtle text-primary d-inline-flex flex-shrink-0 p-2" aria-hidden="true"><i class="ti ti-speakerphone"></i></span>
                    <span class="novedades-aviso flex-grow-1">
                        <span class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-2">
                            <span class="small text-body-secondary" x-text="fechaNovedad(aviso.fecha)"></span>
                            <span x-show="aviso.pendiente" class="badge bg-primary">Nueva</span>
                        </span>
                        <span class="d-grid gap-2">
                            <template x-for="seccion in aviso.secciones" :key="seccion.modulo_id">
                                <span class="d-flex justify-content-between align-items-start gap-2">
                                    <span class="novedades-aviso">
                                        <span class="d-block fw-semibold text-body-emphasis" x-text="encabezadoNovedad(seccion).titulo"></span>
                                        <span class="d-block small text-body-secondary" x-show="encabezadoNovedad(seccion).contexto"
                                            x-text="encabezadoNovedad(seccion).contexto"></span>
                                    </span>
                                    <small class="badge bg-primary-subtle text-primary text-nowrap flex-shrink-0"
                                        x-show="seccion.version" x-text="seccion.version"></small>
                                </span>
                            </template>
                        </span>
                    </span>
                </button>
            </template>
        </div>
        <div class="px-3 py-3 border-top">
            <a class="btn btn-outline-primary w-100 d-inline-flex justify-content-center align-items-center gap-2" href="/novedades">
                <i class="ti ti-eye" aria-hidden="true"></i>Ver historial
            </a>
        </div>
    </div>
</li>
