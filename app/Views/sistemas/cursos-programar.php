<section id="cursosProgramar" class="datatables" data-year="<?= (int)$year ?>">
    <p id="estadoProgramacionCursos" class="alert alert-secondary border-0 text-center text-muted py-4 mt-4 d-none" role="status">
        Selecciona una estación del menú superior para consultar los cursos faltantes.
    </p>
    <div id="errorProgramacionCursos" class="alert alert-danger mt-4 d-none" role="alert"></div>
    <div id="resumenProgramacionCursos" class="pt-3 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-end gap-3 mb-3">
            <label class="form-check mb-0 me-auto">
                <input id="seleccionarPersonalProgramacion" class="form-check-input" type="checkbox" disabled>
                <span class="form-check-label">Seleccionar a todo el personal con cursos por programar</span>
            </label>
            <span id="conteoProgramacionCursos" class="small text-muted" role="status"></span>
            <button id="abrirProgramacionCursos" type="button" class="btn bg-primary-subtle text-primary"
                    data-bs-toggle="modal" data-bs-target="#modalProgramacionCursos" disabled>
                <i class="ti ti-calendar-plus"></i> Programar cursos
            </button>
        </div>
        <p id="avisoFechasProgramacionCursos" class="alert alert-warning d-none" role="status">
            Los cursos sin fecha disponible quedan fuera para conservar el orden de los temas y las fechas existentes.
        </p>
        <div class="table-responsive">
            <table id="tablaProgramacionCursos" class="table table-striped table-bordered align-middle text-nowrap w-100">
                <thead>
                    <tr>
                        <th class="text-center">#</th>
                        <th>Nombre del personal</th>
                        <th class="text-center">Ya asignados</th>
                        <th class="text-center">Por programar</th>
                        <th class="text-center">Sin fecha disponible</th>
                        <th class="text-center">Estatus</th>
                        <th class="text-center px-0" style="width:48px" title="Seleccionar">
                            <i class="ti ti-school fs-6 text-muted" aria-hidden="true"></i>
                            <span class="visually-hidden">Seleccionar</span>
                        </th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</section>

<div class="modal fade" id="modalProgramacionCursos" tabindex="-1" aria-labelledby="tituloProgramacionCursos" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="formProgramacionCursos" class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 id="tituloProgramacionCursos" class="modal-title text-white"><i class="ti ti-calendar-plus me-1"></i> Programar cursos</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <dl class="mb-3">
                    <dt class="form-label mb-1">Periodo a programar:</dt>
                    <dd class="text-muted mb-3"><?= (int)$year ?></dd>
                    <dt class="form-label mb-1">Nombre de la estación:</dt>
                    <dd id="estacionProgramacionCursos" class="text-muted mb-0"></dd>
                </dl>
                <p id="detalleProgramacionCursos" class="alert alert-info mb-3"></p>
                <p class="small text-muted mb-0">Los cursos quedarán pendientes. Las fechas se distribuirán del primer tema al último, dentro del periodo seleccionado.</p>
                <div id="errorGuardarProgramacion" class="alert alert-danger d-none mt-3 mb-0" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x"></i> Cancelar</button>
                <button id="guardarProgramacionCursos" type="submit" class="btn btn-success" disabled><i class="ti ti-check"></i> Programar</button>
            </div>
        </form>
    </div>
</div>
