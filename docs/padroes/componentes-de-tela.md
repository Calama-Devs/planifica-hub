# Componentes das telas administrativas

Base: Manual Calama Devs, capítulo 9. Complementa [frontend](frontend.md) e [layout e views](layout-e-dashboard.md). Este documento registra os componentes que as telas internas do Hub já usam (Acessos, Permissões, Auditoria), para que uma tela nova tenha a mesma aparência e o mesmo comportamento. Antes de criar um componente, procure aqui o equivalente.

## 1. Estrutura da página

Toda tela administrativa segue a mesma ordem:

1. **Cabeçalho**: `div.page-header.mb-3` com `h3.page-title` e o breadcrumb (`Início / Nome da tela`).
2. **Texto de apoio**: `p.text-muted.mb-3` com uma frase sobre o que a tela faz.
3. **Card "Ações"** (quando a tela tiver ações gerais): `col-12 col-md-6 grid-margin stretch-card`, com `h4.card-title` "Ações" e os botões da tela (`btn btn-primary btn-icon-text` para criar; `btn btn-secondary btn-icon-text` para alternar filtro), cada um com `<i class="mdi ... btn-icon-prepend" aria-hidden="true">`.
4. **Card da listagem**: `col-12 grid-margin stretch-card`, com os alertas da página no topo do `card-body` e a tabela em seguida.
5. **Cards de detalhe** (quando houver): abaixo da listagem, um card por assunto.

```php
<div class="row">
    <div class="col-12 col-md-6 grid-margin stretch-card">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">Ações</h4>
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= esc(url_to('rota.index'), 'attr') ?>?situacao=inativos" class="btn btn-secondary btn-icon-text">
                        <i class="mdi mdi-account-off btn-icon-prepend" aria-hidden="true"></i> Usuários inativos
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
```

## 2. Alternar visão ou filtro

- **Filtro da mesma listagem** (ativos/inativos): botão no card "Ações" que leva à mesma rota com um parâmetro na URL (`?situacao=inativos`). O botão mostra só a **outra** opção.
- **Visões diferentes do mesmo conteúdo** (por usuário/por grupo): abas Bootstrap (`ul.nav.nav-tabs` com `button.nav-link` `data-bs-toggle="tab"`, `role="tablist"`/`tab`/`tabpanel` e `aria-controls`/`aria-selected`), logo acima das listagens, cada `tab-pane` com a sua listagem e os seus cards de detalhe. No tema escuro, a aba ativa usa o fundo do card (`#191c24`) e as inativas o texto secundário (`#6c7293`). Ao trocar de aba, chame `columns.adjust()` na DataTable que estava oculta.
- Nos dois casos, o parâmetro da URL (`?situacao=`, `?visao=`) é validado pelo Controller contra uma lista fechada e entregue à View pronto.

## 3. Listagens

- Tabela `table table-hover align-middle mb-0` dentro de `div.table-responsive`, com `aria-label` e uma classe própria da tela (`tabela-acessos`, `tabela-grupos`) para larguras de coluna.
- Cabeçalho com `th scope="col"`; colunas de situação e ações com `text-center`.
- **DataTables** (`assets/vendor/datatables.net` e `datatables.net-bs4`) para listagens que podem crescer, com a tradução em `data-traducao="<?= esc(url_asset_versionado('assets/js/traducao-dataTable/pt_br.json'), 'attr') ?>"`, `ordering: false`, `autoWidth: false`, `lengthMenu: [10, 25, 50, 100]`, `$.fn.dataTable.ext.errMode = 'none'` e textos próprios em `language` (`searchPlaceholder`, `emptyTable`, `zeroRecords`).
- Tabelas pequenas dentro de cards de detalhe usam a mesma classe de tabela, sem DataTables.
- Lista vazia: linha ou parágrafo `text-muted small` ("Nenhum grupo.", "Nenhuma permissão avulsa.").
- Não use `list-group` para listar registros: no tema escuro ele fica com fundo branco e texto ilegível.

## 4. Botões de ação nas linhas

Botão quadrado só com ícone, tooltip e `aria-label`:

```html
<button type="button" class="btn btn-inverse-info button-trans-info btn-icon"
        data-bs-toggle="tooltip" title="Gerenciar grupos" aria-label="Gerenciar grupos de Maria">
    <i class="mdi mdi-account-multiple" aria-hidden="true"></i>
</button>
```

| Cor (`btn-inverse-*` + `button-trans-*`) | Uso | Ícones usados |
|---|---|---|
| `success` | Editar, reativar | `mdi-pencil`, `mdi-account-check`, `mdi-lock-open-outline` |
| `info` | Grupos, integrantes, gerenciar vínculos | `mdi-account-multiple`, `mdi-account-group` |
| `warning` | Senha, bloquear | `mdi-key-variant`, `mdi-lock-outline` |
| `danger` | Desativar, excluir, retirar, remover | `mdi-account-off`, `mdi-delete-outline`, `mdi-account-minus` |
| `primary` | Demais ações | `mdi-shield-account` |

