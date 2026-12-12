$(document).ready(function () {
    var $app = $('#auditoria-app');
    if (!$app.length) return;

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

    var badgesResultado = {
        concluida: 'badge-outline-success',
        sucesso: 'badge-outline-success',
        recusada: 'badge-outline-warning',
        aviso: 'badge-outline-warning',
        erro: 'badge-outline-danger',
        falha: 'badge-outline-danger'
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
            var chave = String(reg.resultado_tipo || reg.resultado || '').trim().toLowerCase();
            var classeBadge = badgesResultado[chave] || 'badge-outline-secondary';

            var $celData = $('<td>').addClass('auditoria-date-col')
                .append($('<span>').addClass('auditoria-date').text(reg.data || reg.ocorrido_em || '-'));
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

    function renderizarPaginacao(info) {
        var total = Number(info?.total_registros || 0);
        var atual = Math.max(1, Number(info?.pagina_atual || 1));
        var paginas = Math.max(1, Number(info?.total_paginas || 1));

        $faixa.text(
            total === 0
                ? 'Mostrando 0 de 0 registros'
                : 'Mostrando ' + (info.inicio || 1) + ' até ' + (info.fim || total) + ' de ' + total + ' registros'
        );

        $paginacao.empty();
        $paginacao.append(
            $('<li>').addClass('page-item' + (atual <= 1 ? ' disabled' : ''))
                .append($('<button>').attr({ type: 'button', disabled: atual <= 1 }).addClass('page-link').text('Anterior'))
        );

        for (var p = 1; p <= paginas; p++) {
            $paginacao.append(
                $('<li>').addClass('page-item' + (p === atual ? ' active' : ''))
                    .append($('<button>').attr({ type: 'button', 'aria-current': p === atual ? 'page' : null }).addClass('page-link').text(p))
            );
        }

        $paginacao.append(
            $('<li>').addClass('page-item' + (atual >= paginas ? ' disabled' : ''))
                .append($('<button>').attr({ type: 'button', disabled: atual >= paginas }).addClass('page-link').text('Próximo'))
        );
    }

    // Interface visual exposta para futura integração com o backend (PLAN-78).
    window.AuditoriaUI = {
        exibirCarregando: exibirCarregando,
        exibirErro: exibirErro,
        renderizarRegistros: renderizarRegistros,
        renderizarPaginacao: renderizarPaginacao,
        renderizarChips: renderizarChips
    };

    $collapse.on('shown.bs.collapse hidden.bs.collapse', function (e) {
        var aberto = e.type === 'shown';
        var texto = aberto ? 'Recolher filtros' : 'Expandir filtros';
        $btnToggle.attr({ 'aria-expanded': aberto ? 'true' : 'false', 'aria-label': texto, title: texto });
        $btnToggle.find('i').toggleClass('mdi-chevron-up', aberto).toggleClass('mdi-chevron-down', !aberto);
    });

    function limparCampo($campo) {
        if ($campo.is('select')) {
            $campo.prop('selectedIndex', 0).trigger('change');
        } else {
            $campo.val('');
        }
    }

    $listaChips.on('click', '.auditoria-chip-remover', function () {
        var nome = $(this).data('campo-filtro');
        if (nome) {
            limparCampo($form.find('[name="' + nome + '"]'));
        }
        renderizarChips();
    });

    $('#auditoria-limpar').on('click', function () {
        $form.find('[data-rotulo-filtro]').each(function () {
            limparCampo($(this));
        });
        renderizarChips();
    });

    $form.on('submit', function (e) {
        e.preventDefault();
        renderizarChips();
    });
});
