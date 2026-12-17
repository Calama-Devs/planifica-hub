<!-- Detalhe do grupo selecionado na listagem: preenchido pelo JS -->
<div id="detalhe-grupo" class="d-none" aria-live="polite">
    <div class="row">
        <div class="col-12 grid-margin stretch-card">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                        <div>
                            <h4 class="card-title d-flex align-items-center gap-2 mb-1">
                                <i class="mdi mdi-account-group text-primary" aria-hidden="true"></i>
                                <span id="detalhe-grupo-titulo">-</span>
                            </h4>
                            <div class="text-muted small" id="detalhe-grupo-descricao">-</div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm btn-fechar-detalhe">Fechar</button>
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
                            <span>Membros</span>
                        </h4>
                        <span class="d-inline-block dica-acao" tabindex="0" data-bs-toggle="tooltip">
                            <button type="button" class="btn btn-primary btn-sm btn-icon-text" data-acao="incluir-membro">
                                <i class="mdi mdi-account-plus btn-icon-prepend" aria-hidden="true"></i> Incluir membro
                            </button>
                        </span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Membros do grupo">
                            <thead>
                                <tr>
                                    <th scope="col">Usuário</th>
                                    <th scope="col" class="text-center coluna-acoes">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-membros-do-grupo"></tbody>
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
                            <span>Permissões avulsas deste grupo</span>
                        </h4>
                        <span class="d-inline-block dica-acao" tabindex="0" data-bs-toggle="tooltip">
                            <button type="button" class="btn btn-primary btn-sm btn-icon-text" data-acao="adicionar-avulsa">
                                <i class="mdi mdi-plus btn-icon-prepend" aria-hidden="true"></i> Adicionar permissão
                            </button>
                        </span>
                    </div>
                    <p class="text-muted small">Usuários que têm permissões deste grupo sem pertencer a ele.</p>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Usuários com permissões avulsas do grupo">
                            <thead>
                                <tr>
                                    <th scope="col">Usuário</th>
                                    <th scope="col">Permissão</th>
                                    <th scope="col" class="text-center coluna-acoes">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-avulsas-do-grupo"></tbody>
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
                        <i class="mdi mdi-shield-check-outline text-primary" aria-hidden="true"></i>
                        <span>Permissões do grupo</span>
                    </h4>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" aria-label="Permissões concedidas pelo grupo">
                            <thead>
                                <tr>
                                    <th scope="col">Permissão</th>
                                </tr>
                            </thead>
                            <tbody id="tabela-permissoes-do-grupo"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
