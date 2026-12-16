<p class="text-muted" x-show="ambito === 'home'">Crea entradas para el menú Home y define su categoría, ruta y quién puede verlas.</p>
<p class="text-muted" x-show="ambito === 'operativo'">El menú muestra únicamente submódulos a los que el usuario tiene acceso. Un submódulo obligatorio visible tiene prioridad sobre los demás del mismo módulo.</p>
<p class="text-muted" x-show="ambito === 'usuario'">La excepción se aplica al menú del usuario seleccionado y requiere que tenga acceso al submódulo.</p>
<div class="row g-3">
    <div class="col-12" x-show="ambito === 'home'">
        <label class="form-label" for="cfg-nombre"><span class="text-danger" aria-hidden="true">*</span> Nombre de la entrada:</label>
        <input class="form-control" id="cfg-nombre" maxlength="100" x-model="formulario.nombre"
               :class="{ 'is-invalid': errores.nombre }" @input="delete errores.nombre"
               :aria-invalid="Boolean(errores.nombre)" aria-describedby="cfg-nombre-error"
               :required="ambito === 'home'" :disabled="ambito !== 'home'">
        <div class="invalid-feedback" id="cfg-nombre-error" x-text="errores.nombre"></div>
    </div>
    <div class="col-12" x-show="ambito === 'home'">
        <label class="form-label" for="cfg-ruta"><span class="text-danger" aria-hidden="true">*</span> Ruta interna:</label>
        <input class="form-control" id="cfg-ruta" maxlength="255" x-model="formulario.ruta" placeholder="/ruta-del-apartado"
               :class="{ 'is-invalid': errores.ruta }" @input="delete errores.ruta"
               :aria-invalid="Boolean(errores.ruta)" aria-describedby="cfg-ruta-error" :required="ambito === 'home'">
        <div class="invalid-feedback" id="cfg-ruta-error" x-text="errores.ruta"></div>
        <div class="form-text">La ruta debe existir y tener sus permisos de acceso configurados.</div>
    </div>
    <div class="col-12" x-show="ambito === 'home'">
        <label class="form-label" for="cfg-categoria"><span class="text-danger" aria-hidden="true">*</span> Categoría del menú:</label>
        <select class="form-select" id="cfg-categoria" x-model="formulario.categoria_id"
                :class="{ 'is-invalid': errores.categoria_id }" @change="delete errores.categoria_id"
                :aria-invalid="Boolean(errores.categoria_id)" aria-describedby="cfg-categoria-error" :required="ambito === 'home'">
            <option value="">Selecciona una categoría</option>
            <template x-for="categoria in datos.categorias || []" :key="categoria.id">
                <option :value="String(categoria.id)"
                        :disabled="categoria.reservada && (!existe || String(categoria.id) !== String(formulario.categoria_id))"
                        x-text="categoria.nombre"></option>
            </template>
        </select>
        <div class="invalid-feedback" id="cfg-categoria-error" x-text="errores.categoria_id"></div>
        <div class="form-text">Las categorías ligadas a permisos propios de otro módulo se administran desde ese módulo.</div>
    </div>
    <div class="col-12" x-show="ambito === 'home'">
        <label class="form-label" for="cfg-puestos"><span class="text-danger" aria-hidden="true">*</span> Puestos con acceso:</label>
        <select id="cfg-puestos" class="form-select" multiple x-ref="cfgPuestos"
                @change="actualizarAccesoMenu('puestos_ids', $event)"
                :disabled="guardando || !puedeEditarFormulario"
                :class="{ 'is-invalid': errores.acceso }" :aria-invalid="Boolean(errores.acceso)"
                aria-describedby="cfg-acceso-ayuda cfg-acceso-error">
            <template x-for="puesto in datos.puestos || []" :key="puesto.id">
                <option :value="String(puesto.id)" x-text="puesto.nombre"></option>
            </template>
        </select>
        <div class="form-text" id="cfg-acceso-ayuda">Elige al menos un puesto o asigna acceso individual a una persona.</div>
        <div class="text-danger small mt-1" id="cfg-acceso-error" x-text="errores.acceso"></div>
    </div>
    <div class="col-12" x-show="ambito === 'home'">
        <label class="form-label" for="cfg-usuarios">Acceso individual (opcional):</label>
        <select id="cfg-usuarios" class="form-select" multiple x-ref="cfgUsuarios"
                @change="actualizarAccesoMenu('usuarios_ids', $event)"
                :disabled="guardando || !puedeEditarFormulario"
                :class="{ 'is-invalid': errores.acceso }" :aria-invalid="Boolean(errores.acceso)"
                aria-describedby="cfg-acceso-ayuda cfg-acceso-error">
            <template x-for="usuario in datos.usuarios || []" :key="usuario.id">
                <option :value="String(usuario.id)" x-text="nombreUsuario(usuario)"></option>
            </template>
        </select>
    </div>
    <div class="col-12" x-show="ambito === 'operativo'">
        <label class="form-label" for="cfg-etiqueta">Etiqueta del sidebar:</label>
        <input class="form-control" id="cfg-etiqueta" maxlength="100" x-model="formulario.etiqueta" placeholder="Usar nombre del submódulo">
    </div>
    <div class="col-12" x-show="ambito !== 'usuario'">
        <label class="form-label" for="cfg-icono">Icono Tabler:</label>
        <input class="form-control" id="cfg-icono" maxlength="50" placeholder="ti ti-box" x-model="formulario.icono"
               :class="{ 'is-invalid': errores.icono }" @input="delete errores.icono"
               :aria-invalid="Boolean(errores.icono)" aria-describedby="cfg-icono-error">
        <div class="invalid-feedback" id="cfg-icono-error" x-text="errores.icono"></div>
    </div>
    <div class="col-12" x-show="ambito === 'usuario'">
        <label class="form-label" for="cfg-modo"><span class="text-danger" aria-hidden="true">*</span> Visibilidad individual:</label>
        <select id="cfg-modo" class="form-select" x-model="formulario.modo">
            <option value="heredar">Usar configuración general</option>
            <option value="mostrar">Mostrar</option>
            <option value="ocultar">Ocultar</option>
        </select>
    </div>
    <div class="col-12" x-show="ambito !== 'usuario' || formulario.modo !== 'heredar'">
        <label class="form-label" for="cfg-orden"><span class="text-danger" aria-hidden="true">*</span> Orden:</label>
        <input type="number" min="0" max="2147483647" class="form-control" id="cfg-orden" x-model.number="formulario.orden"
               :required="ambito !== 'usuario' || formulario.modo !== 'heredar'"
               :class="{ 'is-invalid': errores.orden }" @input="delete errores.orden"
               :aria-invalid="Boolean(errores.orden)" aria-describedby="cfg-orden-error">
        <div class="invalid-feedback" id="cfg-orden-error" x-text="errores.orden"></div>
    </div>
    <div class="col-12" x-show="ambito === 'home'">
        <div class="form-check form-switch">
            <input type="checkbox" class="form-check-input" id="cfg-menu-activo" x-model="formulario.activo">
            <label class="form-check-label" for="cfg-menu-activo">Entrada activa en el menú</label>
        </div>
    </div>
    <div class="col-12 d-flex flex-wrap gap-4" x-show="ambito === 'operativo'">
        <div class="form-check form-switch">
            <input type="checkbox" class="form-check-input" id="cfg-visible" x-model="formulario.activo"
                   :class="{ 'is-invalid': errores.activo }" @change="delete errores.activo"
                   :aria-invalid="Boolean(errores.activo)" aria-describedby="cfg-visible-error">
            <label class="form-check-label" for="cfg-visible">Visible en el sidebar</label>
            <div class="invalid-feedback" id="cfg-visible-error" x-text="errores.activo"></div>
        </div>
        <div class="form-check form-switch">
            <input type="checkbox" class="form-check-input" id="cfg-obligatorio" x-model="formulario.obligatorio" @change="delete errores.activo">
            <label class="form-check-label" for="cfg-obligatorio">Mostrar como prioritario</label>
        </div>
    </div>
</div>
