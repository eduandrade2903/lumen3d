/**
 * LumenNumeric — Máscara numérica padrão Adianti (TNumeric)
 *
 * Comportamento:
 * - Digitação da direita para a esquerda (estilo calculadora/PDV).
 * - Cursor sempre travado à direita do input.
 * - Delegação global de eventos (document.addEventListener) para suportar
 *   automaticamente inputs adicionados dinamicamente no DOM.
 *
 * Uso no HTML:
 *   <input type="text" data-mask="tnumeric" data-decimals="2" value="0,00">
 *
 * Atributos opcionais:
 *   data-decimals="2"        (padrão: 2; use "0" para inteiros ou "3" para kg preciso)
 *   data-decimal-sep=","     (padrão: ",")
 *   data-thousand-sep="."    (padrão: ".")
 */
(function (window, document) {
    'use strict';

    const SELECTOR = 'input[data-mask="tnumeric"]';

    function getConfig(input) {
        const parsedDecimals = parseInt(input.dataset.decimals ?? '2', 10);
        return {
            decimals: Number.isNaN(parsedDecimals) || parsedDecimals < 0 ? 2 : parsedDecimals,
            decimalSep: input.dataset.decimalSep ?? ',',
            thousandSep: input.dataset.thousandSep ?? '.',
        };
    }

    function lockCursorRight(input) {
        if (document.activeElement !== input) {
            return;
        }
        const len = input.value.length;
        try {
            input.setSelectionRange(len, len);
        } catch (_) {
            // Ignora tipos de input que não suportam setSelectionRange
        }
    }

    function addThousandSeparators(intStr, thousandSep) {
        return intStr.replace(/\B(?=(\d{3})+(?!\d))/g, thousandSep);
    }

    /**
     * Formata uma string contendo apenas dígitos (representando o menor incremento)
     * no padrão TNumeric da direita para a esquerda.
     */
    function formatFromDigits(rawDigits, config) {
        let digits = String(rawDigits).replace(/\D/g, '');
        digits = digits.replace(/^0+/, '');

        if (config.decimals === 0) {
            const intPart = digits === '' ? '0' : digits;
            return addThousandSeparators(intPart, config.thousandSep);
        }

        const minLen = config.decimals + 1;
        digits = digits.padStart(minLen, '0');

        const splitAt = digits.length - config.decimals;
        const intPart = digits.slice(0, splitAt);
        const decPart = digits.slice(splitAt);

        return addThousandSeparators(intPart, config.thousandSep) + config.decimalSep + decPart;
    }

    /**
     * Converte string formatada PT-BR (ex.: "1.250,50") para Number JS (1250.5).
     */
    function parse(value, decimalSep = ',', thousandSep = '.') {
        if (typeof value === 'number') {
            return Number.isFinite(value) ? value : 0;
        }
        if (!value) {
            return 0;
        }
        let str = String(value).trim().replace(/[^\d.,-]/g, '');
        if (decimalSep !== '.') {
            if (thousandSep) {
                str = str.split(thousandSep).join('');
            }
            str = str.replace(decimalSep, '.');
        } else if (thousandSep) {
            str = str.split(thousandSep).join('');
        }
        const num = parseFloat(str);
        return Number.isFinite(num) ? num : 0;
    }

    /**
     * Formata um Number JS para string PT-BR.
     */
    function format(num, decimals = 2, decimalSep = ',', thousandSep = '.') {
        const safe = Number.isFinite(Number(num)) ? Number(num) : 0;
        const negative = safe < 0 ? '-' : '';
        const fixed = Math.abs(safe).toFixed(decimals);
        const [intPart, decPart] = fixed.split('.');
        const formattedInt = addThousandSeparators(intPart, thousandSep);
        return decimals > 0
            ? negative + formattedInt + decimalSep + decPart
            : negative + formattedInt;
    }

    /**
     * Formatação visual de massa (Kg <-> g) sincronizada com o helper PHP format_massa().
     */
    function formatMassa(gramas) {
        const g = Number.isFinite(Number(gramas)) ? Number(gramas) : 0;
        const trimZeros = (str) => str.replace(/,0+$/, '').replace(/(,\d*?[1-9])0+$/, '$1');

        if (Math.abs(g) >= 1000) {
            const kgFmt = trimZeros(format(g / 1000, 3));
            const gFmt = trimZeros(format(g, 2));
            return `${kgFmt} kg (${gFmt} g)`;
        }

        return `${trimZeros(format(g, 2))} g`;
    }

    function applyValue(input, formattedValue) {
        input.value = formattedValue;
        lockCursorRight(input);
        input.dataset.tnumericInternal = '1';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        delete input.dataset.tnumericInternal;
    }

    // 1. Trava cursor à direita ao focar ou clicar
    document.addEventListener('focusin', (event) => {
        const input = event.target;
        if (!input || !input.matches || !input.matches(SELECTOR)) return;

        const cfg = getConfig(input);
        if (input.value.trim() === '') {
            input.value = formatFromDigits('', cfg);
        } else {
            input.value = format(parse(input.value, cfg.decimalSep, cfg.thousandSep), cfg.decimals, cfg.decimalSep, cfg.thousandSep);
        }

        requestAnimationFrame(() => lockCursorRight(input));
    });

    document.addEventListener('click', (event) => {
        const input = event.target;
        if (!input || !input.matches || !input.matches(SELECTOR)) return;
        requestAnimationFrame(() => lockCursorRight(input));
    });

    // 2. Intercepta teclas para digitação direita -> esquerda e cursor travado
    document.addEventListener('keydown', (event) => {
        const input = event.target;
        if (!input || !input.matches || !input.matches(SELECTOR)) return;
        if (input.readOnly || input.disabled) return;

        // Permite atalhos do navegador (Ctrl/Cmd + C, V, X, A, R) e teclas de navegação de formulário
        if (event.ctrlKey || event.metaKey || event.altKey) return;
        if (['Tab', 'Enter', 'Escape'].includes(event.key)) return;

        // Impede mover o cursor para a esquerda ou meio do texto
        if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            lockCursorRight(input);
            return;
        }

        const cfg = getConfig(input);
        const currentDigits = input.value.replace(/\D/g, '');

        // Dígito 0-9: empurra pela direita
        if (/^[0-9]$/.test(event.key)) {
            event.preventDefault();
            const nextDigits = (currentDigits === '0' ? '' : currentDigits) + event.key;
            applyValue(input, formatFromDigits(nextDigits, cfg));
            return;
        }

        // Backspace: remove o dígito mais à direita
        if (event.key === 'Backspace') {
            event.preventDefault();
            const nextDigits = currentDigits.slice(0, -1);
            applyValue(input, formatFromDigits(nextDigits, cfg));
            return;
        }

        // Delete: zera o campo rapidamente
        if (event.key === 'Delete') {
            event.preventDefault();
            applyValue(input, formatFromDigits('', cfg));
            return;
        }

        // Bloqueia letras e outros caracteres inválidos
        event.preventDefault();
    });

    // 3. Suporte a colar (Ctrl+V) valores formatados ou decimais
    document.addEventListener('paste', (event) => {
        const input = event.target;
        if (!input || !input.matches || !input.matches(SELECTOR)) return;
        if (input.readOnly || input.disabled) return;

        event.preventDefault();
        const cfg = getConfig(input);
        const pasted = (event.clipboardData || window.clipboardData).getData('text');
        const parsed = parse(pasted, cfg.decimalSep, cfg.thousandSep);
        applyValue(input, format(parsed, cfg.decimals, cfg.decimalSep, cfg.thousandSep));
    });

    // 4. Fallback para teclados móveis / preenchimento programático
    document.addEventListener('input', (event) => {
        const input = event.target;
        if (!input || !input.matches || !input.matches(SELECTOR)) return;
        if (input.dataset.tnumericInternal === '1') return;

        const cfg = getConfig(input);
        const digits = input.value.replace(/\D/g, '');
        input.value = formatFromDigits(digits, cfg);
        lockCursorRight(input);
    });

    // API pública reutilizável em todos os módulos do ERP
    window.LumenNumeric = {
        parse,
        format,
        formatMassa,
        formatInput(input) {
            if (!input) return;
            const cfg = getConfig(input);
            input.value = format(parse(input.value, cfg.decimalSep, cfg.thousandSep), cfg.decimals, cfg.decimalSep, cfg.thousandSep);
        },
    };
})(window, document);
