<?php $token = htmlspecialchars(\App\Core\CsrfToken::generate(), ENT_QUOTES, 'UTF-8'); ?>
<div class="modal fade" id="modalSemanaAguinaldo" tabindex="-1" aria-labelledby="tituloSemanaAguinaldo" aria-hidden="true" data-csrf-token="<?= $token ?>">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 id="tituloSemanaAguinaldo" class="modal-title text-white">
                    <i class="ti ti-gift me-1" aria-hidden="true"></i> Semana de aguinaldo
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div id="aguinaldo-mensaje" class="alert d-none" role="status"></div>
                <form id="formConsultarAguinaldo" method="post" action="/sistemas/aguinaldo/consultar" class="mb-3">
                    <label for="aguinaldo-year" class="form-label">Año de nómina</label>
                    <select id="aguinaldo-year" name="year" class="form-select">
                        <?php foreach ($anios as $anio): ?>
                            <option value="<?= (int)$anio ?>" <?= $anio === $year ? 'selected' : '' ?>><?= (int)$anio ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div id="aguinaldo-contenido">
                    <?php \App\Core\View::renderPartial('sistemas/aguinaldo-contenido', $datosAguinaldo); ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
                    <i class="ti ti-x" aria-hidden="true"></i> Cerrar
                </button>
                <button type="submit" id="aguinaldo-guardar" class="btn btn-success<?= $disponible && !$bloqueado ? '' : ' d-none' ?>" form="formSemanaAguinaldo">
                    <i class="ti ti-check me-1" aria-hidden="true"></i>Guardar
                </button>
            </div>
        </div>
    </div>
</div>
