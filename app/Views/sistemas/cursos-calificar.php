<section id="cursosCalificar" class="datatables pt-3" data-year="<?= (int)$year ?>">
    <div id="accionesCalificacion" class="d-none text-end mb-3">
        <span id="estadoPeriodoCalificacion" class="small text-muted me-2" role="status"></span>
        <button id="abrirLoteCalificaciones" type="button" class="btn bg-primary-subtle text-primary" disabled
                data-bs-toggle="modal" data-bs-target="#modalCalificarEstacion">
            <i class="ti ti-edit"></i> Calificar
        </button>
    </div>
    <div id="errorCalificaciones" class="alert alert-danger d-none" role="alert"></div>
    <div class="table-responsive">
        <table id="tablaCalificaciones" class="table table-striped table-bordered align-middle text-nowrap w-100">
            <thead>
                <tr>
                    <th class="text-center">#</th>
                    <th>Nombre del personal</th>
                    <th class="text-center">Estación</th>
                    <th>Módulo</th>
                    <th>Tema</th>
                    <th class="text-center">Fecha programada</th>
                    <th class="text-center">Fecha real</th>
                    <th class="text-center">Resultado</th>
                    <th class="text-center">Estatus</th>
                    <th class="text-center">Acción</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</section>

<div class="modal fade" id="modalCalificarEstacion" tabindex="-1" aria-labelledby="tituloCalificarEstacion" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="formCalificarLote" class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title text-white" id="tituloCalificarEstacion"><i class="ti ti-edit me-1"></i> Calificar cursos</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <dl class="mb-3">
                    <dt class="form-label mb-1">Periodo a calificar:</dt>
                    <dd class="text-muted mb-3"><?= (int)$year ?></dd>
                    <dt class="form-label mb-1">Nombre de la estación:</dt>
                    <dd id="estacionCalificacion" class="text-muted mb-0"></dd>
                </dl>
                <label for="umbralCalificacion" class="form-label"><span class="text-danger">*</span> Resultado menor o igual a:</label>
                <input id="umbralCalificacion" name="umbral" class="form-control" type="number"
                       min="0" max="100" step="1" value="80" required>
                <p id="resumenLoteCalificaciones" class="alert alert-info mt-3 mb-0" role="status">
                    <strong>Cursos que cumplen:</strong>
                    <span id="conteoLoteCalificaciones" class="d-block"></span>
                </p>
                <p class="small text-muted mt-2 mb-0">Portal3 asignará resultados de 85 a 100, usará la fecha programada como fecha real y marcará los cursos seleccionados como finalizados.</p>
                <div id="errorLoteCalificaciones" class="alert alert-danger d-none mt-3 mb-0" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x"></i> Cerrar</button>
                <button id="guardarLoteCalificaciones" type="submit" class="btn btn-success" disabled><i class="ti ti-check"></i> Calificar</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="modalCalificacion" tabindex="-1" aria-labelledby="tituloModalCalificacion" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="formCalificacion" class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title text-white" id="tituloModalCalificacion"><i class="ti ti-edit me-1"></i> Calificar curso</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1"><strong>Periodo a calificar:</strong> <?= (int)$year ?></p>
                <p class="mb-1"><strong>Nombre de la estación:</strong> <span id="estacionCalificacionIndividual"></span></p>
                <p id="detalleCalificacion" class="text-muted"></p>
                <div class="mb-3">
                    <label for="resultadoCalificacion" class="form-label"><span class="text-danger">*</span> Calificación (0 a 100):</label>
                    <input id="resultadoCalificacion" name="resultado" type="number" min="0" max="100" step="1" required class="form-control">
                </div>
                <p class="text-muted small mb-0">Al guardar, el curso quedará finalizado y se usará su fecha programada como fecha real.</p>
                <div id="errorGuardarCalificacion" class="alert alert-danger d-none mt-3 mb-0" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x"></i> Cancelar</button>
                <button type="submit" class="btn btn-success"><i class="ti ti-check"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>
