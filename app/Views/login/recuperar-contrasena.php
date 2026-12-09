<div class="min-vh-100 d-flex justify-content-center align-items-center radial-gradient p-3 p-md-4"
    x-data="recuperarContrasenaForm(<?= (int) ($requestWait ?? 0) ?>)">
    <main class="card border-0 shadow-lg rounded-4 w-100 overflow-hidden mb-0" style="max-width: 56rem;">
        <div class="row g-0">

            <?php require __DIR__ . '/_recuperacion-guia.php'; ?>

            <!-- Panel derecho: formulario y acciones -->
            <div class="col-lg-7 d-flex flex-column p-4 p-md-5">
                <!-- Contenedor centrado verticalmente -->
                <div class="my-auto py-2">
                    <div class="mb-3">
                        <span class="badge rounded-pill text-bg-primary bg-opacity-10 text-primary fw-semibold px-3 py-2 mb-3">
                            Acceso seguro
                        </span>
                        <h1 class="h3 fw-bolder mb-2">Recuperar contraseña</h1>
                        <p class="text-body-secondary mb-0">
                            Ingresa tu usuario para solicitar un código de recuperación.
                        </p>
                    </div>

                    <div x-cloak x-show="solicitudAceptada" class="alert alert-info border-0 rounded-3 mb-4" role="status">
                        <div class="d-flex align-items-start gap-2">
                            <i class="ti ti-info-circle fs-5 mt-1 flex-shrink-0" aria-hidden="true"></i>
                            <div class="small">
                                <div class="fw-semibold mb-1">Revisa tus mensajes</div>
                                <span x-text="mensajeConfirmacion"></span>
                            </div>
                        </div>
                    </div>

                    <noscript>
                        <div class="alert alert-warning border-0 rounded-3 mb-4" role="alert">
                            Activa JavaScript para solicitar un código.
                        </div>
                    </noscript>

                    <!-- Formulario de solicitud -->
                    <form x-cloak x-show="!solicitudAceptada" @submit.prevent="solicitarCodigo()" novalidate>
                        <div class="mb-3">
                            <!-- <label for="recuperacionSolicitudUsuario" class="form-label fw-semibold">Usuario:</label> -->
<div class="input-group user-input-split"
     :class="{ 'is-invalid-state': usuarioInvalido, 'is-disabled-state': loading }">
    <span class="input-group-text user-input-icon">
        <i class="ti ti-user" aria-hidden="true"></i>
    </span>
    <input id="recuperacionSolicitudUsuario"
           type="text"
           class="form-control user-input-field"
           placeholder="Ingresa tu usuario"
           autocomplete="username"
           autocapitalize="off"
           spellcheck="false"
           required
           maxlength="255"
           x-ref="usuario"
           x-model="usuario"
           :class="{ 'is-invalid': usuarioInvalido }"
           :aria-invalid="usuarioInvalido ? 'true' : null"
           :disabled="loading"
           @input="usuarioInvalido = false">
</div>
                        </div>

                        <div class="d-grid mt-4">
                            <button type="submit"
                                class="btn btn-primary py-2 px-4 rounded-2 fw-semibold d-inline-flex align-items-center justify-content-center gap-2"
                                :disabled="loading || espera.segundos > 0"
                                :aria-busy="loading">
                                <span x-show="loading" class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                                <i x-show="!loading" class="ti ti-send" aria-hidden="true"></i>
                                <span x-text="espera.texto || (loading ? 'Solicitando código…' : 'Solicitar código')">Solicitar código</span>
                            </button>
                        </div>
                    </form>

                    <!-- Separador (solo cuando el formulario está visible) -->
                    <div x-cloak x-show="!solicitudAceptada" class="d-flex align-items-center my-3 text-body-tertiary mt-3">
                        <hr class="flex-grow-1 m-0">
                        <span class="px-3 ">o</span>
                        <hr class="flex-grow-1 m-0">
                    </div>

                    <!-- Botón de canje -->
                    <div class="d-grid">
                        <a href="/recuperar-contrasena/restablecer"
                            class="btn py-2 px-4 rounded-2 d-inline-flex align-items-center justify-content-center gap-2"
                            x-ref="ingresarCodigo"
                            :class="solicitudAceptada ? 'btn-primary fw-semibold' : 'btn-success border text-body-emphasis fw-medium'">
                            <i class="ti ti-key" :class="solicitudAceptada ? '' : 'text-white'" aria-hidden="true"></i>
                            <span class="text-white">Ya tengo un código</span>
                        </a>
                    </div>

                    <!-- Límites de solicitud (solo tras éxito) -->
                    <div x-cloak x-show="solicitudAceptada" class="bg-body-tertiary border rounded-3 p-3 mt-4">
                        <div class="fw-semibold small mb-1">Límites de solicitud</div>
                        <p class="small text-body-secondary mb-2">
                            Espera al menos <strong>2 minutos</strong> antes de pedir otro código. Puedes recibir hasta <strong>5 solicitudes en 15 minutos</strong>.
                        </p>
                        <button type="button"
                            class="btn btn-link link-primary fw-semibold text-decoration-none p-0 d-inline-flex align-items-center gap-1"
                            @click="nuevaSolicitud()" :disabled="espera.segundos > 0">
                            <i class="ti ti-refresh" aria-hidden="true"></i>
                            <span x-text="espera.texto || 'Solicitar otro código'">Solicitar otro código</span>
                        </button>
                    </div>
                </div>

                <!-- Pie del panel derecho -->
                <div class="border-top pt-3 mt-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <a href="/login" class="login-verificar-volver small fw-semibold d-inline-flex align-items-center gap-2">
                        <i class="ti ti-arrow-left" aria-hidden="true"></i>
                        <span>Volver al inicio de sesión</span>
                    </a>
                    <span class="small text-body-tertiary">AdmonGas · Portal3</span>
                </div>
            </div>

        </div>
    </main>
</div>
