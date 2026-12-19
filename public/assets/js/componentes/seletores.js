/**
 * Seletores reutilizáveis do template (Select2 e bootstrap-datepicker) já configurados em pt-BR.
 *
 * Requer, nesta ordem: vendor.bundle.base.js (jQuery), select2.min.js e bootstrap-datepicker.min.js.
 * Uso: PlanificaSeletores.iniciarSelect2($select) e PlanificaSeletores.iniciarPeriodo($inicio, $fim).
 */
(function ($) {
    'use strict';

    if ($.fn.datepicker) {
        $.fn.datepicker.dates['pt-BR'] = {
            days: ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'],
            daysShort: ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'],
            daysMin: ['Do', 'Se', 'Te', 'Qa', 'Qi', 'Sx', 'Sa'],
            months: ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto',
                'Setembro', 'Outubro', 'Novembro', 'Dezembro'],
            monthsShort: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'],
            today: 'Hoje',
            monthsTitle: 'Meses',
            clear: 'Limpar',
            weekStart: 0,
            format: 'dd/mm/yyyy'
        };
    }

    var IDIOMA_SELECT2 = {
        errorLoading: function () { return 'Não foi possível carregar os resultados.'; },
        inputTooLong: function () { return 'Texto muito longo.'; },
        inputTooShort: function () { return 'Digite mais caracteres.'; },
        loadingMore: function () { return 'Carregando mais resultados…'; },
        maximumSelected: function () { return 'Limite de itens selecionados atingido.'; },
        noResults: function () { return 'Nenhum resultado encontrado'; },
        searching: function () { return 'Buscando…'; },
        removeAllItems: function () { return 'Remover todos os itens'; }
    };

    function doisDigitos(numero) {
        return (numero < 10 ? '0' : '') + numero;
    }

    /** Data escolhida no seletor no formato aceito pelo back-end (AAAA-MM-DD), ou '' se vazio. */
    function dataIso($campo) {
        var data = $campo.datepicker('getDate');
        if (!(data instanceof Date) || isNaN(data.getTime())) return '';

        return data.getFullYear() + '-' + doisDigitos(data.getMonth() + 1) + '-' + doisDigitos(data.getDate());
    }

    /**
     * Select2 com busca, botão de limpar e textos em português.
     * Opções extras (ex.: { tags: true }) são repassadas ao plugin.
     */
    function iniciarSelect2($selects, opcoes) {
        $selects.each(function () {
            var $select = $(this);
            $select.select2($.extend({
                language: IDIOMA_SELECT2,
                width: '100%',
                allowClear: true,
                placeholder: $select.data('placeholder') || 'Todos'
            }, opcoes || {}));
        });
    }

    /**
     * Par de datas "de/até": a data final nunca fica antes da inicial (e vice-versa)
     * e, por padrão, nenhuma das duas passa de hoje.
     */
    function iniciarPeriodo($inicio, $fim, opcoes) {
        var config = $.extend({
            language: 'pt-BR',
            format: 'dd/mm/yyyy',
            autoclose: true,
            clearBtn: true,
            todayHighlight: true,
            enableOnReadonly: true,
            orientation: 'bottom auto',
            endDate: '0d'
        }, opcoes || {});

        $inicio.add($fim).datepicker(config);

        $inicio.on('changeDate clearDate', function () {
            $fim.datepicker('setStartDate', $inicio.datepicker('getDate') || config.startDate || false);
        });

        $fim.on('changeDate clearDate', function () {
            $inicio.datepicker('setEndDate', $fim.datepicker('getDate') || config.endDate || false);
        });
    }

    function limparData($campo) {
        $campo.datepicker('clearDates');
    }

    window.PlanificaSeletores = {
        iniciarSelect2: iniciarSelect2,
        iniciarPeriodo: iniciarPeriodo,
        dataIso: dataIso,
        limparData: limparData
    };
})(jQuery);
