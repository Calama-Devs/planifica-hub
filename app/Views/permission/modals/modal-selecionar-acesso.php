<!-- Modal Selecionar Grupo, Permissão ou Usuário (primeira etapa das inclusões) -->
<div class="modal fade" id="modal-selecionar-acesso" tabindex="-1" aria-labelledby="modal-selecionar-acesso-label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-top">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-selecionar-acesso-label">
                    <i class="mdi mdi-plus-circle-outline me-2" aria-hidden="true"></i><span id="selecionar-acesso-titulo">Adicionar</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form id="form-selecionar-acesso" novalidate>
                <div class="modal-body">
                    <div class="mb-3">
                        <span class="form-label text-muted small d-block mb-1" id="selecionar-acesso-rotulo-registro">Selecionado</span>
                        <div class="card bg-dark border border-secondary">
                            <div class="card-body py-2 px-3">
                                <div class="fw-bold text-white" id="selecionar-acesso-registro">-</div>
                                <div class="text-muted small" id="selecionar-acesso-registro-detalhe">-</div>
                            </div>
                        </div>
                    </div>

                    <p class="text-muted small" id="selecionar-acesso-descricao"></p>

                    <div class="mb-3 d-none" id="grupo-campo-usuario">
                        <label for="campo-usuario-acesso" class="form-label">Usuário <span class="text-danger">*</span></label>
                        <select id="campo-usuario-acesso" class="form-control" required></select>
                        <div class="invalid-feedback">Escolha um usuário.</div>
                    </div>

                    <div class="mb-3 d-none" id="grupo-campo-item">
                        <label for="campo-item-acesso" class="form-label"><span id="rotulo-campo-item">Item</span> <span class="text-danger">*</span></label>
                        <select id="campo-item-acesso" class="form-control" required></select>
                        <div class="invalid-feedback">Escolha uma opção.</div>
                    </div>

                    <div id="alerta-selecionar-acesso" class="alert alert-danger d-none" role="alert"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="btn-prosseguir-acesso">
                        Continuar para confirmação
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
