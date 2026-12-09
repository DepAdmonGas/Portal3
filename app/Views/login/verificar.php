<div class="min-vh-100 d-flex justify-content-center align-items-center radial-gradient p-3 p-md-4"
    x-data="verificarAccesoForm(<?= htmlspecialchars(json_encode($recovery ?? [], JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>)">
    <main class="card login-verificar-card w-100 mb-0" aria-labelledby="verificarTitulo">
        <div class="card-body login-verificar-contenido">
            <header class="login-verificar-cabecera d-flex align-items-center justify-content-between gap-3">
                <a href="/login" class="logo-img d-inline-block">
                    <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo img-fluid" alt="AdmonGas" width="156">
                    <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo img-fluid" alt="AdmonGas" width="156">
                </a>
                <div class="login-verificar-emblema" aria-hidden="true"><i class="ti ti-shield-lock"></i></div>
            </header>

            <section>
                <h1 id="verificarTitulo" class="login-verificar-titulo fw-bolder mb-2" tabindex="-1" x-ref="titulo" x-text="titulo">Verificación en dos pasos</h1>
                <p id="verificarInstrucciones" class="text-body-secondary mb-4" x-text="instrucciones">
                    Abre tu aplicación de autenticación e ingresa el código de 6 dígitos.
                </p>

                <noscript><p class="alert alert-warning mb-3">Activa JavaScript para verificar tu acceso.</p></noscript>
                <form x-cloak @submit.prevent="verificar()" novalidate>
                    <div x-show.important="etapa === 'metodos'" class="d-grid gap-2" x-ref="metodos">
                        <button type="button" class="btn login-verificar-metodo" x-show="respaldoDisponible" :disabled="loading || caducado"
                            @click="cambiarEtapa('respaldo')">
                            <span class="login-verificar-metodo-icono" aria-hidden="true"><i class="ti ti-key"></i></span>
                            <span>Código de respaldo</span>
                            <i class="ti ti-chevron-right login-verificar-metodo-flecha" aria-hidden="true"></i>
                        </button>
                        <template x-for="medio in canales" :key="medio.id">
                            <button type="button" class="btn login-verificar-metodo" :disabled="loading || caducado || esperaEnvio.segundos > 0"
                                @click="solicitarCodigo(medio.id)">
                                <span class="login-verificar-metodo-icono" aria-hidden="true"><i class="ti" :class="medio.id === 'correo' ? 'ti-mail' : 'ti-brand-telegram'"></i></span>
                                <span x-text="esperaEnvio.texto || medio.label"></span>
                                <i class="ti ti-chevron-right login-verificar-metodo-flecha" aria-hidden="true"></i>
                            </button>
                        </template>
                        <p class="small text-body-secondary mb-0" x-show="!tieneMetodosAlternativos && !autenticador" x-text="motivoMedios || 'Contacta a soporte para recuperar el acceso.'"></p>
                        <p class="small text-body-secondary mb-0 d-flex align-items-center gap-2" role="status" x-show.important="enviando">
                            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>Enviando código…
                        </p>
                    </div>

                    <div x-show="['autenticador', 'recuperar'].includes(etapa)">
                        <label for="verificarCodigo" class="visually-hidden" x-text="etapa === 'recuperar' ? 'Código de verificación' : 'Código de autenticación'">Código de autenticación</label>
                        <div class="login-verificar-codigo mx-auto" :class="{ 'login-verificar-codigo-invalido': error && !caducado }">
                            <input id="verificarCodigo" x-ref="codigo" class="login-verificar-codigo-input"
                                type="text" inputmode="numeric" autocomplete="one-time-code" spellcheck="false"
                                aria-describedby="verificarInstrucciones verificarError" required
                                :value="codigo" @input="actualizarCodigo($event)"
                                :disabled="loading || caducado" :aria-invalid="error && !caducado ? 'true' : null">
                            <div class="login-verificar-circulos" aria-hidden="true">
                                <template x-for="posicion in 6" :key="posicion">
                                    <span :class="{ 'login-verificar-circulo-lleno': codigo[posicion - 1], 'login-verificar-circulo-siguiente': posicion === Math.min(codigo.length + 1, 6) }"
                                        x-text="codigo[posicion - 1] || '–'"></span>
                                </template>
                            </div>
                        </div>
                    </div>

                    <div x-show="etapa === 'respaldo'">
                        <label for="verificarRespaldo" class="visually-hidden">Código de respaldo</label>
                        <input id="verificarRespaldo" x-ref="respaldo" type="text" class="form-control login-verificar-respaldo font-monospace"
                            placeholder="XXXX-XXXX" maxlength="9" autocapitalize="characters" autocomplete="off" spellcheck="false"
                            aria-describedby="verificarInstrucciones verificarError" x-model="respaldo" @input="error = ''"
                            :disabled="loading || caducado" :aria-invalid="error && !caducado ? 'true' : null"
                            :class="{ 'is-invalid': error && !caducado }">
                    </div>

                    <p id="verificarError" class="alert alert-danger small py-2 px-3 mt-3 mb-0" role="alert" x-show="error" x-text="error"></p>

                    <div x-show="etapa !== 'metodos'" class="mt-4">
                        <button type="submit" class="btn login-verificar-boton w-100 py-2 fw-semibold d-inline-flex justify-content-center align-items-center gap-2"
                            :disabled="loading || caducado || esperaVerificacion.segundos > 0" :aria-busy="loading">
                            <span aria-hidden="true" :class="loading ? 'spinner-border spinner-border-sm' : 'ti ti-shield-check'"></span>
                            <span x-text="esperaVerificacion.texto || (enviando ? 'Enviando…' : (loading ? 'Verificando…' : 'Verificar'))">Verificar</span>
                        </button>
                    </div>
                    <div class="d-grid gap-1 mt-3">
                        <button type="button" x-show="etapa === 'autenticador' && respaldoDisponible" class="btn login-verificar-accion" :disabled="loading || caducado"
                            @click="cambiarEtapa('respaldo')">Usar un código de respaldo</button>
                        <button type="button" x-show="autenticador && (etapa === 'metodos' || etapa === 'respaldo')" class="btn login-verificar-accion" :disabled="loading || caducado"
                            @click="cambiarEtapa('autenticador')">Usar mi aplicación de autenticación</button>
                        <button type="button" x-show="etapa === 'recuperar'" class="btn login-verificar-accion" :disabled="loading || caducado || esperaEnvio.segundos > 0"
                            @click="solicitarCodigo(canal)" x-text="esperaEnvio.texto || 'Reenviar código'">Reenviar código</button>
                        <button type="button" x-show="etapa !== 'metodos' && (etapa === 'respaldo' ? canales.length : tieneMetodosAlternativos)"
                            class="btn login-verificar-accion fw-semibold" :disabled="loading || caducado" @click="cambiarEtapa('metodos')">Probar otro método</button>
                    </div>
                </form>

                <div class="login-verificar-pie d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <a href="/login" class="login-verificar-volver small fw-semibold d-inline-flex align-items-center gap-2">
                        <i class="ti ti-arrow-left" aria-hidden="true"></i>
                        <span>Volver al inicio de sesión</span>
                    </a>
                    <span class="small text-body-tertiary">AdmonGas · Portal3</span>
                </div>
            </section>
        </div>
    </main>
</div>
