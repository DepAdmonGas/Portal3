<div class="modal fade" id="modalArsh" tabindex="-1" aria-labelledby="tituloModalArsh" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="formArsh" class="modal-content" enctype="multipart/form-data" novalidate>
            <div class="modal-header bg-primary text-white">
                <h5 id="tituloModalArsh" class="modal-title text-white">
                    <i id="iconoTituloArsh" class="ti ti-plus me-1" aria-hidden="true"></i>
                    <span id="textoTituloArsh">Nuevo análisis de riesgo</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div id="errorArsh" class="alert alert-danger d-none" role="alert"></div>
                <input type="hidden" name="id" value="0">
                <div class="mb-3">
                    <label for="fechaArsh" class="form-label"><span class="text-danger" aria-hidden="true">*</span> Fecha:</label>
                    <input type="date" id="fechaArsh" name="fecha" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label for="descripcionArsh" class="form-label"><span class="text-danger" aria-hidden="true">*</span> Descripción:</label>
                    <textarea id="descripcionArsh" name="descripcion" class="form-control" rows="3" required></textarea>
                </div>
                <div>
                    <label for="documentoArsh" class="form-label"><span id="documentoArshObligatorio" class="text-danger" aria-hidden="true">*</span> Documento PDF:</label>
                    <input type="file" id="documentoArsh" name="documento" class="form-control" accept=".pdf,application/pdf" aria-describedby="ayudaDocumentoArsh" required>
                    <div id="ayudaDocumentoArsh" class="form-text"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
                    <i class="ti ti-x" aria-hidden="true"></i> Cancelar
                </button>
                <button type="submit" class="btn btn-success">
                    <i class="ti ti-check" aria-hidden="true"></i> Guardar
                </button>
            </div>
        </form>
    </div>
</div>
