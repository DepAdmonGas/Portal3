<?php
$portalIdentity = is_array($portalIdentity ?? null) ? $portalIdentity : [];
$profileName = trim((string) ($portalIdentity['full_name'] ?? ''));
$profileNameDisplay = $profileName !== '' ? $profileName : 'Nombre no disponible';
$profilePosition = trim((string) ($portalIdentity['position_name'] ?? ''));
$profilePositionDisplay = $profilePosition !== '' ? $profilePosition : 'Puesto no disponible';
$profileEmail = trim((string) ($portalIdentity['email'] ?? ''));
$profileEmailDisplay = $profileEmail !== '' ? $profileEmail : 'Correo no registrado';
$profileAvatarUrl = trim((string) ($portalIdentity['avatar_url'] ?? $foto_perfil_url ?? ''));
?>
<!DOCTYPE html>
<html lang="es" dir="ltr" data-bs-theme="light" data-color-theme="Blue_Theme" data-layout="vertical">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= $title ?? 'Portal3' ?></title>


    <!-- Favicon icon-->
    <link rel="shortcut icon" type="image/png" href="<?= asset('images/logos/icono-web.png') ?>" />
    <!-- Core Css -->
    <link rel="stylesheet" href="<?= asset('css/styles.css') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/css/styles.css') ?: 1 ?>" />
    <link rel="stylesheet" href="<?= asset('css/portal-tables.css') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/css/portal-tables.css') ?: 1 ?>" />
    <link rel="stylesheet" href="<?= asset('libs/sweetalert2/dist/sweetalert2.min.css') ?>">



    <!-- Scripts por vista -->
    <?php if (!empty($links)): ?>
        <?php foreach ($links as $link): ?>
            <link rel="stylesheet" href="<?= asset($link) ?>" />
        <?php endforeach; ?>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/dompurify@3.0.6/dist/purify.min.js" integrity="sha384-cwS6YdhLI7XS60eoDiC+egV0qHp8zI+Cms46R0nbn8JrmoAzV9uFL60etMZhAnSu" crossorigin="anonymous"></script>
    <!-- Alpine + Axios -->
    <script defer src="https://unpkg.com/alpinejs@3.17.3/dist/cdn.min.js" integrity="sha384-/7syvHwR9PpZbxOwOnlTTl4DepN0R0q9aiGAu+D0AcTtZXmrNw0zgp+TzUlPgDx2" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/axios@1.7.9/dist/axios.min.js" integrity="sha384-jLwhcmGu/RL8PSTUEl/559f8QVLL4QqM+HBvoZlt4F7XCdsdoDGAwW4nPFfoM7lU" crossorigin="anonymous"></script>

    <meta name="csrf-token" content="<?= \App\Core\CsrfToken::token() ?>">
    <script src="<?= asset('js/core/csrf-http.js') ?>"></script>


    <?php require __DIR__ . '/../novedades/_estilos_layout.php'; ?>
</head>

