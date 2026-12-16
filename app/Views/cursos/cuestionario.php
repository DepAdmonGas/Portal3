<?php if (!$tema): ?>
    <p class="alert alert-secondary border-0 text-center text-muted py-4 mt-4" role="status">No se encontró el tema solicitado.</p>
<?php else: ?>
    <section id="container" class="pt-3" x-data="{ ...actions(), ...cuestionario(<?= (int)$tema->id ?>) }">
        <div class="d-flex flex-wrap justify-content-end gap-2 mb-4">
            <button type="button" class="btn bg-primary-subtle text-primary" @click="abrirModalRespuesta()" <?= $preguntas->isEmpty() ? 'disabled' : '' ?>>
                <i class="ti ti-list me-1"></i>Nueva respuesta
            </button>
            <button type="button" class="btn bg-primary-subtle text-primary" @click="abrirModalPregunta()">
                <i class="ti ti-plus me-1"></i>Nueva pregunta
            </button>
        </div>

        <?php if ($preguntas->isEmpty()): ?>
            <p class="alert alert-secondary border-0 text-center text-muted py-4" role="status">Este tema aún no tiene preguntas. Usa «Nueva pregunta» para comenzar.</p>
        <?php else: ?>
            <div class="row g-3 pb-5">
                <?php foreach ($preguntas as $pregunta): ?>
                    <?php $listaRespuestas = $respuestas->get($pregunta->id, collect()); ?>
                    <div class="col-12 col-xl-6 d-flex">
                        <article class="card h-100 w-100 mb-0">
                            <div class="card-header bg-light-subtle">
                                <span class="small text-primary fw-semibold">Pregunta <?= (int)$pregunta->num_pregunta ?></span>
                                <h6 class="mb-0 mt-1"><?= htmlspecialchars($pregunta->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h6>
                            </div>
                            <div class="card-body">
                                <?php if ($listaRespuestas->isEmpty()): ?>
                                    <p class="text-muted mb-0">Sin respuestas registradas.</p>
                                <?php else: ?>
                                    <fieldset class="mb-0">
                                        <legend class="visually-hidden">Respuesta correcta de la pregunta <?= (int)$pregunta->num_pregunta ?></legend>
                                        <div class="d-flex flex-column gap-2">
                                            <?php foreach ($listaRespuestas as $respuesta): ?>
                                                <label class="form-check mb-0">
                                                    <input type="radio" class="form-check-input"
                                                           name="pregunta-<?= (int)$pregunta->id ?>" value="<?= (int)$respuesta->id ?>"
                                                           <?= (int)$respuesta->valor === 1 ? 'checked' : '' ?>
                                                           :disabled="marcandoRespuesta"
                                                           @change="marcarRespuesta($event, <?= (int)$pregunta->id ?>)">
                                                    <span class="form-check-label"><?= htmlspecialchars($respuesta->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                <?php endif; ?>
                            </div>
                            <div class="card-footer bg-transparent d-flex flex-wrap justify-content-end gap-2">
                                <button type="button" class="btn bg-primary-subtle text-primary"
                                        data-titulo="<?= htmlspecialchars($pregunta->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                                        @click="abrirModalPregunta(<?= (int)$pregunta->id ?>, $el.dataset.titulo)">
                                    <i class="ti ti-edit me-1"></i>Editar pregunta
                                </button>
                                <button type="button" class="btn bg-primary-subtle text-primary" @click="abrirModalRespuesta(<?= (int)$pregunta->id ?>)">
                                    <i class="ti ti-plus me-1"></i>Nueva respuesta
                                </button>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="modal fade" id="modalPregunta" tabindex="-1" aria-labelledby="tituloModalPregunta" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" @submit.prevent="guardarPregunta()" novalidate>
                    <div class="modal-header bg-primary">
                        <h5 class="modal-title text-white" id="tituloModalPregunta"><i class="ti me-1" :class="pregunta.id ? 'ti-edit' : 'ti-plus'"></i><span x-text="pregunta.id ? 'Editar pregunta' : 'Nueva pregunta'"></span></h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="guardando"></button>
                    </div>
                    <div class="modal-body">
                        <label for="textoPreguntaCurso" class="form-label"><span class="text-danger">*</span> Pregunta:</label>
                        <textarea id="textoPreguntaCurso" rows="3" class="form-control" x-model="pregunta.titulo" :class="{ 'is-invalid': errores.includes('pregunta') }" @input="limpiarError('pregunta')" required></textarea>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando"><i class="ti ti-x"></i> Cancelar</button>
                        <button type="submit" class="btn btn-success" :disabled="guardando"><i class="ti ti-check me-1"></i>Guardar</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="modal fade" id="modalRespuesta" tabindex="-1" aria-labelledby="tituloModalRespuesta" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" @submit.prevent="guardarRespuesta()" novalidate>
                    <div class="modal-header bg-primary">
                        <h5 class="modal-title text-white" id="tituloModalRespuesta"><i class="ti ti-plus me-1"></i>Nueva respuesta</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="guardando"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="preguntaDeLaRespuesta" class="form-label"><span class="text-danger">*</span> Pregunta:</label>
                            <select id="preguntaDeLaRespuesta" class="form-select" x-model="nuevaRespuesta.id_pregunta" :class="{ 'is-invalid': errores.includes('pregunta') }" @change="limpiarError('pregunta')" required>
                                <option value="">Selecciona una pregunta</option>
                                <?php foreach ($preguntas as $pregunta): ?>
                                    <option value="<?= (int)$pregunta->id ?>"><?= htmlspecialchars($pregunta->titulo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <label for="textoRespuestaCurso" class="form-label"><span class="text-danger">*</span> Respuesta:</label>
                        <textarea id="textoRespuestaCurso" rows="3" class="form-control" x-model="nuevaRespuesta.titulo" :class="{ 'is-invalid': errores.includes('respuesta') }" @input="limpiarError('respuesta')" required></textarea>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="guardando"><i class="ti ti-x"></i> Cancelar</button>
                        <button type="submit" class="btn btn-success" :disabled="guardando"><i class="ti ti-check me-1"></i>Guardar</button>
                    </div>
                </form>
            </div>
        </div>
    </section>
<?php endif; ?>
