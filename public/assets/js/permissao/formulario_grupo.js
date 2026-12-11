$(document).ready(function () {
    var $form = $('#form-grupo');
    if (!$form.length) return;

    var emEdicao = $form.data('modo') === 'edicao';
    var urlConsulta = String($form.data('url-consulta') || '');
    var urlSalvar = String($form.attr('action') || '');
    var urlVoltar = String($form.data('url-voltar') || '');

    var $btnSalvar = $('#btn-salvar-grupo');
    var $spinnerSalvar = $('#spinner-salvar-grupo');
    var $iconeSalvar = $('#icone-salvar-grupo');
    var $textoSalvar = $('#texto-salvar-grupo');
    var rotuloSalvar = $textoSalvar.text().trim();
    var $modalSair = $('#modal-sair-sem-salvar');
    var $btnConfirmarSaida = $('#btn-confirmar-saida');
    var $campoNome = $('#grupo-nome');
    var $campoDescricao = $('#grupo-descricao');

    var alteracoesPendentes = false;
    var enviando = false;
    var salvandoEdicao = false;
    var grupoCarregado = !emEdicao;
    var permissoesEditaveis = true;
    var estadoInicial = '';

    function atualizarContadores() {
        $('.categoria-permissoes-item').each(function () {
            var $item = $(this);
            var total = $item.find('.checkbox-permissao:not(:disabled)').length;
            var marcadas = $item.find('.checkbox-permissao:not(:disabled):checked').length;
            $item.find('.contador-categoria').text(marcadas + ' de ' + total + ' selecionadas');
        });
    }

    function permissoesMarcadas(somenteEditaveis) {
        var lista = [];
        $form.find('.checkbox-permissao:checked').each(function () {
            if (somenteEditaveis && $(this).is(':disabled')) return;
            lista.push(String($(this).val()));
        });

        return lista.sort();
    }

    // Na edição, o formulário só fica "alterado" quando difere dos dados carregados do servidor.
    function capturarEstado() {
        return JSON.stringify({
            nome: String($campoNome.val() || ''),
            descricao: String($campoDescricao.val() || ''),
            permissoes: permissoesMarcadas(false)
        });
    }

    function marcarAlterado() {
        if (!grupoCarregado) return;
        alteracoesPendentes = emEdicao ? capturarEstado() !== estadoInicial : true;
        if (alteracoesPendentes) registrarSentinelaVoltar();
    }

    $form.on('input change', 'input, textarea', function () {
        marcarAlterado();
        if ($(this).hasClass('checkbox-permissao')) {
            atualizarContadores();
            $('#erro-grupo-permissoes').addClass('d-none').text('');
        } else {
            $(this).removeClass('is-invalid');
        }
    });

    $('#btn-marcar-todas').on('click', function () {
        var $habilitadas = $form.find('.checkbox-permissao:not(:disabled)');
        if (!$habilitadas.length) return;
        $habilitadas.prop('checked', true);
        atualizarContadores();
        marcarAlterado();
    });

    $('#btn-desmarcar-todas').on('click', function () {
        var $habilitadas = $form.find('.checkbox-permissao:not(:disabled)');
        if (!$habilitadas.length) return;
        $habilitadas.prop('checked', false);
        atualizarContadores();
        marcarAlterado();
    });

    $form.on('click', '.btn-marcar-categoria', function () {
        var $habilitadas = $(this).closest('.categoria-permissoes-item').find('.checkbox-permissao:not(:disabled)');
        if (!$habilitadas.length) return;
        $habilitadas.prop('checked', true);
        atualizarContadores();
        marcarAlterado();
    });

    $form.on('click', '.btn-desmarcar-categoria', function () {
        var $habilitadas = $(this).closest('.categoria-permissoes-item').find('.checkbox-permissao:not(:disabled)');
        if (!$habilitadas.length) return;
        $habilitadas.prop('checked', false);
        atualizarContadores();
        marcarAlterado();
    });

    var $btnAlternar = $('#btn-alternar-categorias');

    function atualizarBotaoAlternar() {
        var $paineis = $('#accordion-permissoes .accordion-collapse');
        if (!$paineis.length || !$btnAlternar.length) return;
        var todasAbertas = $paineis.filter('.show').length === $paineis.length;
        $btnAlternar.attr('aria-expanded', todasAbertas ? 'true' : 'false');
        $btnAlternar.find('i')
            .toggleClass('mdi-unfold-more-horizontal', !todasAbertas)
            .toggleClass('mdi-unfold-less-horizontal', todasAbertas);
        $btnAlternar.find('span').text(todasAbertas ? 'Retrair todas' : 'Expandir todas');
    }

    $btnAlternar.on('click', function () {
        var $paineis = $('#accordion-permissoes .accordion-collapse');
        var abrir = $paineis.filter('.show').length < $paineis.length;
        $paineis.each(function () {
            var instancia = bootstrap.Collapse.getOrCreateInstance(this, { toggle: false });
            abrir ? instancia.show() : instancia.hide();
        });
    });

    $('#accordion-permissoes').on('shown.bs.collapse hidden.bs.collapse', atualizarBotaoAlternar);

    // Ao abrir, a tela e a ultima entrada do historico desta aba: o que vem antes
    // dela (fora as entradas extras de um recarregamento) sao paginas anteriores.
    var temPaginaAnterior = history.length - 1 - ((history.state && history.state.grupoNivel) || 0) > 0;
    var tipoSaida = 'link';
    var $formSaida = $();
    var sentinelaVoltar = false;
    var nivelSentinela = 0;

    // Todas as saidas da tela (links, menu, breadcrumb, Cancelar, Sair do topo e
    // botao Voltar do navegador) passam por aqui e abrem o mesmo aviso.
    function abrirModalSaida(destino, tipo) {
        tipoSaida = tipo;
        $btnConfirmarSaida.attr('href', destino);
        bootstrap.Modal.getOrCreateInstance($modalSair[0]).show();
    }

    function saidaPrecisaConfirmar() {
        return alteracoesPendentes && !enviando;
    }

    // Ao alterar o formulario, cria uma entrada extra no historico. Assim o
    // botao Voltar do navegador fica na tela e abre o mesmo aviso das outras saidas.
    // O nivel conta quantas entradas extras ja existem no historico (por exemplo,
    // se a pagina foi recarregada), para voltar a quantidade certa ao sair.
    function nivelHistoricoAtual() {
        return (history.state && history.state.grupoNivel) || 0;
    }

    function criarEntradaHistorico() {
        nivelSentinela = nivelHistoricoAtual() + 1;
        history.pushState({ grupoNivel: nivelSentinela }, '', location.href);
    }

    // Sai da tela pelo historico, pulando as entradas extras criadas por nos.
    // Se nao houver pagina antes desta (tela aberta em uma aba nova), vai para
    // o mesmo destino do Cancelar.
    function sairPeloHistorico(entradasExtras) {
        if (!temPaginaAnterior) {
            location.assign(urlVoltar);
            return;
        }
        history.go(-(entradasExtras + 1));
    }

    function registrarSentinelaVoltar() {
        if (sentinelaVoltar) return;
        sentinelaVoltar = true;
        criarEntradaHistorico();
    }

    $(window).on('popstate', function () {
        if (!sentinelaVoltar || enviando) return;
        if (!saidaPrecisaConfirmar()) {
            // Sem alteracoes pendentes (ja salvas ou desfeitas): sai da tela com um
            // unico clique, pulando as entradas extras criadas por nos.
            sairPeloHistorico(nivelHistoricoAtual());
            return;
        }
        criarEntradaHistorico();
        abrirModalSaida('#', 'voltar');
    });

    // Qualquer link que leve para fora da tela (menu lateral, logo, barra superior,
    // breadcrumb, Cancelar, Meu perfil...). Abrir em nova aba nao sai da tela.
    $(document).on('click', 'a[href]', function (e) {
        if (!saidaPrecisaConfirmar() || e.isDefaultPrevented()) return;
        if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;

        var $link = $(this);
        var href = String($link.attr('href') || '');
        if ($link.is($btnConfirmarSaida) || $link.is('[download], [data-bs-toggle]')) return;
        if ($link.attr('target') && $link.attr('target') !== '_self') return;
        if (href === '' || href.charAt(0) === '#' || /^javascript:/i.test(href)) return;

        e.preventDefault();
        abrirModalSaida(href, 'link');
    });

    // Formularios fora do grupo que saem da tela, como o "Sair" (logout) do topo.
    $(document).on('submit', 'form', function (e) {
        if (this === $form[0] || !saidaPrecisaConfirmar()) return;
        e.preventDefault();
        $formSaida = $(this);
        abrirModalSaida('#', 'formulario');
    });

    $btnConfirmarSaida.on('click', function (e) {
        alteracoesPendentes = false;
        if (tipoSaida === 'formulario') {
            e.preventDefault();
            // O envio direto mantem o POST com o token CSRF do formulario.
            $formSaida[0].submit();
        } else if (tipoSaida === 'voltar') {
            e.preventDefault();
            sairPeloHistorico(nivelSentinela);
        }
    });

    // Recarregar, fechar a aba ou digitar outro endereco: o navegador so permite
    // o aviso nativo dele.
    $(window).on('beforeunload', function (e) {
        if (!saidaPrecisaConfirmar()) return undefined;
        e.preventDefault();
        return '';
    });

    function mostrarSalvando(ativo) {
        $btnSalvar.prop('disabled', ativo);
        if (ativo) {
            $btnSalvar.attr('aria-busy', 'true');
        } else {
            $btnSalvar.removeAttr('aria-busy');
        }
        $iconeSalvar.toggleClass('d-none', ativo);
        $spinnerSalvar.toggleClass('d-none', !ativo);
        $textoSalvar.text(ativo ? 'Salvando...' : rotuloSalvar);
    }

    $form.on('submit', function (e) {
        if (emEdicao) {
            e.preventDefault();
            enviarEdicao();
            return;
        }

        if (enviando) {
            e.preventDefault();
            return;
        }

        if ($campoNome.val().trim().length < 3) {
            e.preventDefault();
            $campoNome.addClass('is-invalid').trigger('focus');
            return;
        }

        enviando = true;
        alteracoesPendentes = false;
        mostrarSalvando(true);
    });

    function atualizarContadorCaracteres() {
        var $campo = $(this);
        var texto = $campo.val().length + '/' + $campo.attr('maxlength') + ' caracteres';
        $('#contador-' + $campo.attr('id')).text(texto);
    }

    $('#grupo-nome, #grupo-descricao')
        .on('input', atualizarContadorCaracteres)
        .each(atualizarContadorCaracteres);

    function ajustarAlturaDescricao() {
        this.style.height = 'auto';
        this.style.height = (this.scrollHeight + this.offsetHeight - this.clientHeight) + 'px';
    }

    $('#grupo-descricao')
        .on('input', ajustarAlturaDescricao)
        .each(ajustarAlturaDescricao);

    atualizarContadores();
    atualizarBotaoAlternar();

    if (!emEdicao) {
        // Quando o servidor devolve a tela com erro, os dados digitados voltam
        // preenchidos e ainda nao foram salvos: a saida tambem deve avisar.
        if ($campoNome.val().trim() !== '' || $campoDescricao.val().trim() !== ''
            || $form.find('.checkbox-permissao:checked').length) {
            marcarAlterado();
        }
        return;
    }

    /* ---------- Edição de grupo ---------- */

    var $estadoCarregando = $('#estado-carregando-grupo');
    var $estadoErro = $('#estado-erro-consulta-grupo');
    var $iconeErro = $('#icone-erro-consulta-grupo');
    var $tituloErro = $('#titulo-erro-consulta-grupo');
    var $mensagemErro = $('#mensagem-erro-consulta-grupo');
    var $btnTentarNovamente = $('#btn-tentar-novamente-consulta');
    var $containerFormulario = $('#container-formulario-edicao');
    var $alertaErro = $('#alerta-erro-formulario-grupo');

    // As respostas JSON trazem o token CSRF regenerado; sem ele, o próximo envio seria recusado.
    function atualizarCsrf(resposta) {
        if (!resposta || typeof resposta !== 'object') return;
        var csrf = resposta.csrf || null;
        var hash = csrf && csrf.hash ? csrf.hash : resposta.csrf_hash;
        if (!hash || typeof hash !== 'string') return;

        var nome = csrf && csrf.nome ? csrf.nome : null;
        $('meta[name="X-CSRF-TOKEN"]').attr('content', hash);
        if (nome) {
            $('input[type="hidden"]').filter(function () {
                return this.name === nome;
            }).val(hash);
        }
    }

    function aplicarProtecaoCampo($campo, protegido) {
        $campo.prop('readonly', protegido).toggleClass('campo-grupo-protegido', protegido);
        if (protegido) {
            $campo.attr('aria-readonly', 'true');
        } else {
            $campo.removeAttr('aria-readonly');
        }
    }

    function aplicarDadosGrupo(grupo) {
        var camposProtegidos = Array.isArray(grupo.campos_protegidos) ? grupo.campos_protegidos : [];
        var vinculadas = Array.isArray(grupo.permissoes) ? grupo.permissoes : [];
        var editaveis = {};

        (Array.isArray(grupo.categorias_permissoes) ? grupo.categorias_permissoes : []).forEach(function (categoria) {
            (Array.isArray(categoria.permissoes) ? categoria.permissoes : []).forEach(function (permissao) {
                editaveis[permissao.identificador] = permissao.habilitada === true;
            });
        });

        $('#nome-grupo-cabecalho').text(String(grupo.nome || grupo.identificador || ''));
        $campoNome.val(String(grupo.nome || ''));
        $campoDescricao.val(String(grupo.descricao || ''));

        var nomeProtegido = camposProtegidos.indexOf('nome') !== -1;
        aplicarProtecaoCampo($campoNome, nomeProtegido);
        $('#badge-nome-protegido').toggleClass('d-none', !nomeProtegido);
        aplicarProtecaoCampo($campoDescricao, camposProtegidos.indexOf('descricao') !== -1);

        $form.find('.checkbox-permissao').each(function () {
            var $checkbox = $(this);
            var identificador = String($checkbox.val());
            var protegida = editaveis[identificador] !== true;
            var $item = $checkbox.closest('.item-permissao');

            $checkbox.prop('checked', vinculadas.indexOf(identificador) !== -1);
            $checkbox.prop('disabled', protegida);
            if (protegida) {
                $checkbox.attr('aria-disabled', 'true');
            } else {
                $checkbox.removeAttr('aria-disabled');
            }
            $item.toggleClass('item-permissao-protegida', protegida);
            $item.find('.form-check-label').toggleClass('text-muted', protegida).toggleClass('text-white', !protegida);
            $item.find('.badge-opcao-protegida').toggleClass('d-none', !protegida);
        });

        permissoesEditaveis = $form.find('.checkbox-permissao:not(:disabled)').length > 0;
        $('#aviso-permissoes-bloqueadas').toggleClass('d-none', permissoesEditaveis);
        $('#btn-marcar-todas, #btn-desmarcar-todas, .btn-marcar-categoria, .btn-desmarcar-categoria')
            .toggleClass('d-none', !permissoesEditaveis);

        $campoNome.each(atualizarContadorCaracteres);
        $campoDescricao.each(atualizarContadorCaracteres);
        atualizarContadores();

        grupoCarregado = true;
        alteracoesPendentes = false;
        estadoInicial = capturarEstado();
    }

    function exibirErroConsulta(status, mensagem) {
        $estadoCarregando.addClass('d-none');
        $containerFormulario.addClass('d-none');
        $estadoErro.removeClass('d-none');
        $iconeErro.removeClass('mdi-alert-circle-outline mdi-folder-alert-outline mdi-shield-lock-outline text-danger text-warning');
        $btnTentarNovamente.addClass('d-none');

        if (status === 404 || status === 422) {
            $iconeErro.addClass('mdi-folder-alert-outline text-warning');
            $tituloErro.text('Grupo não encontrado');
            $mensagemErro.text('O grupo selecionado não existe ou não está mais disponível.');
            return;
        }

        if (status === 401 || status === 403) {
            $iconeErro.addClass('mdi-shield-lock-outline text-danger');
            $tituloErro.text('Acesso negado');
            $mensagemErro.text(mensagem || 'Você não tem permissão para consultar este grupo.');
            return;
        }

        $iconeErro.addClass('mdi-alert-circle-outline text-danger');
        $tituloErro.text('Não foi possível carregar o grupo');
        $mensagemErro.text('Ocorreu uma falha ao consultar os dados do grupo. Tente novamente.');
        $btnTentarNovamente.removeClass('d-none');
    }

    function carregarGrupo() {
        grupoCarregado = false;
        $estadoErro.addClass('d-none');
        $containerFormulario.addClass('d-none');
        $estadoCarregando.removeClass('d-none');

        $.ajax({
            url: urlConsulta,
            method: 'GET',
            dataType: 'json',
            cache: false
        }).done(function (resposta) {
            if (!resposta || resposta.sucesso !== true || !resposta.data) {
                exibirErroConsulta(500, null);
                return;
            }

            $estadoCarregando.addClass('d-none');
            $containerFormulario.removeClass('d-none');
            aplicarDadosGrupo(resposta.data);
            $('#grupo-descricao').each(ajustarAlturaDescricao);
        }).fail(function (xhr) {
            var json = xhr.responseJSON || null;
            exibirErroConsulta(xhr.status, json && typeof json.mensagem === 'string' ? json.mensagem : null);
        });
    }

    function limparMensagensEnvio() {
        $alertaErro.addClass('d-none');
        $campoNome.removeClass('is-invalid');
        $campoDescricao.removeClass('is-invalid');
        $('#erro-grupo-permissoes').addClass('d-none').text('');
    }

    function exibirErroEnvio(mensagem, erros) {
        $('#mensagem-erro-formulario-grupo').text(mensagem);
        $alertaErro.removeClass('d-none');

        if (!erros || typeof erros !== 'object') return;
        if (typeof erros.nome === 'string') {
            $('#erro-grupo-nome').text(erros.nome);
            $campoNome.addClass('is-invalid');
        }
        if (typeof erros.descricao === 'string') {
            $('#erro-grupo-descricao').text(erros.descricao);
            $campoDescricao.addClass('is-invalid');
        }
        if (typeof erros.permissoes === 'string') {
            $('#erro-grupo-permissoes').text(erros.permissoes).removeClass('d-none');
        }
    }

    function enviarEdicao() {
        if (salvandoEdicao || !grupoCarregado) return;
        limparMensagensEnvio();

        if (!$campoNome.prop('readonly') && $campoNome.val().trim().length < 3) {
            $('#erro-grupo-nome').text('Informe o nome do grupo (mínimo 3 caracteres).');
            $campoNome.addClass('is-invalid').trigger('focus');
            return;
        }

        // Campos protegidos não são enviados: o servidor decide o que pode ser alterado.
        var dados = {};
        if (!$campoNome.prop('readonly')) dados.nome = $campoNome.val().trim();
        if (!$campoDescricao.prop('readonly')) dados.descricao = $campoDescricao.val();
        if (permissoesEditaveis) dados.permissoes = permissoesMarcadas(true);

        salvandoEdicao = true;
        mostrarSalvando(true);

        $.ajax({
            url: urlSalvar,
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': $('meta[name="X-CSRF-TOKEN"]').attr('content') || ''
            },
            contentType: 'application/json; charset=utf-8',
            dataType: 'json',
            data: JSON.stringify(dados)
        }).done(function (resposta) {
            atualizarCsrf(resposta);
            if (!resposta || resposta.sucesso !== true) {
                exibirErroEnvio((resposta && resposta.mensagem) || 'Não foi possível salvar as alterações.', resposta && resposta.erros);
                return;
            }

            // Como na criação, depois de salvar volta para a lista, que exibe a mensagem de sucesso.
            alteracoesPendentes = false;
            enviando = true;
            window.location.assign(urlVoltar);
        }).fail(function (xhr) {
            var json = xhr.responseJSON || null;
            atualizarCsrf(json);
            var mensagem = json && typeof json.mensagem === 'string'
                ? json.mensagem
                : 'Não foi possível salvar as alterações. Tente novamente.';
            exibirErroEnvio(mensagem, json && json.erros);
        }).always(function () {
            if (enviando) return;
            // Em erro, o formulário mantém o que foi digitado e o aviso de saída continua ativo.
            salvandoEdicao = false;
            mostrarSalvando(false);
            marcarAlterado();
            $('html, body').animate({ scrollTop: $form.offset().top - 90 }, 200);
        });
    }

    $btnTentarNovamente.on('click', carregarGrupo);

    carregarGrupo();
});
