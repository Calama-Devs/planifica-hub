/* Permissões dos usuários (admin/permissoes-v2): visão por usuário e visão por grupo. */
$(document).ready(function () {
    'use strict';

    var $configuracao = $('#configuracao-permissoes');

    if (!$configuracao.length || !$.fn.DataTable) {
        return;
    }

    var MARCADOR = $configuracao.attr('data-marcador');
    var urls = {
        grupos: $configuracao.attr('data-url-grupos'),
        permissoes: $configuracao.attr('data-url-permissoes'),
        usuarios: $configuracao.attr('data-url-usuarios'),
        poderes: $configuracao.attr('data-url-poderes'),
        alterarGrupos: $configuracao.attr('data-url-alterar-grupos'),
        alterarPermissoes: $configuracao.attr('data-url-alterar-permissoes')
    };

    // Estado carregado dos quatro GETs; toda alteração recarrega tudo do servidor.
    var estado = {
        grupos: {},
        permissoes: {},
        usuarios: [],
        usuariosPorId: {},
        poderes: { grupos_alterar: [], permissoes_alterar: [], operador_id: 0, pode_remover_grupo_gerenciado: false }
    };
    // Cada aba guarda a própria seleção: id do usuário (visão por usuário) e chave do grupo (visão por grupo).
    var selecionados = { usuarios: null, grupos: null };
    var acaoPendente = null;
    var enviandoConfirmacao = false;
    var temporizadorSucesso = null;

    var $campoSenha = $('#admin-password-confirm');
    var $campoUsuario = $('#campo-usuario-acesso');
    var $campoItem = $('#campo-item-acesso');

    // ---------------------------------------------------------------------------------------------
    // Utilitários

    function contem(lista, valor) {
        return $.inArray(valor, lista || []) !== -1;
    }

    // Grupos sem permissões chegam como [] e os demais como objeto { permissao: descricao }.
    function chavesDe(objeto) {
        return Array.isArray(objeto) ? [] : Object.keys(objeto || {});
    }

    function nomeDoUsuario(usuario) {
        return usuario.nome_completo || usuario.username || ('Conta #' + usuario.id);
    }

    function tituloDoGrupo(grupo) {
        return estado.grupos[grupo] ? estado.grupos[grupo].title : grupo;
    }

    function permissoesDoGrupo(grupo) {
        return chavesDe(estado.grupos[grupo] ? estado.grupos[grupo].permissoes : []);
    }

    function semItem(lista, item) {
        return $.grep(lista || [], function (valor) {
            return valor !== item;
        });
    }

    function initTooltips(contexto) {
        $(contexto || document).find('[data-bs-toggle="tooltip"]').each(function () {
            var atual = bootstrap.Tooltip.getInstance(this);
            if (atual) {
                atual.dispose();
            }
            if (this.getAttribute('title')) {
                new bootstrap.Tooltip(this, { container: 'body' });
            }
        });
    }

    function fecharModalPorId(modalId) {
        var modal = bootstrap.Modal.getInstance(document.getElementById(modalId));
        if (modal) {
            modal.hide();
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Regras de habilitação (as mesmas nas duas visões; o servidor continua sendo a barreira final)

    /** Permissões herdadas: { permissao: [grupos que a concedem] }. */
    function herdadasDoUsuario(usuario) {
        var mapa = {};

        $.each(usuario.grupos || [], function (_, grupo) {
            $.each(permissoesDoGrupo(grupo), function (_, permissao) {
                mapa[permissao] = mapa[permissao] || [];
                mapa[permissao].push(grupo);
            });
        });

        return mapa;
    }

    function motivoBloqueioDoUsuario(usuario) {
        if (Number(usuario.id) === Number(estado.poderes.operador_id)) {
            return 'Você não pode alterar os próprios grupos e permissões.';
        }

        if (contem(usuario.grupos, 'superadmin')) {
            return 'As contas do Superadministrador não podem ser alteradas.';
        }

        return null;
    }

    function motivoBloqueioDoGrupo(usuario, grupo) {
        return motivoBloqueioDoUsuario(usuario)
            || (contem(estado.poderes.grupos_alterar, grupo) ? null : 'Você não gerencia este grupo.');
    }

    function motivoBloqueioDaRetirada(usuario, grupo) {
        var bloqueio = motivoBloqueioDoGrupo(usuario, grupo);

        if (bloqueio) {
            return bloqueio;
        }

        if (contem(usuario.permissoes_avulsas, 'gerenciar.' + grupo) && !estado.poderes.pode_remover_grupo_gerenciado) {
            return 'Somente administradores retiram do grupo quem o gerencia.';
        }

        return null;
    }

    function motivoBloqueioDaAvulsa(usuario, permissao) {
        return motivoBloqueioDoUsuario(usuario)
            || (contem(estado.poderes.permissoes_alterar, permissao) ? null : 'Você não pode alterar esta permissão.');
    }

    function gruposAdicionaveis(usuario) {
        if (motivoBloqueioDoUsuario(usuario)) {
            return [];
        }

        return $.grep(estado.poderes.grupos_alterar, function (grupo) {
            return !contem(usuario.grupos, grupo);
        });
    }

    /** Avulsas que o operador pode conceder ao usuário, opcionalmente restritas às permissões de um grupo. */
    function avulsasAdicionaveis(usuario, restritasA) {
        if (motivoBloqueioDoUsuario(usuario)) {
            return [];
        }

        var herdadas = herdadasDoUsuario(usuario);

        return $.grep(estado.poderes.permissoes_alterar, function (permissao) {
            return !herdadas[permissao]
                && !contem(usuario.permissoes_avulsas, permissao)
                && (!restritasA || contem(restritasA, permissao));
        });
    }

    function candidatosAMembro(grupo) {
        return $.grep(estado.usuarios, function (usuario) {
            return !motivoBloqueioDoGrupo(usuario, grupo) && !contem(usuario.grupos, grupo);
        });
    }

    function candidatosAAvulsaDoGrupo(grupo) {
        var permissoes = permissoesDoGrupo(grupo);

        return $.grep(estado.usuarios, function (usuario) {
            return !contem(usuario.grupos, grupo) && avulsasAdicionaveis(usuario, permissoes).length > 0;
        });
    }

    function gruposGerenciados() {
        return $.grep(estado.poderes.grupos_alterar, function (grupo) {
            return Object.prototype.hasOwnProperty.call(estado.grupos, grupo);
        });
    }

    // ---------------------------------------------------------------------------------------------
    // Componentes (padrão: docs/padroes/componentes-de-tela.md)

    /** Botão de ação da linha; sem permissão, fica desabilitado com o motivo no tooltip. */
    function botaoAcao(titulo, cor, icone, ariaLabel, atributos, motivoBloqueio) {
        var $botao = $('<button type="button" class="btn btn-icon">')
            .addClass('btn-inverse-' + cor + ' button-trans-' + cor)
            .attr('aria-label', ariaLabel)
            .attr(atributos || {})
            .append($('<i aria-hidden="true">').addClass('mdi ' + icone));

        if (motivoBloqueio) {
            $botao.prop('disabled', true).attr('aria-disabled', 'true');

            return $('<span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip">')
                .attr('title', motivoBloqueio)
                .append($botao);
        }

        return $botao.attr({ 'data-bs-toggle': 'tooltip', title: titulo });
    }

    function grupoDeBotoes() {
        return $('<div class="d-flex align-items-center justify-content-center">').append($.makeArray(arguments));
    }

    function celulaPermissao(permissao) {
        return $('<td>')
            .append($('<span class="d-block">').text(estado.permissoes[permissao] || permissao))
            .append($('<small class="text-muted codigo-permissao">').text(permissao));
    }

    function celulaUsuario(usuario) {
        return $('<td>')
            .append($('<span class="fw-medium d-block">').text(nomeDoUsuario(usuario)))
            .append($('<small class="text-muted">').text(usuario.username || ''));
    }

    function seloGrupo(grupo) {
        return $('<span class="badge bg-light text-dark me-1">').text(tituloDoGrupo(grupo));
    }

    function seloTravado(texto, motivo) {
        return $('<span class="badge badge-opcao-protegida" tabindex="0" data-bs-toggle="tooltip">')
            .attr('title', motivo)
            .append($('<i class="mdi mdi-lock-outline me-1" aria-hidden="true">'), $('<span>').text(texto));
    }

    function linhaVazia(colunas, texto) {
        return $('<tr>').append($('<td class="text-muted small">').attr('colspan', colunas).text(texto));
    }

    function preencherTabela(seletor, linhas, colunas, textoVazio) {
        var $corpo = $(seletor).empty();
        $corpo.append(linhas.length ? linhas : linhaVazia(colunas, textoVazio));
    }

    /** Habilita o botão do cabeçalho do card ou o desabilita com o motivo no tooltip do invólucro. */
    function definirBotaoCabecalho($detalhe, acao, motivoBloqueio) {
        var $botao = $detalhe.find('[data-acao="' + acao + '"]').filter('.btn-icon-text');
        $botao.prop('disabled', !!motivoBloqueio).attr('aria-disabled', motivoBloqueio ? 'true' : null);
        $botao.closest('.dica-acao').attr('title', motivoBloqueio || '');
    }

    // ---------------------------------------------------------------------------------------------
    // Alertas e CSRF

    // O token CSRF é regenerado a cada POST: a meta tag e os campos ocultos precisam do valor novo.
    function atualizarCsrf(resposta) {
        var csrf = resposta && resposta.csrf ? resposta.csrf : null;
        var hash = csrf && csrf.hash ? csrf.hash : (resposta ? resposta.csrf_hash : null);

        if (!hash) {
            return;
        }

        $('meta[name="X-CSRF-TOKEN"]').attr('content', hash);

        if (csrf && csrf.nome) {
            $('input[name="' + csrf.nome + '"]').val(hash).prop('defaultValue', hash);
        }
    }

    function exibirSucesso(mensagem) {
        var $alerta = $('#alerta-sucesso-permissoes');

        clearTimeout(temporizadorSucesso);
        $alerta.removeClass('d-none').text(mensagem);
        temporizadorSucesso = setTimeout(function () {
            $alerta.addClass('d-none').text('');
        }, 5000);
    }

    function exibirDescartadas(mensagem, descartadas) {
        var $lista = $('#lista-aviso-permissoes').empty();

        $.each(descartadas, function (permissao, grupo) {
            $lista.append($('<li>').text(
                (estado.permissoes[permissao] || permissao) + ' (' + permissao + '): já concedida pelo grupo ' + tituloDoGrupo(grupo)
            ));
        });

        $('#mensagem-aviso-permissoes').text(mensagem);
        $('#alerta-aviso-permissoes').removeClass('d-none');
    }

    function exibirErroPagina(mensagem) {
        $('#mensagem-erro-permissoes').text(mensagem);
        $('#alerta-erro-permissoes').removeClass('d-none');
    }

    /** Traduz a falha em mensagem; devolve null quando a página vai ser redirecionada. */
    function mensagemDaFalha(requisicao, situacao) {
        var resposta = requisicao.responseJSON;
        atualizarCsrf(resposta);

        // Sessão encerrada: o servidor indica o destino; sem JSON, a página protegida leva ao login.
        if (resposta && resposta.redirecionamento) {
            window.location.assign(resposta.redirecionamento);
            return null;
        }

        if (requisicao.status === 401 || situacao === 'parsererror') {
            window.location.reload();
            return null;
        }

        if (requisicao.status === 403 && !resposta) {
            return 'Sua sessão de segurança expirou. Recarregue a página e tente novamente.';
        }

        return resposta && resposta.mensagem
            ? resposta.mensagem
            : 'Não foi possível concluir. Recarregue a página e tente novamente.';
    }

    // ---------------------------------------------------------------------------------------------
    // Listagens (DataTables com os dados já carregados)

    $.fn.dataTable.ext.errMode = 'none';

    function linguagem(searchPlaceholder, emptyTable) {
        return {
            url: $configuracao.attr('data-traducao'),
            searchPlaceholder: searchPlaceholder,
            emptyTable: emptyTable,
            zeroRecords: 'Nenhum resultado para a busca informada.'
        };
    }

    /** Coluna montada com elementos (dados do servidor só com .text()); o render serve à busca. */
    function coluna(classe, textoBusca, montar) {
        return {
            data: null,
            className: classe,
            render: function (_, tipo, linha) {
                return tipo === 'display' ? '' : textoBusca(linha);
            },
            createdCell: function (td, _, linha) {
                $(td).empty().append(montar(linha));
            }
        };
    }

    function textoVazio() {
        return '';
    }

    var tabelas = {};

    tabelas.grupos = $('#tabela-grupos').DataTable({
        data: [],
        ordering: false,
        autoWidth: false,
        lengthMenu: [10, 25, 50, 100],
        language: linguagem('Nome do grupo...', 'Você não gerencia nenhum grupo.'),
        columns: [
            coluna('coluna-grupo', function (linha) {
                return linha.titulo + ' ' + linha.grupo;
            }, function (linha) {
                return [
                    $('<span class="fw-medium d-block">').text(linha.titulo),
                    $('<small class="text-muted">').text(linha.grupo)
                ];
            }),
            coluna('coluna-descricao', function (linha) {
                return linha.descricao;
            }, function (linha) {
                return linha.descricao
                    ? $('<span>').text(linha.descricao)
                    : $('<span class="text-muted">').text('—');
            }),
            coluna('text-center coluna-contagem', textoVazio, function (linha) {
                return $('<span>').text(linha.membros);
            }),
            coluna('text-center coluna-contagem', textoVazio, function (linha) {
                return $('<span>').text(linha.comAvulsas);
            }),
            coluna('text-center coluna-acoes', textoVazio, function (linha) {
                return grupoDeBotoes(botaoAcao(
                    'Gerenciar grupo', 'info', 'mdi-account-group',
                    'Gerenciar o grupo ' + linha.titulo,
                    { 'data-selecionar': linha.grupo }
                ));
            })
        ],
        drawCallback: function () {
            initTooltips('#tabela-grupos');
        }
    });

    tabelas.usuarios = $('#tabela-usuarios').DataTable({
        data: [],
        ordering: false,
        autoWidth: false,
        lengthMenu: [10, 25, 50, 100],
        language: linguagem('Nome ou usuário...', 'Nenhum usuário encontrado.'),
        columns: [
            coluna('coluna-nome', nomeDoUsuario, function (usuario) {
                var nome = nomeDoUsuario(usuario);
                return $('<span class="fw-medium text-truncate d-inline-block texto-celula">').attr('title', nome).text(nome);
            }),
            coluna('coluna-usuario', function (usuario) {
                return usuario.username || '';
            }, function (usuario) {
                return $('<span class="text-muted">').text(usuario.username || '—');
            }),
            coluna('coluna-grupos', function (usuario) {
                return $.map(usuario.grupos || [], tituloDoGrupo).join(' ');
            }, function (usuario) {
                return (usuario.grupos || []).length
                    ? $.map(usuario.grupos, seloGrupo)
                    : $('<span class="text-muted small">').text('Nenhum');
            }),
            coluna('text-center coluna-contagem', textoVazio, function (usuario) {
                var total = (usuario.permissoes_avulsas || []).length;
                return total
                    ? $('<span>').text(total)
                    : $('<span class="text-muted small">').text('Nenhuma');
            }),
            coluna('text-center coluna-situacao', textoVazio, function (usuario) {
                var ativo = Number(usuario.active) === 1;
                return $('<span class="small fw-medium">')
                    .addClass(ativo ? 'text-success' : 'text-danger')
                    .append($('<i class="mdi mdi-circle me-1 indicador-situacao" aria-hidden="true">'))
                    .append(document.createTextNode(ativo ? 'Ativo' : 'Inativo'));
            }),
            coluna('text-center coluna-acoes', textoVazio, function (usuario) {
                return grupoDeBotoes(botaoAcao(
                    'Gerenciar grupos e permissões', 'info', 'mdi-account-key',
                    'Gerenciar grupos e permissões de ' + nomeDoUsuario(usuario),
                    { 'data-selecionar': usuario.id }
                ));
            })
        ],
        drawCallback: function () {
            initTooltips('#tabela-usuarios');
        }
    });

    function linhasDeGrupos() {
        return $.map(gruposGerenciados(), function (grupo) {
            var usuarios = estado.grupos[grupo].usuarios || [];
            var membros = $.grep(usuarios, function (entrada) {
                return entrada.no_grupo;
            }).length;

            return {
                grupo: grupo,
                titulo: tituloDoGrupo(grupo),
                descricao: estado.grupos[grupo].description || '',
                membros: membros,
                comAvulsas: usuarios.length - membros
            };
        });
    }

    function recarregarTabela(tabela, linhas) {
        var pagina = tabela.page();
        tabela.clear().rows.add(linhas).draw(false);
        tabela.page(pagina).draw(false);
    }

    function atualizarListagens() {
        recarregarTabela(tabelas.usuarios, estado.usuarios);
        recarregarTabela(tabelas.grupos, linhasDeGrupos());
    }

    // ---------------------------------------------------------------------------------------------
    // Detalhe do usuário

    function renderizarDetalheUsuario() {
        var usuario = selecionados.usuarios !== null ? estado.usuariosPorId[selecionados.usuarios] : null;
        var $detalhe = $('#detalhe-usuario');

        if (!usuario) {
            $detalhe.addClass('d-none');
            return;
        }

        var bloqueio = motivoBloqueioDoUsuario(usuario);
        var herdadas = herdadasDoUsuario(usuario);

        $('#detalhe-usuario-nome').text(nomeDoUsuario(usuario));
        $('#detalhe-usuario-login').text(usuario.username || '');
        $('#detalhe-usuario-bloqueio').toggleClass('d-none', !bloqueio);
        $('#detalhe-usuario-bloqueio-texto').text(bloqueio || '');

        preencherTabela('#tabela-grupos-do-usuario', $.map(usuario.grupos || [], function (grupo) {
            return $('<tr>')
                .append($('<td>').append(
                    $('<span class="fw-medium d-block">').text(tituloDoGrupo(grupo)),
                    $('<small class="text-muted">').text(grupo)
                ))
                .append($('<td class="text-center">').append(grupoDeBotoes(botaoAcao(
                    'Retirar do grupo', 'danger', 'mdi-account-minus',
                    'Retirar ' + nomeDoUsuario(usuario) + ' do grupo ' + tituloDoGrupo(grupo),
                    { 'data-acao': 'retirar-grupo', 'data-usuario-id': usuario.id, 'data-grupo': grupo },
                    motivoBloqueioDaRetirada(usuario, grupo)
                ))));
        }), 2, 'O usuário não pertence a nenhum grupo.');

        preencherTabela('#tabela-avulsas-do-usuario', $.map(usuario.permissoes_avulsas || [], function (permissao) {
            return $('<tr>')
                .append(celulaPermissao(permissao))
                .append($('<td class="text-center">').append(grupoDeBotoes(botaoAcao(
                    'Remover permissão', 'danger', 'mdi-delete-outline',
                    'Remover a permissão ' + permissao + ' de ' + nomeDoUsuario(usuario),
                    { 'data-acao': 'remover-avulsa', 'data-usuario-id': usuario.id, 'data-permissao': permissao },
                    motivoBloqueioDaAvulsa(usuario, permissao)
                ))));
        }), 2, 'O usuário não tem permissões avulsas.');

        preencherTabela('#tabela-herdadas-do-usuario', $.map(Object.keys(herdadas).sort(), function (permissao) {
            var grupos = herdadas[permissao];
            return $('<tr>')
                .append(celulaPermissao(permissao))
                .append($('<td>').append($.map(grupos, seloGrupo)))
                .append($('<td class="text-center">').append(seloTravado(
                    'Herdada',
                    'Concedida pelo grupo ' + $.map(grupos, tituloDoGrupo).join(', ') + '; não pode ser removida individualmente.'
                )));
        }), 3, 'Os grupos do usuário não concedem permissões.');

        definirBotaoCabecalho($detalhe, 'adicionar-grupo', gruposAdicionaveis(usuario).length
            ? null : (bloqueio || 'Não há grupos que você possa adicionar.'));
        definirBotaoCabecalho($detalhe, 'adicionar-avulsa', avulsasAdicionaveis(usuario).length
            ? null : (bloqueio || 'Não há permissões que você possa conceder.'));

        $detalhe.removeClass('d-none');
        initTooltips($detalhe);
    }

    // ---------------------------------------------------------------------------------------------
    // Detalhe do grupo

    function renderizarDetalheGrupo() {
        var grupo = selecionados.grupos;
        var $detalhe = $('#detalhe-grupo');

        if (grupo === null || !contem(gruposGerenciados(), grupo)) {
            $detalhe.addClass('d-none');
            return;
        }

        var dados = estado.grupos[grupo];
        var permissoes = permissoesDoGrupo(grupo);
        var membros = [];
        var avulsas = [];

        $.each(dados.usuarios || [], function (_, entrada) {
            var usuario = estado.usuariosPorId[entrada.id];

            if (!usuario) {
                return;
            }

            if (entrada.no_grupo) {
                membros.push(usuario);
                return;
            }

            $.each(usuario.permissoes_avulsas || [], function (_, permissao) {
                if (contem(permissoes, permissao)) {
                    avulsas.push({ usuario: usuario, permissao: permissao });
                }
            });
        });

        $('#detalhe-grupo-titulo').text(dados.title);
        $('#detalhe-grupo-descricao').text(dados.description || '');

        preencherTabela('#tabela-membros-do-grupo', $.map(membros, function (usuario) {
            return $('<tr>')
                .append(celulaUsuario(usuario))
                .append($('<td class="text-center">').append(grupoDeBotoes(botaoAcao(
                    'Retirar do grupo', 'danger', 'mdi-account-minus',
                    'Retirar ' + nomeDoUsuario(usuario) + ' do grupo ' + dados.title,
                    { 'data-acao': 'retirar-grupo', 'data-usuario-id': usuario.id, 'data-grupo': grupo },
                    motivoBloqueioDaRetirada(usuario, grupo)
                ))));
        }), 2, 'O grupo não tem membros.');

        preencherTabela('#tabela-avulsas-do-grupo', $.map(avulsas, function (item) {
            return $('<tr>')
                .append(celulaUsuario(item.usuario))
                .append(celulaPermissao(item.permissao))
                .append($('<td class="text-center">').append(grupoDeBotoes(botaoAcao(
                    'Remover permissão', 'danger', 'mdi-delete-outline',
                    'Remover a permissão ' + item.permissao + ' de ' + nomeDoUsuario(item.usuario),
                    { 'data-acao': 'remover-avulsa', 'data-usuario-id': item.usuario.id, 'data-permissao': item.permissao },
                    motivoBloqueioDaAvulsa(item.usuario, item.permissao)
                ))));
        }), 3, 'Nenhum usuário fora do grupo tem permissões dele.');

        preencherTabela('#tabela-permissoes-do-grupo', $.map(permissoes, function (permissao) {
            return $('<tr>').append(celulaPermissao(permissao));
        }), 1, 'Este grupo ainda não tem permissões.');

        definirBotaoCabecalho($detalhe, 'incluir-membro', candidatosAMembro(grupo).length
            ? null : 'Não há usuários que você possa incluir.');
        definirBotaoCabecalho($detalhe, 'adicionar-avulsa', candidatosAAvulsaDoGrupo(grupo).length
            ? null : 'Não há permissões deste grupo que você possa conceder.');

        $detalhe.removeClass('d-none');
        initTooltips($detalhe);
    }

    function renderizarDetalhes() {
        renderizarDetalheUsuario();
        renderizarDetalheGrupo();
    }

    // ---------------------------------------------------------------------------------------------
    // Carga dos dados

    function obterJSON(url) {
        return $.ajax({ url: url, type: 'GET', dataType: 'json', cache: false });
    }

    function carregarDados() {
        return $.when(
            obterJSON(urls.grupos),
            obterJSON(urls.permissoes),
            obterJSON(urls.usuarios),
            obterJSON(urls.poderes)
        ).done(function (rGrupos, rPermissoes, rUsuarios, rPoderes) {
            var respostas = [rGrupos[0], rPermissoes[0], rUsuarios[0], rPoderes[0]];
            var falhou = $.grep(respostas, function (resposta) {
                return !resposta || resposta.sucesso !== true;
            }).length > 0;

            if (falhou) {
                exibirErroPagina('Não foi possível carregar os grupos e permissões. Tente novamente.');
                return;
            }

            estado.grupos = rGrupos[0].grupos || {};
            estado.permissoes = Array.isArray(rPermissoes[0].permissoes) ? {} : (rPermissoes[0].permissoes || {});
            estado.usuarios = rUsuarios[0].usuarios || [];
            estado.poderes = rPoderes[0];
            estado.usuariosPorId = {};
            $.each(estado.usuarios, function (_, usuario) {
                estado.usuariosPorId[usuario.id] = usuario;
            });

            $('#alerta-erro-permissoes').addClass('d-none');
            atualizarListagens();
            renderizarDetalhes();
        }).fail(function (requisicao, situacao) {
            var mensagem = mensagemDaFalha(requisicao, situacao);

            if (mensagem !== null) {
                exibirErroPagina(mensagem);
            }
        });
    }

    // ---------------------------------------------------------------------------------------------
    // Ações: as duas visões montam a mesma requisição (lista final completa de um usuário)

    function requisicaoDeGrupos(usuario, grupos) {
        return { url: urls.alterarGrupos.replace(MARCADOR, usuario.id), dados: { grupos: grupos } };
    }

    function requisicaoDeAvulsas(usuario, permissoes) {
        return { url: urls.alterarPermissoes.replace(MARCADOR, usuario.id), dados: { permissoes: permissoes } };
    }

    function opcoesDeUsuarios(usuarios) {
        return $.map(usuarios, function (usuario) {
            return { valor: String(usuario.id), texto: nomeDoUsuario(usuario) + (usuario.username ? ' (' + usuario.username + ')' : '') };
        });
    }

    function opcoesDeGrupos(grupos) {
        return $.map(grupos, function (grupo) {
            return { valor: grupo, texto: tituloDoGrupo(grupo) };
        });
    }

    function opcoesDePermissoes(permissoes) {
        return $.map(permissoes, function (permissao) {
            return { valor: permissao, texto: (estado.permissoes[permissao] || permissao) + ' (' + permissao + ')' };
        });
    }

    function preencherSelect($select, opcoes, textoInicial) {
        $select.empty().append($('<option value="">').text(textoInicial));
        $.each(opcoes, function (_, opcao) {
            $select.append($('<option>').attr('value', opcao.valor).text(opcao.texto));
        });
    }

    /** Segunda etapa: a modal compartilhada de confirmação de senha (acesso/modals/modal-confirmar-senha-admin). */
    function abrirConfirmacao(usuario, descricao, requisicao, modalOrigemId) {
        acaoPendente = { requisicao: requisicao };

        if (modalOrigemId) {
            fecharModalPorId(modalOrigemId);
        }

        $('#confirmar-senha-descricao').text(descricao);
        $('#confirmar-senha-alvo').text(nomeDoUsuario(usuario));
        $('#confirmar-senha-alvo-email').text(usuario.username || '');
        $campoSenha.val('').removeClass('is-invalid');
        $('#alerta-confirmar-senha').addClass('d-none').text('');
        $('#spinner-confirmar-senha').addClass('d-none');
        $('#btn-executar-confirmacao').prop('disabled', false);

        bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-confirmar-senha-admin')).show();
    }

    /** Primeira etapa das inclusões: escolher grupo, permissão e/ou usuário. */
    var selecao = null;

    function abrirSelecao(configuracao) {
        selecao = configuracao;

        $('#selecionar-acesso-titulo').text(configuracao.titulo);
        $('#selecionar-acesso-rotulo-registro').text(configuracao.rotuloRegistro);
        $('#selecionar-acesso-registro').text(configuracao.registro);
        $('#selecionar-acesso-registro-detalhe').text(configuracao.registroDetalhe || '');
        $('#selecionar-acesso-descricao').text(configuracao.descricao);
        $('#alerta-selecionar-acesso').addClass('d-none').text('');
        $('#form-selecionar-acesso .is-invalid').removeClass('is-invalid');

        $('#grupo-campo-usuario').toggleClass('d-none', !configuracao.usuarios);
        if (configuracao.usuarios) {
            preencherSelect($campoUsuario, configuracao.usuarios, 'Selecione o usuário');
        }

        $('#rotulo-campo-item').text(configuracao.rotuloItem || 'Item');
        atualizarItensDaSelecao();

        bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-selecionar-acesso')).show();
    }

    function usuarioDaSelecao() {
        if (!selecao) {
            return null;
        }

        return selecao.usuarios ? (estado.usuariosPorId[$campoUsuario.val()] || null) : selecao.usuario;
    }

    function atualizarItensDaSelecao() {
        var temItens = !!(selecao && selecao.itens);

        $('#grupo-campo-item').toggleClass('d-none', !temItens);
        if (temItens) {
            var usuario = usuarioDaSelecao();
            preencherSelect($campoItem, usuario ? selecao.itens(usuario) : [], 'Selecione');
        }
    }

    function acaoAdicionarGrupo(usuario) {
        abrirSelecao({
            titulo: 'Adicionar grupo',
            rotuloRegistro: 'Usuário selecionado',
            registro: nomeDoUsuario(usuario),
            registroDetalhe: usuario.username,
            descricao: 'O usuário passa a ter todas as permissões do grupo escolhido.',
            usuario: usuario,
            rotuloItem: 'Grupo',
            itens: function (alvo) {
                return opcoesDeGrupos(gruposAdicionaveis(alvo));
            },
            confirmar: function (alvo, grupo) {
                return {
                    descricao: 'Incluir ' + nomeDoUsuario(alvo) + ' no grupo ' + tituloDoGrupo(grupo) + '.',
                    requisicao: requisicaoDeGrupos(alvo, (alvo.grupos || []).concat([grupo]))
                };
            }
        });
    }

    function acaoAdicionarAvulsa(usuario, grupo) {
        var restritas = grupo ? permissoesDoGrupo(grupo) : null;

        abrirSelecao({
            titulo: 'Adicionar permissão avulsa',
            rotuloRegistro: grupo ? 'Grupo selecionado' : 'Usuário selecionado',
            registro: grupo ? tituloDoGrupo(grupo) : nomeDoUsuario(usuario),
            registroDetalhe: grupo ? grupo : usuario.username,
            descricao: grupo
                ? 'Escolha o usuário e a permissão deste grupo que ele vai receber sem entrar no grupo.'
                : 'Permissões que um grupo do usuário já concede não aparecem na lista.',
            usuario: usuario,
            usuarios: grupo ? opcoesDeUsuarios(candidatosAAvulsaDoGrupo(grupo)) : null,
            rotuloItem: 'Permissão',
            itens: function (alvo) {
                return opcoesDePermissoes(avulsasAdicionaveis(alvo, restritas));
            },
            confirmar: function (alvo, permissao) {
                return {
                    descricao: 'Conceder a permissão avulsa ' + permissao + ' a ' + nomeDoUsuario(alvo) + '.',
                    requisicao: requisicaoDeAvulsas(alvo, (alvo.permissoes_avulsas || []).concat([permissao]))
                };
            }
        });
    }

    function acaoIncluirMembro(grupo) {
        abrirSelecao({
            titulo: 'Incluir membro',
            rotuloRegistro: 'Grupo selecionado',
            registro: tituloDoGrupo(grupo),
            registroDetalhe: grupo,
            descricao: 'O usuário passa a ter todas as permissões do grupo.',
            usuarios: opcoesDeUsuarios(candidatosAMembro(grupo)),
            confirmar: function (alvo) {
                return {
                    descricao: 'Incluir ' + nomeDoUsuario(alvo) + ' no grupo ' + tituloDoGrupo(grupo) + '.',
                    requisicao: requisicaoDeGrupos(alvo, (alvo.grupos || []).concat([grupo]))
                };
            }
        });
    }

    function acaoRetirarGrupo(usuario, grupo) {
        var descricao = 'Retirar ' + nomeDoUsuario(usuario) + ' do grupo ' + tituloDoGrupo(grupo) + '.';

        if (contem(usuario.permissoes_avulsas, 'gerenciar.' + grupo)) {
            descricao += ' A permissão avulsa gerenciar.' + grupo + ' também será retirada.';
        }

        abrirConfirmacao(usuario, descricao, requisicaoDeGrupos(usuario, semItem(usuario.grupos, grupo)));
    }

    function acaoRemoverAvulsa(usuario, permissao) {
        abrirConfirmacao(
            usuario,
            'Remover a permissão avulsa ' + permissao + ' de ' + nomeDoUsuario(usuario) + '.',
            requisicaoDeAvulsas(usuario, semItem(usuario.permissoes_avulsas, permissao))
        );
    }

    /** As ações são as mesmas nas duas abas; o detalhe onde o botão está define o usuário ou o grupo de partida. */
    function executarAcao($botao) {
        var acao = $botao.attr('data-acao');
        var noGrupo = $botao.closest('#detalhe-grupo').length > 0;
        var usuario = estado.usuariosPorId[$botao.attr('data-usuario-id')]
            || (noGrupo ? null : estado.usuariosPorId[selecionados.usuarios])
            || null;
        var grupo = $botao.attr('data-grupo') || (noGrupo ? selecionados.grupos : null);

        if (acao === 'adicionar-grupo' && usuario) {
            acaoAdicionarGrupo(usuario);
        } else if (acao === 'adicionar-avulsa') {
            acaoAdicionarAvulsa(noGrupo ? null : usuario, noGrupo ? grupo : null);
        } else if (acao === 'incluir-membro' && grupo) {
            acaoIncluirMembro(grupo);
        } else if (acao === 'retirar-grupo' && usuario && grupo) {
            acaoRetirarGrupo(usuario, grupo);
        } else if (acao === 'remover-avulsa' && usuario) {
            acaoRemoverAvulsa(usuario, $botao.attr('data-permissao'));
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Eventos

    $('#tabela-usuarios').on('click', '[data-selecionar]', function () {
        selecionados.usuarios = Number($(this).attr('data-selecionar'));
        renderizarDetalheUsuario();
        document.getElementById('detalhe-usuario').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    $('#tabela-grupos').on('click', '[data-selecionar]', function () {
        selecionados.grupos = $(this).attr('data-selecionar');
        renderizarDetalheGrupo();
        document.getElementById('detalhe-grupo').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    $('.btn-fechar-detalhe').on('click', function () {
        if ($(this).closest('#detalhe-grupo').length) {
            selecionados.grupos = null;
        } else {
            selecionados.usuarios = null;
        }
        renderizarDetalhes();
    });

    // Ao trocar de aba: ajusta as colunas da tabela que estava oculta e guarda a aba na URL (recarregar mantém a aba).
    $('#abas-permissoes [data-bs-toggle="tab"]').on('shown.bs.tab', function () {
        var visao = $(this).attr('data-visao') === 'grupos' ? 'grupos' : 'usuarios';

        tabelas[visao].columns.adjust();
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '?visao=' + visao);
        }
    });

    $('#detalhe-usuario, #detalhe-grupo').on('click', '[data-acao]', function () {
        executarAcao($(this));
    });

    $campoUsuario.on('change', atualizarItensDaSelecao);

    $('#form-selecionar-acesso').on('submit', function (evento) {
        evento.preventDefault();

        if (!selecao) {
            return;
        }

        var usuario = usuarioDaSelecao();
        var item = $campoItem.val();

        $campoUsuario.toggleClass('is-invalid', !!selecao.usuarios && !usuario);
        $campoItem.toggleClass('is-invalid', !!selecao.itens && !item);

        if (!usuario || (selecao.itens && !item)) {
            return;
        }

        var confirmacao = selecao.confirmar(usuario, item);
        abrirConfirmacao(usuario, confirmacao.descricao, confirmacao.requisicao, 'modal-selecionar-acesso');
    });

    // Alternar visualização da senha (mesmo comportamento da área de Acessos)
    $('#btn-toggle-admin-password').on('click', function () {
        var mostrar = $campoSenha.attr('type') === 'password';
        $campoSenha.attr('type', mostrar ? 'text' : 'password');
        $('#icone-toggle-admin-password')
            .toggleClass('mdi-eye-outline', !mostrar)
            .toggleClass('mdi-eye-off-outline', mostrar);
    });

    function definirEnvioConfirmacao(emAndamento) {
        enviandoConfirmacao = emAndamento;
        $('#btn-executar-confirmacao, #btn-cancelar-confirmacao').prop('disabled', emAndamento);
        $('#spinner-confirmar-senha').toggleClass('d-none', !emAndamento);
    }

    function exibirFalhaConfirmacao(mensagem) {
        $('#alerta-confirmar-senha')
            .removeClass('d-none alert-warning alert-success')
            .addClass('alert-danger')
            .text(mensagem);
    }

    function aoConcluir(resposta) {
        fecharModalPorId('modal-confirmar-senha-admin');
        exibirSucesso(resposta.mensagem || 'Alteração salva com sucesso.');

        if (resposta.avulsas_descartadas && !$.isEmptyObject(resposta.avulsas_descartadas)) {
            exibirDescartadas(resposta.mensagem, resposta.avulsas_descartadas);
        }

        carregarDados();
    }

    $('#form-confirmar-senha-admin').on('submit', function (evento) {
        evento.preventDefault();

        if (enviandoConfirmacao || !acaoPendente) {
            return;
        }

        var senhaAdmin = $campoSenha.val();

        if (!senhaAdmin || senhaAdmin.trim() === '') {
            $campoSenha.addClass('is-invalid');
            return;
        }

        var requisicao = acaoPendente.requisicao;
        var concluida = false;
        var resposta = null;

        $campoSenha.removeClass('is-invalid').val('');
        $('#alerta-confirmar-senha').addClass('d-none').text('');
        $('#alerta-aviso-permissoes').addClass('d-none');
        definirEnvioConfirmacao(true);

        $.ajax({
            url: requisicao.url,
            type: 'POST',
            data: $.extend({ senha_admin: senhaAdmin }, requisicao.dados),
            dataType: 'json'
        }).done(function (dados) {
            atualizarCsrf(dados);

            // HTTP 2xx não basta: só o retorno estruturado com sucesso verdadeiro conclui a operação.
            if (!dados || dados.sucesso !== true) {
                exibirFalhaConfirmacao(dados && dados.mensagem ? dados.mensagem : 'Não foi possível concluir.');
                return;
            }

            concluida = true;
            resposta = dados;
        }).fail(function (requisicaoFalha, situacao) {
            var mensagem = mensagemDaFalha(requisicaoFalha, situacao);

            if (mensagem !== null) {
                exibirFalhaConfirmacao(mensagem);
            }
        }).always(function () {
            senhaAdmin = null;
            definirEnvioConfirmacao(false);

            if (concluida) {
                aoConcluir(resposta);
            }
        });
    });

    // Enquanto o envio está em andamento, a modal não fecha.
    $('#modal-confirmar-senha-admin').on('hide.bs.modal', function (evento) {
        if (enviandoConfirmacao) {
            evento.preventDefault();
        }
    }).on('hidden.bs.modal', function () {
        $campoSenha.val('').attr('type', 'password');
        $('#icone-toggle-admin-password').removeClass('mdi-eye-off-outline').addClass('mdi-eye-outline');
        acaoPendente = null;
    });

    $('#btn-tentar-novamente-permissoes').on('click', function () {
        $('#alerta-erro-permissoes').addClass('d-none');
        carregarDados();
    });

    carregarDados();
});
