<p class="text-muted" x-show="ambito === 'usuario'">La configuración del usuario puede heredar o reemplazar las opciones del puesto.</p>
<div class="form-check form-switch mb-3">
    <input type="checkbox" class="form-check-input" id="cfg-multi-activo" x-model="formulario.activo">
    <label for="cfg-multi-activo" class="form-check-label">Habilitar configuración de multiestación</label>
</div>
<div class="row g-3">
    <?php foreach ([
        'estaciones' => ['Estaciones', 'estaciones'],
        'departamentos_puestos' => ['Departamentos por puesto', 'puestos'],
        'departamentos_localidades' => ['Departamentos por localidad', 'localidades'],
    ] as $campo => [$etiqueta, $catalogo]): ?>
        <div class="col-12">
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label" for="cfg-<?= $campo ?>"><?= $etiqueta ?>:</label>
                    <select id="cfg-<?= $campo ?>" class="form-select"
                            x-model="formulario.<?= $campo ?>.modo" @change="delete errores.<?= $campo ?>">
                        <option value="heredar" x-show="ambito === 'usuario'" :disabled="ambito !== 'usuario'">Heredar del puesto</option>
                        <option value="sin-lista">Sin lista explícita</option>
                        <option value="seleccionar">Elegir opciones</option>
                    </select>
                </div>
                <div class="col-12" x-show="formulario.<?= $campo ?>.modo === 'seleccionar'">
                    <label class="form-label" for="cfg-<?= $campo ?>-ids">
                        <span class="text-danger" aria-hidden="true">*</span> Selección de <?= mb_strtolower($etiqueta) ?>:
                    </label>
                    <fieldset class="border rounded p-3" :class="{ 'border-danger': errores.<?= $campo ?> }">
                        <legend class="float-none w-auto px-2 fs-6 fw-semibold mb-1"><?= $etiqueta ?></legend>
                        <div class="row g-2">
                            <template x-for="opcion in datos.<?= $catalogo ?> || []" :key="opcion.id">
                                <div class="col-12 col-md-6">
                                    <label class="form-check border rounded px-3 py-2 d-flex align-items-center gap-2 h-100">
                                        <input class="form-check-input ms-0 mt-0" type="checkbox" :value="String(opcion.id)"
                                               x-model="formulario.<?= $campo ?>.ids" :disabled="guardando || !puedeEditarFormulario"
                                               @change="delete errores.<?= $campo ?>">
                                        <span class="form-check-label" x-text="opcion.nombre"></span>
                                    </label>
                                </div>
                            </template>
                        </div>
                    </fieldset>
                    <div class="text-danger small mt-1" id="cfg-<?= $campo ?>-error" x-text="errores.<?= $campo ?>"></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
