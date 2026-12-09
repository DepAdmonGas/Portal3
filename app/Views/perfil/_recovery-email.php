<?php $correoRecuperacion = htmlspecialchars($recoveryEmailAddress ?? '', ENT_QUOTES, 'UTF-8'); ?>
<section class="py-2" aria-labelledby="recoveryEmailTitle" x-data="recoveryEmailSettings()"
    data-recovery-email="<?= $correoRecuperacion ?>" data-recovery-verified="<?= $recoveryEmailVerified ? '1' : '0' ?>">
    <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
        <div class="d-flex align-items-center gap-3">
            <span class="bg-light rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                style="width:46px;height:46px;">
                <i class="ti ti-mail fs-5" aria-hidden="true"></i>
            </span>
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                    <h6 class="mb-0" id="recoveryEmailTitle">Correo de recuperación</h6>
                    <?php if ($recoveryEmailAvailable): ?>
                        <span class="badge" :class="verificado ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'"
                            x-text="verificado ? 'Verificado' : 'Sin verificar'"><?= $recoveryEmailVerified ? 'Verificado' : 'Sin verificar' ?></span>
                    <?php endif; ?>
                </div>
                <?php if (!$recoveryEmailAvailable): ?>
                    <small class="text-muted">La verificación por correo aún no está habilitada en este entorno.</small>
                <?php else: ?>
                    <small class="text-muted text-break" x-text="correo || 'Sin correo registrado'"><?= $correoRecuperacion ?: 'Sin correo registrado' ?></small>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($recoveryEmailAvailable): ?>
<button type="button"
        class="btn flex-shrink-0 d-inline-flex align-items-center justify-content-center gap-1"
        x-ref="recoveryEmailTrigger"
        :class="verificado ? 'btn-outline-danger' : 'btn-outline-primary'"
        @click="abrir()"
        :disabled="ocupado || paso !== ''"
        aria-haspopup="dialog"
        aria-controls="recoveryEmailModal">
    <i class="ti" :class="verificado ? 'ti-mail-cancel' : 'ti-mail-cog'"></i>
    <span x-text="verificado ? 'Revocar correo' : 'Configurar correo'">
        <?= $recoveryEmailVerified ? 'Revocar correo' : 'Configurar correo' ?>
    </span>
</button>
        <?php endif; ?>
    </div>

    <?php if ($recoveryEmailAvailable): ?>
        <div class="modal fade" id="recoveryEmailModal" x-ref="recoveryEmailModal" tabindex="-1"
            aria-labelledby="recoveryEmailModalTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <form class="modal-content" @submit.prevent="procesar()" :aria-busy="ocupado" novalidate>
                    <div class="modal-header bg-primary">
<h5 class="modal-title text-white" id="recoveryEmailModalTitle">
    <span x-show="paso === 'revocar'" style="display: none;">
        <i class="ti ti-mail-cancel me-1"></i> Revocar correo
    </span>
    <span x-show="paso !== 'revocar'">
        <i class="ti ti-mail-cog me-1"></i> Configurar correo de recuperación
    </span>
</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Cerrar" :disabled="ocupado"></button>
                    </div>
                    <div class="modal-body">
                        <div class="visually-hidden" role="alert" x-text="error"></div>
                        <div x-show="paso === 'enviar'" class="mb-3">
                            <label for="recoveryEmailAddress" class="form-label">Correo electrónico:</label>
                            <input id="recoveryEmailAddress" x-ref="recoveryEmailAddress" type="email" class="form-control"
                                x-model.trim="correoNuevo" autocomplete="email" required maxlength="190"
                                :class="{ 'is-invalid': erroresCampos.correo }" :aria-invalid="erroresCampos.correo ? 'true' : null"
                                @input="erroresCampos.correo = ''"
                                :disabled="ocupado || paso !== 'enviar'">
                        </div>

                        <p x-show="paso === 'revocar'" class="text-muted">
                            Al revocar este correo, los códigos de recuperación enviados a esa dirección quedarán invalidados.
                        </p>

                        <div x-show="paso === 'enviar' || paso === 'revocar'">
                            <label for="recoveryEmailPassword" class="form-label">Contraseña actual:</label>
                            <input id="recoveryEmailPassword" x-ref="recoveryEmailPassword" type="password"
                                class="form-control" x-model="password" autocomplete="current-password"
                                :class="{ 'is-invalid': erroresCampos.password }" :aria-invalid="erroresCampos.password ? 'true' : null"
                                @input="erroresCampos.password = ''"
                                :placeholder="ocupado ? '••••••••' : ''"
                                required maxlength="128" :disabled="ocupado || paso === 'verificar'">
                        </div>

                        <div x-show="paso === 'verificar'">
                            <p class="text-muted" role="status" x-show="mensaje" x-text="mensaje"></p>
                            <label for="recoveryEmailCode" class="form-label">Código de verificación:</label>
                            <input id="recoveryEmailCode" x-ref="recoveryEmailCode" type="text" class="form-control font-monospace"
                                x-model.trim="codigo" autocomplete="one-time-code" required maxlength="32"
                                :class="{ 'is-invalid': erroresCampos.codigo }" :aria-invalid="erroresCampos.codigo ? 'true' : null"
                                @input="erroresCampos.codigo = ''"
                                pattern="[0-9a-fA-F]{32}" :disabled="ocupado || paso !== 'verificar'">
                            <button type="button" class="btn login-verificar-accion w-100 fw-semibold mt-3"
                                :disabled="ocupado || esperaEnvio.segundos > 0"
                                @click="limpiar(); paso = 'enviar'; $nextTick(() => $refs.recoveryEmailAddress.focus())"
                                x-text="esperaEnvio.texto || 'Solicitar otro código'">
                                Solicitar otro código
                            </button>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="ocupado">
                            <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                        </button>
<button type="submit" 
        class="btn d-inline-flex align-items-center justify-content-center gap-1" 
        :class="paso === 'revocar' ? 'btn-danger' : 'btn-success'"
        :disabled="ocupado || (paso === 'enviar' && esperaEnvio.segundos > 0)">
    
    <!-- Icono dinámico -->
    <i class="ti" :class="paso === 'revocar' ? 'ti-mail-cancel' : 'ti-check'"></i>
    
    <!-- Texto dinámico -->
    <span x-text="(paso === 'enviar' && esperaEnvio.texto) || { enviar: 'Enviar código', verificar: 'Confirmar correo', revocar: 'Confirmar revocación' }[paso]"></span>
</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>
</section>
