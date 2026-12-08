<div
    id="container"
    class="pb-4"
    x-data="Object.defineProperties(
        { ...actions() },
        Object.getOwnPropertyDescriptors(usuarios(<?= json_encode($idestacion ? (int) $idestacion : null) ?>))
    )">

    <div class="d-flex justify-content-end mt-3 mb-4">
        <button
            type="button"
            class="btn btn-primary text-nowrap"
            @click="openModalCrear()">
            <i class="ti ti-user-plus me-1"></i>
            Nuevo
        </button>
    </div>

    <div class="datatables">
        <div class="table-responsive">

            <table
                id="table-usuarios"
                class="table table-striped table-bordered mb-0 text-nowrap align-middle w-100">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>
                            Nombre
                        </th>

                        <th>
                            Correo
                        </th>

                        <th>
                            Teléfono
                        </th>

                        <th>
                            Puesto
                        </th>

                        <th>
                            Estación
                        </th>

                        <th class="text-center px-0" style="width: 48px; min-width: 48px;" title="Autenticación en dos pasos">
                            <i class="ti ti-auth-2fa fs-8 text-info" aria-hidden="true"></i>
                            <span class="visually-hidden">Autenticación en dos pasos</span>
                        </th>

                        <th class="text-center px-0" style="width: 48px; min-width: 48px;" title="Correo verificado">
                            <i class="ti ti-mail-check fs-8 text-success" aria-hidden="true"></i>
                            <span class="visually-hidden">Correo verificado</span>
                        </th>

                        <th class="text-center px-0" style="width: 48px; min-width: 48px;" title="Telegram">
                            <i class="ti ti-brand-telegram fs-8 text-primary" aria-hidden="true"></i>
                            <span class="visually-hidden">Telegram</span>
                        </th>

                        <th>
                            Estatus
                        </th>

                        <th class="text-center">

                            <a class="text-muted">
                                <i
                                    class="ti ti-dots-vertical fs-6"></i>
                            </a>

                        </th>

                    </tr>

                </thead>

                <tbody></tbody>

            </table>

        </div>
    </div>

    <?php require __DIR__ . '/_recuperacion-asistida.php'; ?>

    <div
        class="modal fade"
        id="modalUsuario"
        tabindex="-1"
        aria-labelledby="modalUsuarioLabel"
        aria-hidden="true">

        <div
            class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">

            <div class="modal-content">

                <div class="modal-header bg-primary">

                    <div>

                        <h5
                            class="modal-title fw-semibold text-white"
                            id="modalUsuarioLabel"
                            x-text="
                            modo === 'create'
                                ? 'Nuevo usuario'
                                : 'Editar usuario'
                        "></h5>

                        <small class="text-white">
                            Información y configuración del usuario
                        </small>

                    </div>

                    <button
                        type="button"
                        class="btn-close btn-close-white"
                        data-bs-dismiss="modal"
                        aria-label="Cerrar"></button>

                </div>


                <!-- =================================================
            BODY
            ================================================== -->
                <div class="modal-body">


                    <!-- =================================================
                CUENTA
                ================================================== -->
                    <div class="d-flex align-items-center mb-3">

                        <div
                            class="bg-primary-subtle text-primary rounded-3 d-flex align-items-center justify-content-center me-3"
                            style="
                            width: 42px;
                            height: 42px;
                            min-width: 42px;
                        ">
                            <i class="ti ti-user fs-5"></i>
                        </div>

                        <div>

                            <h6 class="fw-semibold mb-0">
                                Información de la cuenta
                            </h6>

                            <small class="text-muted">
                                Datos principales y credenciales
                            </small>

                        </div>

                    </div>


                    <div class="row">

                        <!-- NOMBRE -->
                        <div class="col-lg-6 mb-3">

                            <label class="form-label">
                               * Nombre:
                                
                            </label>

                            <input
                                type="text"
                                class="form-control"
                                :class="{
                                'is-invalid':
                                    errors.nombre
                            }"
                                @input="errors.nombre = false"
                                x-model="form.nombre">

                            <div class="invalid-feedback">
                                Ingresa el nombre.
                            </div>

                        </div>


                        <!-- TELEFONO -->
                        <div class="col-lg-3 col-md-6 mb-3">

                            <label class="form-label">
                                Teléfono:
                            </label>

                            <input
                                type="text"
                                class="form-control"
                                x-model="form.telefono">

                        </div>


                        <!-- Correo -->
                        <div class="col-lg-3 col-md-6 mb-3">
                            <label for="usuarios-email" class="form-label">Correo electrónico:</label>
                            <input id="usuarios-email" type="email" class="form-control" x-model="form.email"
                                autocomplete="email" maxlength="190" :disabled="correoVerificado" :class="{ 'is-invalid': errors.email }"
                                :aria-invalid="errors.email ? 'true' : null" @input="errors.email = false">
                            <small class="form-text" x-show="correoVerificado">Correo verificado</small>
                        </div>

                        <!-- Usuario -->
                        <div class="col-12 mb-3">
                            <label for="usuarios-usuario" class="form-label">
                                <span x-show="modo === 'create'">*</span> Usuario:
                            </label>
                            <input id="usuarios-usuario" type="text" class="form-control" x-model="form.usuario"
                                minlength="3" maxlength="50" autocomplete="username"
                                :class="{ 'is-invalid': errors.usuario }" :aria-invalid="errors.usuario ? 'true' : null"
                                @input="errors.usuario = false">
                        </div>

                        <!-- Contraseña -->
                        <div class="col-md-6 mb-3">
                            <label for="usuarios-password" class="form-label">
                                <span x-show="modo === 'create'">*</span> Contraseña:
                            </label>
                            <div class="input-group">
                                <input id="usuarios-password" type="password" :type="mostrarPassword ? 'text' : 'password'"
                                    class="form-control" x-model="form.password" maxlength="128" autocomplete="new-password"
                                    :class="{ 'is-invalid': errors.password }"
                                    :aria-invalid="errors.password ? 'true' : null" @input="errors.password = false">
                                <button type="button" class="btn btn-outline-primary" @click="mostrarPassword = !mostrarPassword"
                                    :aria-label="mostrarPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'">
                                    <i class="ti" :class="mostrarPassword ? 'ti-eye-off' : 'ti-eye'" aria-hidden="true"></i>
                                </button>
                            </div>
                            <small class="form-text" x-show="modo === 'edit'">Déjala vacía para conservar la contraseña actual.</small>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label for="usuarios-confirmacion" class="form-label">
                                <span x-show="modo === 'create' || form.password">*</span> Confirmar contraseña:
                            </label>
                            <div class="input-group">
                                <input id="usuarios-confirmacion" type="password" :type="mostrarConfirmacion ? 'text' : 'password'"
                                    class="form-control" x-model="form.password_confirmacion" maxlength="128" autocomplete="new-password"
                                    :class="{ 'is-invalid': errors.password_confirmacion }"
                                    :aria-invalid="errors.password_confirmacion ? 'true' : null" @input="errors.password_confirmacion = false">
                                <button type="button" class="btn btn-outline-primary" @click="mostrarConfirmacion = !mostrarConfirmacion"
                                    :aria-label="mostrarConfirmacion ? 'Ocultar confirmación' : 'Mostrar confirmación'">
                                    <i class="ti" :class="mostrarConfirmacion ? 'ti-eye-off' : 'ti-eye'" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="col-12">
                            <small class="form-text">Usa al menos 8 caracteres, con mayúsculas, minúsculas, números y símbolos.</small>
                            <div class="mt-2" x-show="form.password.length" x-cloak>
                                <div class="progress" style="height: 6px;" role="progressbar"
                                    aria-label="Fortaleza de la contraseña" aria-valuemin="0" aria-valuemax="100"
                                    :aria-valuenow="fortalezaPassword.score" :aria-valuetext="fortalezaPassword.label">
                                    <div class="progress-bar"
                                        :style="{ width: fortalezaPassword.score + '%', backgroundColor: fortalezaPassword.color }"></div>
                                </div>
                                <small class="d-block mt-1" aria-live="polite">
                                    <span :class="fortalezaPassword.textClass">
                                        Seguridad: <span class="fw-semibold" x-text="fortalezaPassword.label"></span>
                                    </span>
                                    <span class="text-muted ms-2"
                                        x-text="fortalezaPassword.error ? 'Requisitos pendientes' : 'Cumple los requisitos'"></span>
                                </small>
                            </div>
                        </div>

                    </div>


                    <hr class="my-4">


                    <!-- =================================================
                ASIGNACION
                ================================================== -->
                    <div class="d-flex align-items-center mb-3">

                        <div
                            class="bg-success-subtle text-success rounded-3 d-flex align-items-center justify-content-center me-3"
                            style="
                            width: 42px;
                            height: 42px;
                            min-width: 42px;
                        ">
                            <i class="ti ti-building-community fs-5"></i>
                        </div>

                        <div>

                            <h6 class="fw-semibold mb-0">
                                Asignación
                            </h6>

                            <small class="text-muted">
                                Estación y puesto del usuario
                            </small>

                        </div>

                    </div>


                    <div class="row">

                        <!-- ESTACION -->
                        <div class="col-md-6 mb-3">

                            <label class="form-label">
                                * Estación:
                            </label>

                            <select
                                class="form-select"
                                :class="{
                                'is-invalid':
                                    errors.id_gas
                            }"
                                @input="errors.id_gas = false"
                                x-model="form.id_gas">

                                <option value="">
                                    Selecciona una estación
                                </option>

                                <?php foreach ($estaciones as $estacion): ?>

                                    <option
                                        value="<?= (int) $estacion->id ?>">
                                        <?= htmlspecialchars(
                                            $estacion->razonsocial
                                                ?: $estacion->nombre,
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <div class="invalid-feedback">
                                Selecciona una estación.
                            </div>

                            <small
                                class="text-muted"
                                x-show="
                                filtroEstacion
                                && modo === 'create'
                            ">
                                La estación fue seleccionada automáticamente según el filtro actual.
                            </small>

                        </div>


                        <!-- PUESTO -->
                        <div class="col-md-6 mb-3">

                            <label class="form-label">
                                * Puesto:
                                
                            </label>

                            <select
                                class="form-select"
                                :class="{
                                'is-invalid':
                                    errors.id_puesto
                            }"
                                @input="errors.id_puesto = false"
                                x-model="form.id_puesto">

                                <option value="">
                                    Selecciona un puesto
                                </option>

                                <?php foreach ($puestos as $puesto): ?>

                                    <option
                                        value="<?= (int) $puesto->id ?>">
                                        <?= htmlspecialchars(
                                            $puesto->tipo_puesto,
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <div class="invalid-feedback">
                                Selecciona un puesto.
                            </div>

                        </div>

                    </div>


                    <hr class="my-4">

                    <div class="d-flex align-items-center mb-3">

                        <div
                            class="bg-info-subtle text-info rounded-3 d-flex align-items-center justify-content-center me-3"
                            style="
                            width: 42px;
                            height: 42px;
                            min-width: 42px;
                        ">
                            <i class="ti ti-id fs-5"></i>
                        </div>

                        <div>

                            <h6 class="fw-semibold mb-0">
                                Información personal
                            </h6>

                            <small class="text-muted">
                                Datos personales del usuario
                            </small>

                        </div>

                    </div>


                    <div class="row">

                        <!-- FECHA NACIMIENTO -->
                        <div class="col-md-4 mb-3">

                            <label class="form-label">
                                * Fecha de nacimiento:
                                
                            </label>

                            <input
                                type="date"
                                class="form-control"
                                :class="{
                                'is-invalid':
                                    errors.fecha_nacimiento
                            }"
                                @input="errors.fecha_nacimiento = false"
                                x-model="form.fecha_nacimiento">

                            <div class="invalid-feedback">
                                Selecciona la fecha de nacimiento.
                            </div>

                        </div>


                        <!-- ESTADO CIVIL -->
                        <div class="col-md-4 mb-3">

                            <label class="form-label">
                                Estado civil:
                            </label>

                            <input
                                type="text"
                                class="form-control"
                                :class="{
                                'is-invalid':
                                    errors.estado_civil
                            }"
                                x-model="form.estado_civil">

                            <div class="invalid-feedback">
                                Ingresa el estado civil.
                            </div>

                        </div>


                        <!-- SEGURO SOCIAL -->
                        <div class="col-md-4 mb-3">

                            <label class="form-label">
                                Seguro social:
                            </label>

                            <input
                                type="text"
                                class="form-control"
                                :class="{
                                'is-invalid':
                                    errors.seguro_social
                            }"
                                x-model="form.seguro_social">

                            <div class="invalid-feedback">
                                Ingresa el número de seguro social.
                            </div>

                        </div>


                        <!-- DOMICILIO -->
                        <div class="col-12 mb-3">

                            <label class="form-label">
                                Domicilio
                            </label>

                            <textarea
                                class="form-control"
                                rows="3"
                                :class="{
                                'is-invalid':
                                    errors.domicilio
                            }"
                                x-model="form.domicilio"></textarea>

                            <div class="invalid-feedback">
                                Ingresa el domicilio.
                            </div>

                        </div>

                    </div>


                    <hr class="my-4">
                    <div class="d-flex align-items-center mb-3">

                        <div
                            class="bg-warning-subtle text-warning rounded-3 d-flex align-items-center justify-content-center me-3"
                            style="
                            width: 42px;
                            height: 42px;
                            min-width: 42px;
                        ">
                            <i class="ti ti-briefcase fs-5"></i>
                        </div>

                        <div>

                            <h6 class="fw-semibold mb-0">
                                Información laboral
                            </h6>

                            <small class="text-muted">
                                Información relacionada con su puesto
                            </small>

                        </div>

                    </div>


                    <div class="row">

                        <!-- FECHA INGRESO -->
                        <div class="col-12 mb-3">

                            <label class="form-label">
                               * Fecha de ingreso:
                               
                            </label>

                            <input
                                type="date"
                                class="form-control"
                                :class="{
                                'is-invalid':
                                    errors.fecha_ingreso
                            }"
                                @input="errors.fecha_ingreso = false"
                                x-model="form.fecha_ingreso">

                            <div class="invalid-feedback">
                                Selecciona la fecha de ingreso.
                            </div>

                        </div>


                        <!-- RESPONSABILIDAD SGM -->
                        <div class="col-12 mb-3">

                            <label class="form-label">
                                Responsabilidad SGM:
                            </label>

                            <textarea
                                class="form-control"
                                rows="3"
                                :class="{
                                'is-invalid':
                                    errors.responsabilidad_sgm
                            }"
                                x-model="form.responsabilidad_sgm"></textarea>

                            <div class="invalid-feedback">
                                Ingresa la responsabilidad SGM.
                            </div>

                        </div>

                    </div>

                </div>

                <div class="modal-footer">

                    <button
                        type="button"
                        class="btn bg-danger-subtle text-danger"
                        data-bs-dismiss="modal"
                        :disabled="loading">
                        <i class="ti ti-x"></i> Cancelar
                    </button>


                    <button
                        type="button"
                        class="btn btn-success"
                        @click="guardar()"
                        :disabled="loading">

                        <template x-if="!loading">

                            <span>

                                <i class="ti ti-check me-1"></i>

                                <span
                                    x-text="
                                    modo === 'create'
                                        ? 'Crear usuario'
                                        : 'Guardar cambios'
                                "></span>

                            </span>

                        </template>


                        <template x-if="loading">

                            <span>

                                <span
                                    class="spinner-border spinner-border-sm me-2"></span>

                                Guardando...

                            </span>

                        </template>

                    </button>

                </div>

            </div>

        </div>

    </div>

</div>
