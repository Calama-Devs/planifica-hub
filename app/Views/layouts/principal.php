<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <?= csrf_meta() ?>
    <title><?= $this->renderSection('titulo') ?> | PlanIFica Hub</title>

    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/vendor/mdi/css/materialdesignicons.min.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/modern-vertical/style.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/custom.css'), 'attr') ?>">
    <?= $this->renderSection('estilos') ?>

    <link rel="shortcut icon" href="<?= esc(url_asset_versionado('assets/images/logo-ifro-mini.png'), 'attr') ?>">
</head>
<body>
    <div class="container-scroller">
        <?= $this->include('partials/menu') ?>

        <div class="container-fluid page-body-wrapper">
            <?= $this->include('partials/cabecalho') ?>

            <div class="main-panel">
                <main class="content-wrapper">
                    <?= $this->include('partials/mensagens') ?>
                    <?= $this->renderSection('conteudo') ?>
                </main>

                <?= $this->include('partials/rodape') ?>
            </div>
        </div>
    </div>

    <script src="<?= esc(url_asset_versionado('assets/vendor/js/vendor.bundle.base.js'), 'attr') ?>"></script>
    <script src="<?= esc(url_asset_versionado('assets/js/off-canvas.js'), 'attr') ?>"></script>
    <script src="<?= esc(url_asset_versionado('assets/js/hoverable-collapse.js'), 'attr') ?>"></script>
    <script src="<?= esc(url_asset_versionado('assets/js/misc.js'), 'attr') ?>"></script>
    <script src="<?= esc(url_asset_versionado('assets/js/custom.js'), 'attr') ?>"></script>
    <?= $this->renderSection('scripts') ?>
</body>
</html>
