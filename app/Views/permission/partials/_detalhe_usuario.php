<!-- Detalhe do usuário selecionado na listagem: preenchido pelo JS -->
<div id="detalhe-usuario" class="d-none" aria-live="polite">
    <div class="row">
        <div class="col-12 grid-margin stretch-card">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                        <div>
                            <h4 class="card-title d-flex align-items-center gap-2 mb-1">
                                <i class="mdi mdi-account text-primary" aria-hidden="true"></i>
                                <span id="detalhe-usuario-nome">-</span>
                            </h4>
                            <div class="text-muted small" id="detalhe-usuario-login">-</div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm btn-fechar-detalhe">Fechar</button>
                    </div>
                    <div id="detalhe-usuario-bloqueio" class="alert alert-warning py-2 small mt-3 mb-0 d-none" role="note">
                        <i class="mdi mdi-lock-outline me-1" aria-hidden="true"></i>
                        <span id="detalhe-usuario-bloqueio-texto"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12 col-lg-6 grid-margin stretch-card">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <h4 class="card-title d-flex align-items-center gap-2 mb-0">
                            <i class="mdi mdi-account-multiple text-primary" aria-hidden="true"></i>
                            <span>Grupos</span>
                        </h4>
                        <span class="d-inline-block dica-acao" tabindex="0" data-bs-toggle="tooltip">
                            <button type="button" class="btn btn-primary btn-sm btn-icon-text" data-acao="adicionar-grupo">
                                <i class="mdi mdi-plus btn-icon-prepend" aria-hidden="true"></i> Adicionar grupo
                            </button>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Grupos do usuário">
                            <thead>
                                <tr>
                                    <th scope="col">Grupo</th>
                                    <th scope="col" class="text-center coluna-acoes">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-grupos-do-usuario"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6 grid-margin stretch-card">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <h4 class="card-title d-flex align-items-center gap-2 mb-0">
                            <i class="mdi mdi-shield-key-outline text-primary" aria-hidden="true"></i>
                            <span>Permissões avulsas</span>
                        </h4>
                        <span class="d-inline-block dica-acao" tabindex="0" data-bs-toggle="tooltip">
                            <button type="button" class="btn btn-primary btn-sm btn-icon-text" data-acao="adicionar-avulsa">
                                <i class="mdi mdi-plus btn-icon-prepend" aria-hidden="true"></i> Adicionar permissão
                            </button>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Permissões avulsas do usuário">
                            <thead>
                                <tr>
                                    <th scope="col">Permissão</th>
                                    <th scope="col" class="text-center coluna-acoes">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-avulsas-do-usuario"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12 grid-margin stretch-card">
            <div class="card">
                <div class="card-body">
                    <h4 class="card-title d-flex align-items-center gap-2 mb-3">
                        <i class="mdi mdi-shield-lock-outline text-primary" aria-hidden="true"></i>
                        <span>Permissões herdadas dos grupos</span>
                    </h4>
                    <div class="alert aviso-impacto-integrantes d-flex align-items-start gap-2 py-2 small" role="note">
                        <i class="mdi mdi-information-outline" aria-hidden="true"></i>
                        <span>Permissões herdadas não podem ser removidas individualmente: retire o usuário do grupo que as concede.</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Permissões herdadas dos grupos">
                            <thead>
                                <tr>
                                    <th scope="col">Permissão</th>
                                    <th scope="col">Herdada de</th>
                                    <th scope="col" class="text-center coluna-situacao">Situação</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-herdadas-do-usuario"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
