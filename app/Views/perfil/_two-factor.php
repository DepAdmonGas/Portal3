<div class="modal fade" x-ref="twoFactorModal" tabindex="-1" aria-labelledby="twoFactorTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" @submit.prevent="guardar()" novalidate>
<div class="modal-header bg-primary">
    <h5 class="modal-title text-white d-inline-flex align-items-center gap-2" id="twoFactorTitle">
        <i class="ti ti-password-mobile-phone"></i>
        <span x-text="activo ? 'Revocar autenticador' : 'Configurar autenticador'"></span>
    </h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="ocupado || completa"></button>
</div>
            <div class="modal-body">
                <p x-show="ocupado && !listo" role="status">Preparando la configuración…</p>
                <template x-if="activo && !completa">
                    <div>
                        <p>Confirma tu contraseña y elige cómo verificar la revocación. Al confirmar se cerrarán tus sesiones y los códigos del autenticador anterior dejarán de funcionar.</p>
                        <p x-show="ocupado && !metodosRevocacion.length" role="status">Consultando tus métodos…</p>
                        <div x-show="metodosRevocacionDisponibles.length" class="mb-3">
                            <label for="twoFactorRevocationMethod" class="form-label">Método para confirmar</label>
                            <select id="twoFactorRevocationMethod" class="form-select" x-model="canalRevocacion"
                                aria-describedby="twoFactorRevocationDetails"
                                @change="codigoEnviado = false; codigo = error = ''; erroresCampos = {}" :disabled="ocupado">
                                <option value="">Selecciona un método</option>
                                <template x-for="metodo in metodosRevocacionDisponibles" :key="metodo.id">
                                    <option :value="metodo.id" x-text="metodo.label"></option>
                                </template>
                            </select>
                        </div>
                        <div id="twoFactorRevocationDetails" class="form-text">
                            <template x-for="metodo in metodosRevocacion.filter(opcion => opcion.detalle)" :key="metodo.id">
                                <p class="mb-1"><strong x-text="metodo.label"></strong><span x-text="' · ' + metodo.detalle"></span></p>
                            </template>
                        </div>
                        <p x-show="metodosRevocacion.length && !metodosRevocacionDisponibles.length" class="text-body-secondary mb-0">
                            No tienes un método disponible para confirmar la revocación. Contacta a soporte.
                        </p>
                        <div x-show="canalRevocacion" class="mb-3">
                            <label for="twoFactorCurrentPassword" class="form-label">Contraseña actual</label>
                            <input id="twoFactorCurrentPassword" x-ref="setupPassword" type="password" class="form-control"
                                x-model="password" autocomplete="current-password" :disabled="ocupado" required
                                :class="{ 'is-invalid': erroresCampos.password }" :aria-invalid="erroresCampos.password ? 'true' : null"
                                @input="erroresCampos.password = false; error = ''">
                        </div>
                        <p class="form-text mb-3" x-show="codigoEnviado" role="status">Ingresa el código nuevo que enviamos para esta revocación.</p>
                    </div>
                </template>
                <template x-if="requierePassword && !activo && !completa">
                    <div>
                        <label for="twoFactorSetupPassword" class="form-label">Confirma tu contraseña actual:</label>
                        <input id="twoFactorSetupPassword" x-ref="setupPassword" type="password" class="form-control"
                            :class="{ 'is-invalid': erroresCampos.password }" :aria-invalid="erroresCampos.password ? 'true' : null"
                            @input="erroresCampos.password = false"
                            x-model="password" autocomplete="current-password" :disabled="ocupado" required>
                    </div>
                </template>
                <template x-if="!activo && configuracion && !completa">
                    <div class="mb-3 text-center">
                        <p>Escanea este QR con tu aplicación de autenticación. <br> El código debe corresponder a <strong x-text="configuracion.emisor + ': ' + configuracion.cuenta"></strong>.</p>
                        <img x-show="configuracion.qr" :src="configuracion.qr" class="d-block mx-auto mb-2 img-fluid" width="220" height="220" alt="QR para vincular tu aplicación de autenticación">
                        <label for="twoFactorKey" class="form-label">Clave de configuración:</label>
                        <input id="twoFactorKey" class="form-control text-center font-monospace" :value="configuracion.clave" autocomplete="off" readonly>
                        <div class="form-text">Si agregas la clave manualmente, elige un código basado en tiempo.</div>
                    </div>
                </template>
                <template x-if="!activo && configuracion && !completa">
                    <div class="text-center">
                        <label for="twoFactorSetupCode" class="form-label fw-semibold">Código de autenticación</label>
                        <p id="twoFactorSetupCodeHelp" class="form-text mt-0 mb-3">Ingresa los seis dígitos que muestra tu aplicación.</p>
                        <div class="login-verificar-codigo mx-auto" :class="{ 'login-verificar-codigo-invalido': erroresCampos.codigo }">
                            <input id="twoFactorSetupCode" x-ref="setupCode" class="login-verificar-codigo-input"
                                type="text" inputmode="numeric" autocomplete="one-time-code" spellcheck="false"
                                aria-describedby="twoFactorSetupCodeHelp twoFactorModalError" required
                                :value="codigo" @input="actualizarCodigoAutenticador($event)"
                                :disabled="ocupado" :aria-invalid="erroresCampos.codigo ? 'true' : null">
                            <div class="login-verificar-circulos" aria-hidden="true">
                                <template x-for="posicion in 6" :key="posicion">
                                    <span :class="{ 'login-verificar-circulo-lleno': codigo[posicion - 1], 'login-verificar-circulo-siguiente': posicion === Math.min(codigo.length + 1, 6) }"
                                        x-text="codigo[posicion - 1] || '–'"></span>
                                </template>
                            </div>
                        </div>
                        <button type="button" class="btn login-verificar-accion w-100 fw-semibold mt-3"
                            @click="preparar(true)" :disabled="ocupado" :aria-busy="renovando">
                            <i aria-hidden="true" :class="renovando ? 'spinner-border spinner-border-sm me-1' : 'ti ti-refresh me-1'"></i>
                            <span x-text="renovando ? 'Generando…' : 'Generar otra clave'">Generar otra clave</span>
                        </button>
                    </div>
                </template>
                <template x-if="activo && puedeRevocar && !completa">
                    <div>
                        <label for="twoFactorSetupCode" class="form-label"
                            x-text="canalRevocacion === 'respaldo' ? 'Código de respaldo' : 'Código de verificación'"></label>
                        <input id="twoFactorSetupCode" x-ref="setupCode" type="text" class="form-control" x-model="codigo" autocomplete="one-time-code" spellcheck="false"
                            :class="{ 'is-invalid': erroresCampos.codigo }" :aria-invalid="erroresCampos.codigo ? 'true' : null"
                            @input="erroresCampos.codigo = false"
                            :inputmode="canalRevocacion === 'respaldo' ? 'text' : 'numeric'" maxlength="9" :disabled="ocupado" required>
                    </div>
                </template>
                <button type="button" class="btn btn-link px-0 mt-2" x-show="activo && codigoEnviado"
                    @click="enviarCodigoRevocacion()" :disabled="ocupado">Reenviar código</button>
                <template x-if="completa && !activo">
                    <div>
                        <p class="fw-semibold" role="status">Autenticación en dos pasos activada.</p>
                        <p>Guarda los códigos de respaldo en un lugar seguro. Cada uno sirve una sola vez para entrar si pierdes acceso a tu aplicación.</p>
                        <p>Para volver a entrar, usa el siguiente código que genere la aplicación o un código de respaldo.</p>
                        <label for="twoFactorBackupCodes" class="form-label">Códigos de respaldo</label>
                        <textarea id="twoFactorBackupCodes" class="form-control font-monospace" rows="10" :value="respaldo.join('\n')" readonly></textarea>
                    </div>
                </template>
                <p id="twoFactorModalError" x-show="error"
                    :class="activo ? 'text-danger mt-3 mb-0' : (configuracion ? 'alert alert-danger small py-2 px-3 mt-3 mb-0' : 'visually-hidden')"
                    x-text="error" role="alert"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" x-show="!completa" :disabled="ocupado"><i class="ti ti-x"></i> Cancelar</button>
                <button type="submit" class="btn btn-primary" x-show="activo && !puedeRevocar && canalRevocacion" :disabled="ocupado">
                    <i class="ti ti-send me-1"></i> Enviar código
                </button>
                <template x-if="listo && !completa && (!activo || puedeRevocar)">
                    <button type="submit" class="btn d-inline-flex align-items-center justify-content-center gap-1"
                        :class="activo ? 'btn-danger' : 'btn-success'" :disabled="ocupado">
                        <i class="ti" :class="activo ? 'ti-cancel' : 'ti-check'"></i>
                        <span x-text="activo ? 'Revocar autenticador' : 'Activar'"></span>
                    </button>
                </template>
                <button type="submit" class="btn btn-success" x-show="!completa && requierePassword && !listo" :disabled="ocupado"><i class="ti ti-check"></i> Continuar</button>
                <button type="button" class="btn btn-primary" x-show="!completa && !requierePassword && !listo && error" :disabled="ocupado" @click="preparar()">Abrir configuración</button>
                <a href="/login" class="btn btn-success" x-show="completa">
                    <i class="ti ti-logout me-1" aria-hidden="true"></i>Volver a iniciar sesión
                </a>
            </div>
        </form>
    </div>
</div>
 
 
