<?= $this->extend('layouts/principal') ?>

<?= $this->section('titulo') ?>Editar grupo<?= $this->endSection() ?>

<?= $this->section('estilos') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/permissao/formulario_grupo.css'), 'attr') ?>?v=<?= esc($versaoCss, 'attr') ?>">
<?= $this->endSection() ?>

<?= $this->section('conteudo') ?>
<div class="page-header mb-3">
    <div class="d-flex align-items-center gap-3">
        <div class="icone-cabecalho-grupo d-flex align-items-center justify-content-center">
            <i class="mdi mdi-account-edit-outline" aria-hidden="true"></i>
        </div>
        <div>
            <h3 class="page-title mb-1">Editar grupo</h3>
            <p class="text-muted small mb-0">
                Gerencie os dados e as permissões do grupo
                <span id="nome-grupo-cabecalho" class="fw-medium text-white"><?= esc((string) $identificadorGrupo) ?></span>.
            </p>
        </div>
    </div>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item">
                <a href="<?= esc(base_url(), 'attr') ?>" class="link-saida-protegida">Início</a>
            </li>
            <li class="breadcrumb-item">
                <a href="<?= esc($urlVoltar, 'attr') ?>" class="link-saida-protegida">Grupos e permissões</a>
            </li>
            <li class="breadcrumb-item active" aria-current="page">Editar grupo</li>
        </ol>
    </nav>
</div>

<div id="estado-carregando-grupo" class="card estado-consulta-grupo mb-3" role="status" aria-live="polite">
    <div class="card-body text-center py-5">
        <div class="spinner-border text-primary mb-3" aria-hidden="true"></div>
        <h5 class="mb-1 text-white">Carregando dados do grupo...</h5>
        <p class="text-muted small mb-0">Aguarde enquanto buscamos as informações e permissões atuais.</p>
    </div>
</div>

<div id="estado-erro-consulta-grupo" class="card estado-consulta-grupo d-none mb-3" role="alert" aria-live="polite">
    <div class="card-body text-center py-5">
        <div class="icone-estado-erro mb-3">
            <i id="icone-erro-consulta-grupo" class="mdi mdi-alert-circle-outline text-danger" aria-hidden="true"></i>
        </div>
        <h4 id="titulo-erro-consulta-grupo" class="mb-2 text-white">Não foi possível carregar o grupo</h4>
        <p id="mensagem-erro-consulta-grupo" class="text-muted mb-4">
            Ocorreu uma falha ao consultar os dados do grupo selecionado.
        </p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <a href="<?= esc($urlVoltar, 'attr') ?>" class="btn btn-secondary">
                Voltar para grupos e permissões
            </a>
            <button type="button" id="btn-tentar-novamente-consulta" class="btn btn-primary d-none">
                Tentar novamente
            </button>
        </div>
    </div>
</div>

<div id="container-formulario-edicao" class="d-none">
    <?= $this->include('permissao/partials/_formulario_grupo') ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= esc(base_url('assets/js/permissao/formulario_grupo.js'), 'attr') ?>?v=<?= esc($versaoJs, 'attr') ?>"></script>
<?= $this->endSection() ?>
