<?php
$errosCampos            = is_array($errosCampos ?? null) ? $errosCampos : [];
$permissoesSelecionadas = is_array($permissoesSelecionadas ?? null) ? $permissoesSelecionadas : [];
$categoriasPermissoes   = is_array($categoriasPermissoes ?? null) ? $categoriasPermissoes : [];
$rotuloBotaoSalvar      = $rotuloBotaoSalvar ?? 'Salvar grupo';
$modoEdicao             = ! empty($modoEdicao);
?>

<form id="form-grupo"
      action="<?= esc($urlSalvar, 'attr') ?>"
      method="post"
      data-modo="<?= $modoEdicao ? 'edicao' : 'criacao' ?>"
      data-identificador="<?= esc((string) ($identificadorGrupo ?? ''), 'attr') ?>"
      data-url-consulta="<?= esc((string) ($urlConsultar ?? ''), 'attr') ?>"
      data-url-salvar="<?= esc((string) $urlSalvar, 'attr') ?>"
      data-metodo-salvar="<?= esc((string) ($metodoSalvar ?? 'POST'), 'attr') ?>"
      novalidate>
    <?= csrf_field() ?>

    <div id="alerta-sucesso-formulario-grupo"
         class="alert alert-success d-none d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"
         role="status"
         aria-live="polite">
        <div class="d-flex align-items-center gap-2">
            <i class="mdi mdi-check-circle-outline fs-5" aria-hidden="true"></i>
            <span id="mensagem-sucesso-formulario-grupo"></span>
        </div>
        <a href="<?= esc($urlVoltar, 'attr') ?>" class="btn btn-sm btn-outline-light link-saida-protegida">
            Voltar para grupos e permissões
        </a>
    </div>

    <div id="alerta-erro-formulario-grupo"
         class="alert alert-danger d-none d-flex align-items-center gap-2 mb-3"
         role="alert"
         aria-live="polite">
        <i class="mdi mdi-alert-circle-outline fs-5" aria-hidden="true"></i>
        <span id="mensagem-erro-formulario-grupo"></span>
    </div>

    <?php if ($modoEdicao) : ?>
        <div id="aviso-impacto-integrantes" class="alert alert-info aviso-impacto-integrantes d-flex align-items-start gap-2 mb-3" role="note">
            <i class="mdi mdi-information-outline fs-5 mt-1" aria-hidden="true"></i>
            <div>
                <strong>Atenção aos integrantes:</strong>
                alterar as permissões deste grupo afeta imediatamente todos os usuários vinculados a ele.
            </div>
        </div>
    <?php endif ?>

    <div class="row g-3 align-items-start">
        <div class="col-12 col-lg-5">
            <div class="card">
                <div class="card-body">
                    <h4 class="card-title d-flex align-items-center gap-2 mb-4">
                        <i class="mdi mdi-file-document-outline text-primary" aria-hidden="true"></i>
                        <span>Informações do grupo</span>
                    </h4>

                    <div class="mb-3">
                        <label for="grupo-nome" class="form-label d-flex align-items-center justify-content-between gap-2">
                            <span>Nome do grupo <span class="text-danger" aria-hidden="true">*</span></span>
                            <span id="badge-nome-protegido" class="badge badge-opcao-protegida d-none">
                                <i class="mdi mdi-lock-outline me-1" aria-hidden="true"></i>Protegido
                            </span>
                        </label>
                        <input type="text"
                               id="grupo-nome"
                               name="nome"
                               class="form-control campo-grupo <?= isset($errosCampos['nome']) ? 'is-invalid' : '' ?>"
                               placeholder="Ex.: Coordenador"
                               maxlength="80"
                               value="<?= old('nome', $grupo['nome'] ?? '') ?>"
                               required>
                        <div id="erro-grupo-nome" class="invalid-feedback">
                            <?= esc((string) ($errosCampos['nome'] ?? 'Informe o nome do grupo (mínimo 3 caracteres).')) ?>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="grupo-descricao" class="form-label">Descrição</label>
                        <textarea id="grupo-descricao"
                                  name="descricao"
                                  rows="4"
                                  maxlength="255"
                                  class="form-control campo-grupo <?= isset($errosCampos['descricao']) ? 'is-invalid' : '' ?>"
                                  placeholder="Descreva a finalidade do grupo..."><?= old('descricao', $grupo['descricao'] ?? '') ?></textarea>
                        <div id="erro-grupo-descricao" class="invalid-feedback">
                            <?= esc((string) ($errosCampos['descricao'] ?? '')) ?>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap justify-content-end gap-2">
                        <a href="<?= esc($urlVoltar, 'attr') ?>" id="btn-cancelar-grupo" class="btn btn-secondary link-saida-protegida">
                            Cancelar
                        </a>
                        <button type="submit" id="btn-salvar-grupo" class="btn btn-primary btn-icon-text">
                            <span id="spinner-salvar-grupo" class="spinner-border spinner-border-sm d-none me-1" role="status" aria-hidden="true"></span>
                            <i id="icone-salvar-grupo" class="mdi mdi-content-save-outline btn-icon-prepend" aria-hidden="true"></i>
                            <span id="texto-salvar-grupo"><?= esc($rotuloBotaoSalvar) ?></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-7">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <h4 class="card-title d-flex align-items-center gap-2 mb-0">
                            <i class="mdi mdi-shield-check-outline text-primary" aria-hidden="true"></i>
                            <span>Permissões</span>
                        </h4>

                        <?php if ($categoriasPermissoes !== []) : ?>
                            <div class="d-flex flex-wrap align-items-center gap-3">
                                <button type="button" id="btn-marcar-todas" class="btn btn-link btn-sm p-0 acao-selecao-permissoes">
                                    Marcar todas
                                </button>
                                <button type="button" id="btn-desmarcar-todas" class="btn btn-link btn-sm p-0 acao-selecao-permissoes">
                                    Desmarcar todas
                                </button>
                                <button type="button" id="btn-alternar-categorias" class="btn btn-outline-secondary btn-sm py-0 px-2"
                                        aria-expanded="false">
                                    <i class="mdi mdi-unfold-more-horizontal me-1" aria-hidden="true"></i>
                                    <span>Expandir todas</span>
                                </button>
                            </div>
                        <?php endif ?>
                    </div>

                    <div id="erro-grupo-permissoes"
                         class="alert alert-danger py-2 small <?= isset($errosCampos['permissoes']) ? '' : 'd-none' ?>"
                         role="alert">
                        <?= esc((string) ($errosCampos['permissoes'] ?? '')) ?>
                    </div>

                    <?php if ($categoriasPermissoes === []) : ?>
                        <p class="text-muted mb-0">Nenhuma permissão disponível no catálogo.</p>
                    <?php else : ?>
                        <div class="accordion accordion-permissoes" id="accordion-permissoes">
                            <?php foreach ($categoriasPermissoes as $indice => $categoria) : ?>
                                <?php
                                $chave       = (string) $categoria['chave'];
                                $collapseId  = 'categoria-permissoes-' . $chave;
                                $headingId   = 'cabecalho-categoria-' . $chave;
                                $expandida   = $indice === 0;
                                $totalCat    = 0;
                                $marcadasCat = 0;

                                foreach ($categoria['permissoes'] as $itemPermissao) {
                                    if (! empty($itemPermissao['habilitada'])) {
                                        $totalCat++;
                                        if (in_array($itemPermissao['identificador'], $permissoesSelecionadas, true)) {
                                            $marcadasCat++;
                                        }
                                    }
                                }
                                ?>
                                <div class="accordion-item categoria-permissoes-item mb-2" data-categoria="<?= esc($chave, 'attr') ?>">
                                    <h5 class="accordion-header" id="<?= esc($headingId, 'attr') ?>">
                                        <button class="accordion-button <?= $expandida ? '' : 'collapsed' ?>"
                                                type="button"
                                                data-bs-toggle="collapse"
                                                data-bs-target="#<?= esc($collapseId, 'attr') ?>"
                                                aria-expanded="<?= $expandida ? 'true' : 'false' ?>"
                                                aria-controls="<?= esc($collapseId, 'attr') ?>">
                                            <span class="d-flex align-items-center gap-2 flex-grow-1">
                                                <i class="mdi <?= esc($categoria['icone'], 'attr') ?> text-primary" aria-hidden="true"></i>
                                                <span class="fw-medium"><?= esc($categoria['titulo']) ?></span>
                                            </span>
                                            <span class="badge rounded-pill contador-categoria me-3"
                                                  data-total="<?= $totalCat ?>"
                                                  aria-live="polite">
                                                <?= $marcadasCat ?> de <?= $totalCat ?> selecionadas
                                            </span>
                                        </button>
                                    </h5>
                                    <div id="<?= esc($collapseId, 'attr') ?>"
                                         class="accordion-collapse collapse <?= $expandida ? 'show' : '' ?>"
                                         aria-labelledby="<?= esc($headingId, 'attr') ?>">
                                        <div class="accordion-body">
                                            <div class="d-flex justify-content-end gap-3 mb-2">
                                                <button type="button" class="btn btn-link btn-sm p-0 acao-selecao-permissoes btn-marcar-categoria">
                                                    Marcar categoria
                                                </button>
                                                <button type="button" class="btn btn-link btn-sm p-0 acao-selecao-permissoes btn-desmarcar-categoria">
                                                    Desmarcar categoria
                                                </button>
                                            </div>
                                            <div class="row g-2">
                                                <?php $somenteVisual = ! empty($categoria['somenteVisual']); ?>
                                                <?php foreach ($categoria['permissoes'] as $permissao) : ?>
                                                    <?php
                                                    $identificador = (string) $permissao['identificador'];
                                                    $checkboxId    = 'permissao-' . str_replace('.', '-', $identificador);
                                                    $habilitada    = (bool) ($permissao['habilitada'] ?? true);
                                                    $protegida     = ! $habilitada || ! empty($permissao['protegida']);
                                                    $marcada       = ! $somenteVisual
                                                        && in_array($identificador, $permissoesSelecionadas, true);
                                                    ?>
                                                    <div class="col-12 col-sm-6">
                                                        <div class="form-check item-permissao mb-1 <?= $protegida ? 'item-permissao-protegida' : '' ?>">
                                                            <input class="form-check-input checkbox-permissao"
                                                                   type="checkbox"
                                                                   <?= $somenteVisual ? 'data-somente-visual="1"' : 'name="permissoes[]"' ?>
                                                                   id="<?= esc($checkboxId, 'attr') ?>"
                                                                   value="<?= esc($identificador, 'attr') ?>"
                                                                   <?= $marcada ? 'checked' : '' ?>
                                                                   <?= $protegida ? 'disabled aria-disabled="true"' : '' ?>>
                                                            <label class="form-check-label <?= $protegida ? 'text-muted' : 'text-white' ?>"
                                                                   for="<?= esc($checkboxId, 'attr') ?>">
                                                                <span class="d-flex align-items-center flex-wrap gap-2">
                                                                    <span class="texto-descricao-permissao"><?= esc($permissao['descricao']) ?></span>
                                                                    <span class="badge badge-opcao-protegida <?= $protegida ? '' : 'd-none' ?>"
                                                                          title="<?= esc((string) ($permissao['motivo_protecao'] ?? 'Opção protegida')) ?>">
                                                                        <i class="mdi mdi-lock-outline me-1" aria-hidden="true"></i>Protegida
                                                                    </span>
                                                                </span>
                                                                <?php if (! $somenteVisual) : ?>
                                                                    <small class="text-muted codigo-permissao"><?= esc($identificador) ?></small>
                                                                <?php endif ?>
                                                            </label>
                                                        </div>
                                                    </div>
                                                <?php endforeach ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach ?>
                        </div>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </div>
</form>

<div class="modal fade" id="modal-sair-sem-salvar" tabindex="-1" aria-labelledby="modal-sair-sem-salvar-titulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-sair-sem-salvar-titulo">Alterações não salvas</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0">Você tem alterações não salvas neste formulário. Deseja sair mesmo assim?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Continuar editando</button>
                <a href="<?= esc($urlVoltar, 'attr') ?>" id="btn-confirmar-saida" class="btn btn-danger">Sair sem salvar</a>
            </div>
        </div>
    </div>
</div>
