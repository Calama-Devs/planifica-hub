$(document).ready(function () {
    'use strict';

    var modalConvitesEl = document.getElementById('modal-convites');
    var modalReenviarEl = document.getElementById('modal-reenviar-convite');

    // Sem as janelas ou sem o DataTables carregado, a tela não tem lista de convites para controlar.
    if (!modalConvitesEl || !modalReenviarEl || !$.fn.dataTable) return;

    var $tabela         = $('#tabela-convites');
    var urlReenviar     = $(modalReenviarEl).data('url-reenviar');
    var tabelaConvites  = null;
    var conviteId       = null;
    var timerFechamento = null;
    var timerLiberacao  = null;
    var reenvioSucedeu  = false;

    // Escape de HTML do próprio DataTables.
    var escapar = $.fn.dataTable.render.text().display;

    // Espaçamento das células com utilitários do Bootstrap: menor em telas estreitas, normal a partir de 1200 px.
    var ESPACAMENTO_CELULA = 'px-2 px-xl-3';

    // Tempo em que a confirmação discreta do reenvio fica visível antes de a janela fechar.
    var TEMPO_CONFIRMACAO_MS = 1500;

    var SITUACOES = {
        pendente:  { classe: 'bg-warning text-dark',  rotulo: 'Pendente' },
        expirado:  { classe: 'bg-dark text-white',    rotulo: 'Expirado' },
        consumido: { classe: 'bg-success text-white', rotulo: 'Concluído' }
    };

    function renderSituacao(status) {
        var situacao = SITUACOES[status] || { classe: 'bg-dark text-white', rotulo: escapar(status) };
        return '<span class="badge ' + situacao.classe + '">' + situacao.rotulo + '</span>';
    }

    // O servidor envia "aaaa-mm-dd hh:mm:ss" já no horário de Porto Velho. Só o texto é reorganizado,
    // sem Date: assim o fuso do navegador não altera o horário exibido.
    function renderData(valor) {
        var partes = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/.exec(String(valor));
        return partes ? partes[3] + '/' + partes[2] + '/' + partes[1] + ' ' + partes[4] : '—';
    }

    // Mesmo texto da mensagem do servidor, em minutos inteiros: 5, 4, 3, 2 e 1 minuto.
    function textoEspera(milissegundos) {
        var minutos = Math.max(1, Math.ceil(milissegundos / 60000));
        return 'Este convite foi reenviado recentemente. Aguarde ' + minutos +
            (minutos === 1 ? ' minuto' : ' minutos') + ' para reenviar novamente.';
    }

    function renderAcao(row) {
        if (!row.pode_reenviar) {
            return '<span class="text-muted">—</span>';
        }

        var email = escapar(row.email);
        // data-bs-toggle abre a janela de reenvio pelo próprio Bootstrap, que fecha a lista antes.
        var botao = '<button type="button" class="btn btn-sm btn-primary btn-icon-text"' +
            ' data-bs-toggle="modal" data-bs-target="#modal-reenviar-convite"' +
            ' data-convite-id="' + row.id + '" data-email="' + email + '" data-status="' + escapar(row.status) + '"' +
            ' aria-label="Reenviar convite para ' + email + '"' + (row.em_intervalo ? ' disabled' : '') + '>' +
            '<i class="mdi mdi-email-send btn-icon-prepend" aria-hidden="true"></i>Reenviar</button>';

        if (!row.em_intervalo) {
            return botao;
        }

        // Botão desativado não recebe o mouse; o tooltip fica no elemento que o envolve.
        return '<span class="d-inline-block espera-reenvio" tabindex="0"' +
            ' data-liberado-em="' + (Date.now() + row.segundos_restantes * 1000) + '">' + botao + '</span>';
    }

    // Quando a espera mais curta termina, a lista é recarregada e o servidor libera o botão.
    function agendarLiberacao() {
        clearTimeout(timerLiberacao);

        var esperas = this.api().rows().data().toArray()
            .filter(function (convite) { return convite.em_intervalo; })
            .map(function (convite) { return convite.segundos_restantes; });

        if (!esperas.length) return;

        timerLiberacao = setTimeout(function () {
            $tabela.find('.espera-reenvio').each(function () {
                var tooltip = bootstrap.Tooltip.getInstance(this);
                if (tooltip) tooltip.dispose();
            });
            tabelaConvites.ajax.reload(null, false);
        }, (Math.min.apply(null, esperas) + 1) * 1000);
    }

    // Um único tooltip delegado atende todos os botões em espera, inclusive os criados a cada página.
    // O texto é calculado a cada abertura; dentro da janela, ele aparece na frente dela.
    // Fica na tabela, e não na janela: o Bootstrap aceita um só componente por elemento.
    new bootstrap.Tooltip($tabela[0], {
        selector: '.espera-reenvio',
        container: modalConvitesEl,
        title: function (elemento) {
            return textoEspera(Number(elemento.dataset.liberadoEm) - Date.now());
        }
    });

    function iniciarTabela() {
        var $alertaErro = $('#erro-convites-modal');
        var requisicaoListagem;

        // Resposta inválida não é processada pelo DataTables; o alerta abaixo informa a falha.
        $tabela.on('xhr.dt', function (evento, configuracao, dados) {
            return dados === null;
        });

        tabelaConvites = $tabela.DataTable({
            serverSide: true,
            processing: true,
            searchDelay: 400,
            ordering: false,
            autoWidth: false,
            pageLength: 10,
            lengthMenu: [10, 25, 50, 100],
            // Layout padrão do DataTables com Bootstrap, com g-0 nas linhas: sem margens negativas,
            // não há rolagem lateral dentro da janela.
            dom: "<'row g-0'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>>" +
                "<'row g-0'<'col-sm-12'tr>>" +
                "<'row g-0'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
            ajax: {
                url: $tabela.data('url'),
                data: function (d) {
                    d.situacao = $('input[name="filtro-situacao-convite"]:checked').val();
                },
                beforeSend: function (requisicao) {
                    requisicaoListagem = requisicao;
                },
                complete: function (requisicao, situacao) {
                    if (requisicao !== requisicaoListagem) return;

                    if (situacao === 'success' || situacao === 'nocontent' || situacao === 'notmodified') {
                        $alertaErro.addClass('d-none');
                        return;
                    }

                    $('#mensagem-erro-convites').text(
                        requisicao.responseJSON?.mensagem || 'Não foi possível carregar os convites. Tente novamente.'
                    );
                    $alertaErro.removeClass('d-none');
                }
            },
            columns: [
                {
                    data: 'email',
                    className: ESPACAMENTO_CELULA,
                    render: function (data) {
                        var email = escapar(data);
                        return '<span class="text-truncate d-inline-block email-celula-modal" title="' + email + '">' +
                            email + '</span>';
                    }
                },
                {
                    data: 'grupos',
                    className: ESPACAMENTO_CELULA,
                    render: function (data) {
                        return data.length ? escapar(data.join(', ')) : '<span class="text-muted">Nenhum</span>';
                    }
                },
                { data: 'status', className: 'text-center ' + ESPACAMENTO_CELULA, render: renderSituacao },
                { data: 'emitido_em', className: ESPACAMENTO_CELULA, render: renderData },
                { data: 'expira_em', className: ESPACAMENTO_CELULA, render: renderData },
                {
                    data: null,
                    className: 'text-center text-nowrap ' + ESPACAMENTO_CELULA,
                    render: function (data, type, row) {
                        return renderAcao(row);
                    }
                }
            ],
            drawCallback: agendarLiberacao,
            language: {
                url: $tabela.data('traducao'),
                searchPlaceholder: 'Buscar por e-mail...',
                emptyTable: 'Nenhum convite encontrado.',
                zeroRecords: 'Nenhum convite encontrado para a busca informada.'
            }
        });

        $('#btn-tentar-novamente-convites').on('click', function () {
            $alertaErro.addClass('d-none');
            tabelaConvites.ajax.reload(null, false);
        });
    }

    // Cada abertura da lista começa em "Todos", sem busca e com os dados atualizados.
    modalConvitesEl.addEventListener('show.bs.modal', function () {
        $('#filtro-convite-todos').prop('checked', true);

        if (tabelaConvites) {
            tabelaConvites.search('').ajax.reload();
        }
    });

    // A tabela é criada com a janela visível, para o DataTables calcular as colunas corretamente.
    modalConvitesEl.addEventListener('shown.bs.modal', function () {
        if (tabelaConvites) {
            tabelaConvites.columns.adjust();
            return;
        }

        iniciarTabela();
    });

    modalConvitesEl.addEventListener('hide.bs.modal', function () {
        clearTimeout(timerLiberacao);
    });

    $(modalConvitesEl).on('change', 'input[name="filtro-situacao-convite"]', function () {
        tabelaConvites.ajax.reload();
    });

    // O Bootstrap informa em relatedTarget qual botão "Reenviar" abriu a janela.
    modalReenviarEl.addEventListener('show.bs.modal', function (evento) {
        var $botao = $(evento.relatedTarget);

        conviteId = $botao.data('convite-id');
        $('#reenviar-email').text($botao.data('email'));
        $('#reenviar-situacao').html(renderSituacao($botao.data('status')));
        $('#alerta-reenviar-convite, #confirmacao-reenvio-convite').addClass('d-none');
        $('#btn-confirmar-reenvio').prop('disabled', false);
    });

    // A lista só volta, atualizada, depois de um reenvio concluído; cancelar apenas fecha a janela.
    modalReenviarEl.addEventListener('hidden.bs.modal', function () {
        clearTimeout(timerFechamento);
        if (reenvioSucedeu) {
            reenvioSucedeu = false;
            bootstrap.Modal.getOrCreateInstance(modalConvitesEl).show();
        }
    });

    $('#btn-confirmar-reenvio').on('click', function () {
        var $botao  = $(this);
        var $alerta = $('#alerta-reenviar-convite');
        var enviado = false;

        function exibirErro(mensagem) {
            $alerta.text(mensagem || 'O convite não foi enviado. Tente novamente.').removeClass('d-none');
        }

        $botao.prop('disabled', true).find('.spinner-border').removeClass('d-none');
        $alerta.addClass('d-none');

        $.post(urlReenviar.replace('999999999', encodeURIComponent(conviteId)), null, null, 'json')
            .done(function (resposta) {
                atualizarTokenCsrf(resposta);

                if (!resposta.sucesso) {
                    exibirErro(resposta.mensagem);
                    return;
                }

                enviado        = true;
                reenvioSucedeu = true;
                $('#confirmacao-reenvio-convite').removeClass('d-none');
                timerFechamento = setTimeout(function () {
                    bootstrap.Modal.getInstance(modalReenviarEl).hide();
                }, TEMPO_CONFIRMACAO_MS);
            })
            .fail(function (xhr) {
                atualizarTokenCsrf(xhr.responseJSON);
                exibirErro(xhr.responseJSON?.mensagem);
            })
            .always(function () {
                $botao.find('.spinner-border').addClass('d-none');
                // Após o sucesso, o botão continua desativado até a janela fechar: evita um segundo envio.
                $botao.prop('disabled', enviado);
            });
    });

    // O custom.js envia o token da meta tag em todo AJAX; aqui ele é atualizado após cada regeneração.
    function atualizarTokenCsrf(resposta) {
        if (!resposta?.csrf?.hash) return;
        $('meta[name="X-CSRF-TOKEN"]').attr('content', resposta.csrf.hash);
        $('input[name="' + resposta.csrf.nome + '"]').val(resposta.csrf.hash).prop('defaultValue', resposta.csrf.hash);
    }
});
