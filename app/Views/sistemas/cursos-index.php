<?php
$apartadosCursos = [
    ['/sistemas/cursos/configuracion', 'Configuración', 'ti-settings', 'Administrar módulos, temas y cuestionarios'],
    ['/sistemas/cursos/habilitar', 'Habilitar', 'ti-school', 'Habilitar cursos finalizados'],
    ['/sistemas/cursos/calificar', 'Calificación', 'ti-clipboard-check', 'Consultar y registrar calificaciones'],
    ['/sistemas/cursos/programar', 'Programación', 'ti-calendar-plus', 'Asignar cursos al calendario'],
];
?>
<div class="row g-3 mt-3">
    <?php foreach ($apartadosCursos as [$url, $nombre, $icono, $descripcion]): ?>
        <div class="col-xl-4 col-lg-6 mb-4 d-flex align-items-stretch">
            <a href="<?= $url ?>" class="card h-100 w-100 text-decoration-none card-hover overflow-hidden position-relative">
                <div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">
                    <div class="d-flex align-items-center gap-3">
                        <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center flex-shrink-0"
                             style="width:60px;height:60px">
                            <i class="ti <?= $icono ?> text-white display-6" aria-hidden="true"></i>
                        </div>
                        <h4 class="fw-bold text-dark mb-0 lh-sm text-end flex-grow-1"><?= $nombre ?></h4>
                    </div>
                </div>
                <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
                    <span class="small"><?= $descripcion ?></span>
                    <div class="icon-transition"><i class="ti ti-arrow-right fs-5" aria-hidden="true"></i></div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>
