<!-- Modal Convites -->
<div class="modal fade" id="modal-convites" tabindex="-1"
     aria-labelledby="modal-convites-label" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-convites-label">
                    <i class="mdi mdi-email-outline me-2" aria-hidden="true"></i>Convites de cadastro
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">


                <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="Filtrar convites por situação">
                    <input type="radio" class="btn-check" name="filtro-situacao-convite" id="filtro-convite-todos" value="" autocomplete="off" checked>
                    <label class="btn btn-outline-secondary btn-sm" for="filtro-convite-todos">Todos</label>
                    <input type="radio" class="btn-check" name="filtro-situacao-convite" id="filtro-convite-pendente" value="pendente" autocomplete="off">
                    <label class="btn btn-outline-warning btn-sm" for="filtro-convite-pendente">Pendentes</label>
                    <input type="radio" class="btn-check" name="filtro-situacao-convite" id="filtro-convite-expirado" value="expirado" autocomplete="off">
                    <label class="btn btn-outline-secondary btn-sm" for="filtro-convite-expirado">Expirados</label>
                    <input type="radio" class="btn-check" name="filtro-situacao-convite" id="filtro-convite-consumido" value="consumido" autocomplete="off">
                    <label class="btn btn-outline-success btn-sm" for="filtro-convite-consumido">Concluídos</label>
                </div>

                <div id="erro-convites-modal" class="alert alert-danger d-none" role="alert">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span id="mensagem-erro-convites"></span>
                        <button type="button" id="btn-tentar-novamente-convites" class="btn btn-sm btn-outline-light">
                            Tentar novamente
                        </button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 tabela-acessos" id="tabela-convites"
                           aria-label="Convites de cadastro"
                           data-url="<?= esc(url_to('convites.listar'), 'attr') ?>"
                           data-traducao="<?= esc(url_asset_versionado('assets/js/traducao-dataTable/pt_br.json'), 'attr') ?>">
                        <thead>
                            <tr>
                                <th scope="col">E-mail</th>
                                <th scope="col" class="coluna-grupos">Grupos</th>
                                <th scope="col" class="text-center">Situação</th>
                                <th scope="col">Emitido em</th>
                                <th scope="col">Expira em</th>
                                <th scope="col" class="text-center">Ações</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>
