$(document).ready(function () {
    'use strict';

    var modalConvitesEl  = document.getElementById('modal-convites');
    var modalReenviarEl  = document.getElementById('modal-reenviar-convite');
    var urlConvites      = $('#modal-convites').data('url') || '';
    var urlBaseReenviar  = $('#modal-reenviar-convite').data('url-reenviar') || '';
    var filtroModal      = '';
    var timerBusca;
    var reenvioSucedeu   = false;

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function renderBadgeSituacao(status) {
        var config = {
            pendente:  { classe: 'bg-warning text-dark', label: 'Pendente'  },
            expirado:  { classe: 'bg-dark text-white',   label: 'Expirado'  },
            consumido: { classe: 'bg-success text-white', label: 'Concluído' }
        };
        var c = config[status] || { classe: 'bg-dark text-white', label: escapeHtml(status) };
        return '<span class="badge ' + c.classe + '">' + c.label + '</span>';
    }

    function formatarDataBr(dataStr) {
        if (!dataStr) return '—';
        var partes = String(dataStr).split(' ');
        if (partes.length < 2) return escapeHtml(dataStr);
        var d = partes[0].split('-');
        if (d.length < 3) return escapeHtml(dataStr);
        return d[2] + '/' + d[1] + '/' + d[0] + ' ' + partes[1].substring(0, 5);
    }

    function carregarConvites() {
        $('#carregando-convites-modal').removeClass('d-none');
        $('#container-tabela-convites-modal, #sem-convites-modal, #erro-convites-modal').addClass('d-none');
        $('#corpo-convites-modal').empty();

        $.ajax({
            url:      urlConvites,
            type:     'GET',
            data:     { situacao: filtroModal, pesquisa: $('#busca-convites-modal').val() || '', length: 50, start: 0 },
            dataType: 'json'
        }).done(function (resp) {
            var dados = resp.data || [];

            if (!dados.length) {
                $('#sem-convites-modal').removeClass('d-none');
                return;
            }

            var linhas = '';
            $.each(dados, function (i, row) {
                var email  = escapeHtml(row.email);
                var grupos = row.grupos && row.grupos.length
                    ? escapeHtml(row.grupos.join(', '))
                    : '<span class="text-muted">Nenhum</span>';
                var acao = row.pode_reenviar
                    ? '<button type="button" class="btn btn-sm btn-primary btn-icon-text btn-reenviar-modal"' +
                      ' data-convite-id="' + row.id + '"' +
                      ' data-email="' + email + '"' +
                      ' data-status="' + escapeHtml(row.status) + '"' +
                      ' data-em-intervalo="' + (row.em_intervalo ? '1' : '0') + '"' +
                      ' data-minutos-restantes="' + (row.minutos_restantes || 0) + '"' +
                      ' aria-label="Reenviar convite para ' + email + '">' +
                      '<i class="mdi mdi-email-send btn-icon-prepend" aria-hidden="true"></i>Reenviar</button>'
                    : '<span class="text-muted">—</span>';

                linhas += '<tr>' +
                    '<td><span class="text-truncate d-inline-block email-celula-modal" title="' + email + '">' + email + '</span></td>' +
                    '<td>' + grupos + '</td>' +
                    '<td class="text-center">' + renderBadgeSituacao(row.status) + '</td>' +
                    '<td>' + escapeHtml(formatarDataBr(row.emitido_em)) + '</td>' +
                    '<td>' + escapeHtml(formatarDataBr(row.expira_em)) + '</td>' +
                    '<td class="text-center">' + acao + '</td>' +
                    '</tr>';
            });

            $('#corpo-convites-modal').html(linhas);
            $('#container-tabela-convites-modal').removeClass('d-none');
        }).fail(function () {
            $('#erro-convites-modal').removeClass('d-none').text('Não foi possível carregar os convites.');
        }).always(function () {
            $('#carregando-convites-modal').addClass('d-none');
        });
    }

    if (modalConvitesEl) {
        modalConvitesEl.addEventListener('show.bs.modal', function () {
            filtroModal = '';
            $('#busca-convites-modal').val('');
            $('.btn-filtro-modal').removeClass('active');
            $('.btn-filtro-modal[data-situacao=""]').addClass('active');
            carregarConvites();
        });
    }

    $(document).on('input', '#busca-convites-modal', function () {
        clearTimeout(timerBusca);
        timerBusca = setTimeout(carregarConvites, 300);
    });

    $(document).on('click', '.btn-filtro-modal', function () {
        $('.btn-filtro-modal').removeClass('active');
        $(this).addClass('active');
        filtroModal = $(this).data('situacao') || '';
        carregarConvites();
    });

    $(document).on('click', '.btn-reenviar-modal', function () {
        var btn = $(this);

        if (Number(btn.data('em-intervalo')) === 1) {
            var minutos = btn.data('minutos-restantes') || 1;
            var aviso   = $('#aviso-intervalo-convites');
            aviso
                .removeClass('d-none')
                .text('Aguarde ' + minutos + ' min antes de reenviar novamente.');
            clearTimeout(window._timerAvisoIntervalo);
            window._timerAvisoIntervalo = setTimeout(function () {
                aviso.addClass('d-none');
            }, 4000);
            return;
        }

        $('#reenviar-email').text(btn.data('email'));
        $('#reenviar-situacao').html(renderBadgeSituacao(btn.data('status')));
        $('#alerta-reenviar-convite').addClass('d-none').text('');
        $('#btn-confirmar-reenvio')
            .prop('disabled', false)
            .data('convite-id', btn.data('convite-id'))
            .find('.spinner-border').addClass('d-none');

        bootstrap.Modal.getInstance(modalConvitesEl).hide();
        bootstrap.Modal.getOrCreateInstance(modalReenviarEl).show();
    });

    $('#btn-confirmar-reenvio').on('click', function () {
        var btn       = $(this);
        var conviteId = btn.data('convite-id');
        var alerta    = $('#alerta-reenviar-convite');

        btn.prop('disabled', true).find('.spinner-border').removeClass('d-none');
        alerta.removeClass('d-none alert-danger alert-success').addClass('alert-warning').text('Enviando...');

        $.ajax({
            url:      urlBaseReenviar.replace('999999999', conviteId),
            type:     'POST',
            dataType: 'json'
        }).done(function (resposta) {
            atualizarTokenCsrf(resposta);
            if (resposta.sucesso) {
                reenvioSucedeu = true;
                alerta
                    .removeClass('alert-warning alert-danger alert-success')
                    .addClass('alert-success')
                    .text(resposta.mensagem || 'Convite enviado com sucesso.');
                setTimeout(function () {
                    bootstrap.Modal.getOrCreateInstance(modalReenviarEl).hide();
                }, 3000);
                return;
            }
            alerta
                .removeClass('alert-warning alert-danger alert-success')
                .addClass('alert-danger')
                .text(resposta.mensagem || 'Não foi possível concluir o reenvio.');
        }).fail(function (xhr) {
            atualizarTokenCsrf(xhr.responseJSON || {});
            alerta
                .removeClass('alert-warning alert-success')
                .addClass('alert-danger')
                .text(
                    xhr.responseJSON && xhr.responseJSON.mensagem
                        ? xhr.responseJSON.mensagem
                        : 'Não foi possível concluir o reenvio.'
                );
        }).always(function () {
            btn.prop('disabled', false).find('.spinner-border').addClass('d-none');
        });
    });

    if (modalReenviarEl) {
        modalReenviarEl.addEventListener('hidden.bs.modal', function () {
            if (reenvioSucedeu) {
                reenvioSucedeu = false;
                bootstrap.Modal.getOrCreateInstance(modalConvitesEl).show();
            }
        });
    }

    function atualizarTokenCsrf(resposta) {
        if (!resposta || !resposta.csrf || !resposta.csrf.hash) return;
        $('meta[name="X-CSRF-TOKEN"]').attr('content', resposta.csrf.hash);
        $('input[name="' + resposta.csrf.nome + '"]')
            .val(resposta.csrf.hash)
            .prop('defaultValue', resposta.csrf.hash);
    }
});
