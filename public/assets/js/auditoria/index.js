$(document).ready(function () {
    var $app = $('#auditoria-app');
    if (!$app.length) return;

    var urlConsulta = String($app.data('url-consulta') || '');
    var $btnToggle = $('#btn-alternar-filtros');
    var $collapse = $('#auditoria-filtros-collapse');
    var $form = $('#auditoria-form');
    var $wrapChips = $('#auditoria-filtros-aplicados');
    var $listaChips = $('#auditoria-chips-lista');
    var $alerta = $('#auditoria-alerta');
    var $processando = $('#auditoria-processando');
    var $registros = $('#auditoria-registros');
    var $faixa = $('#auditoria-faixa');
    var $paginacao = $('#auditoria-paginacao');
    var $porPagina = $('#auditoria-por-pagina');
    var $dataInicial = $('#auditoria-data-inicial');
    var $dataFinal = $('#auditoria-data-final');
    var $cabecalhosOrdenaveis = $('#tabela-auditoria thead th[data-ordenar]');

    var Seletores = window.PlanificaSeletores;
    var MENSAGEM_ERRO_PADRAO = 'Não foi possível carregar os registros de auditoria. Tente novamente.';
    var PAGINAS_VIZINHAS = 2;

    var estado = { pagina: 1, ordenar: 'data', direcao: 'desc' };
    var requisicaoAtual = null;

    var badgesResultado = {
        concluida: 'badge-outline-success',
        recusada: 'badge-outline-warning',
        erro: 'badge-outline-danger'
    };

    function atualizarVisibilidadeChips() {
        $wrapChips.toggleClass('d-none', $listaChips.find('.auditoria-chip').length === 0);
    }

    function renderizarChips() {
        $listaChips.empty();

        $form.find('[data-rotulo-filtro]').each(function () {
            var $campo = $(this);
            var valor = String($campo.val() || '').trim();
            if (!valor) return;

            var nome = $campo.attr('name') || '';
            var rotulo = $campo.data('rotulo-filtro') || nome;
            var texto = $campo.is('select') ? $campo.find('option:selected').text().trim() : valor;

            var $chip = $('<span>').addClass('badge badge-outline-info auditoria-chip').attr('data-campo-filtro', nome);
            $chip.append($('<span>').text(rotulo + ': ' + texto));
            $chip.append(
                $('<button>')
                    .attr({ type: 'button', 'data-campo-filtro': nome, 'aria-label': 'Remover filtro ' + rotulo })
                    .addClass('auditoria-chip-remover')
                    .text('×')
            );
            $listaChips.append($chip);
        });

        atualizarVisibilidadeChips();
    }

    function exibirCarregando(ativo) {
        $processando.toggleClass('d-none', !ativo);
        $app.attr('aria-busy', ativo ? 'true' : 'false');
    }

    function exibirErro(mensagem) {
        if (!mensagem) {
            $alerta.addClass('d-none').text('');
            return;
        }
        $alerta.text(mensagem).removeClass('d-none');
    }

    function renderizarRegistros(lista) {
        $registros.empty();

        if (!Array.isArray(lista) || !lista.length) {
            $registros.append(
                $('<tr>').append(
                    $('<td>').addClass('auditoria-estado').attr('colspan', 7).text('Nenhum registro de auditoria encontrado.')
                )
            );
            return;
        }

        lista.forEach(function (reg) {
            var chave = String(reg.resultado || '').trim().toLowerCase();
            var classeBadge = badgesResultado[chave] || 'badge-outline-secondary';

            var $celData = $('<td>').addClass('auditoria-date-col')
                .append($('<span>').addClass('auditoria-date').text(reg.data || '-'));
            if (reg.hora) {
                $celData.append($('<span>').addClass('auditoria-time').text(reg.hora));
            }

            $registros.append(
                $('<tr>')
                    .append($celData)
                    .append($('<td>').text(reg.usuario || 'Sistema'))
                    .append($('<td>').text(reg.modulo || '-'))
                    .append($('<td>').text(reg.entidade_tipo || '-'))
                    .append($('<td>').text(reg.acao || '-'))
                    .append($('<td>').text(reg.descricao || '-'))
                    .append(
                        $('<td>').addClass('text-center').append(
                            $('<span>').addClass('badge ' + classeBadge).text(reg.resultado_rotulo || reg.resultado || '-')
                        )
                    )
            );
        });
    }

    function criarItemPagina(rotulo, pagina, opcoes) {
        var $botao = $('<button>').attr('type', 'button').addClass('page-link').text(rotulo);

        if (opcoes.desabilitado) {
            $botao.prop('disabled', true);
        } else if (opcoes.ativo) {
            $botao.attr('aria-current', 'page');
        } else {
            $botao.attr('data-pagina', pagina);
        }

        return $('<li>')
            .addClass('page-item')
            .toggleClass('disabled', !!opcoes.desabilitado)
            .toggleClass('active', !!opcoes.ativo)
            .append($botao);
    }

    function paginasVisiveis(atual, total) {
        var paginas = [1];
        var inicio = Math.max(2, atual - PAGINAS_VIZINHAS);
        var fim = Math.min(total - 1, atual + PAGINAS_VIZINHAS);

        if (inicio > 2) paginas.push(null);
        for (var p = inicio; p <= fim; p++) paginas.push(p);
        if (fim < total - 1) paginas.push(null);
        if (total > 1) paginas.push(total);

        return paginas;
    }

    function renderizarPaginacao(info) {
        info = info || {};
        var total = Number(info.total_registros || 0);
        var atual = Math.max(1, Number(info.pagina_atual || 1));
        var paginas = Math.max(1, Number(info.total_paginas || 1));

        $faixa.text(
            total === 0
                ? 'Mostrando 0 de 0 registros'
                : 'Mostrando ' + info.inicio + ' até ' + info.fim + ' de ' + total + ' registros'
        );

        $paginacao.empty();
        $paginacao.append(criarItemPagina('Anterior', atual - 1, { desabilitado: atual <= 1 }));

        paginasVisiveis(atual, paginas).forEach(function (pagina) {
            $paginacao.append(
                pagina === null
                    ? criarItemPagina('…', null, { desabilitado: true })
                    : criarItemPagina(String(pagina), pagina, { ativo: pagina === atual })
            );
        });

        $paginacao.append(criarItemPagina('Próximo', atual + 1, { desabilitado: atual >= paginas }));
    }

    function atualizarCabecalhosOrdenacao() {
        $cabecalhosOrdenaveis.each(function () {
            var $th = $(this);
            var ativo = $th.data('ordenar') === estado.ordenar;
            var crescente = estado.direcao === 'asc';

            $th.removeClass('sorting sorting_asc sorting_desc')
                .addClass(ativo ? (crescente ? 'sorting_asc' : 'sorting_desc') : 'sorting')
                .attr('aria-sort', ativo ? (crescente ? 'ascending' : 'descending') : 'none');
        });
    }

    function montarParametros() {
        var parametros = {
            pagina: estado.pagina,
            por_pagina: $porPagina.val(),
            ordenar: estado.ordenar,
            direcao: estado.direcao
        };

        $form.find('[data-rotulo-filtro]').each(function () {
            var $campo = $(this);
            var valor = $campo.hasClass('auditoria-data')
                ? Seletores.dataIso($campo)
                : String($campo.val() || '').trim();
            if (valor) {
                parametros[$campo.attr('name')] = valor;
            }
        });

        return parametros;
    }

    function mensagemDeErro(xhr) {
        if (xhr.status === 401) return 'Sua sessão expirou. Entre novamente para continuar.';
        if (xhr.status === 403) return 'Sem permissão para consultar a auditoria.';
        if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.mensagem) {
            return String(xhr.responseJSON.mensagem);
        }

        return MENSAGEM_ERRO_PADRAO;
    }

    function periodoValido() {
        var inicial = Seletores.dataIso($dataInicial);
        var final = Seletores.dataIso($dataFinal);

        return !inicial || !final || final >= inicial;
    }

    function carregarRegistros() {
        if (!urlConsulta) return;

        if (!periodoValido()) {
            exibirErro('A data final deve ser igual ou posterior à data inicial.');
            return;
        }

        if (requisicaoAtual) {
            requisicaoAtual.abort();
        }

        exibirErro('');
        exibirCarregando(true);

        requisicaoAtual = $.ajax({
            url: urlConsulta,
            type: 'GET',
            dataType: 'json',
            data: montarParametros()
        })
            .done(function (resposta) {
                if (!resposta || resposta.sucesso !== true) {
                    exibirErro(MENSAGEM_ERRO_PADRAO);
                    return;
                }

                estado.pagina = Number(resposta.paginacao && resposta.paginacao.pagina_atual) || 1;
                renderizarRegistros(resposta.registros);
                renderizarPaginacao(resposta.paginacao);
            })
            .fail(function (xhr, status) {
                if (status === 'abort') return;
                exibirErro(mensagemDeErro(xhr));
            })
            .always(function (_resposta, status) {
                if (status !== 'abort') {
                    exibirCarregando(false);
                }
            });
    }

    function aplicarFiltros() {
        estado.pagina = 1;
        renderizarChips();
        carregarRegistros();
    }

    function limparCampo($campo) {
        if ($campo.is('select')) {
            $campo.val('').trigger('change');
        } else if ($campo.hasClass('auditoria-data')) {
            Seletores.limparData($campo);
        } else {
            $campo.val('');
        }
    }

    $collapse.on('shown.bs.collapse hidden.bs.collapse', function (e) {
        var aberto = e.type === 'shown';
        var texto = aberto ? 'Recolher filtros' : 'Expandir filtros';
        $btnToggle.attr({ 'aria-expanded': aberto ? 'true' : 'false', 'aria-label': texto, title: texto });
        $btnToggle.find('i').toggleClass('mdi-chevron-up', aberto).toggleClass('mdi-chevron-down', !aberto);
    });

    $listaChips.on('click', '.auditoria-chip-remover', function () {
        var nome = $(this).data('campo-filtro');
        if (nome) {
            limparCampo($form.find('[name="' + nome + '"]'));
        }
        aplicarFiltros();
    });

    $('#auditoria-limpar').on('click', function () {
        $form.find('[data-rotulo-filtro]').each(function () {
            limparCampo($(this));
        });
        aplicarFiltros();
    });

    $form.on('submit', function (e) {
        e.preventDefault();
        aplicarFiltros();
    });

    $porPagina.on('change', function () {
        estado.pagina = 1;
        carregarRegistros();
    });

    $paginacao.on('click', 'button[data-pagina]', function () {
        estado.pagina = Number($(this).data('pagina')) || 1;
        carregarRegistros();
    });

    function alternarOrdenacao($th) {
        var coluna = $th.data('ordenar');

        if (estado.ordenar === coluna) {
            estado.direcao = estado.direcao === 'asc' ? 'desc' : 'asc';
        } else {
            estado.ordenar = coluna;
            estado.direcao = coluna === 'data' ? 'desc' : 'asc';
        }

        estado.pagina = 1;
        atualizarCabecalhosOrdenacao();
        carregarRegistros();
    }

    $cabecalhosOrdenaveis.on('click', function () {
        alternarOrdenacao($(this));
    });

    $cabecalhosOrdenaveis.on('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            alternarOrdenacao($(this));
        }
    });

    Seletores.iniciarSelect2($form.find('[data-seletor="select2"]'));
    Seletores.iniciarSelect2($form.find('[data-seletor="select2-livre"]'), {
        tags: true,
        maximumInputLength: 120,
        createTag: function (parametros) {
            var termo = String(parametros.term || '').trim();
            return termo ? { id: termo, text: termo, newTag: true } : null;
        }
    });
    Seletores.iniciarPeriodo($dataInicial, $dataFinal);

    atualizarCabecalhosOrdenacao();
    carregarRegistros();
});
