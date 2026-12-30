<li class="nav-item dropdown nav-icon-hover-bg rounded-circle novedades-barra" data-portal3-novedades x-data="novedadesCampana()"
    @novedad-leida.window="actualizar('novedades')" @notificacion-leida.window="actualizar('notificaciones')">
    <button type="button" class="nav-link position-relative border-0 bg-transparent"
        data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
        :aria-label="pendientes ? 'Notificaciones Portal3, ' + pendientes + ' pendientes' : 'Notificaciones Portal3'">
        <i class="ti ti-bell" aria-hidden="true"></i>
        <span class="badge-historico position-absolute m-0 novedades-indicador novedades-indicador-campana" x-cloak
            x-show="pendientes" aria-hidden="true" x-text="pendientes > 99 ? '99+' : pendientes"></span>
    </button>
    <div class="dropdown-menu dropdown-menu-end shadow p-0 novedades-menu">
        <div class="px-3 pt-3 border-bottom novedades-menu-cabecera">
            <div class="d-flex align-items-center gap-2 novedades-menu-titulo">
                <h2 class="h6 mb-0">Notificaciones</h2>
                <span class="badge rounded-pill bg-primary-subtle text-primary" x-show="pendientes"
                    x-text="pendientes + (pendientes === 1 ? ' nueva' : ' nuevas')"></span>
            </div>
            <div class="nav nav-underline small gap-3" role="tablist" aria-label="Filtrar notificaciones">
                <button type="button" class="nav-link d-inline-flex align-items-center gap-1 px-0 py-2" role="tab"
                    :aria-selected="filtro === 'todas'" :class="{ 'active fw-semibold': filtro === 'todas' }" @click="filtro = 'todas'">
                    Todas
                </button>
                <button type="button" class="nav-link d-inline-flex align-items-center gap-1 px-0 py-2" role="tab"
                    :aria-selected="filtro === 'pendientes'" :class="{ 'active fw-semibold': filtro === 'pendientes' }" @click="filtro = 'pendientes'">
                    No leídas <span class="badge rounded-pill bg-primary-subtle text-primary" x-text="pendientes"></span>
                </button>
            </div>
        </div>
        <div class="list-group list-group-flush overflow-auto novedades-lista">
            <p class="px-3 py-4 mb-0 text-center text-body-secondary small" x-show="cargando">Consultando notificaciones…</p>
            <div class="px-3 py-4 text-center small" x-show="!cargando && !error && !elementosCampana().length">
                <p class="mb-0 text-body-secondary"
                    x-text="filtro === 'pendientes' ? 'Estás al día. No tienes notificaciones sin leer.' : 'Todavía no hay notificaciones.'"></p>
                <button type="button" class="btn btn-sm btn-link mt-1" x-show="filtro === 'pendientes' && total"
                    @click="filtro = 'todas'">Ver todas</button>
            </div>
            <div class="px-3 py-3" x-show="error" role="status">
                <p class="small text-danger mb-2" x-text="error"></p>
                <button type="button" class="btn btn-sm btn-outline-primary" @click="cargar()">Volver a intentar</button>
            </div>
            <template x-for="elemento in elementosCampana()" :key="elemento.tipo + '-' + elemento.id">
                <button type="button" class="novedades-campana-item list-group-item list-group-item-action d-flex align-items-start gap-3 px-3 py-3 text-start"
                    :class="elemento.pendiente ? 'novedades-campana-nueva' : ''"
                    @click="elemento.tipo === 'notificacion' ? abrirNotificacion(elemento.dato) : abrir(elemento.dato.id)">
                    <span class="rounded-circle bg-primary-subtle text-primary d-inline-flex flex-shrink-0 p-2 mt-1" aria-hidden="true">
                        <i :class="elemento.tipo === 'notificacion' ? 'ti ti-bell-ringing' : 'ti ti-speakerphone'"></i>
                    </span>
                    <span class="novedades-aviso flex-grow-1">
                        <span class="d-flex justify-content-between align-items-start gap-2">
                            <span class="small fw-semibold text-body-emphasis" x-text="elemento.titulo"></span>
                            <span class="novedades-punto-nuevo flex-shrink-0 mt-1" x-show="elemento.pendiente" aria-label="No leída"></span>
                        </span>
                        <span class="d-block small text-body-secondary mt-1" x-text="elemento.resumen"></span>
                        <span class="d-block small text-body-tertiary mt-1" x-text="fechaNovedad(elemento.fecha)"></span>
                    </span>
                </button>
            </template>
        </div>
        <div class="px-3 py-3 border-top novedades-menu-pie">
            <button type="button" class="btn btn-success w-100 d-inline-flex justify-content-center align-items-center gap-2 mb-2"
                x-show="pendientes > 0" x-cloak @click="marcarTodas()" :disabled="!pendientes || marcandoTodas">
                <i class="ti ti-checks" aria-hidden="true"></i>Marcar todo como leído
            </button>
            <a class="btn btn-outline-primary w-100 d-inline-flex justify-content-center align-items-center gap-2" href="/notificaciones">
                <i class="ti ti-eye" aria-hidden="true"></i>Ver notificaciones
            </a>
            <a class="btn btn-outline-primary w-100 d-inline-flex justify-content-center align-items-center gap-2 mt-2" href="/novedades">
                <i class="ti ti-speakerphone" aria-hidden="true"></i>Ver novedades publicadas
            </a>
        </div>
    </div>
    <template x-teleport="[data-portal3-notification-toggle]">
        <span class="badge-historico position-absolute m-0 novedades-indicador novedades-indicador-menu" x-cloak
            x-show="pendientes" aria-hidden="true" x-text="pendientes > 99 ? '99+' : pendientes"></span>
    </template>
    <span class="visually-hidden" role="status" x-text="toastVisible ? 'Tienes notificaciones nuevas en Portal3.' : ''"></span>
    <template x-teleport="body">
        <div class="novedades-alerta" data-portal3-novedades x-show="toastVisible" x-cloak>
            <div class="novedades-alerta-tarjeta">
                <button type="button" class="novedades-alerta-accion" @click.stop="mostrarNotificaciones()">
                    <span class="novedades-icono bg-primary-subtle text-primary novedades-alerta-icono" aria-hidden="true">
                        <i class="ti ti-bell-ringing"></i>
                    </span>
                    <span class="novedades-alerta-contenido">
                        <span class="d-block fw-semibold text-body-emphasis mb-1"
                            x-text="toastCantidad === 1 ? 'Nueva notificación' : toastCantidad + ' notificaciones nuevas'"></span>
                        <span class="novedades-alerta-resumen small text-body-secondary" x-text="toastTitulo"></span>
                    </span>
                    <span class="visually-hidden">Abrir notificaciones no leídas</span>
                </button>
                <button type="button" class="btn-close novedades-alerta-cerrar" aria-label="Cerrar alerta"
                    @click.stop="cerrarAlerta()"></button>
                <div class="novedades-alerta-progreso" aria-hidden="true"
                    :class="toastTimerKey % 2 ? 'novedades-alerta-progreso-a' : 'novedades-alerta-progreso-b'"></div>
            </div>
        </div>
    </template>
</li>
