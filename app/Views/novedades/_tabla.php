<div x-show="error" class="alert alert-danger mb-3" role="alert">
    <span x-text="error"></span>
    <button class="btn btn-sm btn-outline-danger ms-2" type="button" @click="cargar()">Reintentar</button>
</div>

<div class="datatables" x-show="!error">
    <div class="table-responsive pb-4 overflow-x-auto overflow-y-hidden">
        <table x-ref="tabla" class="table table-striped table-bordered mb-0 text-nowrap text-center align-middle"
            aria-label="<?= $tablaAdministrativa ? 'Publicaciones de Sistemas' : 'Historial de novedades' ?>">
            <thead>
                <tr>
                    <?php if ($tablaAdministrativa): ?>
                        <th scope="col" width="72" class="text-center">#</th>
                    <?php endif; ?>
                    <th scope="col" class="text-center">Publicación</th>
                    <th scope="col" class="text-center">Módulo</th>
                    <th scope="col" class="text-center">Fecha</th>
                    <?php if ($tablaAdministrativa): ?>
                        <th scope="col" class="text-center">Responsable</th>
                    <?php endif; ?>
                    <th scope="col" class="text-center">Estado</th>
                    <th scope="col" width="48" class="text-center">
                        <i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i>
                        <span class="visually-hidden">Acciones</span>
                    </th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</div>
