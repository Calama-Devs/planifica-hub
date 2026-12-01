$(document).ready(function () {
    var $form = $('#form-grupo');
    if (!$form.length) return;

    var modo = ($form.data('modo') || 'criacao').toString();
    var emEdicao = modo === 'edicao';
    var urlConsulta = ($form.data('url-consulta') || '').toString();
    var urlSalvar = ($form.data('url-salvar') || $form.attr('action') || '').toString();
    var metodoSalvar = ($form.data('metodo-salvar') || 'POST').toString().toUpperCase();

    var $btnSalvar = $('#btn-salvar-grupo');
    var $spinnerSalvar = $('#spinner-salvar-grupo');
    var $iconeSalvar = $('#icone-salvar-grupo');
    var $textoSalvar = $('#texto-salvar-grupo');
    var rotuloOriginalSalvar = $textoSalvar.text().trim() || 'Salvar grupo';
    var $modalSair = $('#modal-sair-sem-salvar');
    var $btnConfirmarSaida = $('#btn-confirmar-saida');

    var $estadoCarregando = $('#estado-carregando-grupo');
    var $estadoErroConsulta = $('#estado-erro-consulta-grupo');
    var $iconeErroConsulta = $('#icone-erro-consulta-grupo');
    var $tituloErroConsulta = $('#titulo-erro-consulta-grupo');
    var $mensagemErroConsulta = $('#mensagem-erro-consulta-grupo');
    var $btnTentarNovamente = $('#btn-tentar-novamente-consulta');
    var $containerFormulario = $('#container-formulario-edicao');

    var $alertaSucesso = $('#alerta-sucesso-formulario-grupo');
    var $mensagemSucesso = $('#mensagem-sucesso-formulario-grupo');
    var $alertaErro = $('#alerta-erro-formulario-grupo');
    var $mensagemErro = $('#mensagem-erro-formulario-grupo');

    var $campoNome = $('#grupo-nome');
    var $campoDescricao = $('#grupo-descricao');
    var $badgeNomeProtegido = $('#badge-nome-protegido');
    var $erroNome = $('#erro-grupo-nome');
    var $erroDescricao = $('#erro-grupo-descricao');
    var $erroPermissoes = $('#erro-grupo-permissoes');
    var $nomeGrupoCabecalho = $('#nome-grupo-cabecalho');

    var alteracoesPendentes = false;
    var enviando = false;
    var grupoCarregado = !emEdicao;
    var estadoInicialJson = '';

    function obterPermissoesSelecionadas(apenasEditaveis) {
        var lista = [];
        $form.find('.checkbox-permissao').each(function () {
            var $cb = $(this);
            if ($cb.attr('data-somente-visual') === '1') return;
            if (apenasEditaveis && $cb.is(':disabled')) return;
            if ($cb.is(':checked')) {
                lista.push(String($cb.val() || ''));
            }
        });
        lista.sort();
        return lista;
    }

    function capturarSnapshotEstado() {
        return JSON.stringify({
            nome: ($campoNome.val() || '').toString(),
            descricao: ($campoDescricao.val() || '').toString(),
            permissoes: obterPermissoesSelecionadas(false)
        });
    }

    function atualizarStatusAlteracoes() {
        if (!grupoCarregado) {
            alteracoesPendentes = false;
            return;
        }
        if (emEdicao && estadoInicialJson !== '') {
            alteracoesPendentes = capturarSnapshotEstado() !== estadoInicialJson;
            return;
        }
        alteracoesPendentes = true;
    }

    function atualizarContadores() {
        $('.categoria-permissoes-item').each(function () {
            var $item = $(this);
            var total = $item.find('.checkbox-permissao:not(:disabled)').length;
            var marcadas = $item.find('.checkbox-permissao:not(:disabled):checked').length;
            $item.find('.contador-categoria').text(marcadas + ' de ' + total + ' selecionadas');
        });
    }

    function marcarAlterado() {
        atualizarStatusAlteracoes();
    }

    function atualizarCsrf(resposta) {
        if (!resposta || typeof resposta !== 'object') return;
        var nomeToken = resposta.csrf && resposta.csrf.nome ? resposta.csrf.nome : 'csrf_test_name';
        var hashToken = (resposta.csrf && resposta.csrf.hash) ? resposta.csrf.hash : resposta.csrf_hash;
        if (!hashToken || typeof hashToken !== 'string') return;

        $('meta[name="X-CSRF-TOKEN"]').attr('content', hashToken);
        $form.find('input[type="hidden"]').filter(function () {
            return $(this).attr('name') === nomeToken;
        }).val(hashToken);
    }

    function limparMensagensEnvio() {
        $alertaSucesso.addClass('d-none');
        $mensagemSucesso.text('');
        $alertaErro.addClass('d-none');
        $mensagemErro.text('');
        $campoNome.removeClass('is-invalid');
        $campoDescricao.removeClass('is-invalid');
        $erroPermissoes.addClass('d-none').text('');
    }

    function restaurarBotaoSalvar() {
        enviando = false;
        $btnSalvar.prop('disabled', false).removeAttr('aria-busy');
        $spinnerSalvar.addClass('d-none');
        $iconeSalvar.removeClass('d-none');
        $textoSalvar.text(rotuloOriginalSalvar);
    }

    function aplicarRestricaoCampo($campo, protegido, $badge) {
        if (protegido) {
            $campo.prop('readonly', true).attr('aria-readonly', 'true').addClass('campo-grupo-protegido');
            if ($badge && $badge.length) $badge.removeClass('d-none');
        } else {
            $campo.prop('readonly', false).removeAttr('aria-readonly').removeClass('campo-grupo-protegido');
            if ($badge && $badge.length) $badge.addClass('d-none');
        }
    }

    function aplicarDadosGrupo(grupo) {
        var nome = (grupo.nome ?? '').toString();
        var descricao = (grupo.descricao ?? '').toString();
        var camposProtegidos = Array.isArray(grupo.campos_protegidos) ? grupo.campos_protegidos : [];
        var grupoProtegido = Boolean(grupo.protegido);

        if ($nomeGrupoCabecalho.length) {
            $nomeGrupoCabecalho.text(nome || (grupo.identificador || ''));
        }

        $campoNome.val(nome);
        $campoDescricao.val(descricao);

        aplicarRestricaoCampo(
            $campoNome,
            grupoProtegido || camposProtegidos.indexOf('nome') !== -1,
            $badgeNomeProtegido
        );
        aplicarRestricaoCampo($campoDescricao, camposProtegidos.indexOf('descricao') !== -1, null);

        var vinculadasRaw = Array.isArray(grupo.permissoes_vinculadas)
            ? grupo.permissoes_vinculadas
            : (Array.isArray(grupo.permissoes) ? grupo.permissoes : []);
        var vinculadas = {};
        vinculadasRaw.forEach(function (id) {
            if (typeof id === 'string' && id !== '') vinculadas[id] = true;
        });

        var metadados = {};
        var possuiMetadadosBackend = Array.isArray(grupo.categorias_permissoes);
        if (possuiMetadadosBackend) {
            grupo.categorias_permissoes.forEach(function (categoria) {
                if (!categoria || !Array.isArray(categoria.permissoes)) return;
                categoria.permissoes.forEach(function (perm) {
                    if (perm && typeof perm.identificador === 'string') {
                        metadados[perm.identificador] = perm;
                    }
                });
            });
        }

        $form.find('.checkbox-permissao').each(function () {
            var $cb = $(this);
            if ($cb.attr('data-somente-visual') === '1') {
                $cb.prop('checked', false);
                return;
            }

            var id = ($cb.val() || '').toString();
            var $item = $cb.closest('.item-permissao');
            var $label = $item.find('.form-check-label');
            var $badge = $item.find('.badge-opcao-protegida');

            $cb.prop('checked', Boolean(vinculadas[id]));

            var protegida = $cb.is(':disabled');
            var motivo = 'Opção protegida';

            if (possuiMetadadosBackend && Object.prototype.hasOwnProperty.call(metadados, id)) {
                var meta = metadados[id];
                protegida = Boolean(meta.protegida) || meta.editavel === false || meta.habilitada === false;
                if (typeof meta.motivo_protecao === 'string' && meta.motivo_protecao !== '') {
                    motivo = meta.motivo_protecao;
                }
            }

            $cb.prop('disabled', protegida);
            if (protegida) {
                $cb.attr('aria-disabled', 'true');
                $item.addClass('item-permissao-protegida');
                $label.removeClass('text-white').addClass('text-muted');
                $badge.removeClass('d-none').attr('title', motivo);
            } else {
                $cb.removeAttr('aria-disabled');
                $item.removeClass('item-permissao-protegida');
                $label.removeClass('text-muted').addClass('text-white');
                $badge.addClass('d-none');
            }
        });

        atualizarContadores();
        grupoCarregado = true;
        estadoInicialJson = capturarSnapshotEstado();
        alteracoesPendentes = false;
    }

    function exibirErroConsulta(status, mensagemServidor) {
        grupoCarregado = false;
        alteracoesPendentes = false;
        $estadoCarregando.addClass('d-none');
        $containerFormulario.addClass('d-none');
        $estadoErroConsulta.removeClass('d-none');

        $iconeErroConsulta.removeClass('mdi-alert-circle-outline mdi-folder-alert-outline mdi-shield-lock-outline text-danger text-warning');
        $btnTentarNovamente.addClass('d-none');

        if (status === 404) {
            $iconeErroConsulta.addClass('mdi-folder-alert-outline text-warning');
            $tituloErroConsulta.text('Grupo não encontrado');
            $mensagemErroConsulta.text(mensagemServidor || 'O grupo solicitado não foi encontrado ou não está disponível.');
            return;
        }

        if (status === 401 || status === 403) {
            $iconeErroConsulta.addClass('mdi-shield-lock-outline text-danger');
            $tituloErroConsulta.text('Acesso negado');
            $mensagemErroConsulta.text(mensagemServidor || 'Você não possui permissão para consultar ou editar este grupo.');
            return;
        }

        $iconeErroConsulta.addClass('mdi-alert-circle-outline text-danger');
        $tituloErroConsulta.text('Falha ao consultar grupo');
        $mensagemErroConsulta.text(mensagemServidor || 'Não foi possível carregar os dados do grupo. Tente novamente.');
        $btnTentarNovamente.removeClass('d-none');
    }

    function carregarGrupoParaEdicao() {
        if (!emEdicao || !urlConsulta) return;

        $estadoErroConsulta.addClass('d-none');
        $containerFormulario.addClass('d-none');
        $estadoCarregando.removeClass('d-none');

        $.ajax({
            url: urlConsulta,
            method: 'GET',
            cache: false,
            dataType: 'json',
            success: function (resp) {
                atualizarCsrf(resp);
                if (!resp || !resp.sucesso || !resp.grupo) {
                    exibirErroConsulta(500, resp && resp.mensagem ? resp.mensagem : null);
                    return;
                }
                aplicarDadosGrupo(resp.grupo);
                $estadoCarregando.addClass('d-none');
                $containerFormulario.removeClass('d-none');
            },
            error: function (xhr) {
                var json = xhr && xhr.responseJSON ? xhr.responseJSON : null;
                atualizarCsrf(json);
                var status = xhr ? xhr.status : 0;
                var msg = json && typeof json.mensagem === 'string' ? json.mensagem : null;
                exibirErroConsulta(status, msg);
            }
        });
    }

    $btnTentarNovamente.on('click', function () {
        carregarGrupoParaEdicao();
    });

    $form.on('input change', 'input, textarea', function () {
        marcarAlterado();
        if ($(this).hasClass('checkbox-permissao')) {
            atualizarContadores();
            $erroPermissoes.addClass('d-none').text('');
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

    $('.link-saida-protegida').on('click', function (e) {
        if (!alteracoesPendentes || enviando) return;
        e.preventDefault();
        var destino = $(this).attr('href');
        $btnConfirmarSaida.attr('href', destino);
        bootstrap.Modal.getOrCreateInstance($modalSair[0]).show();
    });

    $btnConfirmarSaida.on('click', function () {
        alteracoesPendentes = false;
    });

    $(window).on('beforeunload', function (e) {
        if (!alteracoesPendentes || enviando) return undefined;
        e.preventDefault();
        return '';
    });

    function exibirErrosValidacao(json) {
        var erros = json && json.erros && typeof json.erros === 'object' ? json.erros : {};

        if (typeof erros.nome === 'string' && erros.nome !== '') {
            $erroNome.text(erros.nome);
            $campoNome.addClass('is-invalid');
        }
        if (typeof erros.descricao === 'string' && erros.descricao !== '') {
            $erroDescricao.text(erros.descricao);
            $campoDescricao.addClass('is-invalid');
        }
        if (typeof erros.permissoes === 'string' && erros.permissoes !== '') {
            $erroPermissoes.text(erros.permissoes).removeClass('d-none');
        }
    }

    function enviarEdicaoAjax() {
        limparMensagensEnvio();

        if (!$campoNome.prop('readonly') && $campoNome.val().trim().length < 3) {
            $erroNome.text('Informe o nome do grupo (mínimo 3 caracteres).');
            $campoNome.addClass('is-invalid').trigger('focus');
            return;
        }

        enviando = true;
        $btnSalvar.prop('disabled', true).attr('aria-busy', 'true');
        $iconeSalvar.addClass('d-none');
        $spinnerSalvar.removeClass('d-none');
        $textoSalvar.text('Salvando...');

        var payload = {
            nome: $campoNome.val().trim(),
            descricao: $campoDescricao.val(),
            permissoes: obterPermissoesSelecionadas(true)
        };

        $.ajax({
            url: urlSalvar,
            method: metodoSalvar,
            contentType: 'application/json; charset=utf-8',
            dataType: 'json',
            data: JSON.stringify(payload),
            success: function (resp) {
                atualizarCsrf(resp);
                if (!resp || resp.sucesso === false) {
                    $mensagemErro.text((resp && resp.mensagem) || 'Não foi possível salvar as alterações.');
                    $alertaErro.removeClass('d-none');
                    exibirErrosValidacao(resp);
                    return;
                }

                if ($nomeGrupoCabecalho.length) {
                    $nomeGrupoCabecalho.text((resp.grupo && resp.grupo.nome) || payload.nome);
                }

                estadoInicialJson = capturarSnapshotEstado();
                alteracoesPendentes = false;
                $mensagemSucesso.text(resp.mensagem || 'Alterações salvas com sucesso.');
                $alertaSucesso.removeClass('d-none');
            },
            error: function (xhr) {
                var json = xhr && xhr.responseJSON ? xhr.responseJSON : null;
                atualizarCsrf(json);
                exibirErrosValidacao(json);

                var msgPadrao = xhr && (xhr.status === 401 || xhr.status === 403)
                    ? 'Você não tem permissão para salvar alterações neste grupo.'
                    : 'Não foi possível salvar as alterações. Revise os dados e tente novamente.';
                $mensagemErro.text((json && json.mensagem) || msgPadrao);
                $alertaErro.removeClass('d-none');
            },
            complete: function () {
                restaurarBotaoSalvar();
                atualizarStatusAlteracoes();
            }
        });
    }

    $form.on('submit', function (e) {
        if (enviando) {
            e.preventDefault();
            return;
        }

        if (emEdicao) {
            e.preventDefault();
            enviarEdicaoAjax();
            return;
        }

        if ($campoNome.val().trim().length < 3) {
            e.preventDefault();
            $campoNome.addClass('is-invalid').trigger('focus');
            return;
        }

        enviando = true;
        alteracoesPendentes = false;
        $btnSalvar.prop('disabled', true).attr('aria-busy', 'true');
        $iconeSalvar.addClass('d-none');
        $spinnerSalvar.removeClass('d-none');
        $textoSalvar.text('Salvando...');
    });

    atualizarContadores();
    atualizarBotaoAlternar();

    if (emEdicao) {
        carregarGrupoParaEdicao();
    }
});
