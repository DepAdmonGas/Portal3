<?php
$e = static fn($valor): string => htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
$rangoVigente = \App\Services\RecibosNominaService::getRangoFechasSemana($year, $semanaVigente);
?>
<?php if ($disponible): ?>
<p class="mb-1">
    <strong>Semana vigente <?= (int)$semanaVigente ?></strong>
    <span class="text-muted">del <?= $e(formatearFecha($rangoVigente['inicio'])) ?> al <?= $e(formatearFecha($rangoVigente['fin'])) ?></span>
</p>
<?php if ($configuracion): ?>
    <p class="text-muted small">
        Actualizada el <?= $e($configuracion->actualizado_en) ?> por
        <?= $e($responsable?->nombre ?? ('Usuario ' . $configuracion->actualizado_por)) ?>.
    </p>
<?php else: ?>
    <p class="text-muted small">Semana predeterminada para <?= (int)$year ?>.</p>
<?php endif; ?>
<?php endif; ?>

<?php if (!$disponible): ?>
    <div class="alert alert-warning mb-0" role="status">El almacenamiento de la configuración todavía no está disponible.</div>
<?php elseif ($bloqueado): ?>
    <div class="alert alert-warning mb-0" role="status">La semana está bloqueada porque ya hay recibos de aguinaldo semanal para este año.</div>
<?php else: ?>
    <form id="formSemanaAguinaldo" method="post" action="/sistemas/aguinaldo" class="mt-3">
        <input type="hidden" name="year" value="<?= (int)$year ?>">
        <div>
            <label for="aguinaldo-semana" class="form-label">Semana de aguinaldo</label>
            <select id="aguinaldo-semana" name="semana" class="form-select" required>
                <?php foreach ($semanas as $semana => $rango): ?>
                    <option value="<?= (int)$semana ?>" <?= $semana === $semanaVigente ? 'selected' : '' ?>>
                        Semana <?= (int)$semana ?> · del <?= $e(formatearFecha($rango['inicio'])) ?> al <?= $e(formatearFecha($rango['fin'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>
<?php endif; ?>
