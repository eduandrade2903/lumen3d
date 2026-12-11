<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Lumen\Estoque\LocalRepository;
use Lumen\Producao3D\InsumoService;
use Lumen\Producao3D\ProdutoService;

$produtoService = new ProdutoService();
$insumoService = new InsumoService();
$localRepo = new LocalRepository();

// Processamento POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf_verify($_POST['_csrf_token'] ?? null);
        $acao = (string) ($_POST['acao'] ?? '');

        if ($acao === 'salvar') {
            $id = !empty($_POST['id']) ? (int) $_POST['id'] : null;
            $modo = strtoupper(trim((string) ($_POST['modo_producao'] ?? 'UNICA')));
            $tempoUnicoH = max(0, (int) ($_POST['tempo_unico_h'] ?? 0));
            $tempoUnicoM = max(0, (int) ($_POST['tempo_unico_m'] ?? 0));

            $fichaInsumos = $_POST['ficha_insumo_id'] ?? [];
            $fichaPartes = $_POST['ficha_parte_nome'] ?? [];
            $fichaQtds = $_POST['ficha_qtd'] ?? [];
            $fichaHoras = $_POST['ficha_tempo_h'] ?? [];
            $fichaMins = $_POST['ficha_tempo_m'] ?? [];

            $itensFicha = [];
            if (is_array($fichaInsumos)) {
                foreach ($fichaInsumos as $idx => $insId) {
                    $h = max(0, (int) ($fichaHoras[$idx] ?? 0));
                    $m = max(0, (int) ($fichaMins[$idx] ?? 0));
                    $itensFicha[] = [
                        'insumo_id'       => (int) $insId,
                        'parte_nome'      => (string) ($fichaPartes[$idx] ?? ''),
                        'quantidade_base' => parse_br_number($fichaQtds[$idx] ?? '0'),
                        'tempo_min'       => ($h * 60) + $m,
                    ];
                }
            }

            $produtoService->salvar([
                'sku'             => $_POST['sku'] ?? '',
                'nome'            => $_POST['nome'] ?? '',
                'natureza'        => $_POST['natureza'] ?? 'PRODUTO',
                'modo_producao'   => $modo,
                'preco_venda'     => parse_br_number($_POST['preco_venda'] ?? '0'),
                'estoque_minimo'  => parse_br_number($_POST['estoque_minimo'] ?? '0'),
                'tempo_unico_min' => ($tempoUnicoH * 60) + $tempoUnicoM,
                'peso_manual_g'   => parse_br_number($_POST['peso_manual_g'] ?? '0'),
                'custo_manual'    => parse_br_number($_POST['custo_manual'] ?? '0'),
            ], $itensFicha, $id);

            flash('success', $id ? 'Produto e ficha técnica atualizados com sucesso.' : 'Produto cadastrado com sucesso.');
            redirect('produtos.php');
        }

        if ($acao === 'produzir') {
            $produtoId = (int) ($_POST['produto_id'] ?? 0);
            $localId = (int) ($_POST['local_producao_id'] ?? 0);
            $qtdPecas = parse_br_number($_POST['quantidade'] ?? '0');
            $abaterFicha = !empty($_POST['abater_ficha']);
            $permitirNegativo = !empty($_POST['permitir_saldo_negativo']);
            $obs = trim((string) ($_POST['observacao'] ?? ''));

            $produtoService->registrarProducao(
                $produtoId,
                $localId,
                $qtdPecas,
                $abaterFicha,
                $permitirNegativo,
                $obs !== '' ? $obs : null
            );

            $msgAbate = $abaterFicha ? ' com abate automático dos insumos da ficha técnica' : ' sem abate de insumos';
            flash('success', "Produção registrada ({$qtdPecas} UN){$msgAbate}!");
            redirect('produtos.php');
        }

        if ($acao === 'alternar_ativo') {
            $id = (int) ($_POST['id'] ?? 0);
            $ficouAtivo = $produtoService->alternarAtivo($id);
            flash('info', $ficouAtivo ? 'Produto reativado com sucesso.' : 'Produto inativado (histórico preservado).');
            redirect('produtos.php');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
        $editParam = !empty($_POST['id']) ? '?editar=' . (int) $_POST['id'] : '';
        redirect('produtos.php' . $editParam);
    }
}

// Filtros GET
$filtros = [
    'busca'            => trim((string) ($_GET['busca'] ?? '')),
    'modo'             => trim((string) ($_GET['modo'] ?? '')),
    'incluir_inativos' => !empty($_GET['inativos']),
];

$produtos = $produtoService->listar($filtros);
$insumosAtivos = $insumoService->listar(['incluir_inativos' => false]);
$locaisAtivos = $localRepo->listar(true);
$oficinaPadrao = $localRepo->buscarOficinaPadrao();
$oficinaPadraoId = (int) ($oficinaPadrao['id'] ?? 0);

$editando = null;
if (!empty($_GET['editar'])) {
    $editando = $produtoService->buscarPorId((int) $_GET['editar']);
}

// KPIs dos produtos ativos
$kpiAtivos = 0;
$kpiOficina = 0.0;
$kpiLojas = 0.0;
$kpiValorPotencial = 0.0;

foreach ($produtoService->listar(['incluir_inativos' => false]) as $p) {
    $kpiAtivos++;
    $kpiOficina += max(0.0, (float) $p['saldo_oficina']);
    $kpiLojas += max(0.0, (float) $p['saldo_lojas']);
    $kpiValorPotencial += max(0.0, (float) $p['saldo_total']) * (float) $p['preco_venda'];
}

