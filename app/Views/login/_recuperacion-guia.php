<!-- Panel izquierdo: marca, pasos y soporte -->
<div class="col-lg-5 bg-body-tertiary border-end d-flex flex-column justify-content-between p-4 p-md-5">
    <div>
        <a href="/login" class="logo-img d-inline-block mb-4">
            <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo" alt="AdmonGas" width="156">
            <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo" alt="AdmonGas" width="156">
        </a>

        <h2 class="h5 fw-bold mb-2">¿Cómo funciona la recuperación?</h2>
        <p class="small text-body-secondary mb-4">
            <?= $isAssisted
                ? 'Un administrador de Portal3 verifica tu identidad y te proporciona un código temporal.'
                : 'Protegemos tu cuenta enviando un código temporal únicamente a tus canales verificados.' ?>
        </p>

        <ol class="list-unstyled d-flex flex-column gap-3 mb-0">
            <li class="d-flex align-items-start gap-3" :aria-current="pasoRecuperacion === 1 ? 'step' : null">
                <span class="badge rounded-pill d-inline-flex align-items-center justify-content-center flex-shrink-0"
                    :class="pasoRecuperacion === 1 ? 'text-bg-primary' : 'bg-white border text-body-secondary'"
                    style="width: 1.75rem; height: 1.75rem;">1</span>
                <div>
                    <div class="fw-semibold small"><?= $isAssisted ? 'Solicita ayuda' : 'Solicita tu código' ?></div>
                    <div class="small text-body-secondary">
                        <?= $isAssisted
                            ? 'Presenta tu identificación oficial o institucional a un administrador.'
                            : 'Ingresa tu usuario para generar un código de un solo uso.' ?>
                    </div>
                </div>
            </li>
            <li class="d-flex align-items-start gap-3" :aria-current="pasoRecuperacion === 2 ? 'step' : null">
                <span class="badge rounded-pill d-inline-flex align-items-center justify-content-center flex-shrink-0"
                    :class="pasoRecuperacion === 2 ? 'text-bg-primary' : 'bg-white border text-body-secondary'"
                    style="width: 1.75rem; height: 1.75rem;">2</span>
                <div>
                    <div class="fw-semibold small"><?= $isAssisted ? 'Recibe tu código temporal' : 'Revisa Telegram y correo' ?></div>
                    <div class="small text-body-secondary">
                        <?= $isAssisted
                            ? 'El administrador te entrega el código en persona o te lo envía por correo.'
                            : 'Recibirás el código en tu Telegram vinculado y correo verificado.' ?>
                    </div>
                </div>
            </li>
            <li class="d-flex align-items-start gap-3" :aria-current="pasoRecuperacion === 3 ? 'step' : null">
                <span class="badge rounded-pill d-inline-flex align-items-center justify-content-center flex-shrink-0"
                    :class="pasoRecuperacion === 3 ? 'text-bg-primary' : 'bg-white border text-body-secondary'"
                    style="width: 1.75rem; height: 1.75rem;">3</span>
                <div>
                    <div class="fw-semibold small">Canjea tu código</div>
                    <div class="small text-body-secondary">Valídalo para establecer una contraseña nueva.</div>
                </div>
            </li>
        </ol>
    </div>

    <div class="border-top pt-3 mt-4 d-flex flex-column gap-2">
        <?php if ($isAssisted): ?>
            <div class="d-flex align-items-start gap-2 small text-body-secondary">
                <i class="ti ti-clock text-primary mt-1 flex-shrink-0" aria-hidden="true"></i>
                <span>Tu código vence en 15 minutos y se puede usar una sola vez.</span>
            </div>
            <div class="d-flex align-items-start gap-2 small text-body-secondary">
                <i class="ti ti-shield-lock text-primary mt-1 flex-shrink-0" aria-hidden="true"></i>
                <span>Si necesitas otro código, solicítalo a un administrador de <strong>Portal3</strong>.</span>
            </div>
        <?php else: ?>
            <div class="d-flex align-items-start gap-2 small text-body-secondary">
                <i class="ti ti-mail text-primary mt-1 flex-shrink-0" aria-hidden="true"></i>
                <span>Usaremos el correo verificado y el Telegram vinculado que tengas disponibles en <strong>Portal3</strong>.</span>
            </div>
            <div class="d-flex align-items-start gap-2 small text-body-secondary">
                <i class="ti ti-shield-lock text-primary mt-1 flex-shrink-0" aria-hidden="true"></i>
                <span>Si no tienes acceso a esos medios, solicita recuperación asistida a un administrador de <strong>Portal3</strong>.</span>
            </div>
        <?php endif; ?>
    </div>
</div>
