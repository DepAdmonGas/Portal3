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
                        <p>Confirma tu contraseña y elige cómo verificar la revocación. Al confirmar se desactivará la verificación en dos pasos, se invalidarán los códigos de respaldo y se cerrarán tus sesiones.</p>
                        <p x-show="ocupado && !metodosRevocacion.length" role="status">Consultando tus métodos…</p>
                        <div x-show="metodosRevocacionDisponibles.length" class="mb-3">
                            <label for="twoFactorRevocationMethod" class="form-label">Método para confirmar:</label>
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
                            <label for="twoFactorCurrentPassword" class="form-label">Contraseña actual:</label>
                            <input id="twoFactorCurrentPassword" x-ref="setupPassword" type="password" class="form-control"
                                x-model="password" autocomplete="current-password" :disabled="ocupado" required
                                :class="{ 'is-invalid': erroresCampos.password }" :aria-invalid="erroresCampos.password ? 'true' : null"
                                @input="erroresCampos.password = false; error = ''">
                        </div>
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
                <template x-if="listo && !completa && (!activo || puedeRevocar)">
                    <div class="text-center">
                        <label for="twoFactorSetupCode" class="form-label fw-semibold"
                            x-text="usaCodigoRespaldo ? 'Código de respaldo' : (activo ? 'Código de verificación' : 'Código de autenticación')"></label>
                        <p id="twoFactorSetupCodeHelp" class="form-text mt-0 mb-3" role="status"
                            x-text="usaCodigoRespaldo ? 'Ingresa un respaldo sin usar de 8 caracteres (XXXX-XXXX). Si usaste uno al entrar, elige otro.' : (activo ? 'Ingresa los seis dígitos del mensaje.' : 'Ingresa los seis dígitos que muestra tu aplicación.')"></p>
                        <div class="login-verificar-codigo mx-auto"
                            :class="{ 'login-verificar-codigo-invalido': erroresCampos.codigo, 'login-verificar-codigo-respaldo': usaCodigoRespaldo }">
                            <input id="twoFactorSetupCode" x-ref="setupCode" class="login-verificar-codigo-input"
                                type="text" :inputmode="usaCodigoRespaldo ? 'text' : 'numeric'"
                                :autocomplete="usaCodigoRespaldo ? 'off' : 'one-time-code'" spellcheck="false"
                                aria-describedby="twoFactorSetupCodeHelp twoFactorModalError" required
                                :value="codigo" @input="actualizarCodigo($event)"
                                :disabled="ocupado" :aria-invalid="erroresCampos.codigo ? 'true' : null">
                            <div class="login-verificar-circulos" aria-hidden="true">
                                <template x-for="posicion in longitudCodigo" :key="posicion">
                                    <span :class="{ 'login-verificar-circulo-lleno': codigo[posicion - 1], 'login-verificar-circulo-siguiente': posicion === Math.min(codigo.length + 1, longitudCodigo) }"
                                        x-text="codigo[posicion - 1] || '–'"></span>
                                </template>
                            </div>
                        </div>
                        <button type="button" class="btn login-verificar-accion w-100 fw-semibold mt-3"
                            x-show="!activo" @click="preparar(true)" :disabled="ocupado || esperaClave.segundos > 0" :aria-busy="renovando">
                            <i aria-hidden="true" :class="renovando ? 'spinner-border spinner-border-sm me-1' : 'ti ti-refresh me-1'"></i>
                            <span x-text="esperaClave.texto || (renovando ? 'Generando…' : 'Generar otra clave')">Generar otra clave</span>
                        </button>
                        <button type="button" class="btn login-verificar-accion w-100 fw-semibold mt-3"
                            x-show="activo && codigoEnviado" @click="enviarCodigoRevocacion()" :disabled="ocupado || esperaEnvio.segundos > 0"
                            x-text="esperaEnvio.texto || 'Reenviar código'">Reenviar código</button>
                    </div>
                </template>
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
                    :class="activo || configuracion ? 'alert alert-danger small py-2 px-3 mt-3 mb-0' : 'visually-hidden'"
                    x-text="error" role="alert"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" x-show="!completa" :disabled="ocupado"><i class="ti ti-x"></i> Cancelar</button>
                <button type="submit" class="btn btn-primary" x-show="activo && !puedeRevocar && canalRevocacion" :disabled="ocupado || esperaEnvio.segundos > 0">
                    <i class="ti ti-send me-1" aria-hidden="true"></i><span x-text="esperaEnvio.texto || 'Enviar código'">Enviar código</span>
                </button>
                <template x-if="listo && !completa && (!activo || puedeRevocar)">
                    <button type="submit" class="btn d-inline-flex align-items-center justify-content-center gap-1"
                        :class="activo ? 'btn-danger' : 'btn-success'" :disabled="ocupado">
                        <i class="ti" :class="activo ? 'ti-cancel' : 'ti-check'"></i>
                        <span x-text="activo ? 'Revocar autenticador' : 'Activar'"></span>
                    </button>
                </template>
                <button type="submit" class="btn btn-success" x-show="!completa && requierePassword && !listo" :disabled="ocupado"><i class="ti ti-check"></i> Continuar</button>
                <button type="button" class="btn btn-primary" x-show="!completa && !requierePassword && !listo && error" :disabled="ocupado || esperaClave.segundos > 0"
                    @click="preparar()" x-text="esperaClave.texto || 'Abrir configuración'">Abrir configuración</button>
                <button type="button" class="btn btn-outline-primary" x-show="completa && !activo && respaldo.length"
                    @click="descargarRespaldos()">
                    <i class="ti ti-download me-1" aria-hidden="true"></i>Descargar códigos (.txt)
                </button>
                <a href="/login" class="btn btn-success" x-show="completa">
                    <i class="ti ti-logout me-1" aria-hidden="true"></i>Volver a iniciar sesión
                </a>
            </div>
        </form>
    </div>
</div>
 
 
