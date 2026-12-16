$(function () {
    'use strict';

    // 1. Alternância de visibilidade de senha (mostrar/ocultar)
    $(document).on('click', '[data-toggle-senha]', function () {
        var $botao = $(this);
        var idAlvo = $botao.attr('data-toggle-senha');
        var $inputAlvo = $('#' + idAlvo);

        if ($inputAlvo.length === 0) {
            return;
        }

        var senhaOculta = $inputAlvo.attr('type') === 'password';
        $inputAlvo.attr('type', senhaOculta ? 'text' : 'password');

        var $icone = $botao.find('i');
        if ($icone.length > 0) {
            $icone.toggleClass('mdi-eye', !senhaOculta)
                  .toggleClass('mdi-eye-off', senhaOculta);
        }

        $botao.attr('aria-label', senhaOculta ? 'Ocultar senha' : 'Mostrar senha');
    });

    // 2. Proteção de envio único e validações visuais
    var $formulario = $('form[data-envio-unico]');
    if ($formulario.length === 0) {
        return;
    }

    var $botaoSubmit = $formulario.find('button[type="submit"]');
    var $inputSenha = $('#senha');
    var $inputConfirmar = $('#confirmar-senha');
    var $feedbackSenha = $('#erro-senha-curta');
    var $feedbackDivergencia = $('#erro-divergencia-senha');
    var textoOriginal = $botaoSubmit.html() || '';
    var minimoSenha = parseInt($inputSenha.attr('minlength'), 10) || 8;
    var $erroSenhaCurta = $('#erro-senha-curta');
    var $inputNome = $('#nome-completo');
    var $feedbackNome = $('#erro-nome-curto');

    // Marca o campo e escreve a mensagem abaixo dele; mensagem vazia limpa o estado
    function mostrarErro($campo, $feedback, mensagem) {
        $campo.toggleClass('is-invalid', mensagem !== '');
        $feedback.text(mensagem)
            .toggleClass('d-block', mensagem !== '')
            .toggleClass('d-none', mensagem === '');
    }

    // Igual ao trim() do PHP, usado no servidor; o do JavaScript também tira o espaço não separável
    function aparar(texto) {
        return texto.replace(/^[ \t\n\r\x00\x0B]+|[ \t\n\r\x00\x0B]+$/g, '');
    }

    // Aviso em tempo real: aparece enquanto a senha tem menos que o mínimo
    $inputSenha.on('input', function () {
        var tamanho = $inputSenha.val().length;
        var curta = tamanho > 0 && tamanho < minimoSenha;

        $inputSenha.toggleClass('border-danger', curta);
        $erroSenhaCurta
            .text('A senha deve ter pelo menos ' + minimoSenha + ' caracteres.')
            .toggleClass('d-none', !curta);
    });

    // Aviso em tempo real: aparece enquanto o nome tem de 1 a 2 caracteres
    $inputNome.on('input', function () {
        var tamanho = $.trim($inputNome.val()).length;
        var curto = tamanho > 0 && tamanho < 3;

        $inputNome.toggleClass('is-invalid', curto);
        $feedbackNome.toggleClass('d-none', !curto);
    });

    $formulario.on('submit', function (evento) {
        // Validação do nome (mínimo de 3 caracteres, igual ao backend)
        $inputNome.removeClass('is-invalid');
        $feedbackNome.addClass('d-none');
        if ($inputNome.length > 0 && $.trim($inputNome.val()).length < 3) {
            evento.preventDefault();
            $inputNome.addClass('is-invalid');
            $feedbackNome.removeClass('d-none');
            $inputNome.trigger('focus');
            return;
        }

        // No envio, a mensagem da senha passa a ser a de baixo do campo (evita texto repetido)
        $erroSenhaCurta.addClass('d-none');

        var senha = String($inputSenha.val() || '');
        var confirmacao = String($inputConfirmar.val() || '');
        // Como no servidor (Shield), os espaços das pontas não contam para o tamanho mínimo
        var senhaCurta = Array.from(aparar(senha)).length < minimoSenha;
        var erroSenha = '';
        var erroConfirmacao = '';

        if (aparar(senha) === '') {
            erroSenha = 'Informe a senha.';
        } else if (senhaCurta) {
            erroSenha = 'A senha deve ter pelo menos ' + minimoSenha + ' caracteres.';
        }

        if (aparar(confirmacao) === '') {
            erroConfirmacao = 'Confirme a senha.';
        } else if (confirmacao !== senha) {
            erroConfirmacao = 'As senhas informadas não correspondem.';
        } else if (senhaCurta) {
            erroConfirmacao = 'A confirmação deve ter pelo menos ' + minimoSenha + ' caracteres.';
        }

        mostrarErro($inputSenha, $feedbackSenha, erroSenha);
        mostrarErro($inputConfirmar, $feedbackDivergencia, erroConfirmacao);

        if (erroSenha !== '' || erroConfirmacao !== '') {
            evento.preventDefault();
            (erroSenha !== '' ? $inputSenha : $inputConfirmar).trigger('focus');
            return;
        }

        // Prevenção de múltiplos envios acidentais
        if ($formulario.data('enviando') === true) {
            evento.preventDefault();
            return;
        }

        var formEl = $formulario[0];
        if (formEl && formEl.checkValidity && !formEl.checkValidity()) {
            return;
        }

        if ($botaoSubmit.length > 0) {
            $formulario.data('enviando', true);
            $botaoSubmit.prop('disabled', true);

            var textoProcessando = $botaoSubmit.attr('data-texto-processando') || 'Processando...';
            $botaoSubmit.html('<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>' + textoProcessando);
        }
    });

    // Reativação dos botões ao navegar pelo histórico (pageshow)
    $(window).on('pageshow', function () {
        $formulario.data('enviando', false);
        if ($botaoSubmit.length > 0) {
            $botaoSubmit.prop('disabled', false);
            $botaoSubmit.html(textoOriginal);
        }
    });
});