// Payload JSON seguro para JS (insumos disponíveis + fichas agrupadas p/ modal de produção)
$insumosPayload = array_map(static function (array $i): array {
    $detalhes = array_filter([$i['marca'] ?? null, $i['tipo_material'] ?? null, $i['cor'] ?? null]);
    return [
        'id'            => (int) $i['id'],
        'nome'          => (string) $i['nome'],
        'label'         => (string) $i['nome'] . (!empty($detalhes) ? ' (' . implode(' / ', $detalhes) . ')' : ''),
        'unidade_base'  => (string) $i['unidade_base_codigo'],
        'custo_por_base'=> (float) $i['custo_por_base'],
        'saldo_atual'   => (float) $i['saldo_total_base'],
    ];
}, $insumosAtivos);

$fichasProducaoPayload = [];
foreach ($produtos as $p) {
    $pid = (int) $p['id'];
    $fichasProducaoPayload[$pid] = $produtoService->agruparConsumoFicha($pid, 1.0);
}

$fichaEditandoPayload = [];
if ($editando && !empty($editando['ficha_tecnica'])) {
    foreach ($editando['ficha_tecnica'] as $ft) {
        $fichaEditandoPayload[] = [
            'insumo_id'       => (int) $ft['insumo_id'],
            'parte_nome'      => (string) ($ft['parte_nome'] ?? ''),
            'quantidade_base' => (float) $ft['quantidade_base'],
            'tempo_min'       => (int) $ft['tempo_min'],
        ];
    }
}

$modoAtual = $editando['modo_producao'] ?? 'UNICA';
$tempoUnicoTotal = (int) ($editando['tempo_impressao_min'] ?? 0);
$tempoUnicoH = intdiv($tempoUnicoTotal, 60);
$tempoUnicoM = $tempoUnicoTotal % 60;

$pageTitle = 'Produtos & Ficha Técnica';
$pageSubtitle = 'Precificação assistida por peso, composição Peça Única / Peça Montada e Ordem de Produção';

require LUMEN_ROOT . '/src/Views/layout/header.php';
?>

<!-- KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="kpi-card">
            <div class="kpi-label">Produtos Ativos</div>
            <div class="kpi-value text-gold"><?= $kpiAtivos ?></div>
            <div class="small text-muted-lumen">Catálogo de peças finais</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-net">
            <div class="kpi-label">Estoque Oficina</div>
            <div class="kpi-value text-net"><?= e(format_number_br($kpiOficina, 0)) ?> <span class="fs-6 fw-normal">UN</span></div>
            <div class="small text-muted-lumen">Prontas para envio / venda</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-commission">
            <div class="kpi-label">Estoque em Lojas</div>
            <div class="kpi-value text-commission"><?= e(format_number_br($kpiLojas, 0)) ?> <span class="fs-6 fw-normal">UN</span></div>
            <div class="small text-muted-lumen">Consignado / parceiros</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-gross">
            <div class="kpi-label">Valor Potencial (Venda)</div>
            <div class="kpi-value text-gross"><?= e(format_brl($kpiValorPotencial)) ?></div>
            <div class="small text-muted-lumen">Saldo total × preço de venda</div>
        </div>
    </div>
</div>

