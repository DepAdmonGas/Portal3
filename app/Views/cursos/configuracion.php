<section id="container" class="datatables pt-3" @click="editarCurso($event)" x-data="{ ...actions(), ...cursos() }">
    <div class="d-flex flex-wrap justify-content-end gap-2 mb-3">
        <button type="button" class="btn bg-primary-subtle text-primary" @click="abrirModalModulo()">
            <i class="ti ti-folders me-1"></i>Módulos
        </button>
        <button type="button" class="btn bg-primary-subtle text-primary" @click="abrirModalTema()">
            <i class="ti ti-plus me-1"></i>Nuevo tema
        </button>
    </div>

    <div class="table-responsive">
        <table id="table-cursos" class="table table-striped table-bordered align-middle w-100">
            <thead>
                <tr>
                    <th scope="col" class="text-center">#</th>
                    <th scope="col">Módulo</th>
                    <th scope="col">Nombre del tema</th>
                    <th scope="col" class="text-center">Categoría</th>
                    <th scope="col" class="text-center px-0">
                        <i class="ti ti-file-type-pdf fs-7 text-muted" aria-hidden="true"></i>
                        <span class="visually-hidden">Material PDF</span>
                    </th>
                    <th scope="col" class="text-center px-0">
                        <i class="ti ti-dots-vertical fs-6 text-muted" aria-hidden="true"></i>
                        <span class="visually-hidden">Acciones</span>
                    </th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>

    <div class="modal fade" id="modalModulo" tabindex="-1" aria-labelledby="tituloModalModulo" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" @submit.prevent="guardarModulo()" novalidate>
                <div class="modal-header bg-primary">
                    <h5 class="modal-title text-white" id="tituloModalModulo"><i class="ti ti-folders me-1"></i>Módulos</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="guardando"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="nombreModuloCurso"><span class="text-danger">*</span> Nombre del módulo:</label>
                        <input id="nombreModuloCurso" class="form-control" x-model="nuevoModulo" :class="{ 'is-invalid': errores.includes('modulo') }" @input="limpiarError('modulo')" required>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered align-middle mb-0">
                            <thead><tr><th scope="col" class="text-center" style="width:48px">#</th><th scope="col">Módulo</th></tr></thead>
                            <tbody>
                                <?php foreach ($modulos as $modulo): ?>
                                    <tr>
                                        <td class="text-center"><?= (int)$modulo->num_modulo ?></td>
                                        <td><?= htmlspecialchars($modulo->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($modulos->isEmpty()): ?>
                                    <tr><td colspan="2" class="text-center text-muted">No hay módulos registrados.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando"><i class="ti ti-x"></i> Cerrar</button>
                    <button type="submit" class="btn btn-success" :disabled="guardando"><i class="ti ti-plus me-1"></i>Agregar módulo</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalTema" tabindex="-1" aria-labelledby="tituloModalTema" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" @submit.prevent="guardarTema()" novalidate>
                <div class="modal-header bg-primary">
                    <h5 class="modal-title text-white" id="tituloModalTema"><i class="ti ti-plus me-1"></i>Nuevo tema</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="guardando"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="moduloNuevoTema"><span class="text-danger">*</span> Módulo:</label>
                        <select id="moduloNuevoTema" class="form-select" x-model="nuevoTema.id_modulo" :class="{ 'is-invalid': errores.includes('modulo') }" @change="limpiarError('modulo')" required>
                            <option value="">Selecciona un módulo</option>
                            <?php foreach ($modulos as $modulo): ?>
                                <option value="<?= (int)$modulo->id ?>"><?= (int)$modulo->num_modulo ?> · <?= htmlspecialchars($modulo->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <label class="form-label" for="nombreNuevoTema"><span class="text-danger">*</span> Nombre del tema:</label>
                    <input id="nombreNuevoTema" class="form-control" x-model="nuevoTema.titulo" :class="{ 'is-invalid': errores.includes('titulo') }" @input="limpiarError('titulo')" required>
                    <div class="mt-3">
                        <label class="form-label" for="archivoNuevoTema">Curso en PDF:</label>
                        <input id="archivoNuevoTema" type="file" class="form-control" accept="application/pdf,.pdf" @change="nuevoTema.archivo = $event.target.files?.[0] || null">
                        <div class="form-text">Archivo PDF de hasta 10 MB. Opcional.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando"><i class="ti ti-x"></i> Cancelar</button>
                    <button type="submit" class="btn btn-success" :disabled="guardando"><i class="ti ti-check me-1"></i>Guardar</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalEditarCurso" tabindex="-1" aria-labelledby="tituloEditarCurso" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" @submit.prevent="guardarEdicion()" novalidate>
                <div class="modal-header bg-primary">
                    <h5 class="modal-title text-white" id="tituloEditarCurso"><i class="ti ti-edit me-1"></i>Editar configuración del tema</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="guardando"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="tituloEditarTema"><span class="text-danger">*</span> Nombre del tema:</label>
                        <input id="tituloEditarTema" class="form-control" x-model="edicion.titulo" :class="{ 'is-invalid': errores.includes('titulo') }" @input="limpiarError('titulo')" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="moduloEditarTema"><span class="text-danger">*</span> Nombre del módulo:</label>
                        <input id="moduloEditarTema" class="form-control" x-model="edicion.modulo" :class="{ 'is-invalid': errores.includes('modulo') }" @input="limpiarError('modulo')" aria-describedby="ayudaNombreModulo" required>
                        <div class="form-text" id="ayudaNombreModulo">El nombre del módulo se comparte con todos sus temas.</div>
                    </div>
                    <label class="form-label" for="categoriaEditarTema">Categoría:</label>
                    <select id="categoriaEditarTema" class="form-select" x-model="edicion.categoria">
                        <option value="">Selecciona una opción...</option>
                        <option value="SASISOPA">SASISOPA</option>
                        <option value="SGM">SGM</option>
                    </select>
                    <div class="mt-3">
                        <label class="form-label" for="archivoEditarTema">Curso en PDF:</label>
                        <input id="archivoEditarTema" type="file" class="form-control" accept="application/pdf,.pdf" @change="edicion.archivoNuevo = $event.target.files?.[0] || null">
                        <div class="form-text">Archivo PDF de hasta 10 MB. Si eliges uno, reemplazará el actual.</div>
                        <div class="form-text mt-2" x-show="edicion.archivo">
                            Archivo actual:
                            <a x-show="edicion.archivoDisponible" :href="edicion.archivoUrl" target="_blank" rel="noopener" x-text="edicion.archivo"></a>
                            <span x-show="!edicion.archivoDisponible" class="text-muted"><i class="ti ti-file-off fs-6 text-muted" aria-hidden="true"></i> No disponible</span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando"><i class="ti ti-x"></i> Cancelar</button>
                    <button type="submit" class="btn btn-success" :disabled="guardando"><i class="ti ti-check me-1"></i>Guardar</button>
                </div>
            </form>
        </div>
    </div>
</section>
