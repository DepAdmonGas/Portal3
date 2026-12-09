<!DOCTYPE html>
<html
    lang="es"
    dir="ltr"
    data-bs-theme="light"
    data-color-theme="Blue_Theme"
    data-layout="vertical">

<head>
    <meta charset="UTF-8">
    <meta
        http-equiv="X-UA-Compatible"
        content="IE=edge" />
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0" />
    <?php if (!empty($csrfToken)): ?>
        <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
    <?php endif; ?>
    <title><?= $title ?? 'Portal3' ?></title>
    <link
        rel="shortcut icon"
        type="image/png"
        href="<?= asset('images/logos/icono-web.png') ?>" />

    <!-- Core Css -->
    <link
        rel="stylesheet"
        href="<?= asset('css/styles.css') ?>" />
    <?php foreach ($links ?? [] as $link): ?>
        <link rel="stylesheet" href="<?= asset($link) ?>" />
    <?php endforeach; ?>

    <!-- DOMPurify -->
    <script
        src="https://cdn.jsdelivr.net/npm/dompurify@3.0.6/dist/purify.min.js" integrity="sha384-cwS6YdhLI7XS60eoDiC+egV0qHp8zI+Cms46R0nbn8JrmoAzV9uFL60etMZhAnSu" crossorigin="anonymous"></script>

    <!-- Alpine + Axios -->
    <script
        defer
        src="https://unpkg.com/alpinejs@3.17.3/dist/cdn.min.js" integrity="sha384-/7syvHwR9PpZbxOwOnlTTl4DepN0R0q9aiGAu+D0AcTtZXmrNw0zgp+TzUlPgDx2" crossorigin="anonymous"></script>
    <script
        src="https://cdn.jsdelivr.net/npm/axios@1.7.9/dist/axios.min.js" integrity="sha384-jLwhcmGu/RL8PSTUEl/559f8QVLL4QqM+HBvoZlt4F7XCdsdoDGAwW4nPFfoM7lU" crossorigin="anonymous"></script>

    <style>
        [x-cloak] {
            display: none !important;
        }
    </style>
</head>

<body>
    <?= $content ?>

    <!-- Import Js Files -->

    <script
        src="<?= asset('js/loader.min.js') ?>"></script>
    <script
        src="<?= asset('libs/bootstrap/dist/js/bootstrap.bundle.min.js') ?>"></script>
    <script
        src="<?= asset('libs/simplebar/dist/simplebar.min.js') ?>"></script>
    <script
        src="<?= asset('js/theme/app.init.js') ?>"></script>
    <script
        src="<?= asset('js/theme/theme.js') ?>"></script>
    <script
        src="<?= asset('js/theme/app.min.js') ?>"></script>

    <!-- Solar Icons -->

    <script
        src="https://cdn.jsdelivr.net/npm/iconify-icon@1.0.8/dist/iconify-icon.min.js" integrity="sha384-D4fI2O1dD9gQnn73J775jfm7LFa+lp87psAf0aiqjF9EQjnhGwZwkGm+2bffcJSF" crossorigin="anonymous"></script>

    <script src="<?= asset('js/core/retry-countdown.js?v=' . (@filemtime(PUBLIC_PATH . '/assets/js/core/retry-countdown.js') ?: 1)) ?>"></script>

    <!-- Scripts por vista -->

    <?php if (!empty($scripts)): ?>
        <?php foreach ($scripts as $script): ?>
            <script
                src="<?= asset($script) ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>
</body>

</html>
