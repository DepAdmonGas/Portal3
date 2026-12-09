<div class="min-vh-100 d-flex justify-content-center align-items-center radial-gradient p-3 p-md-4"
    x-data="canjearContrasenaForm(<?= $isAssisted ? 'true' : 'false' ?>, <?= (int) ($redeemWait ?? 0) ?>, <?= (int) ($requestWait ?? 0) ?>)">
    <main class="card border-0 shadow-lg rounded-4 w-100 overflow-hidden mb-0" style="max-width: 56rem;">
        <div class="row g-0">
            <?php require __DIR__ . '/_recuperacion-guia.php'; ?>

            <div class="col-lg-7 d-flex flex-column p-4 p-md-5">
                <div class="my-auto py-2">
                    <div class="mb-4">
                        <span class="badge rounded-pill text-bg-primary bg-opacity-10 text-primary fw-semibold px-3 py-2 mb-3">
                            Acceso seguro
                        </span>
                        <h1 class="h3 fw-bolder mb-2"><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
                        <p class="text-body-secondary mb-0">
                            <?php if ($isAssisted): ?>
                                Ingresa el código que te entregó el administrador y elige una contraseña nueva.
                            <?php else: ?>
                                Ingresa tu usuario y el código que recibiste por Telegram o correo.
                            <?php endif; ?>
                        </p>
                    </div>

                    <noscript>
                        <div class="alert alert-warning border-0 rounded-3 mb-4" role="alert">
                            Activa JavaScript para canjear tu código de recuperación.
                        </div>
                    </noscript>

                    <form x-cloak @submit.prevent="canjearCodigo()" novalidate>
                        <fieldset :disabled="loading || completado">
                            <?php if (!$isAssisted): ?>
                                <div class="mb-3">
                                    <label for="canjeUsuario" class="form-label fw-semibold">Usuario:</label>
                                    <div class="input-group user-input-split" :class="{ 'is-invalid-state': errores.usuario }">
                                        <span class="input-group-text user-input-icon">
                                            <i class="ti ti-user" aria-hidden="true"></i>
                                        </span>
                                        <input id="canjeUsuario" type="text" class="form-control user-input-field"
                                            placeholder="Ingresa tu usuario" autocomplete="username" autocapitalize="off"
                                            spellcheck="false" maxlength="255" required
                                            x-ref="usuario" x-model="usuario" @input="errores.usuario = false"
                                            :class="{ 'is-invalid': errores.usuario }"
                                            :aria-invalid="errores.usuario ? 'true' : null">
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="mb-3">
                                <label for="canjeCodigo" class="form-label fw-semibold">Código de recuperación:</label>
                                <div class="input-group user-input-split" :class="{ 'is-invalid-state': errores.codigo }">
                                    <span class="input-group-text user-input-icon">
                                        <i class="ti ti-key" aria-hidden="true"></i>
                                    </span>
                                    <input id="canjeCodigo" type="text" class="form-control user-input-field font-monospace"
                                        placeholder="Pega el código que recibiste" autocomplete="one-time-code" autocapitalize="off"
                                        spellcheck="false" maxlength="48" required
                                        x-ref="codigo" x-model="codigo" @input="errores.codigo = false"
                                        :class="{ 'is-invalid': errores.codigo }"
                                        :aria-invalid="errores.codigo ? 'true' : null">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="canjePassword" class="form-label fw-semibold">Contraseña nueva:</label>
                                <div class="input-group user-input-split" :class="{ 'is-invalid-state': errores.password }">
                                    <span class="input-group-text user-input-icon">
                                        <i class="ti ti-lock" aria-hidden="true"></i>
                                    </span>
                                    <input id="canjePassword" type="password" class="form-control user-input-field"
                                        placeholder="Ingresa tu contraseña nueva" autocomplete="new-password"
                                        minlength="8" maxlength="128" required aria-describedby="canjeRequisitos"
                                        x-ref="password" x-model="password" @input="errores.password = false"
                                        :class="{ 'is-invalid': errores.password }"
                                        :aria-invalid="errores.password ? 'true' : null">
                                </div>
                                <div id="canjeRequisitos" class="form-text">
                                    Usa al menos 8 caracteres con mayúsculas, minúsculas, números y símbolos.
                                </div>
                                <div class="mt-2" x-show="password.length" x-cloak>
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
                                            x-text="fortalezaPassword.cumpleRequisitos ? 'Cumple los requisitos' : 'Requisitos pendientes'"></span>
                                    </small>
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="canjeConfirmacion" class="form-label fw-semibold">Confirma la contraseña:</label>
                                <div class="input-group user-input-split" :class="{ 'is-invalid-state': errores.password_confirmacion }">
                                    <span class="input-group-text user-input-icon">
                                        <i class="ti ti-lock-check" aria-hidden="true"></i>
                                    </span>
                                    <input id="canjeConfirmacion" type="password" class="form-control user-input-field"
                                        placeholder="Repite tu contraseña nueva" autocomplete="new-password"
                                        minlength="8" maxlength="128" required
                                        x-ref="password_confirmacion" x-model="confirmacion" @input="errores.password_confirmacion = false"
                                        :class="{ 'is-invalid': errores.password_confirmacion }"
                                        :aria-invalid="errores.password_confirmacion ? 'true' : null">
                                </div>
                            </div>

                            <button type="submit"
                                class="btn btn-primary w-100 py-2 px-4 rounded-2 fw-semibold d-inline-flex align-items-center justify-content-center gap-2"
                                :aria-busy="loading" :disabled="loading || completado || espera.segundos > 0">
                                <span x-show="loading" class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                                <i x-show="!loading" class="ti ti-device-floppy" aria-hidden="true"></i>
                                <span x-text="espera.texto || (completado ? 'Volviendo al inicio de sesión…' : (loading ? 'Actualizando contraseña…' : 'Actualizar contraseña'))">
                                    Actualizar contraseña
                                </span>
                            </button>
                        </fieldset>
                    </form>

                    <?php if (!$isAssisted): ?>
                        <a href="/recuperar-password" class="btn login-verificar-accion w-100 fw-semibold mt-2"
                            x-show="solicitud.segundos === 0">Solicitar otro código</a>
                        <button type="button" class="btn login-verificar-accion w-100 fw-semibold mt-2" disabled
                            x-cloak x-show="solicitud.segundos > 0" x-text="solicitud.texto"></button>
                    <?php endif; ?>
                </div>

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
