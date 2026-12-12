<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <?= csrf_meta() ?>
    <title><?= $this->renderSection('titulo') ?: $this->renderSection('title') ?> | PlanIFica</title>
    <link rel="shortcut icon" href="<?= esc(url_asset_versionado('assets/images/logo-ifro-mini.png'), 'attr') ?>">

    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/vendor/mdi/css/materialdesignicons.min.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/modern-vertical/style.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/custom.css'), 'attr') ?>">
    <?= $this->renderSection('estilos') ?>
    <?= $this->renderSection('pageStyles') ?>
</head>
<body>
    <div class="container-scroller">
        <div class="container-fluid page-body-wrapper full-page-wrapper">
            <div class="row w-100 m-0">
                <?= $this->renderSection('conteudo') ?: $this->renderSection('main') ?>
            </div>
        </div>
    </div>

    <?= $this->renderSection('scripts') ?>
    <?= $this->renderSection('pageScripts') ?>
</body>
</html>
