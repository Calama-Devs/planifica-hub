$(document).ready(function () {
    var $form = $('#form-grupo');
    if (!$form.length) return;

    var $btnSalvar = $('#btn-salvar-grupo');
    var $spinnerSalvar = $('#spinner-salvar-grupo');
    var $iconeSalvar = $('#icone-salvar-grupo');
    var $textoSalvar = $('#texto-salvar-grupo');
    var $modalSair = $('#modal-sair-sem-salvar');
    var $btnConfirmarSaida = $('#btn-confirmar-saida');

    var alteracoesPendentes = false;
    var enviando = false;

    function atualizarContadores() {
        $('.categoria-permissoes-item').each(function () {
            var $item = $(this);
            var total = $item.find('.checkbox-permissao:not(:disabled)').length;
            var marcadas = $item.find('.checkbox-permissao:not(:disabled):checked').length;
            $item.find('.contador-categoria').text(marcadas + ' de ' + total + ' selecionadas');
        });
    }

    function marcarAlterado() {
        alteracoesPendentes = true;
        registrarSentinelaVoltar();
    }

    $form.on('input change', 'input, textarea', function () {
        marcarAlterado();
        if ($(this).hasClass('checkbox-permissao')) {
            atualizarContadores();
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

    var $formLogout = $('#botao-sair').closest('form');
    var tipoSaida = 'link';
    var sentinelaVoltar = false;
    var nivelSentinela = 0;

    function abrirModalSaida(destino, tipo) {
        tipoSaida = tipo;
        $btnConfirmarSaida.attr('href', destino);
        bootstrap.Modal.getOrCreateInstance($modalSair[0]).show();
    }

    // Ao alterar o formulario, cria uma entrada extra no historico. Assim o
    // botao Voltar do navegador fica na tela e abre o mesmo aviso das outras saidas.
    // O nivel conta quantas entradas extras ja existem no historico (por exemplo,
    // se a pagina foi recarregada), para voltar a quantidade certa ao sair.
    function criarEntradaHistorico() {
        var base = (history.state && history.state.grupoNivel) || 0;
        nivelSentinela = base + 1;
        history.pushState({ grupoNivel: nivelSentinela }, '', location.href);
    }

    function registrarSentinelaVoltar() {
        if (sentinelaVoltar) return;
        sentinelaVoltar = true;
        criarEntradaHistorico();
    }

    $(window).on('popstate', function () {
        if (!sentinelaVoltar || enviando) return;
        if (!alteracoesPendentes) {
            history.back();
            return;
        }
        criarEntradaHistorico();
        abrirModalSaida('#', 'voltar');
    });

    $('.link-saida-protegida, .sidebar a[href], .navbar a[href]').on('click', function (e) {
        if (!alteracoesPendentes || enviando) return;
        e.preventDefault();
        abrirModalSaida($(this).attr('href'), 'link');
    });

    // O "Sair" do topo e um botao de formulario (logout), nao um link.
    $formLogout.on('submit', function (e) {
        if (!alteracoesPendentes || enviando) return;
        e.preventDefault();
        abrirModalSaida('#', 'logout');
    });

    $btnConfirmarSaida.on('click', function (e) {
        alteracoesPendentes = false;
        if (tipoSaida === 'logout') {
            e.preventDefault();
            // O envio direto mantem o POST com o token CSRF do formulario.
            $formLogout[0].submit();
        } else if (tipoSaida === 'voltar') {
            e.preventDefault();
            // Volta as entradas extras criadas por nos e mais a da propria tela.
            history.go(-(nivelSentinela + 1));
        }
    });

    $(window).on('beforeunload', function (e) {
        if (!alteracoesPendentes || enviando) return undefined;
        e.preventDefault();
        return '';
    });

    $form.on('submit', function (e) {
        if (enviando) {
            e.preventDefault();
            return;
        }

        var $nome = $('#grupo-nome');
        if ($nome.val().trim().length < 3) {
            e.preventDefault();
            $nome.addClass('is-invalid').trigger('focus');
            return;
        }

        enviando = true;
        alteracoesPendentes = false;
        $btnSalvar.prop('disabled', true).attr('aria-busy', 'true');
        $iconeSalvar.addClass('d-none');
        $spinnerSalvar.removeClass('d-none');
        $textoSalvar.text('Salvando...');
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
});
