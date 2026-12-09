<div class="modal fade" id="modalRecuperacionAsistida" tabindex="-1" aria-labelledby="recuperacionAsistidaTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary">
                <h5 class="modal-title text-white" id="recuperacionAsistidaTitulo"><i class="ti ti-restore"></i> Recuperación asistida</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="recuperacionOcupada"></button>
            </div>
            <template x-if="recuperacion">
                <form @submit.prevent="recuperacion.resultado ? enviarRecuperacionPorCorreo() : registrarRecuperacion()">
                    <div class="modal-body">
                        <p class="fw-semibold fs-4" x-text="recuperacion.nombre"></p>
                        <template x-if="recuperacion.resultado">
                            <div>
                                <p role="status" x-text="recuperacion.resultado.message"></p>
                                <template x-if="recuperacion.resultado.codigo">
                                    <div>
                                        <p>Comparte el código y el enlace con la persona. El código es de un solo uso y vence en <span x-text="recuperacion.resultado.vigencia_minutos"></span> minutos.</p>
                                        <label for="codigoRecuperacionEmitido" class="form-label">Código temporal: </label>
                                        <input id="codigoRecuperacionEmitido" type="text" class="form-control font-monospace" autocomplete="off" readonly :value="recuperacion.resultado.codigo">
                                        <div class="mt-3">
                                            <label for="urlRecuperacionEmitida" class="form-label">URL de recuperación: </label>
                                            <div class="input-group">
                                                <input id="urlRecuperacionEmitida" x-ref="urlRecuperacion" type="text" class="form-control" readonly :value="recuperacion.urlCanje">
                                                <button type="button" class="btn btn-outline-primary" @click="copiarUrlRecuperacion()">
                                                    <i class="ti ti-copy me-1" aria-hidden="true"></i>Copiar URL
                                                </button>
                                            </div>
                                            <small class="text-muted" role="status" x-show="recuperacion.avisoCopia" x-text="recuperacion.avisoCopia"></small>
                                        </div>
                                        <hr>
                                        <div>
                                            <label for="correoRecuperacion" class="form-label">Enviar código y URL por correo:</label>
                                            <input id="correoRecuperacion" type="email" class="form-control" maxlength="254" autocomplete="off"
                                                x-model="recuperacion.correo" :disabled="recuperacionOcupada || recuperacion.correoIntentado"
                                                aria-describedby="correoRecuperacionAyuda">
                                            <div id="correoRecuperacionAyuda" class="form-text">Usa el correo que la persona confirmó para recibir el código.</div>
                                            <button type="submit" class="btn btn-outline-primary mt-2"
                                                :disabled="recuperacionOcupada || recuperacion.correoIntentado || !recuperacion.correo.trim() || esperaEnvio.segundos > 0">
                                                <i class="ti ti-mail me-1" aria-hidden="true"></i><span x-text="(!recuperacion.correoIntentado && esperaEnvio.texto) || 'Enviar por correo'">Enviar por correo</span>
                                            </button>
                                            <p class="alert mt-3 mb-0" :class="recuperacion.errorCorreo ? 'alert-warning' : 'alert-success'"
                                                role="status" x-show="recuperacion.avisoCorreo" x-text="recuperacion.avisoCorreo"></p>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                        <template x-if="!recuperacion.resultado">
                            <div>
                                <div class="form-check">
                                    <input id="recuperacionIdentidad" type="checkbox" class="form-check-input" x-model="recuperacion.verificada" :disabled="recuperacionOcupada">
                                    <label for="recuperacionIdentidad" class="form-check-label">
                                        Confirmo que comprobé presencialmente la identidad de la persona con su credencial oficial o institucional.
                                    </label>
                                </div>
                                <p class="alert alert-danger mt-3 mb-0" x-show="recuperacion.error" x-text="recuperacion.error" role="alert"></p>
                            </div>
                        </template>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="recuperacionOcupada"><i class="ti ti-x"></i>   Cerrar</button>

 <template x-if="!recuperacion.resultado">
                            <button type="submit" class="btn btn-success d-inline-flex align-items-center "
    x-show="!recuperacion.resultado"
    :disabled="!recuperacion.verificada || recuperacionOcupada || esperaGeneracion.segundos > 0">
    <i class="ti ti-check me-1" aria-hidden="true"></i>
    <span x-text="esperaGeneracion.texto || 'Generar código'">Generar código</span>
</button>
 </template>

                    </div>
                </form>
            </template>
        </div>
    </div>
</div>
