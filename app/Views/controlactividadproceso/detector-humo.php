<div id="container" class="mb-4"
    data-module-station-key="<?= htmlspecialchars($moduleStationKey ?? '', ENT_QUOTES, 'UTF-8') ?>"
    data-estacion-id="<?= (int) ($estacionId ?? 0) ?>"
x-data="{ ...actions(), ...detectorHumo()}">

<?php if (empty($estacionId)): ?>
    <div id="sasisopa-empty-message"
         class="alert alert-secondary border-0 text-center text-muted py-4 mt-4">
        Debes de seleccionar una estación del menú superior para poder visualizar los elementos de SASISOPA.
    </div>
<?php else: ?>

<div class="row g-0 ms-auto w-100 justify-content-end">
                    <div class="col-12 col-md-auto d-grid mb-3 mt-3">
                      
      <?= 
        !empty($permisos['crear']) ? 
        '<button type="button" class="btn bg-primary-subtle text-primary" @click="modalopen()">
        <i class="ti ti-plus"></i> Nuevo
        </button>' 
        : '' 
        ?>   
                    </div>
                  </div>
  
  

  <div class="datatables mt-3">
        <div class="table-responsive pb-4 overflow-x-auto overflow-y-hidden">
      <table id="table-detector-humo" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
        <thead>
          <tr>
           <th class="text-center align-middle" width="96px">No. Detector</th>
            <th class="text-center align-middle">Ubicación</th>
          <th class="text-center align-middle" width="48px">
          <a class="text-muted"><i class="ti ti-trash text-danger fs-6"></i></a>
          </th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
    </div>
  </div>

  <!--- Modal nuevo -->

    <div class="modal fade" id="modalNuevo" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">

    <div class="modal-header modal-colored-header bg-primary text-white">
        <h4 class="modal-title text-white">
        <i class="ti ti-alarm-smoke ms-2"></i>
        Nuevo Detector de Humo
        </h4>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" @click="closeModal()"></button>
    </div>

    <div class="modal-body">


        <label class="form-label">* No. Detector:</label>
        <input type="number" class="form-control mb-3" x-model="no_detector"
                :class="errors.no_detector ? 'is-invalid' : ''"
                @input="errors.no_detector = false" />

        <label class="form-label">* Ubicación:</label>
        <textarea class="form-control " x-model="ubicacion"
                :class="errors.ubicacion ? 'is-invalid' : ''"
                @input="errors.ubicacion = false"></textarea>

    </div>

    <div class="modal-footer">
      <div class="row g-0 ms-auto w-100 justify-content-end">
                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                              <button class="btn bg-danger-subtle text-danger" @click="closeModal()"><i class="ti ti-x"></i> Cancelar</button>

                    </div>
                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                             <button class="btn btn-success" @click="guardar()"><i class="ti ti-check"></i> Guardar
                    </div>
                  </div>
        </button>
    </div>

    </div>
    </div>
    </div>

<?php endif; ?>

</div>
