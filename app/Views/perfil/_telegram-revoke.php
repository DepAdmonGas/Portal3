<div class="modal fade" id="telegramRevokeModal" x-ref="telegramRevokeModal" tabindex="-1"
    aria-labelledby="telegramRevokeTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" @submit.prevent="confirmarRevocacion()" :aria-busy="revocando" novalidate>
            <div class="modal-header bg-primary">
                <h5 class="modal-title text-white" id="telegramRevokeTitle">
                    <i class="ti ti-brand-telegram me-1" aria-hidden="true"></i> Revocar Telegram
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                    aria-label="Cerrar" :disabled="revocando"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted">Al revocar Telegram, dejarás de recibir notificaciones y códigos de acceso de Portal3 en ese chat.</p>
                <label for="telegramRevokePassword" class="form-label">Contraseña actual:</label>
                <input id="telegramRevokePassword" x-ref="telegramRevokePassword" type="password" class="form-control"
                    x-model="passwordRevocacion" autocomplete="current-password" :disabled="revocando" required
                    :class="{ 'is-invalid': passwordRevocacionInvalida }"
                    :aria-invalid="passwordRevocacionInvalida ? 'true' : null"
                    @input="passwordRevocacionInvalida = false; errorRevocacion = ''">
                <p class="text-danger mt-3 mb-0" role="alert" x-show="errorRevocacion" x-text="errorRevocacion"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" :disabled="revocando">
                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                </button>
                <button type="submit" class="btn btn-danger d-inline-flex align-items-center justify-content-center gap-1"
                    :disabled="revocando || !modalRevocacionListo">
                    <i aria-hidden="true" :class="revocando ? 'spinner-border spinner-border-sm' : 'ti ti-shield-x'"></i>
                    <span x-text="revocando ? 'Revocando…' : 'Confirmar revocación'">Confirmar revocación</span>
                </button>
            </div>
        </form>
    </div>
</div>
