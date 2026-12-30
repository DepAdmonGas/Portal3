<?php $tipoHistorial = $historialDeNovedades ? 'novedades' : 'notificaciones'; ?>
<section class="mt-3" data-portal3-novedades x-data="historialAvisos('<?= $tipoHistorial ?>')"
    @<?= $historialDeNovedades ? 'novedad-leida' : 'notificacion-leida' ?>.window="cargar()"
    @avisos-nuevos.window="if ($event.detail.tipo === '<?= $tipoHistorial ?>' && pagina === 1) cargar()" x-cloak>
    <header class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
        <p class="text-body-secondary mb-0">
            <?= $historialDeNovedades ? 'Publicaciones y actualizaciones de tus módulos.' : 'Avisos de Bitácora y del calendario de tu estación.' ?>
        </p>
        <?php if ($historialDeNovedades): ?>
            <a href="/notificaciones" class="btn btn-outline-primary">
                <i class="ti ti-bell-ringing me-1" aria-hidden="true"></i>Ver notificaciones
            </a>
        <?php else: ?>
            <a href="/novedades" class="btn btn-outline-primary">
                <i class="ti ti-speakerphone me-1" aria-hidden="true"></i>Ver novedades publicadas
            </a>
        <?php endif; ?>
    </header>

    <div class="card novedades-historial border shadow-sm">
        <div class="novedades-historial-barra px-3 px-md-4">
            <div class="nav nav-underline gap-3" role="group" aria-label="Filtrar por estado de lectura">
                <button type="button" class="nav-link px-0" :class="{ active: !soloPendientes }"
                    :aria-pressed="!soloPendientes" @click="filtrar(false)">Todas</button>
                <button type="button" class="nav-link px-0" :class="{ active: soloPendientes }"
                    :aria-pressed="soloPendientes" @click="filtrar(true)">
                    No leídas <span class="badge rounded-pill bg-primary-subtle text-primary ms-1" x-text="pendientes"></span>
                </button>
            </div>
            <label class="input-group input-group-sm novedades-historial-busqueda">
                <span class="input-group-text bg-body"><i class="ti ti-search" aria-hidden="true"></i></span>
                <input type="search" class="form-control" placeholder="Buscar en el historial" maxlength="100"
                    aria-label="Buscar en el historial" x-model.trim="busqueda" @input.debounce.300ms="buscar()">
            </label>
        </div>

        <div x-show="cargando" class="text-center py-4 text-body-secondary" role="status">
            <span class="spinner-border spinner-border-sm text-primary me-2" aria-hidden="true"></span>Consultando historial…
        </div>
        <div x-show="error" class="alert alert-danger m-3" role="alert">
            <span x-text="error"></span>
            <button type="button" class="btn btn-sm btn-outline-danger ms-2" @click="cargar()">Reintentar</button>
        </div>
        <div x-show="!cargando && !error && !grupos.length" class="text-center py-5 px-3">
            <i class="ti ti-bell-off fs-6 text-primary" aria-hidden="true"></i>
            <p class="text-body-secondary mt-2 mb-0"
                x-text="busqueda ? 'No hay coincidencias.' : soloPendientes ? 'No tienes avisos sin leer en esta sección.' : 'Todavía no hay registros disponibles.'"></p>
        </div>
        <div x-show="!error && !cargando">
            <template x-for="grupo in grupos" :key="grupo.nombre">
                <section>
                    <div class="novedades-historial-grupo px-3 px-md-4">
                        <h2 class="mb-0" x-text="grupo.nombre"></h2>
                        <span x-text="grupo.elementos.length + (grupo.elementos.length === 1 ? ' evento' : ' eventos')"></span>
                    </div>
                    <ul class="list-unstyled mb-0">
                        <template x-for="fila in grupo.elementos" :key="fila.id">
                            <li>
                                <button type="button" class="novedades-historial-fila px-3 px-md-4"
                                    :class="{ 'novedades-historial-nueva': fila.pendiente }"
                                    :aria-label="fila.titulo + (fila.pendiente ? ', no leída' : '')" @click="abrir(fila)">
                                    <span class="novedades-icono novedades-historial-icono bg-primary-subtle text-primary" aria-hidden="true">
                                        <i class="ti" :class="fila.icono"></i>
                                    </span>
                                    <span class="novedades-historial-contenido">
                                        <span class="novedades-historial-titulo" x-text="fila.titulo"></span>
                                        <span class="novedades-historial-resumen" x-show="fila.resumen" x-text="fila.resumen"></span>
                                        <span class="novedades-historial-etiquetas" x-show="fila.etiquetas.length">
                                            <template x-for="etiqueta in fila.etiquetas" :key="etiqueta">
                                                <span class="badge bg-secondary-subtle text-body-secondary fw-medium" x-text="etiqueta"></span>
                                            </template>
                                        </span>
                                    </span>
                                    <span class="novedades-historial-meta">
                                        <span class="novedades-historial-fecha">
                                            <span class="novedades-punto-nuevo flex-shrink-0" x-show="fila.pendiente" aria-hidden="true"></span>
                                            <time :datetime="fila.fecha.replace(' ', 'T')" :title="fechaNovedad(fila.fecha)" x-text="fila.hora"></time>
                                        </span>
                                        <i class="ti ti-chevron-right novedades-historial-flecha text-primary" aria-hidden="true"></i>
                                    </span>
                                </button>
                            </li>
                        </template>
                    </ul>
                </section>
            </template>
        </div>
        <?php if ($historialDeNovedades): ?>
            <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-top p-3"
                aria-label="Páginas del historial" x-show.important="!error && (pagina > 1 || hayMas)">
                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="cargando || pagina <= 1"
                    @click="cargar(pagina - 1)">Anterior</button>
                <span class="small text-body-secondary" x-text="'Página ' + pagina"></span>
                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="cargando || !hayMas"
                    @click="cargar(pagina + 1)">Siguiente</button>
            </nav>
        <?php endif; ?>
    </div>
</section>
