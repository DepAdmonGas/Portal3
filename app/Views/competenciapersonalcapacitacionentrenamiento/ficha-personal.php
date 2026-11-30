<?php
$fechaNacimientoFicha = trim((string) ($usuario->fecha_nacimiento ?? ''));
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fechaNacimientoFicha, $partesFechaFicha)
    || (int) $partesFechaFicha[1] === 0
    || !checkdate((int) $partesFechaFicha[2], (int) $partesFechaFicha[3], (int) $partesFechaFicha[1])) {
    $fechaNacimientoFicha = '';
}
$firmaArchivoFicha = basename((string) ($usuario->firma ?? ''));
$firmaUrlFicha = $firmaArchivoFicha !== ''
    && is_file(PUBLIC_PATH . '/uploads/firma-personal/' . $firmaArchivoFicha)
        ? rtrim((string) ($_ENV['APP_URL'] ?? ''), '/') . '/uploads/firma-personal/' . rawurlencode($firmaArchivoFicha)
        : '';
?>
<div id="container" class="pb-4"
    data-module-station-key="<?= htmlspecialchars($moduleStationKey ?? '', ENT_QUOTES, 'UTF-8') ?>"
    data-estacion-id="<?= (int) ($estacionId ?? 0) ?>"
    x-data="{ ...actions(), ...fichaPersonalForm() }"
    data-id="<?= $usuario->id ?? '' ?>"
    x-init='Object.assign($data, <?= htmlspecialchars(json_encode([
        "nombre" => $usuario->nombre ?? "",
        "domicilio" => $usuario->domicilio ?? "",
        "fechaNacimiento" => $fechaNacimientoFicha,
        "estadoCivil" => $usuario->estado_civil ?? "",
        "seguroSocial" => $usuario->seguro_social ?? "",
        "telefono" => $usuario->telefono ?? "",
        "email" => $usuario->email ?? "",
        "firmaPreview" => $firmaUrlFicha,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: "{}", ENT_QUOTES, "UTF-8") ?>)'>
<!-- Botón Descargar -->
<div class="row g-0 w-100 justify-content-end">
    <div class="col-12 col-md-auto d-grid mt-3 mb-3">
        <a href="/sasisopa/competencia-personal-capacitacion-entrenamiento/ficha-personal-pdf/<?= $usuario->id ?? '' ?>"
           class="btn bg-primary-subtle text-primary"
           aria-label="Descargar PDF">
            <i class="ti ti-download"></i> Descargar
        </a>
    </div>
</div>