<!-- Formulário de Produto + Ficha Técnica + Precificação -->
<div class="lumen-card lumen-card-gold mb-4">
    <div class="lumen-card-header">
        <h3 class="lumen-card-title">
            <i class="bi bi-<?= $editando ? 'pencil-square' : 'box-seam' ?> me-2"></i>
            <?= $editando ? 'Editar Produto: ' . e($editando['nome']) : 'Novo Produto Final & Ficha Técnica' ?>
        </h3>
        <?php if ($editando): ?>
            <a href="produtos.php" class="btn btn-sm btn-outline-secondary">Cancelar Edição</a>
        <?php endif; ?>
    </div>

    <div class="p-3 p-lg-4">
        <form method="POST" action="produtos.php" id="formProduto">
            <?= csrf_field() ?>
            <input type="hidden" name="acao" value="salvar">
            <?php if ($editando): ?>
                <input type="hidden" name="id" value="<?= (int) $editando['id'] ?>">
            <?php endif; ?>

            <!-- Linha 1: Dados Gerais -->
            <div class="row g-3 mb-4">
                <div class="col-md-5">
                    <label for="nome" class="form-label small text-gold">Nome do Produto *</label>
                    <input type="text"
                           id="nome"
                           name="nome"
                           class="form-control"
                           required
                           placeholder="Ex.: Dragão Articulado Dourado 30cm"
                           value="<?= e($editando['nome'] ?? '') ?>">
                </div>
                <div class="col-md-2">
                    <label for="sku" class="form-label small text-gold">SKU</label>
                    <input type="text"
                           id="sku"
                           name="sku"
                           class="form-control"
                           placeholder="PRD-001"
                           value="<?= e($editando['sku'] ?? '') ?>">
                </div>
                <div class="col-md-3">
                    <label for="natureza" class="form-label small text-gold">Natureza</label>
                    <select id="natureza" name="natureza" class="form-select">
                        <?php $natAtual = $editando['natureza'] ?? 'PRODUTO'; ?>
                        <?php foreach (ProdutoService::NATUREZAS_PRODUTO as $k => $v): ?>
                            <option value="<?= e($k) ?>" <?= $natAtual === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label for="estoque_minimo" class="form-label small text-gold">Est. Mínimo (UN)</label>
                    <input type="text"
                           id="estoque_minimo"
                           name="estoque_minimo"
                           class="form-control"
                           data-mask="tnumeric"
                           data-decimals="0"
                           value="<?= e(format_number_br((float) ($editando['estoque_minimo'] ?? 0), 0)) ?>">
                </div>
            </div>

            <!-- Linha 2: Modo de Produção (Peça Única vs. Peça Montada) -->
            <div class="p-3 rounded bg-black bg-opacity-25 border border-secondary border-opacity-25 mb-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <div class="small text-gold fw-semibold text-uppercase">
                            <i class="bi bi-layers-half me-1"></i>Ficha Técnica &amp; Composição de Impressão
                        </div>
                        <div class="small text-muted-lumen">
                            Escolha se a peça é impressa de uma vez (múltiplas cores/filamentos) ou montada por partes.
                        </div>
                    </div>

                    <div class="btn-group" role="group" aria-label="Modo de produção">
                        <input type="radio"
                               class="btn-check"
                               name="modo_producao"
                               id="modoUnica"
                               value="UNICA"
                               <?= $modoAtual === 'UNICA' ? 'checked' : '' ?>>
                        <label class="btn btn-outline-gold btn-sm" for="modoUnica">
                            <i class="bi bi-box me-1"></i>Peça Única
                        </label>

                        <input type="radio"
                               class="btn-check"
                               name="modo_producao"
                               id="modoMontada"
                               value="MONTADA"
                               <?= $modoAtual === 'MONTADA' ? 'checked' : '' ?>>
                        <label class="btn btn-outline-gold btn-sm" for="modoMontada">
                            <i class="bi bi-puzzle me-1"></i>Peça Montada (Partes)
                        </label>
                    </div>
                </div>

                <!-- Tempo único (visível apenas no modo Peça Única) -->
                <div id="blocoTempoUnico" class="row g-2 align-items-end mb-3">
                    <div class="col-auto">
                        <label class="form-label small text-gold mb-1">Tempo Único de Impressão</label>
                        <div class="input-group input-group-sm" style="max-width: 240px;">
                            <input type="number"
                                   min="0"
                                   id="tempo_unico_h"
                                   name="tempo_unico_h"
                                   class="form-control text-end"
                                   value="<?= $tempoUnicoH ?>">
                            <span class="input-group-text">h</span>
                            <input type="number"
                                   min="0"
                                   max="59"
                                   id="tempo_unico_m"
                                   name="tempo_unico_m"
                                   class="form-control text-end"
                                   value="<?= $tempoUnicoM ?>">
                            <span class="input-group-text">min</span>
                        </div>
                    </div>
                    <div class="col small text-muted-lumen">
                        No modo Peça Única, adicione abaixo todos os filamentos/cores ou insumos usados nessa impressão.
                    </div>
                </div>

                <div id="avisoModoMontada" class="small text-gold mb-3 d-none">
                    <i class="bi bi-info-circle me-1"></i>
                    No modo <strong>Peça Montada</strong>, informe cada parte (ex.: <em>Cabeça</em>, <em>Corpo</em>, <em>Base</em>) com seu filamento, peso e tempo. O sistema soma o peso total, soma o tempo total e agrupa os filamentos repetidos para o abate!
                </div>

                <?php if (empty($insumosAtivos)): ?>
                    <div class="alert alert-warning py-2 small mb-2">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        Você ainda não cadastrou insumos/filamentos.
                        <a href="insumos.php" class="alert-link">Cadastre seus filamentos primeiro</a> para montar a ficha técnica.
                    </div>
                <?php endif; ?>

                <!-- Tabela dinâmica da Ficha Técnica -->
                <div class="table-responsive mb-2">
                    <table class="table table-lumen table-sm align-middle" id="tabelaFichaTecnica">
                        <thead>
                            <tr>
                                <th class="col-parte d-none" style="min-width: 170px;">Nome da Parte *</th>
                                <th style="min-width: 240px;">Filamento / Insumo *</th>
                                <th style="width: 155px;">Peso / Qtd *</th>
                                <th class="col-tempo-parte d-none" style="width: 190px;">Tempo da Parte</th>
                                <th class="text-end" style="width: 115px;">Custo Est.</th>
                                <th style="width: 48px;"></th>
                            </tr>
                        </thead>
                        <tbody id="fichaBody"></tbody>
                    </table>
                </div>

                <button type="button" id="btnAddLinhaFicha" class="btn btn-sm btn-outline-gold">
                    <i class="bi bi-plus-lg me-1"></i>
                    <span id="labelBtnAddLinha">Adicionar Filamento / Insumo</span>
                </button>
            </div>

            <!-- Linha 3: Resumo Consolidado (Agrupado) + Calculadora de Precificação por Peso -->
            <div class="row g-4 mb-3">
                <!-- Resumo da Ficha Técnica em tempo real -->
                <div class="col-lg-6">
                    <div class="p-3 rounded bg-black bg-opacity-25 border border-secondary border-opacity-25 h-100">
                        <div class="small text-gold fw-semibold text-uppercase mb-3">
                            <i class="bi bi-calculator me-1"></i>Resumo Consolidado da Peça
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-4">
                                <div class="p-2 rounded bg-dark bg-opacity-50">
                                    <div class="small text-muted-lumen">Peso Total</div>
                                    <div class="fw-bold text-gold-bright" id="resumoPesoTotal">0 g</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="p-2 rounded bg-dark bg-opacity-50">
                                    <div class="small text-muted-lumen">Tempo Total</div>
                                    <div class="fw-bold text-light" id="resumoTempoTotal">0min</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="p-2 rounded bg-dark bg-opacity-50">
                                    <div class="small text-muted-lumen">Custo Material</div>
                                    <div class="fw-bold text-commission" id="resumoCustoMaterial">R$ 0,00</div>
                                </div>
                            </div>
                        </div>

                        <div class="small text-muted-lumen mb-1">Consumo agrupado por filamento/insumo (dedução na produção):</div>
                        <div id="resumoAgrupadoContainer" class="small">
                            <span class="text-muted-lumen fst-italic">Adicione itens na ficha técnica para visualizar o agrupamento.</span>
                        </div>

                        <!-- Fallback manual caso o produto não tenha ficha técnica (ex.: revenda) -->
                        <div id="blocoManualSemFicha" class="row g-2 mt-3 pt-2 border-top border-secondary border-opacity-25 d-none">
                            <div class="col-6">
                                <label for="peso_manual_g" class="form-label small text-muted-lumen mb-1">Peso manual (g)</label>
                                <input type="text"
                                       id="peso_manual_g"
                                       name="peso_manual_g"
                                       class="form-control form-control-sm"
                                       data-mask="tnumeric"
                                       data-decimals="2"
                                       value="<?= e(format_number_br((float) ($editando['peso_total_g'] ?? 0), 2)) ?>">
                            </div>
                            <div class="col-6">
                                <label for="custo_manual" class="form-label small text-muted-lumen mb-1">Custo manual (R$)</label>
                                <input type="text"
                                       id="custo_manual"
                                       name="custo_manual"
                                       class="form-control form-control-sm"
                                       data-mask="tnumeric"
                                       data-decimals="2"
                                       value="<?= e(format_number_br((float) ($editando['custo_referencia'] ?? 0), 2)) ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Precificação Assistida por Peso -->
                <div class="col-lg-6">
                    <div class="p-3 rounded bg-black bg-opacity-25 border border-warning border-opacity-25 h-100 d-flex flex-column justify-content-between">
                        <div>
                            <div class="small text-gold fw-semibold text-uppercase mb-3">
                                <i class="bi bi-currency-dollar me-1"></i>Precificação por Peso &amp; Preço de Venda
                            </div>

                            <div class="row g-2 align-items-end mb-3">
                                <div class="col-5">
                                    <label for="calcTaxaPeso" class="form-label small text-muted-lumen mb-1">Taxa de Venda</label>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">R$</span>
                                        <input type="text"
                                               id="calcTaxaPeso"
                                               class="form-control"
                                               data-mask="tnumeric"
                                               data-decimals="2"
                                               value="0,00">
                                    </div>
                                </div>
                                <div class="col-4">
                                    <label for="calcBaseTaxa" class="form-label small text-muted-lumen mb-1">Base da Taxa</label>
                                    <select id="calcBaseTaxa" class="form-select form-select-sm">
                                        <option value="kg" selected>por Kg (1.000 g)</option>
                                        <option value="g">por Grama (1 g)</option>
                                    </select>
                                </div>
                                <div class="col-3">
                                    <button type="button" id="btnAplicarTaxa" class="btn btn-sm btn-outline-gold w-100">
                                        Aplicar
                                    </button>
                                </div>
                            </div>

                            <div class="small text-muted-lumen mb-3" id="previewTaxaCalculada">
                                Informe uma taxa por Kg ou Grama para sugerir automaticamente o preço a partir do peso total.
                            </div>

                            <div class="row g-2 align-items-end">
                                <div class="col-7">
                                    <label for="preco_venda" class="form-label small text-gold fw-semibold mb-1">
                                        Preço de Venda Final (Editável) *
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text">R$</span>
                                        <input type="text"
                                               id="preco_venda"
                                               name="preco_venda"
                                               class="form-control fw-bold text-gold-bright"
                                               data-mask="tnumeric"
                                               data-decimals="2"
                                               required
                                               value="<?= e(format_number_br((float) ($editando['preco_venda'] ?? 0), 2)) ?>">
                                    </div>
                                </div>
                                <div class="col-5">
                                    <div class="p-2 rounded bg-dark bg-opacity-50 text-end">
                                        <div class="small text-muted-lumen">Margem Estimada</div>
                                        <div class="fw-bold text-net" id="resumoMargem">R$ 0,00 (0%)</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 pt-2 border-top border-secondary border-opacity-25">
                            <button type="submit" class="btn btn-gold w-100">
                                <i class="bi bi-check2-circle me-1"></i>
                                <?= $editando ? 'Salvar Produto & Ficha Técnica' : 'Cadastrar Produto Final' ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Filtros e Tabela de Produtos -->