- Os botões de uma linha ficam em `div.d-flex.align-items-center.justify-content-center`.
- **Ação não permitida**: o botão aparece desabilitado (`disabled aria-disabled="true"`) dentro de `span.d-inline-block` com `tabindex="0"`, `data-bs-toggle="tooltip"` e o motivo no `title`, para o tooltip funcionar com o botão desabilitado.
- Inicialize os tooltips depois de cada renderização (`drawCallback` ou após montar o card), descartando a instância anterior (`bootstrap.Tooltip.getInstance(el)?.dispose()`), com `container: 'body'`.

## 5. Indicadores, selos e textos

- **Situação**: `span.text-success.small` (ou `text-danger`) com `<i class="mdi mdi-circle me-1 indicador-situacao" aria-hidden="true">` e o texto "Ativo"/"Inativo".
- **Grupo**: `span.badge.bg-light.text-dark` com o título do grupo.
- **Item protegido ou travado**: `span.badge.badge-opcao-protegida` com `mdi-lock-outline` e o texto ("Protegida", "Herdada").
- **Permissão**: a descrição como texto principal e o identificador abaixo em `small.text-muted.codigo-permissao`.
- **Nome e contato**: nome em `fw-medium` (`text-truncate` com `title` quando puder ser longo) e o dado secundário em `small.text-muted`.

## 6. Cards de detalhe

- Título com ícone: `h4.card-title.d-flex.align-items-center.gap-2`, com `<i class="mdi ... text-primary" aria-hidden="true">`.
- Ação do card (adicionar, incluir) no cabeçalho, alinhada à direita: `d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3` com `btn btn-primary btn-sm btn-icon-text`.
- Aviso de bloqueio: `alert alert-warning py-2 small` com `mdi-lock-outline`.
- Aviso informativo de impacto: `alert aviso-impacto-integrantes d-flex align-items-start gap-2` com `mdi-information-outline`.

## 7. Modais

- `modal fade` com `modal-dialog modal-dialog-top`; título `h5.modal-title` com ícone (`<i class="mdi ... me-2">`) e `btn-close btn-close-white`.
- O registro afetado aparece no corpo em `div.card.bg-dark.border.border-secondary` (nome em `fw-bold text-white`, dado secundário em `text-muted small`).
- Campos com `label.form-label` e `select.form-control` ou `input.form-control`; erro em `invalid-feedback`; mensagens da operação em `div.alert` dentro da modal.
- Rodapé: `btn btn-secondary` "Cancelar" (`data-bs-dismiss="modal"`) e a ação principal `btn btn-primary`.
- **Operação administrativa com senha** (ver [confirmação administrativa](../autorizacao/confirmacao-administrativa.md)) em duas etapas:
  1. a modal da ação mostra o registro, os campos e os avisos e termina em "Continuar para confirmação";
  2. a modal compartilhada `acesso/modals/modal-confirmar-senha-admin` (incluída na View com `$this->include()`) recebe a descrição e a conta afetada e envia o POST com `senha_admin`.
  Remoções simples podem ir direto à etapa 2, com a descrição da remoção.
- Durante o envio, a modal não fecha (`hide.bs.modal` com `preventDefault()`), o botão principal mostra `spinner-border-sm` e fica desabilitado.

## 8. Alertas e retorno ao usuário

- Sucesso na página: `div.alert.alert-success.d-none` com `role="status" aria-live="polite"`, escondido após 5 segundos.
- Falha de carga: `div.alert.alert-danger` com a mensagem e o botão `btn btn-sm btn-outline-light` "Tentar novamente".
- Recusa de uma operação: a mensagem do servidor (`resposta.mensagem`) dentro da modal, com `.text()`; a modal continua aberta.
- Após cada POST, atualize a meta `X-CSRF-TOKEN` e os campos ocultos com `csrf.hash` (ou `csrf_hash`), inclusive nas respostas de erro.

## 9. Tema escuro

| Elemento | Cor |
|---|---|
| Card | `#191c24` |
| Campo, busca do DataTables | fundo `#2a3038`, borda `#2c2e33`, texto `#fff` |
| Texto secundário, paginação | `#6c7293` |
| Link e foco visível | `#58a6ff` (hover `#79c0ff`) |
| Página atual, destaque primário | `#0090e7` |

- Não use `bg-light`, `bg-white` nem componentes que assumem fundo claro em containers; só no selo de grupo (`badge bg-light text-dark`).
- Foco visível nos botões e links da tela: `outline: 2px solid #58a6ff; outline-offset: 2px`.

## 10. Arquivos e JavaScript

- CSS em `public/assets/css/<pasta da view>/index.css` e JS em `public/assets/js/<pasta da view>/index.js`, carregados com `url_asset_versionado()`. O estilo do DataTables no tema escuro, o `.btn-icon` e o `.modal-dialog-top` ficam hoje no CSS de cada tela que os usa.
- URLs vêm da View por `data-url-*`, geradas com `url_to()` e o marcador `999999999` para o identificador; o JS só troca o marcador.
- Dados do servidor entram no DOM com `.text()` ou montando elementos com jQuery. Em DataTables, preencha a célula em `createdCell` com elementos e `.text()`, deixando o `render` só para busca.
