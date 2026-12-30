<?php
$portalIdentity = is_array($portalIdentity ?? null) ? $portalIdentity : [];
$profileName = trim((string) ($portalIdentity['full_name'] ?? ''));
$profileNameDisplay = $profileName !== '' ? $profileName : 'Nombre no disponible';
$profilePosition = trim((string) ($portalIdentity['position_name'] ?? ''));
$profilePositionDisplay = $profilePosition !== '' ? $profilePosition : 'Puesto no disponible';
$profileEmail = trim((string) ($portalIdentity['email'] ?? ''));
$profileEmailDisplay = $profileEmail !== '' ? $profileEmail : 'Correo no registrado';
$profileAvatarUrl = trim((string) ($portalIdentity['avatar_url'] ?? $foto_perfil_url ?? ''));
$displayTitle = match (trim((string) ($title ?? ''))) {
    'Configuración de Checador' => 'Configuración del Checador',
    'Vigencias de horarios' => 'Horarios y turnos',
    default => (string) ($title ?? 'Portal3'),
};
?>
<!DOCTYPE html>
<html lang="es" dir="ltr" data-bs-theme="light" data-color-theme="Blue_Theme" data-layout="vertical">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?></title>

    <!-- Favicon icon-->
    <link rel="shortcut icon" type="image/png" href="<?= asset('images/logos/icono-web.png') ?>" />
    <!-- Core Css -->
    <link rel="stylesheet" href="<?= asset('css/styles.css') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/css/styles.css') ?: 1 ?>" />
    <link rel="stylesheet" href="<?= asset('css/portal-tables.css') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/css/portal-tables.css') ?: 1 ?>" />
    <link rel="stylesheet" href="<?= asset('libs/sweetalert2/dist/sweetalert2.min.css') ?>">
    <!-- Scripts por vista -->
    <?php if (!empty($links)): ?>
        <?php foreach ($links as $link): ?>
            <link rel="stylesheet" href="<?= $link ?>" />
        <?php endforeach; ?>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/dompurify@3.0.6/dist/purify.min.js"></script>
    <!-- Alpine + Axios -->
    <script src="<?= asset('js/core/script-fallbacks.js') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/js/core/script-fallbacks.js') ?: 1 ?>"></script>
    <script defer src="<?= asset('libs/alpinejs/dist/alpinejs.min.js') ?>" data-fallback-src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script src="<?= asset('libs/axios/dist/axios.min.js') ?>" data-fallback-src="https://cdn.jsdelivr.net/npm/axios/dist/axios.min.js"></script>

    <meta name="csrf-token" content="<?= \App\Core\CsrfToken::token() ?>">
    <script src="<?= asset('js/core/csrf-request-setup.js?v=20261112-1') ?>"></script>
    <?php require __DIR__ . '/../novedades/_estilos_layout.php'; ?>
</head>

<body class="link-sidebar">



    <!-- Pantalla de carga (Loader) -->
    <div class="loader-admongas">
        <img src="<?= asset('images/logos/logo-empresaMov.gif') ?>" alt="Cargando..." class="logo-loader-admongas" />
    </div>


    <div id="main-wrapper">
        <!-- Sidebar Start -->
        <aside class="left-sidebar with-vertical">

            <!-- sidebarmenu.js expects #get-url -->
            <a id="get-url" href="./" style="display:none;"></a>

            <!-- Logo Sidebar -->
            <div class="brand-logo d-flex align-items-center justify-content-between">
                <a href="/home" class="text-nowrap logo-img mt-3 mb-3">
                    <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo w-100" alt="Logo Admongas" />
                    <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo w-100" alt="Logo Admongas Dark" />
                </a>
                <a class="sidebartoggler ms-auto text-decoration-none fs-5 d-block d-xl-none pointer"><i class="ti ti-x"></i></a>
            </div>

            <nav class="sidebar-nav scroll-sidebar" data-simplebar <?= empty($refaccionesOnlySidebar) ? 'x-data="menuDoApp()" x-init="init()"' : '' ?>>

                <ul id="sidebarnav" class="mt-3">

                    <!-- HOME -->
                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/home" aria-expanded="false">
                            <span>
                                <i class="ti ti-home"></i>
                            </span>
                            <span class="hide-menu">Home</span>
                        </a>
                    </li>