<div class="lumen-card mb-3">
    <div class="p-3">
        <form method="GET" action="produtos.php" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label for="filtroBusca" class="form-label small text-muted-lumen mb-1">Buscar Produto</label>
                <input type="text"
                       id="filtroBusca"
                       name="busca"
                       class="form-control form-control-sm"
                       placeholder="Nome ou SKU..."
                       value="<?= e($filtros['busca']) ?>">
            </div>
            <div class="col-md-3">
                <label for="filtroModo" class="form-label small text-muted-lumen mb-1">Modo</label>
                <select id="filtroModo" name="modo" class="form-select form-select-sm">
                    <option value="">Todos</option>
                    <?php foreach (ProdutoService::MODOS_PRODUCAO as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= $filtros['modo'] === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <div class="form-check mb-1">
                    <input class="form-check-input"
                           type="checkbox"
                           id="filtroInativos"
                           name="inativos"
                           value="1"
                           <?= $filtros['incluir_inativos'] ? 'checked' : '' ?>>
                    <label class="form-check-label small text-muted-lumen" for="filtroInativos">Inativos</label>
                </div>
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-outline-gold w-100"><i class="bi bi-search"></i></button>
                <?php if ($filtros['busca'] !== '' || $filtros['modo'] !== '' || $filtros['incluir_inativos']): ?>
                    <a href="produtos.php" class="btn btn-sm btn-outline-secondary" title="Limpar"><i class="bi bi-x-lg"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="lumen-card">
    <div class="lumen-card-header">
        <h3 class="lumen-card-title">
            <i class="bi bi-grid-3x3-gap me-2"></i>Catálogo de Produtos Finais
        </h3>
        <span class="badge badge-gold"><?= count($produtos) ?> produtos</span>
    </div>
    <div class="table-responsive">
        <table class="table table-lumen table-hover">
            <thead>
                <tr>
                    <th>Produto</th>
                    <th>Modo / Ficha</th>
                    <th class="text-end">Peso &amp; Tempo</th>
                    <th class="text-end">Custo / Venda</th>
                    <th class="text-end">Estoque (Ofic. / Lojas)</th>
                    <th class="text-end">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($produtos)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-4 text-muted-lumen">
                            Nenhum produto final cadastrado ainda. Monte o primeiro acima!
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($produtos as $prod): ?>
                        <?php
                        $ativo = (int) $prod['ativo'] === 1;
                        $pid = (int) $prod['id'];
                        $temFicha = (int) $prod['total_linhas_ficha'] > 0;
                        ?>
                        <tr class="<?= $ativo ? '' : 'opacity-50' ?>">
                            <td>
                                <div class="fw-semibold d-flex align-items-center gap-2 flex-wrap">
                                    <span><?= e($prod['nome']) ?></span>
                                    <?php if (!empty($prod['sku'])): ?>
                                        <span class="badge bg-secondary bg-opacity-25 text-muted-lumen"><?= e($prod['sku']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!$ativo): ?>
                                        <span class="badge bg-secondary">Inativo</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="small">
                                <span class="badge <?= $prod['modo_producao'] === 'MONTADA' ? 'bg-info bg-opacity-25 text-info border border-info border-opacity-25' : 'badge-gold' ?>">
                                    <?= $prod['modo_producao'] === 'MONTADA' ? 'Peça Montada' : 'Peça Única' ?>
                                </span>
                                <div class="text-muted-lumen mt-1">
                                    <?= (int) $prod['total_linhas_ficha'] ?> <?= $prod['modo_producao'] === 'MONTADA' ? 'parte(s)' : 'insumo(s)' ?>
                                </div>
                            </td>
                            <td class="text-end small">
                                <div class="fw-semibold text-gold-bright">
                                    <?= e(format_massa((float) $prod['peso_total_g'])) ?>
                                </div>
                                <div class="text-muted-lumen">
                                    <i class="bi bi-clock me-1"></i><?= e(format_tempo((int) $prod['tempo_impressao_min'])) ?>
                                </div>
                            </td>
                            <td class="text-end small">
                                <div class="fw-bold text-gross"><?= e(format_brl((float) $prod['preco_venda'])) ?></div>
                                <div class="text-muted-lumen">
                                    Custo: <?= e(format_brl((float) $prod['custo_referencia'])) ?>
                                    <span class="text-net">(<?= e(format_number_br((float) $prod['margem_percentual'], 1)) ?>%)</span>
                                </div>
                            </td>
                            <td class="text-end small">
                                <div>
                                    <strong class="text-net"><?= e(format_number_br((float) $prod['saldo_oficina'], 0)) ?></strong>
                                    <span class="text-muted-lumen">Ofic.</span>
                                    <span class="mx-1 text-muted-lumen">/</span>
                                    <strong class="text-commission"><?= e(format_number_br((float) $prod['saldo_lojas'], 0)) ?></strong>
                                    <span class="text-muted-lumen">Lojas</span>
                                </div>
                                <div class="text-muted-lumen">
                                    Total: <strong class="text-light"><?= e(format_number_br((float) $prod['saldo_total'], 0)) ?> UN</strong>
                                </div>
                            </td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <?php if ($ativo): ?>
                                        <button type="button"
                                                class="btn btn-gold btn-abrir-producao"
                                                title="Registrar Produção (com abate de filamentos)"
                                                data-bs-toggle="modal"
                                                data-bs-target="#modalProduzir"
                                                data-id="<?= $pid ?>"
                                                data-nome="<?= e($prod['nome']) ?>"
                                                data-tem-ficha="<?= $temFicha ? '1' : '0' ?>">
                                            <i class="bi bi-gear-wide-connected me-1"></i>Produzir
                                        </button>
                                    <?php endif; ?>
                                    <a href="produtos.php?editar=<?= $pid ?>"
                                       class="btn btn-outline-gold"
                                       title="Editar produto e ficha técnica">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <form method="POST" action="produtos.php" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="acao" value="alternar_ativo">
                                        <input type="hidden" name="id" value="<?= $pid ?>">
                                        <button type="submit"
                                                class="btn btn-outline-secondary"
                                                title="<?= $ativo ? 'Inativar' : 'Reativar' ?>">
                                            <i class="bi bi-<?= $ativo ? 'pause-circle' : 'play-circle' ?>"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal Ordem de Produção (Abate Agrupado de Ficha Técnica) -->
<div class="modal fade" id="modalProduzir" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content lumen-card lumen-card-gold">
            <form method="POST" action="produtos.php">
                <?= csrf_field() ?>
                <input type="hidden" name="acao" value="produzir">
                <input type="hidden" name="produto_id" id="prodModalId" value="">

                <div class="modal-header border-secondary border-opacity-25">
                    <h5 class="modal-title text-gold">
                        <i class="bi bi-gear-wide-connected me-2"></i>Registrar Ordem de Produção
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>

                <div class="modal-body">
                    <div class="p-2 rounded bg-black bg-opacity-25 mb-3">
                        <div class="small text-muted-lumen">Peça a ser produzida</div>
                        <div class="fw-bold text-light fs-6" id="prodModalNome">—</div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="prodModalQtd" class="form-label small text-gold">Quantidade Produzida (UN) *</label>
                            <input type="text"
                                   id="prodModalQtd"
                                   name="quantidade"
                                   class="form-control"
                                   data-mask="tnumeric"
                                   data-decimals="0"
                                   value="1"
                                   required>
                        </div>
                        <div class="col-md-8">
                            <label for="prodModalLocal" class="form-label small text-gold">Local de Produção / Entrada *</label>
                            <select id="prodModalLocal" name="local_producao_id" class="form-select" required>
                                <?php foreach ($locaisAtivos as $loc): ?>
                                    <option value="<?= (int) $loc['id'] ?>" <?= (int) $loc['id'] === $oficinaPadraoId ? 'selected' : '' ?>>
                                        <?= e($loc['nome']) ?> (<?= e($loc['tipo']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="prodModalAbater" name="abater_ficha" value="1" checked>
                        <label class="form-check-label text-light small" for="prodModalAbater">
                            Lançar <code>CONSUMO_PRODUCAO</code> abatendo automaticamente os filamentos/insumos da ficha técnica
                        </label>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="prodModalPermitirNeg" name="permitir_saldo_negativo" value="1">
                        <label class="form-check-label text-muted-lumen small" for="prodModalPermitirNeg">
                            Permitir concluir mesmo se algum insumo ficar com saldo negativo
                        </label>
                    </div>

                    <!-- Preview do abate agrupado -->
                    <div id="prodModalPreviewBox" class="p-3 rounded bg-black bg-opacity-25 border border-warning border-opacity-25 mb-3">
                        <div class="small text-gold fw-semibold mb-2">
                            <i class="bi bi-arrow-down-circle me-1"></i>Abate Previsto de Insumos (Agrupado)
                        </div>
                        <div id="prodModalPreviewLista" class="small"></div>
                    </div>

                    <div>
                        <label for="prodModalObs" class="form-label small text-gold">Observação</label>
                        <input type="text"
                               id="prodModalObs"
                               name="observacao"
                               class="form-control form-control-sm"
                               placeholder="Ex.: Impressora Bambu A1, lote de sexta-feira...">
                    </div>
                </div>

                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-gold">
                        <i class="bi bi-check2-circle me-1"></i>Confirmar Produção
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$insumosJson = json_encode($insumosPayload, $jsonFlags);
$fichaEditandoJson = json_encode($fichaEditandoPayload, $jsonFlags);
$fichasProducaoJson = json_encode($fichasProducaoPayload, $jsonFlags);

$pageScripts = <<<HTML
<script>
(function () {
    const INSUMOS = {$insumosJson};
    const FICHA_INICIAL = {$fichaEditandoJson};
    const FICHAS_PRODUCAO = {$fichasProducaoJson};

    const insumosMap = new Map(INSUMOS.map((i) => [String(i.id), i]));

    const radioUnica = document.getElementById('modoUnica');
    const radioMontada = document.getElementById('modoMontada');
    const blocoTempoUnico = document.getElementById('blocoTempoUnico');
    const avisoModoMontada = document.getElementById('avisoModoMontada');
    const labelBtnAddLinha = document.getElementById('labelBtnAddLinha');
    const fichaBody = document.getElementById('fichaBody');
    const btnAddLinha = document.getElementById('btnAddLinhaFicha');
    const blocoManualSemFicha = document.getElementById('blocoManualSemFicha');

    const inpTempoUnicoH = document.getElementById('tempo_unico_h');
    const inpTempoUnicoM = document.getElementById('tempo_unico_m');
    const inpPesoManual = document.getElementById('peso_manual_g');
    const inpCustoManual = document.getElementById('custo_manual');

    const elResumoPeso = document.getElementById('resumoPesoTotal');
    const elResumoTempo = document.getElementById('resumoTempoTotal');
    const elResumoCusto = document.getElementById('resumoCustoMaterial');
    const elResumoAgrupado = document.getElementById('resumoAgrupadoContainer');
    const elResumoMargem = document.getElementById('resumoMargem');

    const inpTaxaPeso = document.getElementById('calcTaxaPeso');
    const selBaseTaxa = document.getElementById('calcBaseTaxa');
    const btnAplicarTaxa = document.getElementById('btnAplicarTaxa');
    const elPreviewTaxa = document.getElementById('previewTaxaCalculada');
    const inpPrecoVenda = document.getElementById('preco_venda');

    let estadoAtual = { pesoTotalG: 0, tempoTotalMin: 0, custoTotal: 0 };

    function isMontada() {
        return radioMontada.checked;
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatarTempo(min) {
        const m = Math.max(0, Math.round(min));
        if (m === 0) return '0min';
        const h = Math.floor(m / 60);
        const r = m % 60;
        if (h > 0 && r > 0) return `\${h}h \${r}min`;
        if (h > 0) return `\${h}h`;
        return `\${r}min`;
    }

    function formatarUnidade(qtd, unBase) {
        if (unBase === 'g') return window.LumenNumeric.formatMassa(qtd);
        const trim = (s) => s.replace(/,0+\$/, '').replace(/(,\\d*?[1-9])0+\$/, '\$1');
        return `\${trim(window.LumenNumeric.format(qtd, 2))} \${unBase}`;
    }

    function buildInsumoOptions(selectedId) {
        const opts = ['<option value="">Selecione um insumo...</option>'];
        for (const i of INSUMOS) {
            const sel = String(i.id) === String(selectedId) ? 'selected' : '';
            opts.push(`<option value="\${i.id}" \${sel}>\${escapeHtml(i.label)} [\${escapeHtml(i.unidade_base)}]</option>`);
        }
        return opts.join('');
    }

    function criarLinhaFicha(dados = {}) {
        const tr = document.createElement('tr');
        const montada = isMontada();
        const tempoMin = parseInt(dados.tempo_min ?? 0, 10) || 0;
        const h = Math.floor(tempoMin / 60);
        const m = tempoMin % 60;
        const insumo = insumosMap.get(String(dados.insumo_id ?? ''));
        const unBase = insumo ? insumo.unidade_base : 'g';
        const dec = unBase === 'UN' ? 0 : 2;
        const qtdFormatada = window.LumenNumeric.format(Number(dados.quantidade_base ?? 0), dec);

        tr.innerHTML = `
            <td class="col-parte \${montada ? '' : 'd-none'}">
                <input type="text"
                       name="ficha_parte_nome[]"
                       class="form-control form-control-sm input-parte"
                       placeholder="Ex.: Cabeça, Corpo..."
                       value="\${escapeHtml(dados.parte_nome ?? '')}"
                       \${montada ? 'required' : ''}>
            </td>
            <td>
                <select name="ficha_insumo_id[]" class="form-select form-select-sm select-insumo">
                    \${buildInsumoOptions(dados.insumo_id ?? '')}
                </select>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="text"
                           name="ficha_qtd[]"
                           class="form-control input-qtd"
                           data-mask="tnumeric"
                           data-decimals="\${dec}"
                           value="\${qtdFormatada}">
                    <span class="input-group-text sufixo-un">\${escapeHtml(unBase)}</span>
                </div>
            </td>
            <td class="col-tempo-parte \${montada ? '' : 'd-none'}">
                <div class="input-group input-group-sm">
                    <input type="number" min="0" name="ficha_tempo_h[]" class="form-control text-end input-th" value="\${h}">
                    <span class="input-group-text">h</span>
                    <input type="number" min="0" max="59" name="ficha_tempo_m[]" class="form-control text-end input-tm" value="\${m}">
                    <span class="input-group-text">m</span>
                </div>
            </td>
            <td class="text-end small text-muted-lumen col-custo-linha">R$ 0,00</td>
            <td class="text-end">
                <button type="button" class="btn btn-sm btn-outline-danger btn-remover-linha" title="Remover">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;

        fichaBody.appendChild(tr);
        recalcularTudo();
    }

    function aplicarVisibilidadeModo() {
        const montada = isMontada();
        blocoTempoUnico.classList.toggle('d-none', montada);
        avisoModoMontada.classList.toggle('d-none', !montada);
        labelBtnAddLinha.textContent = montada ? 'Adicionar Parte da Peça' : 'Adicionar Filamento / Insumo';

        document.querySelectorAll('#tabelaFichaTecnica .col-parte').forEach((el) => {
            el.classList.toggle('d-none', !montada);
            const inp = el.querySelector('.input-parte');
            if (inp) inp.required = montada;
        });

        document.querySelectorAll('#tabelaFichaTecnica .col-tempo-parte').forEach((el) => {
            el.classList.toggle('d-none', !montada);
        });

        recalcularTudo();
    }

    function recalcularTudo() {
        const linhas = fichaBody.querySelectorAll('tr');
        let pesoTotalG = 0;
        let tempoPartesMin = 0;
        let custoTotal = 0;
        let linhasValidas = 0;
        const agrupado = new Map();

        linhas.forEach((tr) => {
            const sel = tr.querySelector('.select-insumo');
            const inpQtd = tr.querySelector('.input-qtd');
            const sufixo = tr.querySelector('.sufixo-un');
            const elCustoLinha = tr.querySelector('.col-custo-linha');
            const insumo = insumosMap.get(String(sel.value));

            if (insumo) {
                sufixo.textContent = insumo.unidade_base;
            }

            const qtd = window.LumenNumeric.parse(inpQtd.value);
            const h = Math.max(0, parseInt(tr.querySelector('.input-th')?.value || '0', 10) || 0);
            const m = Math.max(0, parseInt(tr.querySelector('.input-tm')?.value || '0', 10) || 0);

            if (insumo && qtd > 0) {
                linhasValidas++;
                const custoLinha = qtd * insumo.custo_por_base;
                custoTotal += custoLinha;
                elCustoLinha.textContent = 'R$ ' + window.LumenNumeric.format(custoLinha, 2);

                if (insumo.unidade_base === 'g') {
                    pesoTotalG += qtd;
                }

                if (isMontada()) {
                    tempoPartesMin += (h * 60) + m;
                }

                const prev = agrupado.get(insumo.id) || { insumo, qtd: 0, custo: 0 };
                prev.qtd += qtd;
                prev.custo += custoLinha;
                agrupado.set(insumo.id, prev);
            } else {
                elCustoLinha.textContent = 'R$ 0,00';
            }
        });

        const usarManual = linhasValidas === 0;
        blocoManualSemFicha.classList.toggle('d-none', !usarManual);

        if (usarManual) {
            pesoTotalG = window.LumenNumeric.parse(inpPesoManual.value);
            custoTotal = window.LumenNumeric.parse(inpCustoManual.value);
        }

        const tempoTotalMin = isMontada()
            ? tempoPartesMin
            : ((Math.max(0, parseInt(inpTempoUnicoH.value || '0', 10) || 0) * 60) + (Math.max(0, parseInt(inpTempoUnicoM.value || '0', 10) || 0)));

        estadoAtual = { pesoTotalG, tempoTotalMin, custoTotal };

        elResumoPeso.textContent = window.LumenNumeric.formatMassa(pesoTotalG);
        elResumoTempo.textContent = formatarTempo(tempoTotalMin);
        elResumoCusto.textContent = 'R$ ' + window.LumenNumeric.format(custoTotal, 2);

        if (agrupado.size === 0) {
            elResumoAgrupado.innerHTML = '<span class="text-muted-lumen fst-italic">Nenhum insumo selecionado na ficha técnica.</span>';
        } else {
            const badges = [];
            agrupado.forEach(({ insumo, qtd, custo }) => {
                badges.push(`
                    <div class="d-flex justify-content-between py-1 border-bottom border-secondary border-opacity-25">
                        <span class="text-light">\${escapeHtml(insumo.label)}</span>
                        <span>
                            <strong class="text-gold-bright">\${escapeHtml(formatarUnidade(qtd, insumo.unidade_base))}</strong>
                            <span class="text-muted-lumen ms-1">(R$ \${window.LumenNumeric.format(custo, 2)})</span>
                        </span>
                    </div>
                `);
            });
            elResumoAgrupado.innerHTML = badges.join('');
        }

        atualizarPreviewTaxa(false);
        atualizarMargem();
    }

    function calcularSugestaoPreco() {
        const taxa = window.LumenNumeric.parse(inpTaxaPeso.value);
        if (taxa <= 0 || estadoAtual.pesoTotalG <= 0) {
            return 0;
        }
        return selBaseTaxa.value === 'kg'
            ? (estadoAtual.pesoTotalG / 1000) * taxa
            : estadoAtual.pesoTotalG * taxa;
    }

    function atualizarPreviewTaxa(aplicarNoInput) {
        const sugestao = calcularSugestaoPreco();
        if (sugestao > 0) {
            elPreviewTaxa.innerHTML = `Preço sugerido pelo peso (\${window.LumenNumeric.formatMassa(estadoAtual.pesoTotalG)}): <strong class="text-gold-bright">R$ \${window.LumenNumeric.format(sugestao, 2)}</strong>`;
            if (aplicarNoInput) {
                inpPrecoVenda.value = window.LumenNumeric.format(sugestao, 2);
                atualizarMargem();
            }
        } else {
            elPreviewTaxa.textContent = 'Informe uma taxa por Kg ou Grama para sugerir automaticamente o preço a partir do peso total.';
        }
    }

    function atualizarMargem() {
        const venda = window.LumenNumeric.parse(inpPrecoVenda.value);
        const margemVal = venda - estadoAtual.custoTotal;
        const margemPct = venda > 0 ? (margemVal / venda) * 100 : 0;
        elResumoMargem.textContent = `R$ \${window.LumenNumeric.format(margemVal, 2)} (\${window.LumenNumeric.format(margemPct, 1)}%)`;
        elResumoMargem.classList.toggle('text-net', margemVal >= 0);
        elResumoMargem.classList.toggle('text-danger', margemVal < 0);
    }

    // Eventos da ficha técnica (delegação)
    fichaBody.addEventListener('change', (e) => {
        if (e.target.matches('.select-insumo')) {
            const tr = e.target.closest('tr');
            const insumo = insumosMap.get(String(e.target.value));
            if (insumo && tr) {
                const inpQtd = tr.querySelector('.input-qtd');
                inpQtd.dataset.decimals = insumo.unidade_base === 'UN' ? '0' : '2';
                window.LumenNumeric.formatInput(inpQtd);
            }
        }
        recalcularTudo();
    });

    fichaBody.addEventListener('input', recalcularTudo);

    fichaBody.addEventListener('click', (e) => {
        const btnRem = e.target.closest('.btn-remover-linha');
        if (!btnRem) return;
        btnRem.closest('tr').remove();
        recalcularTudo();
    });

    btnAddLinha.addEventListener('click', () => criarLinhaFicha());
    radioUnica.addEventListener('change', aplicarVisibilidadeModo);
    radioMontada.addEventListener('change', aplicarVisibilidadeModo);

    inpTempoUnicoH.addEventListener('input', recalcularTudo);
    inpTempoUnicoM.addEventListener('input', recalcularTudo);
    inpPesoManual.addEventListener('input', recalcularTudo);
    inpCustoManual.addEventListener('input', recalcularTudo);

    inpTaxaPeso.addEventListener('input', () => atualizarPreviewTaxa(true));
    selBaseTaxa.addEventListener('change', () => atualizarPreviewTaxa(true));
    btnAplicarTaxa.addEventListener('click', () => atualizarPreviewTaxa(true));
    inpPrecoVenda.addEventListener('input', atualizarMargem);

    // Inicializa ficha existente (em edição) ou 1 linha vazia se houver insumos
    if (FICHA_INICIAL.length > 0) {
        FICHA_INICIAL.forEach((linha) => criarLinhaFicha(linha));
    } else if (INSUMOS.length > 0) {
        criarLinhaFicha();
    }
    aplicarVisibilidadeModo();

    // ---- Modal Ordem de Produção ----
    let prodModalAtualId = null;
    const prodModalId = document.getElementById('prodModalId');
    const prodModalNome = document.getElementById('prodModalNome');
    const prodModalQtd = document.getElementById('prodModalQtd');
    const prodModalAbater = document.getElementById('prodModalAbater');
    const prodModalPreviewBox = document.getElementById('prodModalPreviewBox');
    const prodModalPreviewLista = document.getElementById('prodModalPreviewLista');

    function atualizarPreviewProducao() {
        const ficha = FICHAS_PRODUCAO[prodModalAtualId] || [];
        const qtdPecas = Math.max(0, window.LumenNumeric.parse(prodModalQtd.value));
        const abater = prodModalAbater.checked;

        prodModalPreviewBox.classList.toggle('d-none', !abater);
        if (!abater) return;

        if (ficha.length === 0) {
            prodModalPreviewLista.innerHTML = '<span class="text-muted-lumen">Este produto não possui ficha técnica cadastrada — será lançada apenas a entrada da peça pronta.</span>';
            return;
        }

        const linhasHtml = ficha.map((item) => {
            const total = item.qtd_base_unitaria * qtdPecas;
            const partesTxt = item.partes ? `<span class="text-muted-lumen"> (\${escapeHtml(item.partes)})</span>` : '';
            return `
                <div class="d-flex justify-content-between py-1 border-bottom border-secondary border-opacity-25">
                    <span>\${escapeHtml(item.insumo_nome)}\${partesTxt}</span>
                    <strong class="text-commission">- \${escapeHtml(formatarUnidade(total, item.unidade_base_codigo))}</strong>
                </div>
            `;
        });

        prodModalPreviewLista.innerHTML = linhasHtml.join('');
    }

    document.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-abrir-producao');
        if (!btn) return;

        prodModalAtualId = btn.dataset.id;
        prodModalId.value = prodModalAtualId;
        prodModalNome.textContent = btn.dataset.nome || '—';
        prodModalQtd.value = '1';
        prodModalAbater.checked = btn.dataset.temFicha === '1';
        atualizarPreviewProducao();
    });

    prodModalQtd.addEventListener('input', atualizarPreviewProducao);
    prodModalAbater.addEventListener('change', atualizarPreviewProducao);
})();
</script>
HTML;

require LUMEN_ROOT . '/src/Views/layout/footer.php';