<!-- 1. Datos del personal -->
<div class="row mt-4 align-items-start">

    <div class="col-xl-8 col-lg-8 col-md-8 col-sm-12">
        <div class="card">

            <div class="card-header">
                <h5 class="mb-0">1. Datos del personal</h5>
            </div>

            <div class="card-body">

                <label class="form-label">* Nombre completo:</label>
                <input type="text"
                       class="form-control"
                       x-model="nombre"
                       :class="errors.nombre ? 'is-invalid' : ''"
                       @input="errors.nombre = false">

                <label class="form-label mt-3">
                    * Domicilio (Calle, Número, Colonia, Municipio, Estado, C.P.):
                </label>
                <input type="text"
                       class="form-control"
                       x-model="domicilio"
                       :class="errors.domicilio ? 'is-invalid' : ''"
                       @input="errors.domicilio = false">

                <div class="row">

                    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12 mt-3">
                        <label class="form-label">* Fecha de nacimiento:</label>
                        <input type="date"
                               class="form-control"
                               x-model="fechaNacimiento"
                               :class="errors.fechaNacimiento ? 'is-invalid' : ''"
                               @input="errors.fechaNacimiento = false">
                    </div>

                    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12 mt-3">
                        <label class="form-label">* Estado civil:</label>
                        <select class="form-select"
                                x-model="estadoCivil"
                                :class="errors.estadoCivil ? 'is-invalid' : ''"
                                @change="errors.estadoCivil = false">
                            <option value="">Selecciona una opción</option>
                            <option value="Soltero(a)">Soltero(a)</option>
                            <option value="Casado(a)">Casado(a)</option>
                            <option value="Divorciado(a)">Divorciado(a)</option>
                            <option value="Viudo(a)">Viudo(a)</option>
                        </select>
                    </div>

                    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12 mt-3">
                        <label class="form-label">* No. de seguro social:</label>
                        <input type="text"
                               class="form-control"
                               x-model="seguroSocial"
                               :class="errors.seguroSocial ? 'is-invalid' : ''"
                               @input="errors.seguroSocial = false">
                    </div>

                    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12 mt-3">
                        <label class="form-label">Teléfono:</label>
                        <input type="tel"
                               class="form-control"
                               x-model="telefono"
                               :class="errors.telefono ? 'is-invalid' : ''">
                    </div>

                    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12 mt-3">
                        <label class="form-label">Correo electrónico:</label>
                        <input type="email"
                               class="form-control"
                               x-model="email"
                               :class="errors.email ? 'is-invalid' : ''"
                               @input="errors.email = false">
                    </div>

                </div>
            </div>

            <div class="card-footer">
                <div class="row g-0 w-100 justify-content-end">
                    <div class="col-12 col-md-auto d-grid">
                        <button type="button"
                                class="btn btn-success"
                                @click="actualizar()">
                            <i class="ti ti-check"></i> Actualizar
                        </button>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- Firma -->
    <div class="col-xl-4 col-lg-4 col-md-4 col-sm-12">
        <div class="card border-0 bg-white">
            <div class="card-header bg-light border-0 d-flex align-items-center justify-content-between flex-wrap gap-3 py-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="bg-info-subtle text-info rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width:38px;height:38px;">
                        <i class="ti ti-signature fs-5"></i>
                    </span>
                    <div>
                        <h5 class="card-title mb-0">Firma</h5>
                        <small class="text-muted">Firma asociada al usuario</small>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-outline-danger" x-show="firmaPreview && !editorFirmaAbierto" @click="eliminarFirma()" :disabled="guardandoFirma || eliminandoFirma">
                        <i class="ti" :class="eliminandoFirma ? 'ti-loader-2 ti-spin me-1' : 'ti-trash me-1'"></i>
                        <span x-text="eliminandoFirma ? 'Eliminando...' : 'Eliminar firma'"></span>
                    </button>
                    <button type="button" class="btn" :class="editorFirmaAbierto ? 'bg-danger-subtle text-danger' : 'btn-outline-primary'" @click="alternarEditorFirma()" :disabled="guardandoFirma || eliminandoFirma">
                        <i class="ti me-1" :class="editorFirmaAbierto ? 'ti-x' : 'ti-signature fs-4'"></i>
                        <span x-text="editorFirmaAbierto ? 'Cancelar' : (firmaPreview ? 'Actualizar firma' : 'Nueva firma')"></span>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <div class="border border-dashed rounded-3 p-4 text-center" x-show="!editorFirmaAbierto">
                    <template x-if="firmaPreview">
                        <img :src="firmaPreview" alt="Firma registrada" class="img-fluid" style="max-height:200px;max-width:100%;object-fit:contain">
                    </template>
                    <div x-show="!firmaPreview">
                        <div class="bg-light rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width:58px;height:58px"><i class="ti ti-signature fs-7 text-muted"></i></div>
                        <h6 class="mb-1">Sin firma registrada</h6>
                        <p class="text-muted mb-0">Este usuario aún no tiene una firma asociada.</p>
                    </div>
                </div>

                <div x-show="editorFirmaAbierto" x-cloak>
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                        <div class="btn-group" role="group" aria-label="Forma de agregar firma">
                            <button type="button" class="btn" :class="modoFirma === 'pad' ? 'btn-primary' : 'btn-outline-primary'" @click="seleccionarModoFirma('pad')"><i class="ti ti-pencil me-1"></i>Dibujar firma</button>
                            <button type="button" class="btn" :class="modoFirma === 'archivo' ? 'btn-primary' : 'btn-outline-primary'" @click="seleccionarModoFirma('archivo')"><i class="ti ti-upload me-1"></i>Subir imagen</button>
                        </div>
                        <button type="button" class="btn btn-success" @click="guardarFirma()" :disabled="guardandoFirma">
                            <span x-show="!guardandoFirma"><i class="ti ti-check me-1"></i>Guardar firma</span>
                            <span x-show="guardandoFirma"><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Guardando...</span>
                        </button>
                    </div>

                    <div x-show="modoFirma === 'pad'" x-cloak>
                        <div class="signature-pad-wrapper border border-dashed rounded-3 overflow-hidden" style="cursor:crosshair;touch-action:none">
                            <div class="signature-pad--body">
                                <canvas x-ref="canvasFirma" aria-label="Área para dibujar la firma" style="width:100%;height:250px;display:block;touch-action:none"></canvas>
                            </div>
                        </div>
                        <button type="button" class="btn bg-danger-subtle text-danger w-100 rounded-0 mt-2" @click="limpiarFirma()"><i class="ti ti-eraser me-1"></i>Repetir firma</button>
                    </div>

                    <div x-show="modoFirma === 'archivo'" x-cloak>
                        <label class="form-label mt-3 mb-2">Imagen de firma <span class="small">(PNG, JPG o WEBP; máximo 3 MB)</span>:</label>
                        <input type="file" accept="image/png,image/jpeg,image/webp" class="form-control" :class="{'is-invalid': errorFirma}" x-ref="archivoFirma" @change="seleccionarArchivo($event)" :disabled="guardandoFirma">
                        <div class="invalid-feedback" x-text="errorFirma"></div>
                        <template x-if="vistaPreviaFirma"><img :src="vistaPreviaFirma" alt="Vista previa de la firma" class="img-fluid mt-3 border rounded p-2" style="max-height:160px"></template>
                    </div>

                    <div class="alert alert-danger mt-3 mb-0" x-show="errorFirma" x-text="errorFirma" role="alert"></div>
                </div>
            </div>
        </div>
    </div>

