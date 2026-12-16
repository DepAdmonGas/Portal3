<?php
$escape = static fn (string $valor): string => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
?>
<div id="container" class="mt-4 pb-4" x-data="administracionConfiguracion()"
     data-seccion="<?= $escape($seccion) ?>"
     data-ambito="<?= $escape($ambito) ?>"
     data-usuario="<?= $usuarioSeleccionado ? (int)$usuarioSeleccionado->id : '' ?>"
     data-usuario-nombre="<?= $escape($usuarioSeleccionado ? $usuarioSeleccionado->nombre . ($usuarioSeleccionado->puesto?->tipo_puesto ? ' · ' . $usuarioSeleccionado->puesto->tipo_puesto : '') : '') ?>"
     data-crear="<?= (int)!empty($permisos['crear']) ?>"
     data-editar="<?= (int)!empty($permisos['editar']) ?>"
     data-eliminar="<?= (int)!empty($permisos['eliminar']) ?>">
    <p x-show="cargando && !listo" role="status" class="text-muted" x-cloak>Consultando configuración…</p>
    <template x-if="error">
        <div class="alert alert-danger" role="alert">
            <div class="d-flex align-items-center justify-content-between gap-2">
                <span x-text="error"></span>
                <button @click="cargar()" type="button" class="btn bg-danger-subtle text-danger">Reintentar</button>
            </div>
        </div>
    </template>

    <div x-show="listo || ambito === 'indice'" x-cloak>
        <?php if ($seccion === 'sidebar'): ?>
            <?php if ($ambito === 'indice'): ?>
                <section class="mb-4">
                    <div class="row g-3" role="navigation" aria-label="Secciones de menús laterales">
                        <?php foreach ([
                            ['Home', 'Administra las entradas del menú general.', 'ti-home', '/configuracion/administracion/sidebar/home'],
                            ['Departamento Operativo', 'Consulta y organiza los submódulos del menú operativo.', 'ti-sitemap', '/configuracion/administracion/sidebar/operativo'],
                            ['Excepciones por usuario', 'Busca al personal y configura sus módulos visibles.', 'ti-users', '/configuracion/administracion/sidebar/usuarios'],
                        ] as [$nombre, $descripcion, $icono, $url]): ?>
                            <div class="col-lg-4 col-md-6 col-12 d-flex">
                                <a href="<?= $escape($url) ?>" class="text-decoration-none d-flex flex-column w-100">
                                    <div class="card body-container-do overflow-hidden card-hover shadow-sm flex-grow-1">
                                        <div class="d-flex align-items-center flex-grow-1">
                                            <div class="icon-container-do">
                                                <span class="h3 text-white mb-0"><i class="ti <?= $escape($icono) ?> fs-9" aria-hidden="true"></i></span>
                                            </div>
                                            <div class="p-3 p-xl-4 flex-grow-1">
                                                <h3 class="h5 text-white mb-0"><?= $escape($nombre) ?></h3>
                                                <p class="text-white small mt-1 mb-0"><?= $escape($descripcion) ?></p>
                                            </div>
                                            <i class="ti ti-arrow-right fs-8 text-white me-3" aria-hidden="true"></i>
                                        </div>
                                    </div>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php else: ?>
                <?php
                $descripcionVista = match ($ambito) {
                    'home' => 'Consulta y edita el nombre, icono y orden de las entradas del menú general.',
                    'operativo' => 'Consulta los submódulos y configura su visibilidad, prioridad y orden.',
                    'usuario' => $usuarioSeleccionado
                        ? 'Consulta los módulos operativos de esta persona y define si cada uno hereda, se muestra o se oculta.'
                        : 'Busca a una persona y selecciona Configurar para revisar sus módulos y excepciones.',
                    default => '',
                };
                ?>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                    <div>
                        <?php if ($usuarioSeleccionado): ?>
                            <h2 class="h5 mb-1"><?= $escape($usuarioSeleccionado->nombre) ?></h2>
                            <p class="text-muted small mb-0">
                                <?= $usuarioSeleccionado->puesto?->tipo_puesto ? $escape($usuarioSeleccionado->puesto->tipo_puesto) . ' · ' : '' ?>
                                <?= $escape($descripcionVista) ?>
                            </p>
                        <?php else: ?>
                            <p class="text-muted mb-0"><?= $escape($descripcionVista) ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($seccion === 'multiestacion'): ?>
            <div class="row g-3 align-items-end mb-3">
                <?php if ($seccion === 'multiestacion'): ?>
                    <div class="col-md-4 ms-md-auto">
                        <label for="cfg-ambito" class="visually-hidden">Asignar por</label>
                        <select id="cfg-ambito" class="form-select" x-ref="ambito" x-model="ambito" @change="cambiarAmbito()">
                            <option value="puesto">Puesto</option>
                            <option value="usuario">Usuario</option>
                        </select>
                    </div>
                <?php endif; ?>
            </div>
        <?php elseif (!empty($permisos['crear']) && ($seccion === 'selectores' || ($seccion === 'sidebar' && $ambito === 'home'))): ?>
            <div class="d-flex justify-content-end mb-3">
                <button type="button" class="btn bg-primary-subtle text-primary" x-ref="nuevo" @click="nuevoRegistro()">
                    <i class="ti ti-plus me-1" aria-hidden="true"></i><span x-text="seccion === 'sidebar' ? 'Nueva entrada' : 'Nuevo'"></span>
                </button>
            </div>
        <?php endif; ?>
        <?php if (!($seccion === 'sidebar' && $ambito === 'indice')): ?>
        <div class="datatables">
            <div class="table-responsive pb-4 overflow-x-auto overflow-y-hidden">
                <table id="tabla-configuracion-<?= $escape($seccion) ?>" x-ref="tabla"
                       class="table table-striped table-bordered mb-0 text-nowrap align-middle w-100">
                    <thead>
                        <tr>
                            <th scope="col"><span x-text="encabezadoElemento"></span></th>
                            <th scope="col" class="text-center"><span x-text="encabezadoGrupo"></span></th>
                            <th scope="col" class="text-center"><span x-text="encabezadoOrden"></span></th>
                            <th scope="col" class="text-center">Estado</th>
                            <th scope="col" class="text-center"><i class="ti ti-dots-vertical fs-6 text-muted" aria-hidden="true"></i><span class="visually-hidden">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </div>


    <div class="modal fade" id="cfg-modal" x-ref="modal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false"
         aria-labelledby="cfg-modal-titulo" aria-hidden="true" x-cloak>
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <form class="modal-content" @submit.prevent="guardar()" novalidate>
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <h2 class="modal-title h5 text-white mb-0" id="cfg-modal-titulo">
                        <i class="ti me-1" :class="existe ? 'ti-edit' : 'ti-plus'" aria-hidden="true"></i>
                        <span x-text="tituloModal"></span>
                    </h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" :disabled="guardando" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold mb-3" x-show="contextoModal" x-text="contextoModal"></p>
                    <div class="alert alert-danger" role="alert" x-show="errorFormulario" x-text="errorFormulario"></div>
                    <fieldset :disabled="guardando || !puedeEditarFormulario">
                        <?php require __DIR__ . '/_administracion-' . $seccion . '.php'; ?>
                    </fieldset>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando">
                        <i class="ti ti-x me-1" aria-hidden="true"></i><span x-text="puedeEditarFormulario ? 'Cancelar' : 'Cerrar'"></span>
                    </button>
                    <button type="submit" class="btn btn-success" x-show="puedeEditarFormulario" :disabled="!puedeGuardar || guardando">
                        <i class="ti ti-check me-1" aria-hidden="true"></i><span x-text="guardando ? 'Guardando…' : 'Guardar'"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
