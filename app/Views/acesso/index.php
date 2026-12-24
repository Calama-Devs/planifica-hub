<?= $this->extend('layouts/principal') ?>

<?= $this->section('titulo') ?>Gerenciamento de Usuários<?= $this->endSection() ?>

<?= $this->section('estilos') ?>
<link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/vendor/datatables.net-bs4/dataTables.bootstrap4.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(url_asset_versionado('assets/css/acesso/index.css'), 'attr') ?>">
<?= $this->endSection() ?>

<?= $this->section('conteudo') ?>
<?php if ($podeCriarConta) : ?>
    <?= $this->include('acesso/modals/modal-adicionar-usuario') ?>
<?php endif ?>
<?php if ($podeConsultarContas) : ?>
    <?php if ($podeEditarConta) : ?>
        <?= $this->include('acesso/modals/modal-atualizar-usuario') ?>
    <?php endif ?>
    <?php if ($podeDesativarConta) : ?>
        <?= $this->include('acesso/modals/modal-desativar-usuario') ?>
    <?php endif ?>
    <?php if ($podeReativarConta) : ?>
        <?= $this->include('acesso/modals/modal-reativar-usuario') ?>
    <?php endif ?>
    <?php if ($podeAdministrarAcessos) : ?>
        <?= $this->include('acesso/modals/modal-alterar-grupos') ?>
    <?php endif ?>
    <?php if ($podeResetarSenha ?? false) : ?>
        <?= $this->include('acesso/modals/modal-resetar-senha') ?>
    <?php endif ?>
    <?php if ($podeEditarConta || $podeDesativarConta || $podeReativarConta || $podeAdministrarAcessos || $podeResetarSenha) : ?>
        <?= $this->include('acesso/modals/modal-confirmar-senha-admin') ?>
    <?php endif ?>
<?php endif ?>
<?php if ($podeVerConvites) : ?>
    <?= $this->include('acesso/modals/modal-reenviar-convite') ?>
    <?= $this->include('acesso/modals/modal-convites') ?>
<?php endif ?>

<div class="page-header mb-3">
    <h3 class="page-title">Gerenciamento de Usuários</h3>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= base_url() ?>">Início</a></li>
            <li class="breadcrumb-item active" aria-current="page">Gerenciamento de Usuários</li>
        </ol>
    </nav>
</div>

<p class="text-muted mb-3">
    Acessos das contas, identificação de grupos e administração geral de usuários do PlanIFica.
</p>

<div id="configuracao-contas" class="d-none"
     data-consultar-url="<?= esc(base_url('admin/contas/__ID__'), 'attr') ?>"
     data-atualizar-url="<?= esc(base_url('admin/contas/__ID__'), 'attr') ?>"></div>

<div class="row">
    <div class="col-12 col-md-6 grid-margin stretch-card">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">Ações</h4>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($podeCriarConta) : ?>
                        <button type="button" class="btn btn-primary btn-icon-text"
                                data-bs-toggle="modal" data-bs-target="#modal-adicionar-usuario">
                            <i class="mdi mdi-account-plus btn-icon-prepend" aria-hidden="true"></i> Adicionar Usuário
                        </button>
                    <?php endif ?>

                     <?php if ($podeConsultarContas) : ?>
                            <?php if ($situacao === 'inativos') : ?>
                            <a href="<?= esc(url_to('acessos.index'), 'attr') ?>?situacao=ativos" class="btn btn-secondary btn-icon-text">
                                <i class="mdi mdi-account-check btn-icon-prepend" aria-hidden="true"></i> Usuários Ativos
                            </a>
                            <?php else : ?>
                            <a href="<?= esc(url_to('acessos.index'), 'attr') ?>?situacao=inativos" class="btn btn-secondary btn-icon-text">
                                <i class="mdi mdi-account-off btn-icon-prepend" aria-hidden="true"></i> Usuários Inativos
                            </a>
                            <?php endif ?>
                     <?php endif ?>

                    <?php if ($podeVerConvites) : ?>
                        <button type="button" class="btn btn-secondary btn-icon-text"
                                data-bs-toggle="modal" data-bs-target="#modal-convites">
                            <i class="mdi mdi-email-outline btn-icon-prepend" aria-hidden="true"></i> Convites
                        </button>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($podeConsultarContas) : ?>
<div class="row">
    <div class="col-12 grid-margin stretch-card">
        <div class="card">
            <div class="card-body">
                <div id="alerta-sucesso-usuarios" class="alert alert-success d-none" role="status" aria-live="polite"></div>
                <div id="alerta-erro-usuarios" class="alert alert-danger d-none" role="alert">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span id="mensagem-erro-usuarios"></span>
                        <button type="button" id="btn-tentar-novamente-usuarios" class="btn btn-sm btn-outline-light">
                            Tentar novamente
                        </button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 tabela-acessos" id="tabela-usuarios"
                           aria-label="Listagem e gerenciamento de usuários"
                           data-url="<?= esc(url_to('acessos.listar'), 'attr') ?>"
                           data-marcador-conta="999999999"
                           <?php if ($podeEditarConta) : ?>
                               data-url-atualizar="<?= esc(url_to('contas.atualizar', 999999999), 'attr') ?>"
                           <?php endif ?>
                           <?php if ($podeDesativarConta) : ?>
                               data-url-desativar="<?= esc(url_to('contas.desativar', 999999999), 'attr') ?>"
                           <?php endif ?>
                           <?php if ($podeReativarConta) : ?>
                               data-url-reativar="<?= esc(url_to('contas.reativar', 999999999), 'attr') ?>"
                           <?php endif ?>
                           <?php if ($podeResetarSenha ?? false) : ?>
                               data-url-resetar="<?= esc(url_to('acessos.solicitar_redefinicao_senha', 999999999), 'attr') ?>"
                           <?php endif ?>
                           data-pode-administrar-acessos="<?= $podeAdministrarAcessos ? 'true' : 'false' ?>"
                           data-operador-id="<?= esc((string) $operadorId, 'attr') ?>"
                           data-operador-superadmin="<?= $operadorSuperadmin ? 'true' : 'false' ?>"
                           data-situacao="<?= esc($situacao, 'attr') ?>"
                           data-traducao="<?= esc(url_asset_versionado('assets/js/traducao-dataTable/pt_br.json'), 'attr') ?>">
                        <thead>
                            <tr>
                                <th scope="col" class="coluna-nome">Nome</th>
                                <th scope="col" class="coluna-email">E-mail</th>
                                <th scope="col" class="coluna-grupos">Grupo(s)</th>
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
<?php endif ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?php if ($podeConsultarContas) : ?>
<script src="<?= esc(url_asset_versionado('assets/vendor/datatables.net/jquery.dataTables.js'), 'attr') ?>"></script>
<script src="<?= esc(url_asset_versionado('assets/vendor/datatables.net-bs4/dataTables.bootstrap4.js'), 'attr') ?>"></script>
<?php endif ?>
<script src="<?= esc(url_asset_versionado('assets/js/acesso/index.js'), 'attr') ?>"></script>
<?php if ($podeVerConvites) : ?>
<script src="<?= esc(url_asset_versionado('assets/js/acesso/convites.js'), 'attr') ?>"></script>
<?php endif ?>
<?= $this->endSection() ?>