</div>

<!-- 2. Datos de familiares -->
<div class="card mt-4">

    <div class="card-header">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between w-100 gap-2">

            <h4 class="card-title mb-0">2. Datos de familiares</h4>

            <?php if (!empty($permisos['crear'])): ?>
                <div class="d-grid d-md-block">
                    <button type="button"
                            class="btn bg-primary-subtle text-primary"
                            @click="openModalFamiliar()">
                        <i class="ti ti-plus"></i> Nuevo
                    </button>
                </div>
            <?php endif; ?>

        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-striped mb-0">
                <thead>
                    <tr class="text-center align-middle">
                        <th>Nombre</th>
                        <th>Parentesco</th>
                        <th>Dirección</th>
                        <th>Teléfono</th>
                        <th width="48px">
                            <i class="ti ti-trash text-danger fs-6"></i>
                        </th>
                    </tr>
                </thead>

                <tbody>
                    <template x-if="familiares.length === 0">
                        <tr>
                            <td colspan="5" class="text-center text-primary">
                                No se encontraron datos familiares
                            </td>
                        </tr>
                    </template>

                    <template x-for="f in familiares" :key="f.id">
                        <tr class="text-center align-middle">
                            <td x-text="f.nombrecompleto"></td>
                            <td x-text="f.parentesco"></td>
                            <td x-text="f.domicilio"></td>
                            <td x-text="f.telefono"></td>
                            <td >
                                <a class="pointer"
                                   @click="eliminarFamiliar(f.id, f.nombrecompleto)">
                                    <i class="ti ti-trash text-danger fs-6"></i>
                                </a>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- 3. Formación académica -->
