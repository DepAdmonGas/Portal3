<?php $mostrarCampanaPortal3 = isset($user) && (string) ($user->estatus ?? '') === '0'; ?>
<?php if ($mostrarCampanaPortal3 || !empty($administrarNovedades)): ?>
    <link rel="stylesheet" href="<?= asset('css/novedades.css') ?>">
<?php endif; ?>