<?php if (!empty($refaccionesOnlySidebar)): ?>
                    <li class="nav-small-cap">
                        <i class="ti ti-dots nav-small-cap-icon fs-4"></i>
                        <span class="hide-menu"><?= htmlspecialchars((string) ($refaccionesSidebarTitle ?? 'Refacciones'), ENT_QUOTES, 'UTF-8') ?></span>
                    </li>
                    <?php foreach (($refaccionesSidebarItems ?? []) as $item): ?>
                        <li class="sidebar-item">
                            <a class="sidebar-link<?= !empty($item['disabled']) ? ' pe-none opacity-50' : '' ?>"
                               href="<?= htmlspecialchars((string) ($item['ruta'] ?? '#'), ENT_QUOTES, 'UTF-8') ?>"
                               aria-expanded="false"<?= !empty($item['disabled']) ? ' aria-disabled="true" tabindex="-1" title="Opción pendiente de desarrollo"' : '' ?>>
                                <span><i class="<?= htmlspecialchars((string) ($item['icono'] ?? 'ti ti-layout-grid'), ENT_QUOTES, 'UTF-8') ?>"></i></span>
                                <span class="hide-menu"><?= htmlspecialchars((string) ($item['nombre'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ((int) ($item['badge_count'] ?? 0) > 0): ?><span class="badge-historico"><?= (int) $item['badge_count'] ?></span><?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
<?php else: ?>
<?php 
$esPuestoProcedimientos = in_array((int) ($user->id_puesto ?? 0), [3, 13], true); 
$idExcluido = in_array((int) ($user->id ?? 0), [635, 650], true);
?>

<?php if (($esPuestoProcedimientos || $solicitudesFirmaAutorizado) && !$idExcluido): ?>
    <!-- HERRAMIENTAS -->
    <li class="nav-small-cap">
        <i class="ti ti-dots nav-small-cap-icon fs-4"></i>
        <span class="hide-menu">HERRAMIENTAS</span>
    </li>

                    <?php if ($esPuestoProcedimientos): ?>
                    <!-- PROCEDIMIENTOS -->
                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/departamento-operativo/procedimientos" aria-expanded="false">
                            <span>
                                <i class="ti ti-files"></i>
                            </span>
                            <span class="hide-menu">Procedimientos</span>
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if ($solicitudesFirmaAutorizado): ?>
                    <!-- SOLICITUDES PENDIENTES (FIRMA) -->
                    <li class="sidebar-item">
                        <a class="sidebar-link pointer" href="#" data-solicitudes-firma="true" aria-expanded="false">
                            <span>
                                <i class="ti ti-signature"></i>
                            </span>
                            <span class="hide-menu">Solicitudes pendientes (Firma)</span>
                            <span class="badge-historico<?= ((int) $solicitudesFirmaPendientes) > 0 ? '' : ' d-none' ?>" id="solicitudes-firma-do-badge"><?= (int) $solicitudesFirmaPendientes ?></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <?php endif; ?>

                    <!-- GRUPOS Y ELEMENTOS (vienen de /menu-do) -->
                    <template x-for="grupo in menus" :key="grupo.nombre">

                        <div>
                            <!-- CATEGORÍA -->
                            <li class="nav-small-cap">
                                <i class="ti ti-dots nav-small-cap-icon fs-4"></i>
                                <span class="hide-menu" x-text="grupo.nombre"></span>
                            </li>

                            <!-- ELEMENTOS -->
                            <template x-for="item in grupo.items" :key="item.id">
                                <li class="sidebar-item">
                                    <a class="sidebar-link"
                                       :href="item.ruta"
                                       aria-expanded="false">
                                        <span><i :class="item.icono"></i></span>
                                        <span class="hide-menu" x-text="item.nombre"></span>
                                        <span class="badge-historico"
                                              x-show="Number(item.badge_count || 0) > 0"
                                              x-text="item.badge_count"
                                              x-cloak></span>
                                    </a>
                                </li>
                            </template>
                        </div>

                    </template>

                    <li class="nav-small-cap" x-show="!loading && menus.length === 0">
                        <i class="ti ti-alert-circle nav-small-cap-icon fs-4"></i>
                        <span class="hide-menu"></span>
                    </li>
<?php endif; ?>

                </ul>
            </nav>


            <div class="bg-footer-do">
                <div class="fixed-profile p-2 mx-2 mb-5 bg-secondary-subtle-do rounded mt-0">
                    <div class="hstack gap-2">
                        <div class="john-img">
                            <img src="<?= htmlspecialchars($profileAvatarUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" class="rounded-circle object-fit-cover" width="40" height="40" alt="Foto de <?= htmlspecialchars($profileNameDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" />
                        </div>
                        <div class="john-title">
                            <h6 class="mb-0 fs-5 fw-normal text-white"><?= htmlspecialchars($profileNameDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h6>
                            <span class="fs-2"><?= htmlspecialchars($profilePosition !== '' ? $profilePosition : 'Puesto no disponible', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        </div>
                        <!-- SECURITY: BAJO #34 - Logout via POST -->
                        <a class="border-0 bg-transparent text-primary ms-auto pointer" tabindex="0" type="button" aria-label="logout" data-bs-toggle="tooltip" data-bs-placement="top" data-bs-title="Salir" data-action="logout">
                            <i class="ti ti-power text-danger fs-6"></i>
                        </a>
                    </div>
                </div>
            </div>

        </aside>

        <!--  Sidebar End -->
        <div class="page-wrapper">
            <!--  Header Start -->
            <header class="topbar">
                <div class="with-vertical"><!-- ---------------------------------- -->
                    <!-- Start Vertical Layout Header -->
                    <!-- ---------------------------------- -->
                    <nav class="navbar navbar-expand-lg p-0">
                        <ul class="navbar-nav">
                            <li class="nav-item nav-icon-hover-bg rounded-circle ms-n2">
                                <a class="nav-link sidebartoggler pointer" id="headerCollapse">
                                    <i class="ti ti-menu-2"></i>
                                </a>
                            </li>
                        </ul>

                        <div class="d-block d-lg-none py-2 text-center">
                            <a href="/home" class="d-flex justify-content-center align-items-center logo-navbar">
                                <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo img-fluid" alt="Logo Admongas" />
                                <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo img-fluid" alt="Logo Admongas Dark" />
                            </a>
                        </div>

                        <a class="navbar-toggler nav-icon-hover-bg rounded-circle p-0 mx-0 border-0 pointer position-relative" data-portal3-notification-toggle data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                            <i class="ti ti-dots fs-7"></i>
                        </a>
                        <div class="collapse navbar-collapse justify-content-end" id="navbarNav">
                            <div class="d-flex align-items-center justify-content-between">

                                <ul class="navbar-nav flex-row ms-auto align-items-center justify-content-center">
                                    <?php require __DIR__ . '/../novedades/_barra_layout.php'; ?>

                                    <li class="nav-item nav-icon-hover-bg rounded-circle">
                                        <a class="nav-link moon dark-layout pointer" style="display: flex;">
                                            <i class="ti ti-moon moon" style="display: flex;"></i>
                                        </a>
                                        <a class="nav-link sun light-layout pointer" style="display: none;">
                                            <i class="ti ti-sun sun" style="display: none;"></i>
                                        </a>
                                    </li>

                                    <!-- ------------------------------- -->
                                    <!-- start profile Dropdown -->
                                    <!-- ------------------------------- -->
                                    <li class="nav-item dropdown">

                                        <a class="nav-link pe-0 pointer" id="drop1" aria-expanded="false">
                                            <div class="d-flex align-items-center">
                                                <div class="user-profile-img">
                                                    <img src="<?= htmlspecialchars($profileAvatarUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" class="rounded-circle object-fit-cover" width="35" height="35" alt="Foto de <?= htmlspecialchars($profileNameDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" />
                                                </div>
                                            </div>
                                        </a>

                                        <div class="dropdown-menu content-dd dropdown-menu-end dropdown-menu-animate-up" aria-labelledby="drop1">
                                            <div class="profile-dropdown position-relative" data-simplebar>
                                                <div class="py-3 px-7 pb-0">
                                                    <h5 class="mb-0 fs-5 fw-semibold">Perfil de Usuario</h5>
                                                </div>

                                                <div class="d-flex align-items-center py-9 mx-7 border-bottom">
                                                    <img src="<?= htmlspecialchars($profileAvatarUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" class="rounded-circle object-fit-cover" width="80" height="80" alt="Foto de <?= htmlspecialchars($profileNameDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" />

                                                    <div class="ms-3 user-info">
                                                        <h5 class="mb-1 fs-3"><?= htmlspecialchars($profileNameDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h5>
                                                        <span class="mb-1 d-block"><?= htmlspecialchars($profilePositionDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                                                        <span class="mb-1 d-block mt-3"><i class="ti ti-mail fs-4"></i> Correo electronico:</span>
                                                        <p class="mb-0 d-flex align-items-center gap-2"><span><?= htmlspecialchars($profileEmailDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></p>
                                                    </div>
                                                </div>

                                                <div class="message-body">
                                                    <a href="/perfil" class="py-8 px-7 mt-8 d-flex align-items-center">
                                                        <span class="d-flex align-items-center justify-content-center text-bg-light rounded-1 p-6">
                                                            <img src="<?= asset('images/svgs/icon-account.svg') ?>" alt="modernize-img" width="24" height="24" />
                                                        </span>

                                                        <div class="w-100 ps-3">
                                                            <h6 class="mb-1 fs-3 fw-semibold lh-base">Mi Perfil</h6>
                                                            <span class="fs-2 d-block text-body-secondary">Configuración</span>
                                                        </div>
                                                    </a>
                                                </div>

                                                <!-- SECURITY: BAJO #34 - Logout via POST -->
                                                <div class="d-grid py-4 px-7 pt-8">
                                                    <a class="btn btn-outline-primary pointer" data-action="logout">Salir</a>
                                                </div>
                                            </div>
                                        </div>
                                    </li>
                                    <!-- ------------------------------- -->
                                    <!-- end profile Dropdown -->
                                    <!-- ------------------------------- -->
                                </ul>
                            </div>
                        </div>
                    </nav>
                    <!-- ---------------------------------- -->
                    <!-- End Vertical Layout Header -->
                    <!-- ---------------------------------- -->

                </div>
            </header>
            <!--  Header End -->
            <div class="body-wrapper">
                <div class="container-fluid" x-data="yearMesComponent()" data-year-mes-template="<?= htmlspecialchars($yearMesTemplate ?? '', ENT_QUOTES, 'UTF-8') ?>">

                    <div class="d-flex align-items-center">
                        <?php include __DIR__ . '/../partials/_global-badge.php'; ?>

                    </div>

                    <?php if (empty($moduleStationSelector) && isset($estacionesFiltradas) && ((!empty($estacionesFiltradas) && $multiestacion) || ($esGestoria ?? false))): ?>
                        <div class="d-flex align-items-center justify-content-between flex-wrap w-100">
                            <span id="sc-badge" class="badge rounded-pill text-bg-info">
                                <?= htmlspecialchars($nombreFiltro ?? ($esGestoria ? 'Gestoría' : '')) ?>
                            </span>
                            <?php if (!($esGestoria ?? false)): ?>
                                <div class="ms-auto">
                                    <select class="form-select form-select-sm"
                                        id="sc-selector-estacion"
                                        data-action="station-change"
                                        style="min-width:260px;">
                                        <option value="all" <?= (!$idEstacion && !$idDepto) ? ' selected' : '' ?>>
                                            <?= htmlspecialchars($nombreFiltro ?? 'Todas las estaciones y departamentos') ?> (<?= $totalPendientes ?>)
                                        </option>
                                        <optgroup label="Estaciones">
                                            <?php foreach ($estacionesFiltradas as $s):
                                                $sel = ($s['id'] == $idEstacion && !$idDepto) ? ' selected' : '';
                                            ?>
                                                <option value="estacion_<?= $s['id'] ?>" <?= $sel ?>>
                                                    <?= htmlspecialchars($s['nombre']) ?> (<?= $s['pendientes'] ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                        <optgroup label="Departamentos">
                                            <?php foreach ($departamentosFiltrados as $d):
                                                $sel = ($d['id_puesto'] == $idDepto) ? ' selected' : '';
                                            ?>
                                                <option value="depto_<?= $d['id_puesto'] ?>" <?= $sel ?>>
                                                    <?= htmlspecialchars($d['nombre']) ?> (<?= $d['pendientes'] ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    </select>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($moduleStationSelector)): ?>
                        <div class="d-flex justify-content-end w-100 mb-2"><?= $moduleStationSelector ?></div>
                    <?php endif; ?>
                    <?php if (isset($pendientesJson)): ?>
                        <span id="sc-pendientes-data" style="display:none;"><?= htmlspecialchars($pendientesJson, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>

                    <?php
                    $badgeText = $nombreContexto ?? '';
                    if (empty($badgeText) && !empty($detalle['estacion_nombre'])) {
                        $badgeText = $detalle['estacion_nombre'];
                    }
                    ?>
                    <?php if (!empty($badgeText)): ?>
                        <span id="contextBadge" class="mb-1 badge rounded-pill text-bg-info w-auto"><?= htmlspecialchars($badgeText, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                    <h4 class="fw-semibold mt-3"><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8'); ?></h4>
                    <?php \App\Core\Breadcrumb::render(); ?>

                    <?= $content ?>

                </div>
            </div>

        </div>

    </div>

    <?php require __DIR__ . '/../novedades/_componentes_layout.php'; ?>

    <div class="dark-transparent sidebartoggler"></div>

    <?php if ($solicitudesFirmaAutorizado): ?>
        <?php require __DIR__ . '/../partials/_solicitudes-firma-do-offcanvas.php'; ?>
    <?php endif; ?>
    <!-- Import Js Files -->
    <script src="<?= asset('js/home/actions-home.init.js?v=1.2') ?>"></script>
    <!-- Menú lateral de Departamento Operativo -->
    <?php if (empty($refaccionesOnlySidebar)): ?>
        <script src="<?= asset('js/departamento-operativo/menu-do.init.js?v=1.1') ?>"></script>
    <?php endif; ?>

    <script src="<?= asset('js/loader.min.js') ?>"></script>
    <script src="<?= asset('js/core/request-action-loader.js?v=' . (@filemtime(PUBLIC_PATH . '/assets/js/core/request-action-loader.js') ?: 1)) ?>"></script>
    <script src="<?= asset('libs/bootstrap/dist/js/bootstrap.bundle.min.js') ?>"></script>
    <script src="<?= asset('libs/simplebar/dist/simplebar.min.js') ?>"></script>
    <script src="<?= asset('js/theme/app.init.js') ?>"></script>
    <script src="<?= asset('js/theme/theme.js') ?>"></script>
    <script src="<?= asset('js/theme/app.min.js') ?>"></script>
    <?php if (empty($refaccionesOnlySidebar)): ?>
        <script src="<?= asset('js/theme/sidebarmenu.js') ?>"></script>
    <?php endif; ?>

    <!-- solar icons -->
    <script src="https://cdn.jsdelivr.net/npm/iconify-icon@1.0.8/dist/iconify-icon.min.js"></script>
    <!-- highlight.js (code view) -->
    <script src="<?= asset('js/highlights/highlight.min.js') ?>"></script>
    <script src="<?= asset('libs/sweetalert2/dist/sweetalert2.min.js') ?>"></script>
    <script src="<?= asset('js/core/notify.js?v=1.2') ?>"></script>
    <script src="<?= asset('js/core/chat-comments.js?v=1.3') ?>"></script>
    <script src="<?= asset('js/core/actions.alpine.js?v=1.4') ?>"></script>
    <script src="<?= asset('js/core/inline-handler-remediation.js?v=' . (@filemtime(PUBLIC_PATH . '/assets/js/core/inline-handler-remediation.js') ?: 1)) ?>"></script>

    <?php if ($solicitudesFirmaAutorizado): ?>
    <!-- Solicitudes pendientes (Firma) - Departamento Operativo -->
    <script src="<?= asset('js/departamento-operativo/solicitudes-firma/solicitudes-firma-do.init.js?v=1.0') ?>"></script>
    <?php endif; ?>

    <!-- Scripts por vista -->
    <?php if (!empty($scripts)): ?>
        <?php foreach ($scripts as $script): ?>
            <script src="<?= $script ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>

    <script src="<?= asset('js/core/csrf-jquery.js') ?>"></script>
    <script src="<?= asset('js/core/datatables-scroll-isolation.js') ?>"></script>
    <script src="<?= asset('js/core/table-dropdown-overflow.js') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/js/core/table-dropdown-overflow.js') ?: 1 ?>"></script>
    <script src="<?= asset('js/core/portal-table-selection.js') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/js/core/portal-table-selection.js') ?: 1 ?>"></script>




</body>

</html>