<div class="card">

    <div class="card-header">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between w-100 gap-2">

            <h4 class="card-title mb-0">3. Formación académica</h4>

            <?php if (!empty($permisos['crear'])): ?>
                <div class="d-grid d-md-block">
                    <button type="button"
                            class="btn bg-primary-subtle text-primary"
                            @click="openModalFormacion()">
                        <i class="ti ti-plus"></i> Nuevo
                    </button>
                </div>
            <?php endif; ?>

        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-striped mb-0">
                <thead class="navbar-bg">
                    <tr class="text-center align-middle">
                        <th>Nivel</th>
                        <th>Institución</th>
                        <th width="48px">
                            <i class="ti ti-trash text-danger fs-6"></i>
                        </th>
                    </tr>
                </thead>

                <tbody>
                    <template x-if="formaciones.length === 0">
                        <tr>
                            <td colspan="3" class="text-center">
                                No se encontraron datos de formación académica
                            </td>
                        </tr>
                    </template>

                    <template x-for="fa in formaciones" :key="fa.id">
                        <tr class="text-center align-middle">
                            <td x-text="fa.nivel"></td>
                            <td x-text="fa.detalle"></td>
                            <td>
                                <a class="pointer"
                                   @click="eliminarFormacion(fa.id, fa.nivel)">
                                    <i class="ti ti-trash text-danger fs-6"></i>
                                </a>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- 4. Experiencia laboral -->
<div class="card">

    <div class="card-header">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between w-100 gap-2">

            <div>
                <h4 class="card-title mb-2">4. Experiencia laboral</h4>
                <small class="mb-0">4.1 En otras empresas</small>
            </div>

            <?php if (!empty($permisos['crear'])): ?>
                <div class="d-grid d-md-block">
                    <button type="button"
                            class="btn bg-primary-subtle text-primary"
                            @click="openModalExperiencia()">
                        <i class="ti ti-plus"></i> Nuevo
                    </button>
                </div>
            <?php endif; ?>

        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-striped mb-0">
                <tbody>
                    <template x-if="experiencias.length === 0">
                        <tr>
                            <td colspan="2" class="text-center text-primary">
                                No se encontró información de experiencia laboral en otras empresas
                            </td>
                        </tr>
                    </template>

                    <template x-for="exp in experiencias" :key="exp.id">
                        <tr>
                            <td x-text="exp.detalle"></td>
                            <td class="align-middle text-center" width="48px">
                                <a class="pointer"
                                   @click="eliminarExperiencia(exp.id, exp.detalle)">
                                    <i class="ti ti-trash text-danger fs-6"></i>
                                </a>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- 4.2 En la empresa -->
