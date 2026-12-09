<style>
    .input-group.user-input-split {
    display: flex;
    align-items: stretch;
    background-color: var(--bs-body-bg, #ffffff);
    border: 1px solid var(--bs-border-color, #dfe3e8);
    border-radius: 0.75rem;
    overflow: hidden;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}

/* Hover */
.input-group.user-input-split:hover:not(.is-disabled-state):not(:focus-within) {
    border-color: #b8c0cc;
}

/* Focus */
.input-group.user-input-split:focus-within {
    border-color: var(--bs-primary, #0d6efd);
    box-shadow: 0 0 0 3.5px rgba(var(--bs-primary-rgb, 13, 110, 253), 0.12);
}

/* Zona del ícono con tono sutil y borde derecho suave */
.input-group.user-input-split > .user-input-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 3.1rem;
    padding: 0;
    border: none;
    border-right: 1px solid rgba(0, 0, 0, 0.06);
    border-radius: 0;
    background-color: var(--bs-tertiary-bg, #f8fafc);
    color: var(--bs-secondary-color, #64748b);
    font-size: 1.2rem;
    transition:
        background-color 0.2s ease,
        color 0.2s ease,
        border-color 0.2s ease;
}

.input-group.user-input-split:focus-within > .user-input-icon {
    background-color: rgba(var(--bs-primary-rgb, 13, 110, 253), 0.08);
    border-right-color: rgba(var(--bs-primary-rgb, 13, 110, 253), 0.2);
    color: var(--bs-primary, #0d6efd);
}

/* Área de escritura */
.input-group.user-input-split > .user-input-field {
    border: none;
    background-color: transparent;
    box-shadow: none;
    padding: 0.72rem 0.95rem;
    font-size: 1rem;
    color: var(--bs-body-color, #1e293b);
}

.input-group.user-input-split > .user-input-field::placeholder {
    color: var(--bs-secondary-color, #94a3b8);
    opacity: 0.8;
}

.input-group.user-input-split > .user-input-field:focus {
    background-color: transparent;
    box-shadow: none;
}

/* Botón ver/ocultar contraseña */
.input-group.user-input-split > .user-input-toggle {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    background: transparent;
    padding: 0 0.85rem;
    color: var(--bs-secondary-color, #64748b);
    font-size: 1.15rem;
    transition: color 0.2s ease;
}

.input-group.user-input-split > .user-input-toggle:hover {
    color: var(--bs-primary, #0d6efd);
}

.input-group.user-input-split > .user-input-toggle:focus {
    box-shadow: none;
}

/* Limpia autofill del navegador */
.input-group.user-input-split > .user-input-field:-webkit-autofill {
    -webkit-text-fill-color: var(--bs-body-color, #1e293b);
    -webkit-box-shadow: 0 0 0 1000px var(--bs-body-bg, #ffffff) inset;
}

/* Estado inválido */
.input-group.user-input-split.is-invalid-state {
    border-color: var(--bs-danger, #dc3545);
}

.input-group.user-input-split.is-invalid-state:focus-within {
    box-shadow: 0 0 0 3.5px rgba(var(--bs-danger-rgb, 220, 53, 69), 0.14);
}

.input-group.user-input-split.is-invalid-state > .user-input-icon,
.input-group.user-input-split.is-invalid-state:focus-within > .user-input-icon {
    background-color: rgba(var(--bs-danger-rgb, 220, 53, 69), 0.08);
    border-right-color: rgba(var(--bs-danger-rgb, 220, 53, 69), 0.22);
    color: var(--bs-danger, #dc3545);
}

.input-group.user-input-split > .user-input-field.is-invalid {
    background-image: none;
}

/* Deshabilitado */
.input-group.user-input-split.is-disabled-state {
    opacity: 0.6;
    pointer-events: none;
}
</style>


<!-- Pantalla de carga -->
<div class="loader-admongas">
    <img src="<?= asset('images/logos/logo-empresaMov.gif') ?>" alt="Cargando..." class="logo-loader-admongas" />
</div>

<div id="main-wrapper" class="auth-customizer-none" x-data="loginForm(<?= (int) ($loginWait ?? 0) ?>)">
    <div class="position-relative overflow-hidden radial-gradient min-vh-100 w-100">
        <div class="position-relative z-index-5">

            <div class="row">
                <div class="col-xl-5 col-xxl-4">

                    <div class="authentication-login min-vh-100 bg-body row justify-content-center align-items-center p-4">
                        <div class="auth-max-width col-sm-8 col-md-6 col-xl-7 px-4">

                            <a class="logo-img d-block py-4 w-100">
                                <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo w-75" alt="Logo Admongas" />
                                <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo w-75" alt="Logo Admongas Dark" />
                            </a>

                            <div class="mb-4">

                                <h1
                                    class="fw-bolder mb-2">
                                    Bienvenido a Portal3
                                </h1>

                                <p
                                    class="text-muted mb-0 fs-4">
                                    Ingresa tus credenciales para acceder a tu cuenta.
                                </p>

                            </div>

                            <?php if (!empty($recoveryCompleted)): ?>
                                <div class="alert alert-success mb-4" role="status">
                                    <strong>Contraseña actualizada.</strong> Inicia sesión con tu nueva contraseña.
                                </div>
                            <?php endif; ?>

                            <form
                                x-show="!avanzando"
                                @submit.prevent="login()"
                                novalidate>

                                <div class="mb-4">

                                    <label
                                        for="usuario"
                                        class="form-label">
                                        Usuario:
                                    </label>

                <!-- Input Usuario -->
<div class="input-group input-group-lg user-input-split"
     :class="{ 'is-invalid-state': errors.usuario, 'is-disabled-state': loading }">
    <span class="input-group-text user-input-icon">
        <i class="ti ti-user" aria-hidden="true"></i>
    </span>
    <input type="text"
           class="form-control user-input-field"
           id="usuario"
           x-model="usuario"
           :class="{ 'is-invalid': errors.usuario }"
           :aria-invalid="errors.usuario ? 'true' : null"
           @input="errors.usuario = ''"
           :disabled="loading"
           autocomplete="username"
           placeholder="Ingresa tu usuario">
</div>

                                    <div
                                        class="invalid-feedback"
                                        x-show="errors.usuario"
                                        x-text="errors.usuario"></div>

                                </div>


                                <div class="mb-3">

                                    <label
                                        for="password"
                                        class="form-label">
                                        Contraseña:
                                    </label>

       <!-- Input Contraseña (con botón ver/ocultar integrado) -->
<div class="input-group input-group-lg user-input-split"
     x-data="{ showPass: false }"
     :class="{ 'is-invalid-state': errors.password, 'is-disabled-state': loading }">
    <span class="input-group-text user-input-icon">
        <i class="ti ti-lock" aria-hidden="true"></i>
    </span>
    <input :type="showPass ? 'text' : 'password'"
           class="form-control user-input-field"
           id="password"
           x-model="password"
           :class="{ 'is-invalid': errors.password }"
           :aria-invalid="errors.password ? 'true' : null"
           @input="errors.password = ''"
           :disabled="loading"
           autocomplete="current-password"
           placeholder="Ingresa tu contraseña">
    <button type="button"
            class="btn user-input-toggle"
            @click="showPass = !showPass"
            :disabled="loading"
            :aria-label="showPass ? 'Ocultar contraseña' : 'Mostrar contraseña'"
            tabindex="-1">
        <i class="ti" :class="showPass ? 'ti-eye-off' : 'ti-eye'" aria-hidden="true"></i>
    </button>
</div>

                                    <div
                                        class="invalid-feedback"
                                        x-show="errors.password"
                                        x-text="errors.password"></div>

                                </div>

                                <div
                                    class="d-flex align-items-center justify-content-between mb-3">

                                    <div class="form-check">

                                        <input
                                            class="form-check-input primary"
                                            type="checkbox"
                                            id="flexCheckChecked"
                                            checked>

                                        <label
                                            class="form-check-label text-dark fs-3"
                                            for="flexCheckChecked">
                                            Recordar este usuario
                                        </label>

                                    </div>

                                    <a href="/recuperar-password" class="link-primary fs-3">¿Olvidaste tu contraseña?</a>

                                </div>

                                <button
                                    type="submit"
                                    class="btn btn-primary w-100 py-3 rounded-2 fw-semibold"
                                    :disabled="loading || avanzando || espera.segundos > 0" :aria-busy="loading">

                                    <template x-if="!loading">

                                        <span x-text="espera.texto || 'Iniciar sesión'">Iniciar sesión</span>

                                    </template>

                                    <template x-if="loading">

                                        <span
                                            class="d-inline-flex align-items-center gap-2">

                                            <span
                                                class="spinner-border spinner-border-sm"></span>

                                            Iniciando sesión...

                                        </span>

                                    </template>

                                </button>


                                <div x-cloak x-show="message" x-transition class="alert alert-danger mt-4" role="alert">
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="ti ti-alert-circle" aria-hidden="true"></i>
                                        <span x-text="message"></span>
                                    </div>
                                </div>

                            </form>

                            <div x-cloak x-show="avanzando" class="alert alert-success" role="status">
                                <span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>
                                <span x-text="mensajeAvance"></span>
                            </div>

                        </div>
                    </div>
                </div>

                <div class="col-xl-7 col-xxl-8 d-none d-xl-block position-relative">

                    <div
                        class="position-relative vh-100 overflow-hidden">

                        <img
                            src="<?= asset('images/desing-photo-estaciones/img-login.png') ?>"
                            alt="Estación de servicio"
                            class="position-absolute top-0 start-0 w-100 h-100 object-fit-cover">

                        <div
                            class="position-absolute top-0 start-0 w-100 h-100"
                            style="
                            background:
                                linear-gradient(
                                    180deg,
                                    rgba(0,0,0,.05) 0%,
                                    rgba(0,0,0,.10) 45%,
                                    rgba(0,0,0,.55) 100%
                                );
                        "></div>

                        <div
                            class="position-absolute start-0 bottom-0 p-5 text-white"
                            style="max-width: 720px;">

                            <div class="mb-3">

                                <span
                                    class="badge bg-white bg-opacity-25 text-white border border-white border-opacity-25 px-3 py-2">
                                    Portal3
                                </span>

                            </div>

                            <h2
                                class="text-white fw-bolder mb-3">
                                Gestión eficiente para tu estación de servicio
                            </h2>

                            <p
                                class="text-white mb-0 fs-4"
                                style="opacity: .9;">
                                Centraliza operaciones, seguimiento y administración
                                desde una sola plataforma.
                            </p>

                        </div>

                    </div>

                </div>

            </div>
        </div>
    </div>
</div>
