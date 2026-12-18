<?php if (!$usuarioCurso): ?>
    <div class="alert alert-danger mt-3" role="alert">No se encontró el usuario solicitado.</div>
<?php else: ?>
    <div class="datatables mt-3">
        <div class="table-responsive">
            <table id="tablaCursosUsuario" class="table table-striped table-bordered align-middle text-nowrap w-100">
                <thead>
                    <tr>
                        <th class="text-center">Fecha programada</th>
                        <th>Módulo</th>
                        <th>Tema</th>
                        <th class="text-center">Fecha real</th>
                        <th class="text-center">Resultado</th>
                        <th class="text-center">Estatus</th>
                        <th class="text-center">PDF</th>
                        <th class="text-center">Acción</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
    <div id="cursosHabilitarConfig"
         data-csrf-token="<?= htmlspecialchars((string)$csrfToken, ENT_QUOTES, 'UTF-8') ?>"
         data-user-id="<?= (int)$idUsuarioCurso ?>"
         class="d-none"
         aria-hidden="true"></div>
<?php endif; ?>