<body class="link-sidebar layout-sasisopa">

    <!-- Pantalla de carga (Loader) -->
    <div class="loader-admongas">
        <img src="<?= asset('images/logos/logo-empresaMov.gif') ?>" alt="Cargando..." class="logo-loader-admongas" />
    </div>

    <div id="main-wrapper">
        <!-- Sidebar Start -->
        <aside class="left-sidebar with-vertical">

            <!-- Logo Sidebar -->
            <div class="brand-logo d-flex align-items-center justify-content-between">
                <a href="/home" class="text-nowrap logo-img mt-3 mb-3">
                    <img src="<?= asset('images/logos/Logo.png') ?>" class="dark-logo w-100" alt="Logo Admongas" />
                    <img src="<?= asset('images/logos/Logo-dark.png') ?>" class="light-logo w-100" alt="Logo Admongas Dark" />
                </a>
                <a class="sidebartoggler ms-auto text-decoration-none fs-5 d-block d-xl-none pointer"><i class="ti ti-x"></i></a>
            </div>

            <nav class="sidebar-nav scroll-sidebar" data-simplebar>
                <ul id="sidebarnav" class="mt-3">

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/home" aria-expanded="false">
                            <span>
                                <i class="ti ti-home"></i>
                            </span>
                            <span class="hide-menu">Home</span>
                        </a>
                    </li>

                    <!-- ---------------------------------- -->
                    <!-- SASISOPA -->
                    <!-- ---------------------------------- -->
                    <li class="nav-small-cap">
                        <i class="ti ti-dots nav-small-cap-icon fs-4"></i>
                        <span class="hide-menu">SASISOPA</span>
                    </li>
                    <!-- ---------------------------------- -->
                    <!-- Dashboard -->
                    <!-- ---------------------------------- -->
                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/calendario" aria-expanded="false">

                            <div class="d-flex align-items-center gap-3">
                                <span class="d-flex">
                                    <i class="ti ti-calendar-event"></i>
                                </span>
                                <span class="hide-menu">Calendario</span>
                            </div>

                            <?= (int) ($pendientes['sasisopa'] ?? 0) > 0
                                ? '<span class="badge-historico">' . (int) $pendientes['sasisopa'] . '</span>'
                                : '' ?>

                        </a>
                    </li>
                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa" aria-expanded="false">
                            <span>
                                <i class="ti ti-stack-3"></i>
                            </span>
                            <span class="hide-menu">Elementos SASISOPA</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/comunicados" aria-expanded="false">
                            <span>
                                <i class="ti ti-speakerphone"></i>
                            </span>
                            <span class="hide-menu">Comunicados</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/consulta" aria-expanded="false">
                            <span>
                                <i class="ti ti-clipboard-check"></i>
                            </span>
                            <span class="hide-menu">Consulta tu SASISOPA</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/programa-implementacion" aria-expanded="false">
                            <span>
                                <i class="ti ti-list-check"></i>
                            </span>
                            <span class="hide-menu">Programa Implementación</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/reporte-diario" aria-expanded="false">
                            <span>
                                <i class="ti ti-chart-bar"></i>
                            </span>
                            <span class="hide-menu">Reporte Estadístico CRE</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/control-actividades-procesos/programa-anual-mantenimiento" aria-expanded="false">
                            <span>
                                <i class="ti ti-tool"></i>
                            </span>
                            <span class="hide-menu">Programa Mantenimiento</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/cursos" aria-expanded="false">
                            <span>
                                <i class="ti ti-school"></i>
                            </span>
                            <span class="hide-menu">Mis Cursos</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/personal/SASISOPA" aria-expanded="false">
                            <span>
                                <i class="ti ti-users"></i>
                            </span>
                            <span class="hide-menu">Personal</span>
                        </a>
                    </li>

                    <li class="sidebar-item">
                        <a class="sidebar-link" href="/sasisopa/cambio-precio" aria-expanded="false">
                            <span>
                                <i class="ti ti-arrows-exchange"></i>
                            </span>
                            <span class="hide-menu">Cambio de Precio</span>
                        </a>
                    </li>

                    <!-- -->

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
                            <span class="fs-2"><?= htmlspecialchars($profilePositionDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        </div>
                        <a href="#" class="border-0 bg-transparent text-primary ms-auto" tabindex="0" type="button" aria-label="logout" data-action="logout" data-bs-toggle="tooltip" data-bs-placement="top" data-bs-title="Salir">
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

                                    <?php if (!empty($help)): ?>
                                        <li class="nav-item nav-icon-hover-bg rounded-circle">
                                            <a class="nav-link position-relative" data-bs-toggle="offcanvas" data-bs-target="#offcanvasHelp" aria-controls="offcanvasHelp">
                                                <i class="ti ti-help"></i>
                                            </a>
                                        </li>
                                    <?php endif; ?>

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

                                                <div class="d-grid py-4 px-7 pt-8">
                                                    <a href="#" class="btn btn-outline-primary" data-action="logout">Salir</a>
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
                <div class="container-fluid">

                    <?php include __DIR__ . '/../partials/_global-badge.php'; ?>

                    <?= $moduleStationSelector ?? '' ?>

                    <?php if (!empty($yearMesTemplate)): ?>
                    <div x-data="yearMesComponent()" data-year-mes-template="<?= htmlspecialchars($yearMesTemplate, ENT_QUOTES, 'UTF-8') ?>">
                    <?php endif; ?>

                    <h4 class="fw-semibold mt-3"><?= $title; ?></h4>
                    <?php \App\Core\Breadcrumb::render(); ?>
                    <?= $content ?>

                    <?php if (!empty($yearMesTemplate)): ?>
                    </div>
                    <?php endif; ?>


                </div>
            </div>

        </div>

    </div>

    <?php require __DIR__ . '/../novedades/_componentes_layout.php'; ?>

    <div class="dark-transparent sidebartoggler"></div>
    <!-- Import Js Files -->
    <script src="<?= asset('js/home/actions-home.init.js?v=1.1') ?>"></script>

    <script src="<?= asset('js/loader.min.js') ?>"></script>
    <script src="<?= asset('js/core/request-action-loader.js?v=' . (@filemtime(PUBLIC_PATH . '/assets/js/core/request-action-loader.js') ?: 1)) ?>"></script>
    <script src="<?= asset('libs/bootstrap/dist/js/bootstrap.bundle.min.js') ?>"></script>
    <script src="<?= asset('libs/simplebar/dist/simplebar.min.js') ?>"></script>
    <script src="<?= asset('js/theme/app.init.js') ?>"></script>
    <script src="<?= asset('js/theme/theme.js') ?>"></script>
    <script src="<?= asset('js/theme/app.min.js') ?>"></script>
    <script src="<?= asset('js/theme/sidebarmenu.js') ?>"></script>

    <!-- solar icons -->
    <script src="https://cdn.jsdelivr.net/npm/iconify-icon@1.0.8/dist/iconify-icon.min.js" integrity="sha384-D4fI2O1dD9gQnn73J775jfm7LFa+lp87psAf0aiqjF9EQjnhGwZwkGm+2bffcJSF" crossorigin="anonymous"></script>
    <!-- highlight.js (code view) -->
    <script src="<?= asset('js/highlights/highlight.min.js') ?>"></script>
    <script src="<?= asset('libs/sweetalert2/dist/sweetalert2.min.js') ?>"></script>
    <script src="<?= asset('js/core/notify.js?v=1.0.1') ?>"></script>
    <script src="<?= asset('js/core/chat-comments.js?v=1.3') ?>"></script>
    <script src="<?= asset('js/core/actions.alpine.js?v=1.0.4') ?>"></script>
    <script src="<?= asset('js/core/inline-handler-remediation.js') ?>"></script>

    <!-- Scripts por vista -->
    <?php if (!empty($scripts)): ?>
        <?php foreach ($scripts as $script): ?>
            <script src="<?= asset($script) ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>


    <script src="<?= asset('js/core/csrf-jquery.js') ?>"></script>

    <script src="<?= asset('js/core/highlight-init.js') ?>"></script>
    <script src="<?= asset('js/core/datatables-scroll-isolation.js') ?>"></script>
    <script src="<?= asset('js/core/table-dropdown-overflow.js') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/js/core/table-dropdown-overflow.js') ?: 1 ?>"></script>
    <script src="<?= asset('js/core/portal-table-selection.js') ?>?v=<?= @filemtime(PUBLIC_PATH . '/assets/js/core/portal-table-selection.js') ?: 1 ?>"></script>


</body>

</html>
