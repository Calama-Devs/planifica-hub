<?= $this->extend('layouts/principal') ?>

<?= $this->section('titulo') ?>Auditoria<?= $this->endSection() ?>

<?= $this->section('estilos') ?>
<link rel="stylesheet" href="<?= esc(base_url('assets/vendor/datatables.net-bs4/dataTables.bootstrap4.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(base_url('assets/css/auditoria/index.css'), 'attr') ?>?v=<?= is_file(FCPATH . 'assets/css/auditoria/index.css') ? filemtime(FCPATH . 'assets/css/auditoria/index.css') : '1' ?>">
<?= $this->endSection() ?>

<?= $this->section('conteudo') ?>
<div id="auditoria-app"
     data-url-consulta="<?= esc((string) ($urlConsulta ?? ''), 'attr') ?>"
     data-url-filtros="<?= esc((string) ($urlFiltros ?? ''), 'attr') ?>">
    <div class="page-header mb-3">
        <h3 class="page-title">Auditoria</h3>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= esc(base_url(), 'attr') ?>">Início</a></li>
                <li class="breadcrumb-item active" aria-current="page">Auditoria</li>
            </ol>
        </nav>
    </div>

    <div class="row">
        <div class="col-12 grid-margin stretch-card auditoria-filter-wrap">
            <div class="card">
                <div class="card-body auditoria-filter-card">
                    <div class="d-flex align-items-center justify-content-between">
                        <h5 class="card-title mb-0">Filtros</h5>
                        <button type="button"
                                id="btn-alternar-filtros"
                                class="btn btn-link btn-sm text-muted p-0 auditoria-toggle-filtros"
                                data-bs-toggle="collapse"
                                data-bs-target="#auditoria-filtros-collapse"
                                aria-expanded="true"
                                aria-controls="auditoria-filtros-collapse"
                                aria-label="Recolher filtros"
                                title="Recolher filtros">
                            <i class="mdi mdi-chevron-up" aria-hidden="true"></i>
                        </button>
                    </div>

                    <div id="auditoria-filtros-collapse" class="collapse show mt-3">
                        <form id="auditoria-form" class="auditoria-filter-grid" novalidate>
                            <div class="auditoria-filter-field">
                                <label for="auditoria-modulo">Módulo</label>
                                <select id="auditoria-modulo" name="modulo" class="form-control" data-rotulo-filtro="Módulo">
                                    <option value="">--</option>
                                </select>
                            </div>

                            <div class="auditoria-filter-field">
                                <label for="auditoria-entidade">Tipo de entidade</label>
                                <select id="auditoria-entidade" name="entidade_tipo" class="form-control" data-rotulo-filtro="Tipo de entidade">
                                    <option value="">--</option>
                                </select>
                            </div>

                            <div class="auditoria-filter-field">
                                <label for="auditoria-acao">Ação</label>
                                <select id="auditoria-acao" name="acao" class="form-control" data-rotulo-filtro="Ação">
                                    <option value="">--</option>
                                </select>
                            </div>

                            <div class="auditoria-filter-field">
                                <label for="auditoria-resultado">Resultado</label>
                                <select id="auditoria-resultado" name="resultado" class="form-control" data-rotulo-filtro="Resultado">
                                    <option value="">--</option>
                                </select>
                            </div>

                            <div class="auditoria-filter-field">
                                <label for="auditoria-usuario">Usuário</label>
                                <input id="auditoria-usuario"
                                       name="usuario"
                                       type="search"
                                       class="form-control"
                                       list="auditoria-usuarios-opcoes"
                                       placeholder="Pesquisar usuário..."
                                       maxlength="120"
                                       autocomplete="off"
                                       data-rotulo-filtro="Usuário">
                                <datalist id="auditoria-usuarios-opcoes"></datalist>
                            </div>

                            <div class="auditoria-filter-field">
                                <span class="auditoria-label">Período</span>
                                <div class="auditoria-periodo">
                                    <label for="auditoria-data-inicial" class="visually-hidden">Data inicial</label>
                                    <input id="auditoria-data-inicial" name="data_inicial" type="date" class="form-control" data-rotulo-filtro="Data inicial">
                                    <span class="auditoria-periodo-separador">até</span>
                                    <label for="auditoria-data-final" class="visually-hidden">Data final</label>
                                    <input id="auditoria-data-final" name="data_final" type="date" class="form-control" data-rotulo-filtro="Data final">
                                </div>
                            </div>

                            <div class="auditoria-filter-field auditoria-filter-descricao">
                                <label for="auditoria-descricao">Descrição</label>
                                <input id="auditoria-descricao"
                                       name="descricao"
                                       type="search"
                                       class="form-control"
                                       placeholder="Buscar na descrição..."
                                       maxlength="255"
                                       autocomplete="off"
                                       data-rotulo-filtro="Descrição">
                            </div>

                            <div class="auditoria-filter-actions">
                                <button id="auditoria-limpar" class="btn btn-outline-secondary" type="button">Limpar filtros</button>
                                <button id="auditoria-filtrar" class="btn btn-primary" type="submit">Filtrar</button>
                            </div>
                        </form>
                    </div>

                    <div id="auditoria-filtros-aplicados" class="auditoria-chips-wrap d-none" aria-label="Filtros aplicados">
                        <span class="text-muted small">Filtros aplicados:</span>
                        <div id="auditoria-chips-lista" class="d-inline-flex flex-wrap gap-2"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12 grid-margin stretch-card">
            <div class="card">
                <div class="card-body auditoria-table-card">
                    <div id="auditoria-alerta" class="alert alert-danger d-none" role="alert" aria-live="polite"></div>

                    <div class="dataTables_wrapper dt-bootstrap4 no-footer auditoria-datatable">
                        <div class="row">
                            <div class="col-sm-12 col-md-6">
                                <div class="dataTables_length">
                                    <label for="auditoria-por-pagina">
                                        Exibir
                                        <select id="auditoria-por-pagina" name="por_pagina" form="auditoria-form" class="custom-select custom-select-sm form-control form-control-sm">
                                            <option value="10">10</option>
                                            <option value="25" selected>25</option>
                                            <option value="50">50</option>
                                            <option value="100">100</option>
                                        </select>
                                        registros por página
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="auditoria-table-wrap position-relative">
                            <div id="auditoria-processando" class="dataTables_processing card d-none" role="status" aria-live="polite">
                                Processando...
                            </div>

                            <table class="table dataTable no-footer" id="tabela-auditoria" aria-label="Registros de auditoria">
                                <thead>
                                    <tr>
                                        <th scope="col" class="auditoria-date-col sorting_desc" aria-sort="descending">Data e hora</th>
                                        <th scope="col" class="sorting">Usuário</th>
                                        <th scope="col" class="sorting">Módulo</th>
                                        <th scope="col" class="sorting">Tipo de entidade</th>
                                        <th scope="col" class="sorting">Ação</th>
                                        <th scope="col">Descrição</th>
                                        <th scope="col" class="text-center sorting">Resultado</th>
                                    </tr>
                                </thead>
                                <tbody id="auditoria-registros">
                                    <tr>
                                        <td class="auditoria-estado" colspan="7">Nenhum registro de auditoria encontrado.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="auditoria-table-controls">
                            <div id="auditoria-faixa" class="dataTables_info" role="status" aria-live="polite">
                                Mostrando 0 de 0 registros
                            </div>
                            <div class="dataTables_paginate paging_simple_numbers">
                                <nav aria-label="Paginação dos registros de auditoria">
                                    <ul id="auditoria-paginacao" class="pagination auditoria-paginacao">
                                        <li class="page-item disabled"><button type="button" class="page-link" disabled>Anterior</button></li>
                                        <li class="page-item active"><button type="button" class="page-link" aria-current="page">1</button></li>
                                        <li class="page-item disabled"><button type="button" class="page-link" disabled>Próximo</button></li>
                                    </ul>
                                </nav>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= esc(base_url('assets/js/auditoria/index.js'), 'attr') ?>?v=<?= is_file(FCPATH . 'assets/js/auditoria/index.js') ? filemtime(FCPATH . 'assets/js/auditoria/index.js') : '1' ?>"></script>
<?= $this->endSection() ?>
