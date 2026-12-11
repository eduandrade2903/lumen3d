<?php

declare(strict_types=1);

/**
 * Escapa saída HTML para prevenir XSS.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Gera ou retorna o token CSRF da sessão atual.
 */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_csrf_token'];
}

/**
 * Retorna o input hidden pronto para formulários POST.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Valida o token CSRF recebido via POST.
 */
function csrf_verify(?string $token): void
{
    $expected = $_SESSION['_csrf_token'] ?? '';
    if ($expected === '' || !is_string($token) || !hash_equals($expected, $token)) {
        http_response_code(403);
        throw new RuntimeException('Sessão expirada ou token de segurança inválido. Recarregue a página e tente novamente.');
    }
}

/**
 * Registra uma mensagem flash na sessão (success, danger, warning, info).
 */
function flash(string $type, string $message): void
{
    $_SESSION['_flashes'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

/**
 * Consome e retorna todas as mensagens flash pendentes.
 *
 * @return array<int, array{type: string, message: string}>
 */
function get_flashes(): array
{
    $flashes = $_SESSION['_flashes'] ?? [];
    unset($_SESSION['_flashes']);

    return $flashes;
}

/**
 * Redireciona via HTTP e encerra a execução.
 */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Converte números formatados no padrão PT-BR / TNumeric (ex.: "1.250,50") para float.
 */
function parse_br_number(string|int|float|null $value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }

    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }

    $clean = trim($value);
    $clean = str_replace(['R$', ' '], '', $clean);

    // Se houver vírgula, assume padrão brasileiro (ponto = milhar, vírgula = decimal)
    if (str_contains($clean, ',')) {
        $clean = str_replace('.', '', $clean);
        $clean = str_replace(',', '.', $clean);
    }

    return is_numeric($clean) ? (float) $clean : 0.0;
}

/**
 * Formata número no padrão brasileiro sem zeros decimais desnecessários quando solicitado.
 */
function format_number_br(float $value, int $decimals = 2, bool $trimTrailingZeros = false): string
{
    $formatted = number_format($value, $decimals, ',', '.');

    if ($trimTrailingZeros && $decimals > 0) {
        $formatted = rtrim($formatted, '0');
        $formatted = rtrim($formatted, ',');
    }

    return $formatted;
}

/**
 * Formata valor monetário em Real Brasileiro (R$).
 */
function format_brl(float $value): string
{
    $prefix = $value < 0 ? '-R$ ' : 'R$ ';
    return $prefix . number_format(abs($value), 2, ',', '.');
}

/**
 * Regra de exibição de massa (Kg <-> g):
 * - >= 1000g: exibe "1 kg (1.000 g)" ou "1,25 kg (1.250 g)"
 * - < 1000g:  exibe "400 g" ou "125,5 g"
 */
function format_massa(float $gramas): string
{
    $abs = abs($gramas);

    if ($abs >= 1000.0) {
        $kg = $gramas / 1000.0;
        $kgFmt = format_number_br($kg, 3, true);
        $gFmt = format_number_br($gramas, 2, true);
        return "{$kgFmt} kg ({$gFmt} g)";
    }

    return format_number_br($gramas, 2, true) . ' g';
}

/**
 * Formatador global de quantidades do ERP a partir da unidade base armazenada no banco.
 */
function format_quantidade(float $qtdBase, string $unidadeBase): string
{
    return match ($unidadeBase) {
        'g' => format_massa($qtdBase),
        'ml' => abs($qtdBase) >= 1000.0
            ? format_number_br($qtdBase / 1000.0, 3, true) . ' L (' . format_number_br($qtdBase, 2, true) . ' ml)'
            : format_number_br($qtdBase, 2, true) . ' ml',
        'cm' => abs($qtdBase) >= 100.0
            ? format_number_br($qtdBase / 100.0, 2, true) . ' m (' . format_number_br($qtdBase, 2, true) . ' cm)'
            : format_number_br($qtdBase, 2, true) . ' cm',
        default => format_number_br($qtdBase, 2, true) . ' ' . $unidadeBase,
    };
}

/**
 * Converte quantidade informada em qualquer unidade para a unidade base usando o fator da tabela unidades_medida.
 */
function converter_para_base(float $quantidade, float $fatorParaBase): float
{
    return round($quantidade * $fatorParaBase, 4);
}

/**
 * Formata minutos inteiros em formato legível (ex.: 150 -> "2h 30min").
 */
function format_tempo(int $minutos): string
{
    if ($minutos <= 0) {
        return '0min';
    }

    $horas = intdiv($minutos, 60);
    $resto = $minutos % 60;

    if ($horas > 0 && $resto > 0) {
        return "{$horas}h {$resto}min";
    }

    if ($horas > 0) {
        return "{$horas}h";
    }

    return "{$resto}min";
}

/**
 * Retorna a classe CSS 'active' quando a página atual corresponde ao item de menu.
 */
function active_nav(string $scriptName): string
{
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    return $current === $scriptName ? 'active' : '';
}
