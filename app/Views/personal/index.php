<div id="container"
    class="pb-4"
    x-data="{ ...actions(), ...personal()}"
    data-layout="<?= $layout ?>"
    data-module-station-key="<?= htmlspecialchars($moduleStationKey ?? '') ?>"
    data-estacion-id="<?= (int) ($estacionId ?? 0) ?>">

    <?php if (empty($estacionId)): ?>

        <div id="personal-empty-message"
            class="alert alert-secondary border-0 text-center text-muted py-4 mt-4">
            Debes de seleccionar una estación del menú superior para poder visualizar los elementos.
        </div>

    <?php else: ?>

    <div id="personal-content">

    <script type="application/json" id="personal-data"><?= json_encode($puestos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

    <div class="text-end mt-3 mb-3">
        <div class="btn-group">
            <button type="button" class="btn btn-light dropdown-toggle text-dark" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                <i class="ti ti-dots-vertical fs-4"></i>
            </button>
            <ul class="dropdown-menu animated rubberBand">

                <?=
                !empty($permisos['crear']) ?
                    '<li>
                  <a class="dropdown-item pointer" @click="openCreate()"><i class="ti ti-plus"></i> Nuevo</a>
                </li>'
                    : ''
                ?>
                <li>

                    <a class="dropdown-item" href="<?= ($layout == 'sgm') ? '/personal/sgm/pdf' : '/uploads/archivos/renuncia/' . $renuncia; ?>" download><i class="ti ti-download"></i> Descargar</a>

                </li>
            </ul>
        </div>
    </div>

    <div class="datatables mt-3">
        <div class="table-responsive overflow-x-auto overflow-y-hidden pb-2" >
            <table id="table-personal" class="table table-striped table-bordered align-middle">
                <thead>
                    <tr>
                        <th class="text-center">#</th>
                        <th>Nombre Usuario</th>
                        <th>Puesto</th>
                        <th>Telefono</th>
                        <th>Email</th>
                        <th>Usuario</th>
                        <?= ($layout == 'sgm') ? '<th>Grado de responsabilidad SGM</th>' : '' ?>
                        <th>Estatus</th>
                        <th class="text-center">
                            <a class="text-muted"><i class="ti ti-dots-vertical fs-6"></i></a>
                        </th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>

    <!-- Modal -->
    <div class="modal fade"
        id="modalPersonal"
        tabindex="-1"
        data-bs-backdrop="static"
        data-bs-keyboard="false">

        <div class="modal-dialog modal-dialog-scrollable modal-lg modal-dialog-centered">

            <div class="modal-content">

                <!-- HEADER -->
                <div class="modal-header modal-colored-header bg-primary text-white">

                    <h4 class="modal-title text-white">

                    <span> <i class="ti" :class="mode === 'create' ? 'ti ti-user-plus' :'ti-edit'"></i></span>  
                        <span
                            x-text="mode === 'create'
                                ? 'Nuevo Usuario'
                                : 'Editar Usuario'">
                        </span>

                    </h4>

                    <button class="btn-close btn-close-white"
                        data-bs-dismiss="modal"
                        @click="resetModal()">
                    </button>

                </div>

                <!-- BODY -->
                <div class="modal-body">

                    <div class="row g-3">

                        <!-- Nombre -->
                        <div class="col-12">

                            <label class="form-label fw-semibold">
                                * Nombre completo:
                            </label>

                            <input type="text"
                                class="form-control"
                                placeholder="Nombre completo"
                                x-model="nombre"
                                @input="errors.nombre = false"
                                :class="errors.nombre ? 'is-invalid' : ''">

                        </div>

                        <!-- Telefono -->
                        <div class="col-md-6">

                            <label class="form-label fw-semibold">

                                Teléfono:

                            </label>

                            <input type="text"
                                class="form-control"
                                placeholder="Teléfono"
                                x-model="telefono">

                        </div>

                        <!-- Email -->
                        <div class="col-md-6">

                            <label for="personal-email" class="form-label fw-semibold">

                                <span x-show="mode === 'create'">*</span> Correo electrónico:

                            </label>

                            <input id="personal-email" type="email"
                                class="form-control"
                                :placeholder="mode === 'edit' ? 'No registrado' : 'Correo electrónico'"
                                :disabled="correoVerificado"
                                x-model="email"
                                maxlength="190" autocomplete="email"
                                @input="errors.email = false"
                                :class="errors.email ? 'is-invalid' : ''">
                            <small class="form-text" x-show="correoVerificado">Correo verificado</small>

                        </div>

                        <!-- Fecha -->
                        <div class="col-md-6">

                            <label class="form-label fw-semibold">

                                * Fecha de ingreso:

                            </label>

                            <input type="date"
                                class="form-control"
                                x-model="fecha_ingreso"
                                @input="errors.fecha_ingreso = false"
                                :class="errors.fecha_ingreso ? 'is-invalid' : ''">

                        </div>

                        <!-- Puesto -->
                        <div class="col-md-6">

                            <label class="form-label fw-semibold">

                                * Puesto:

                            </label>

                            <select class="form-select"
                                x-model="id_puesto"
                                @change="errors.id_puesto = false"
                                :class="errors.id_puesto ? 'is-invalid' : ''">

                                <option value="">
                                    Selecciona una opción...
                                </option>

                                <?php foreach ($puestos as $puesto): ?>
                                    <option value="<?= $puesto->id ?>">
                                        <?= htmlspecialchars($puesto->tipo_puesto) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                        </div>

                        <!-- Usuario -->
                        <div class="col-12 col-md-10">

                            <label for="personal-usuario" class="form-label fw-semibold">

                                <span x-show="mode === 'create'">*</span> Usuario:

                            </label>

                            <input id="personal-usuario" type="text"
                                class="form-control"
                                placeholder="Usuario"
                                minlength="3"
                                maxlength="50"
                                autocomplete="username"
                                x-model="usuario"
                                @input="errors.usuario = false"
                                :class="errors.usuario ? 'is-invalid' : ''">

                        </div>

                        <div class="col-md-2">

                            <label class="form-label">

                                &nbsp;

                            </label>

                            <button class="btn btn-outline-primary w-100"
                                type="button"
                                aria-label="Generar usuario"
                                @click="usuarioAleatorio()">

                                <i class="ti ti-refresh"></i>

                            </button>

                        </div>

                        <!-- Password -->
                        <div class="col-md-5">
                            <label for="personal-password" class="form-label fw-semibold">
                                <span x-show="mode === 'create'">*</span> Contraseña
                            </label>
                            <div class="input-group">
                                <input id="personal-password" type="password" :type="mostrarPassword ? 'text' : 'password'"
                                    class="form-control" placeholder="Mínimo 8 caracteres"
                                    maxlength="128" autocomplete="new-password" x-model="password"
                                    @input="errors.password = false" :class="{ 'is-invalid': errors.password }">
                                <button type="button" class="btn btn-outline-primary"
                                    :aria-label="mostrarPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                                    @click="mostrarPassword = !mostrarPassword">
                                    <i class="ti" :class="mostrarPassword ? 'ti-eye-off' : 'ti-eye'" aria-hidden="true"></i>
                                </button>
                            </div>
                            <small class="form-text" x-show="mode === 'edit'">Déjala vacía para conservar la contraseña actual.</small>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label" aria-hidden="true">&nbsp;</label>
                            <button class="btn btn-outline-primary w-100" type="button"
                                aria-label="Generar contraseña" @click="passwordAleatorio()">
                                <i class="ti ti-refresh" aria-hidden="true"></i>
                            </button>
                        </div>

                        <div class="col-md-5">
                            <label for="personal-password-confirmacion" class="form-label fw-semibold">
                                <span x-show="mode === 'create' || password">*</span> Confirmar contraseña
                            </label>
                            <div class="input-group">
                                <input id="personal-password-confirmacion" type="password" :type="mostrarConfirmacion ? 'text' : 'password'"
                                    class="form-control" placeholder="Repite la contraseña"
                                    maxlength="128" autocomplete="new-password" x-model="password_confirmacion"
                                    @input="errors.password_confirmacion = false" :class="{ 'is-invalid': errors.password_confirmacion }">
                                <button type="button" class="btn btn-outline-primary"
                                    :aria-label="mostrarConfirmacion ? 'Ocultar confirmación' : 'Mostrar confirmación'"
                                    @click="mostrarConfirmacion = !mostrarConfirmacion">
                                    <i class="ti" :class="mostrarConfirmacion ? 'ti-eye-off' : 'ti-eye'" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="col-12">
                            <small class="form-text text-muted d-block">
                                Usa al menos 8 caracteres, con mayúsculas, minúsculas, números y símbolos.
                            </small>
                            <div class="progress mt-2" style="height: 6px;" role="progressbar"
                                x-show="password"
                                :aria-valuenow="evaluarFortalezaPassword(password).score"
                                aria-valuemin="0"
                                aria-valuemax="100">
                                <div class="progress-bar"
                                    :style="'width:' + evaluarFortalezaPassword(password).score + '%;background-color:' + evaluarFortalezaPassword(password).color">
                                </div>
                            </div>
                            <small class="d-block mt-1"
                                x-show="password"
                                :class="evaluarFortalezaPassword(password).textClass">
                                Seguridad: <span class="fw-semibold" x-text="evaluarFortalezaPassword(password).label"></span>
                            </small>
                        </div>

                    </div>

                </div>

                <!-- FOOTER -->

                <div class="modal-footer">
<div class="row g-0 ms-auto w-100 justify-content-end">
                    <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
                      <button class="btn bg-danger-subtle text-danger"
                        data-bs-dismiss="modal"
                        @click="resetModal()">

                        <i class="ti ti-x"></i> Cancelar

                    </button>
                    </div>
                    <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
                        <button class="btn btn-success"
                        @click="submit()"
                        :disabled="loading">

                        <span x-show="!loading">

                            <i class="ti ti-check"></i>
                            
                        <span x-show="!loading">
<span x-text="mode=== 'create' ? 'Guardar' :'Actualizar'"></span>
                        </span>

                        </span>

                        <span x-show="loading">

                            <span class="spinner-border spinner-border-sm me-2">
                            </span>

                            Guardando...

                        </span>

                    </button>
                    </div>
                  </div>

                    

                  

                </div>

            </div>

        </div>

    </div>

    </div>

    <?php endif; ?>

</div>