<div class="card">

    <div class="card-header">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between w-100 gap-2">

            <h4 class="card-title mb-0">4.2 En la empresa</h4>

            <?php if (!empty($permisos['crear'])): ?>
                <div class="d-grid d-md-block">
                    <button type="button"
                            class="btn bg-primary-subtle text-primary"
                            @click="openModalEmpresa()">
                        <i class="ti ti-plus"></i> Nuevo
                    </button>
                </div>
            <?php endif; ?>

        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-striped mb-0">
                <thead>
                    <tr>
                        <th class="text-center align-middle" rowspan="2">Razón social</th>
                        <th class="text-center align-middle" rowspan="2">Puesto</th>
                        <th colspan="4" class="text-center">Periodo</th>
                    </tr>
                    <tr>
                        <th class="text-center">Inicio</th>
                        <th class="text-center">Término</th>
                        <th class="text-center">
                            <i class="ti ti-edit text-warning fs-6"></i>
                        </th>
                        <th class="text-center" width="48px">
                            <i class="ti ti-trash text-danger fs-6"></i>
                        </th>
                    </tr>
                </thead>

                <tbody>
                    <template x-for="e in empresas" :key="e.id">
                        <tr class="text-center">
                            <td x-text="e.razon_social"></td>
                            <td x-text="e.puesto"></td>
                            <td x-text="formatearFecha(e.periodo_inicio)"></td>
                            <td x-text="formatearFecha(e.periodo_fin)"></td>
                            <td>
                                <a @click="editarEmpresa(e.id)">
                                    <i class="ti ti-edit text-warning fs-6 pointer"></i>
                                </a>
                            </td>
                            <td>
                                <a @click="eliminarEmpresa(e.id, e.razon_social)">
                                    <i class="ti ti-trash text-danger fs-6 pointer"></i>
                                </a>
                            </td>
                        </tr>
                    </template>

                    <tr x-show="empresas.length === 0">
                        <td colspan="6" class="text-center text-primary">
                            No se encontró información de experiencia laboral en la empresa
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- Modal para agregar familiar -->
<div class="modal fade"
     id="modalFamiliar"
     tabindex="-1"
     data-bs-backdrop="static"
     data-bs-keyboard="false">

    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header modal-colored-header bg-primary text-white">
                <h5 class="modal-title text-white">
                    <i class="ti ti-user-plus"></i> Nuevo familiar
                </h5>
                <button type="button"
                        class="btn-close btn-close-white"
                        @click="closeModal('familiar')">
                </button>
            </div>

            <div class="modal-body">

                <label class="form-label">* Nombre de mi familiar:</label>
                <input class="form-control mb-2"
                       placeholder="Nombre"
                       x-model="familiar.nombrecompleto"
                       :class="errorsFamiliar.nombrecompleto ? 'is-invalid' : ''"
                       @input="errorsFamiliar.nombrecompleto = false">

                <label class="form-label">* Parentesco:</label>
                <input class="form-control mb-2"
                       placeholder="Parentesco"
                       x-model="familiar.parentesco"
                       :class="errorsFamiliar.parentesco ? 'is-invalid' : ''"
                       @input="errorsFamiliar.parentesco = false">

                <label class="form-label">* Dirección completa:</label>
                <input class="form-control mb-2"
                       placeholder="Domicilio"
                       x-model="familiar.domicilio"
                       :class="errorsFamiliar.domicilio ? 'is-invalid' : ''"
                       @input="errorsFamiliar.domicilio = false">

                <label class="form-label">* Teléfono:</label>
                <input class="form-control"
                       placeholder="Teléfono"
                       x-model="familiar.telefono"
                       :class="errorsFamiliar.telefono ? 'is-invalid' : ''"
                       @input="errorsFamiliar.telefono = false">

            </div>

            <div class="modal-footer">
                <div class="row g-0 w-100 justify-content-end">

                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                        <button type="button"
                                class="btn bg-danger-subtle text-danger"
                                @click="closeModal('familiar')">
                            <i class="ti ti-x"></i> Cancelar
                        </button>
                    </div>

                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                        <button type="button"
                                class="btn btn-success"
                                @click="guardarFamiliar()">
                            <i class="ti ti-check"></i> Guardar
                        </button>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>

<!-- Modal para agregar formación académica -->
<div class="modal fade"
     id="modalFormacion"
     tabindex="-1"
     data-bs-backdrop="static"
     data-bs-keyboard="false">

    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header modal-colored-header bg-primary text-white">
                <h5 class="modal-title text-white">
                    <i class="ti ti-school"></i> Nueva formación académica
                </h5>
                <button type="button"
                        class="btn-close btn-close-white"
                        @click="closeModal('formacion')">
                </button>
            </div>

            <div class="modal-body">

                <label class="form-label">* Nivel:</label>
                <select class="form-select"
                        x-model="formacion.nivel"
                        :class="errorsFormacion.nivel ? 'is-invalid' : ''"
                        @change="errorsFormacion.nivel = false">
                    <option value="">Selecciona una opción...</option>
                    <option value="Primaria">Primaria</option>
                    <option value="Secundaria">Secundaria</option>
                    <option value="Bachillerato">Bachillerato</option>
                    <option value="Licenciatura">Licenciatura</option>
                </select>

                <label class="form-label mt-3">* Institución:</label>
                <input class="form-control"
                       x-model="formacion.detalle"
                       placeholder="Nombre de la institución"
                       :class="errorsFormacion.detalle ? 'is-invalid' : ''"
                       @input="errorsFormacion.detalle = false">

            </div>

            <div class="modal-footer">
                <div class="row g-0 w-100 justify-content-end">

                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                        <button type="button"
                                class="btn bg-danger-subtle text-danger"
                                @click="closeModal('formacion')">
                            <i class="ti ti-x"></i> Cancelar
                        </button>
                    </div>

                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                        <button type="button"
                                class="btn btn-success"
                                @click="guardarFormacion()">
                            <i class="ti ti-check"></i> Guardar
                        </button>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>

