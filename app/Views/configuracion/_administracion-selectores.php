<p class="text-muted">Las ubicaciones que elijas estarán disponibles según los permisos de multiestación de cada usuario.</p>
<div class="row g-3">
    <div class="col-12">
        <label for="cfg-clave" class="form-label"><span class="text-danger" aria-hidden="true">*</span> Clave del módulo:</label>
        <input type="text" id="cfg-clave" class="form-control" maxlength="100" pattern="[a-z0-9][a-z0-9\-]*"
               required list="cfg-claves" x-model="formulario.modulo_key" :readonly="Boolean(id)"
               :class="{ 'is-invalid': errores.modulo_key }" @input="delete errores.modulo_key"
               :aria-invalid="Boolean(errores.modulo_key)" aria-describedby="cfg-clave-error">
        <div class="invalid-feedback" id="cfg-clave-error" x-text="errores.modulo_key"></div>
        <datalist id="cfg-claves">
            <template x-for="clave in datos.claves || []" :key="clave"><option :value="clave"></option></template>
        </datalist>
    </div>
    <div class="col-12">
        <label for="cfg-tipo" class="form-label"><span class="text-danger" aria-hidden="true">*</span> Tipo de selector:</label>
        <select id="cfg-tipo" class="form-select" x-model="formulario.tipo" required @change="delete errores.tipo_departamento">
            <option value="stations_only">Solo estaciones</option>
            <option value="stations_and_departments">Estaciones y departamentos</option>
        </select>
    </div>
    <div class="col-12">
        <label for="cfg-catalogo" class="form-label">
            <span class="text-danger" aria-hidden="true" x-show="formulario.tipo === 'stations_and_departments'">*</span> Catálogo de departamentos:
        </label>
        <select id="cfg-catalogo" class="form-select" x-model="formulario.tipo_departamento"
                :required="formulario.tipo === 'stations_and_departments'" @change="cambiarCatalogoDepartamentos()"
                :class="{ 'is-invalid': errores.tipo_departamento }"
                :aria-invalid="Boolean(errores.tipo_departamento)" aria-describedby="cfg-catalogo-error">
            <option value="">Sin catálogo</option>
            <option value="puestos">Puestos</option>
            <option value="localidades">Localidades</option>
        </select>
        <div class="invalid-feedback" id="cfg-catalogo-error" x-text="errores.tipo_departamento"></div>
    </div>
    <div class="col-12">
        <label for="cfg-placeholder" class="form-label">Texto del selector:</label>
        <select id="cfg-placeholder" class="form-select" x-model="formulario.placeholder">
            <option value="Todas las estaciones y departamentos" x-show="formulario.tipo === 'stations_and_departments'">Todas las estaciones y departamentos</option>
            <option value="Todas las estaciones">Todas las estaciones</option>
            <option value="Selecciona una estación">Selecciona una estación</option>
            <option value="Selecciona una estación o departamento" x-show="formulario.tipo === 'stations_and_departments'">Selecciona una estación o departamento</option>
        </select>
    </div>
    <div class="col-12">
        <fieldset class="border rounded p-3">
            <legend class="float-none w-auto px-2 fs-6 fw-semibold mb-1">Estaciones soportadas</legend>
            <div class="row g-2">
                <template x-for="opcion in datos.estaciones || []" :key="opcion.id">
                    <div class="col-12 col-md-6">
                        <label class="form-check border rounded px-3 py-2 d-flex align-items-center gap-2 h-100">
                            <input class="form-check-input ms-0 mt-0" type="checkbox" :value="String(opcion.id)"
                                   x-model="formulario.estaciones_soportadas" :disabled="guardando || !puedeEditarFormulario">
                            <span class="form-check-label" x-text="opcion.nombre"></span>
                        </label>
                    </div>
                </template>
            </div>
        </fieldset>
    </div>
    <div class="col-12" x-show="formulario.tipo === 'stations_and_departments'">
        <fieldset class="border rounded p-3">
            <legend class="float-none w-auto px-2 fs-6 fw-semibold mb-1">Departamentos soportados</legend>
            <div class="row g-2">
                <template x-for="opcion in opcionesDepartamentos" :key="opcion.id">
                    <div class="col-12">
                        <label class="form-check border rounded px-3 py-2 d-flex align-items-center gap-2 h-100">
                            <input class="form-check-input ms-0 mt-0" type="checkbox" :value="String(opcion.id)"
                                   x-model="formulario.departamentos_soportados" :disabled="guardando || !puedeEditarFormulario">
                            <span class="form-check-label" x-text="opcion.nombre"></span>
                        </label>
                    </div>
                </template>
            </div>
        </fieldset>
    </div>
    <div class="col-12 d-flex flex-wrap gap-4">
        <div class="form-check form-switch">
            <input type="checkbox" class="form-check-input" id="cfg-selector-activo" x-model="formulario.activo">
            <label class="form-check-label" for="cfg-selector-activo">Selector activo</label>
        </div>
        <div class="form-check form-switch">
            <input type="checkbox" class="form-check-input" id="cfg-selector-todos" x-model="formulario.allow_all">
            <label class="form-check-label" for="cfg-selector-todos">Permitir la opción «Todos»</label>
        </div>
    </div>
</div>
