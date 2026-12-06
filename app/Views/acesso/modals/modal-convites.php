<!-- Modal Convites -->
<div class="modal fade" id="modal-convites" tabindex="-1"
     aria-labelledby="modal-convites-label" aria-hidden="true"
     data-url="<?= esc(url_to('convites.listar'), 'attr') ?>">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-convites-label">
                    <i class="mdi mdi-email-outline me-2" aria-hidden="true"></i>Convites de cadastro
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">

                <div class="mb-3">
                    <input type="search" class="form-control form-control-sm"
                           id="busca-convites-modal" placeholder="Buscar por e-mail..."
                           aria-label="Buscar convite por e-mail" autocomplete="off">
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm btn-filtro-modal active" data-situacao="">Todos</button>
                    <button type="button" class="btn btn-outline-warning btn-sm btn-filtro-modal" data-situacao="pendente">Pendentes</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm btn-filtro-modal" data-situacao="expirado">Expirados</button>
                    <button type="button" class="btn btn-outline-success btn-sm btn-filtro-modal" data-situacao="consumido">Concluídos</button>
                </div>

                <div id="carregando-convites-modal" class="text-center py-4">
                    <span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Carregando...
                </div>

                <div class="alert alert-danger d-none" id="erro-convites-modal" role="alert"></div>
                <div class="alert alert-warning d-none" id="aviso-intervalo-convites" role="alert"></div>

                <div class="table-responsive d-none" id="container-tabela-convites-modal">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">E-mail</th>
                                <th scope="col">Grupos</th>
                                <th scope="col" class="text-center">Situação</th>
                                <th scope="col">Emitido em</th>
                                <th scope="col">Expira em</th>
                                <th scope="col" class="text-center">Ações</th>
                            </tr>
                        </thead>
                        <tbody id="corpo-convites-modal"></tbody>
                    </table>
                </div>

                <p class="text-muted text-center py-3 d-none" id="sem-convites-modal">
                    Nenhum convite encontrado.
                </p>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>