<!-- Modal para agregar experiencia laboral -->
<div class="modal fade"
     id="modalExperiencia"
     tabindex="-1"
     data-bs-backdrop="static"
     data-bs-keyboard="false">

    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header modal-colored-header bg-primary text-white">
                <h5 class="modal-title text-white">
                    <i class="ti ti-briefcase-2"></i> Nueva experiencia laboral
                </h5>
                <button type="button"
                        class="btn-close btn-close-white"
                        @click="closeModal('experiencia')">
                </button>
            </div>

            <div class="modal-body">

                <label class="form-label">* Experiencia laboral:</label>
                <textarea class="form-control"
                          rows="3"
                          x-model="experiencia.detalle"
                          :class="errorsExperiencia.detalle ? 'is-invalid' : ''"
                          placeholder="Describe la experiencia">
                </textarea>

            </div>

            <div class="modal-footer">
                <div class="row g-0 w-100 justify-content-end">

                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                        <button type="button"
                                class="btn bg-danger-subtle text-danger"
                                @click="closeModal('experiencia')">
                            <i class="ti ti-x"></i> Cancelar
                        </button>
                    </div>

                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                        <button type="button"
                                class="btn btn-success"
                                @click="guardarExperiencia()">
                            <i class="ti ti-check"></i> Guardar
                        </button>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>

<!-- Modal para agregar o editar experiencia en la empresa -->
<div class="modal fade"
     id="modalEmpresa"
     tabindex="-1"
     data-bs-backdrop="static"
     data-bs-keyboard="false">

    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header modal-colored-header bg-primary text-white">
                <h5 class="modal-title text-white">
                    <i class="ti ti-briefcase-2"></i>
                    <span x-text="editandoEmpresa ? 'Editar experiencia' : 'Nueva experiencia en la empresa'"></span>
                </h5>

                <button type="button"
                        class="btn-close btn-close-white"
                        @click="closeModalEmpresa()">
                </button>
            </div>

            <div class="modal-body">

                <label class="form-label">* Razón social:</label>
                <input class="form-control mb-2"
                       x-model="empresa.razon_social"
                       :class="errorsEmpresa.razon_social ? 'is-invalid' : ''">

                <label class="form-label">* Puesto:</label>
                <input class="form-control mb-2"
                       x-model="empresa.puesto"
                       :class="errorsEmpresa.puesto ? 'is-invalid' : ''">

                <label class="form-label">* Fecha inicio:</label>
                <input type="date"
                       class="form-control mb-2"
                       x-model="empresa.periodo_inicio"
                       :class="errorsEmpresa.periodo_inicio ? 'is-invalid' : ''">

                <label class="form-label">Fecha fin:</label>
                <input type="date"
                       class="form-control"
                       x-model="empresa.periodo_fin">

            </div>

            <div class="modal-footer">
                <div class="row g-0 w-100 justify-content-end">

                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                        <button type="button"
                                class="btn bg-danger-subtle text-danger"
                                @click="closeModalEmpresa()">
                            <i class="ti ti-x"></i> Cancelar
                        </button>
                    </div>

                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                        <button type="button"
                                class="btn btn-success"
                                @click="guardarEmpresa()">
                            <i class="ti ti-check"></i> Guardar
                        </button>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>
