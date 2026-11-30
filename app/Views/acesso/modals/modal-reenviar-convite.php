<!-- Modal Reenviar Convite -->
<div class="modal fade" id="modal-reenviar-convite" tabindex="-1"
     aria-labelledby="modal-reenviar-convite-label" aria-hidden="true"
     data-url-reenviar="<?= esc(site_url('admin/convites'), 'attr') ?>">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-reenviar-convite-label">
                    <i class="mdi mdi-email-send me-2" aria-hidden="true"></i>Reenviar convite
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <dl class="row mb-3">
                    <dt class="col-sm-4">Destinatário</dt>
                    <dd class="col-sm-8 mb-0" id="reenviar-email"></dd>
                    <dt class="col-sm-4">Situação atual</dt>
                    <dd class="col-sm-8 mb-0" id="reenviar-situacao"></dd>
                </dl>

                <div class="alert alert-warning small mb-3" role="alert">
                    <i class="mdi mdi-alert-outline me-1" aria-hidden="true"></i>
                    A emissão de um novo convite poderá invalidar o link anterior enviado ao destinatário.
                </div>

                <?= csrf_field() ?>
                <div id="alerta-reenviar-convite" class="alert d-none" role="alert" tabindex="-1"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" id="btn-confirmar-reenvio">
                    <span class="spinner-border spinner-border-sm d-none me-1" role="status" aria-hidden="true"></span>
                    Confirmar
                </button>
            </div>
        </div>
    </div>
</div>
