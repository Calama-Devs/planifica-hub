<?= $this->extend('layouts/principal') ?>

<?= $this->section('titulo') ?>Permissões dos usuários<?= $this->endSection() ?>

<?= $this->section('estilos') ?>
<link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/vendor/datatables.net-bs4/dataTables.bootstrap4.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/permission/index.css'), 'attr') ?>">
<?= $this->endSection() ?>

<?= $this->section('conteudo') ?>
<?= $this->include('permission/modals/modal-selecionar-acesso') ?>
<?= $this->include('acesso/modals/modal-confirmar-senha-admin') ?>

<div class="page-header mb-3">
    <h3 class="page-title">Permissões dos usuários</h3>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= esc(base_url(), 'attr') ?>">Início</a></li>
            <li class="breadcrumb-item active" aria-current="page">Permissões dos usuários</li>
        </ol>
    </nav>
</div>

<p class="text-muted mb-3">
    Inclua ou retire usuários dos grupos e conceda ou remova permissões avulsas, partindo do usuário ou do grupo.
    Só ficam habilitadas as alterações que você pode fazer.
</p>

<div id="configuracao-permissoes" class="d-none"
     data-visao="<?= esc($visao, 'attr') ?>"
     data-marcador="999999999"
     data-traducao="<?= esc(url_asset_versionado('assets/js/traducao-dataTable/pt_br.json'), 'attr') ?>"
     data-url-grupos="<?= esc(url_to('permissoes-v2.grupos'), 'attr') ?>"
     data-url-permissoes="<?= esc(url_to('permissoes-v2.permissoes'), 'attr') ?>"
     data-url-usuarios="<?= esc(url_to('permissoes-v2.usuarios'), 'attr') ?>"
     data-url-poderes="<?= esc(url_to('permissoes-v2.poderes'), 'attr') ?>"
     data-url-alterar-grupos="<?= esc(url_to('permissoes-v2.usuarios.grupos', 999999999), 'attr') ?>"
     data-url-alterar-permissoes="<?= esc(url_to('permissoes-v2.usuarios.permissoes', 999999999), 'attr') ?>"></div>

<div id="alerta-sucesso-permissoes" class="alert alert-success d-none" role="status" aria-live="polite"></div>

<div id="alerta-aviso-permissoes" class="alert alert-warning d-none" role="status" aria-live="polite">
    <p class="mb-1" id="mensagem-aviso-permissoes"></p>
    <ul class="mb-0" id="lista-aviso-permissoes"></ul>
</div>

<div id="alerta-erro-permissoes" class="alert alert-danger d-none" role="alert">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span id="mensagem-erro-permissoes"></span>
        <button type="button" id="btn-tentar-novamente-permissoes" class="btn btn-sm btn-outline-light">
            Tentar novamente
        </button>
    </div>
</div>

<ul class="nav nav-tabs abas-permissoes mb-3" id="abas-permissoes" role="tablist">
    <li class="nav-item" role="presentation">
        <button type="button" class="nav-link<?= $visao === 'usuarios' ? ' active' : '' ?>" id="aba-usuarios"
                data-bs-toggle="tab" data-bs-target="#painel-usuarios" data-visao="usuarios"
                role="tab" aria-controls="painel-usuarios" aria-selected="<?= $visao === 'usuarios' ? 'true' : 'false' ?>">
            <i class="mdi mdi-account me-1" aria-hidden="true"></i> Por usuário
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button type="button" class="nav-link<?= $visao === 'grupos' ? ' active' : '' ?>" id="aba-grupos"
                data-bs-toggle="tab" data-bs-target="#painel-grupos" data-visao="grupos"
                role="tab" aria-controls="painel-grupos" aria-selected="<?= $visao === 'grupos' ? 'true' : 'false' ?>">
            <i class="mdi mdi-account-group me-1" aria-hidden="true"></i> Por grupo
        </button>
    </li>
</ul>

<div class="tab-content p-0 border-0">
    <div class="tab-pane fade<?= $visao === 'usuarios' ? ' show active' : '' ?>" id="painel-usuarios"
         role="tabpanel" aria-labelledby="aba-usuarios" tabindex="0">
        <div class="row">
            <div class="col-12 grid-margin stretch-card">
                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 tabela-permissoes" id="tabela-usuarios"
                                   aria-label="Usuários e seus grupos">
                                <thead>
                                    <tr>
                                        <th scope="col" class="coluna-nome">Nome</th>
                                        <th scope="col" class="coluna-usuario">Usuário</th>
                                        <th scope="col" class="coluna-grupos">Grupo(s)</th>
                                        <th scope="col" class="text-center coluna-contagem">Permissões avulsas</th>
                                        <th scope="col" class="text-center coluna-situacao">Situação</th>
                                        <th scope="col" class="text-center coluna-acoes">Ações</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?= $this->include('permission/partials/_detalhe_usuario') ?>
    </div>

    <div class="tab-pane fade<?= $visao === 'grupos' ? ' show active' : '' ?>" id="painel-grupos"
         role="tabpanel" aria-labelledby="aba-grupos" tabindex="0">
        <div class="row">
            <div class="col-12 grid-margin stretch-card">
                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 tabela-permissoes" id="tabela-grupos"
                                   aria-label="Grupos que você gerencia">
                                <thead>
                                    <tr>
                                        <th scope="col" class="coluna-grupo">Grupo</th>
                                        <th scope="col" class="coluna-descricao">Descrição</th>
                                        <th scope="col" class="text-center coluna-contagem">Membros</th>
                                        <th scope="col" class="text-center coluna-contagem">Com avulsas do grupo</th>
                                        <th scope="col" class="text-center coluna-acoes">Ações</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?= $this->include('permission/partials/_detalhe_grupo') ?>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= esc(url_asset_versionado('assets/vendor/datatables.net/jquery.dataTables.js'), 'attr') ?>"></script>
<script src="<?= esc(url_asset_versionado('assets/vendor/datatables.net-bs4/dataTables.bootstrap4.js'), 'attr') ?>"></script>
<script src="<?= esc(url_asset_versionado('assets/js/permission/index.js'), 'attr') ?>"></script>
<?= $this->endSection() ?>
