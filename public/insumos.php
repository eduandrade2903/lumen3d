<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Lumen\Estoque\LocalRepository;
use Lumen\Producao3D\InsumoService;

$insumoService = new InsumoService();
$localRepo = new LocalRepository();

// Processamento POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf_verify($_POST['_csrf_token'] ?? null);
        $acao = (string) ($_POST['acao'] ?? '');

        if ($acao === 'salvar') {
            $id = !empty($_POST['id']) ? (int) $_POST['id'] : null;
            $insumoService->salvar([
                'sku'                      => $_POST['sku'] ?? '',
                'nome'                     => $_POST['nome'] ?? '',
                'natureza'                 => $_POST['natureza'] ?? 'INSUMO',
                'unidade_base_codigo'      => $_POST['unidade_base_codigo'] ?? 'g',
                'custo_referencia'         => parse_br_number($_POST['custo_referencia'] ?? '0'),
                'estoque_minimo'           => parse_br_number($_POST['estoque_minimo'] ?? '0'),
                'marca'                    => $_POST['marca'] ?? '',
                'tipo_material'            => $_POST['tipo_material'] ?? '',
                'cor'                      => $_POST['cor'] ?? '',
                'estoque_inicial_qtd'      => parse_br_number($_POST['estoque_inicial_qtd'] ?? '0'),
                'estoque_inicial_unidade'  => $_POST['estoque_inicial_unidade'] ?? 'kg',
                'estoque_inicial_local_id' => !empty($_POST['estoque_inicial_local_id']) ? (int) $_POST['estoque_inicial_local_id'] : null,
            ], $id);

            flash('success', $id ? 'Insumo atualizado com sucesso.' : 'Insumo cadastrado com sucesso.');
            redirect('insumos.php');
        }

        if ($acao === 'entrada_rapida') {
            $insumoId = (int) ($_POST['insumo_id'] ?? 0);
            $localId = (int) ($_POST['local_destino_id'] ?? 0);
            $qtd = parse_br_number($_POST['quantidade'] ?? '0');
            $unidade = trim((string) ($_POST['unidade'] ?? 'kg'));
            $custoRef = parse_br_number($_POST['custo_referencia'] ?? '0');
            $atualizarCusto = !empty($_POST['atualizar_custo']);
            $obs = trim((string) ($_POST['observacao'] ?? ''));

            $insumoService->registrarEntradaRapida(
                $insumoId,
                $localId,
                $qtd,
                $unidade,
                $custoRef,
                $atualizarCusto,
                $obs !== '' ? $obs : null
            );

            flash('success', 'Entrada de estoque registrada e saldo atualizado automaticamente.');
            redirect('insumos.php');
        }

        if ($acao === 'alternar_ativo') {
            $id = (int) ($_POST['id'] ?? 0);
            $ficouAtivo = $insumoService->alternarAtivo($id);
            flash('info', $ficouAtivo ? 'Insumo reativado com sucesso.' : 'Insumo inativado (histórico preservado).');
            redirect('insumos.php');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
        $editParam = !empty($_POST['id']) ? '?editar=' . (int) $_POST['id'] : '';
        redirect('insumos.php' . $editParam);
    }
}

// Filtros GET
$filtros = [
    'busca'            => trim((string) ($_GET['busca'] ?? '')),
    'natureza'         => trim((string) ($_GET['natureza'] ?? '')),
    'material'         => trim((string) ($_GET['material'] ?? '')),
    'incluir_inativos' => !empty($_GET['inativos']),
];

$insumos = $insumoService->listar($filtros);
$resumo = $insumoService->resumoIndicadores();
$locaisAtivos = $localRepo->listar(true);
$oficinaPadrao = $localRepo->buscarOficinaPadrao();
$oficinaPadraoId = (int) ($oficinaPadrao['id'] ?? 0);

$editando = null;
if (!empty($_GET['editar'])) {
    $editando = $insumoService->buscarPorId((int) $_GET['editar']);
}

$unidadeBaseAtual = $editando['unidade_base_codigo'] ?? 'g';

$pageTitle = 'Insumos & Filamentos';
$pageSubtitle = 'Catálogo de filamentos, resinas e materiais com padronização global em unidade base (g / ml / UN)';

require LUMEN_ROOT . '/src/Views/layout/header.php';
?>

<!-- Indicadores -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="kpi-card">
            <div class="kpi-label">Insumos Ativos</div>
            <div class="kpi-value text-gold"><?= (int) $resumo['total_ativos'] ?></div>
            <div class="small text-muted-lumen">Filamentos, embalagens e itens</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-gross">
            <div class="kpi-label">Reserva de Filamentos</div>
            <div class="kpi-value text-gross fs-4"><?= e(format_massa((float) $resumo['reserva_filamentos_g'])) ?></div>
            <div class="small text-muted-lumen">Saldo consolidado em massa</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-net">
            <div class="kpi-label">Valor em Estoque</div>
            <div class="kpi-value text-net"><?= e(format_brl((float) $resumo['valor_estimado'])) ?></div>
            <div class="small text-muted-lumen">Baseado no custo de referência</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card <?= (int) $resumo['abaixo_minimo'] > 0 ? 'kpi-danger' : 'kpi-net' ?>">
            <div class="kpi-label">Alerta de Reposição</div>
            <div class="kpi-value <?= (int) $resumo['abaixo_minimo'] > 0 ? 'text-danger' : 'text-net' ?>">
                <?= (int) $resumo['abaixo_minimo'] ?>
            </div>
            <div class="small text-muted-lumen">Itens abaixo do mínimo</div>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Formulário de Cadastro / Edição -->
    <div class="col-lg-4">
        <div class="lumen-card lumen-card-gold">
            <div class="lumen-card-header">
                <h3 class="lumen-card-title">
                    <i class="bi bi-<?= $editando ? 'pencil-square' : 'plus-circle' ?> me-2"></i>
                    <?= $editando ? 'Editar Insumo' : 'Novo Insumo / Filamento' ?>
                </h3>
                <?php if ($editando): ?>
                    <a href="insumos.php" class="btn btn-sm btn-outline-secondary">Cancelar</a>
                <?php endif; ?>
            </div>
            <div class="p-3">
                <form method="POST" action="insumos.php" id="formInsumo">
                    <?= csrf_field() ?>
                    <input type="hidden" name="acao" value="salvar">
                    <?php if ($editando): ?>
                        <input type="hidden" name="id" value="<?= (int) $editando['id'] ?>">
                    <?php endif; ?>

                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="natureza" class="form-label small text-gold">Natureza *</label>
                            <select id="natureza" name="natureza" class="form-select" required>
                                <?php $natAtual = $editando['natureza'] ?? 'INSUMO'; ?>
                                <?php foreach (InsumoService::NATUREZAS_INSUMO as $chave => $rotulo): ?>
                                    <option value="<?= e($chave) ?>" <?= $natAtual === $chave ? 'selected' : '' ?>>
                                        <?= e($rotulo) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-5">
                            <label for="unidade_base_codigo" class="form-label small text-gold">Unidade Base *</label>
                            <select id="unidade_base_codigo" name="unidade_base_codigo" class="form-select" required>
                                <option value="g" <?= $unidadeBaseAtual === 'g' ? 'selected' : '' ?>>Massa (g / kg)</option>
                                <option value="ml" <?= $unidadeBaseAtual === 'ml' ? 'selected' : '' ?>>Volume (ml / L)</option>
                                <option value="UN" <?= $unidadeBaseAtual === 'UN' ? 'selected' : '' ?>>Unidade (UN)</option>
                                <option value="cm" <?= $unidadeBaseAtual === 'cm' ? 'selected' : '' ?>>Compr. (cm / m)</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-8">
                            <label for="nome" class="form-label small text-gold">Nome / Descrição *</label>
                            <input type="text"
                                   id="nome"
                                   name="nome"
                                   class="form-control"
                                   required
                                   placeholder="Ex.: PLA Preto Fosco"
                                   value="<?= e($editando['nome'] ?? '') ?>">
                        </div>
                        <div class="col-4">
                            <label for="sku" class="form-label small text-gold">SKU</label>
                            <input type="text"
                                   id="sku"
                                   name="sku"
                                   class="form-control"
                                   placeholder="FIL-001"
                                   value="<?= e($editando['sku'] ?? '') ?>">
                        </div>
                    </div>

                    <!-- Extensão 3D (Marca / Material / Cor) -->
                    <div class="p-2 rounded bg-black bg-opacity-25 border border-secondary border-opacity-25 mb-3">
                        <div class="small text-gold fw-semibold mb-2">
                            <i class="bi bi-disc me-1"></i>Especificações de Material / 3D
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <label for="marca" class="form-label small text-muted-lumen mb-1">Marca</label>
                                <input type="text"
                                       id="marca"
                                       name="marca"
                                       class="form-control form-control-sm"
                                       placeholder="3D Lab, eSUN..."
                                       value="<?= e($editando['marca'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="tipo_material" class="form-label small text-muted-lumen mb-1">Tipo Material</label>
                                <input type="text"
                                       id="tipo_material"
                                       name="tipo_material"
                                       list="materiaisSugeridos"
                                       class="form-control form-control-sm"
                                       placeholder="PLA, PETG..."
                                       value="<?= e($editando['tipo_material'] ?? '') ?>">
                                <datalist id="materiaisSugeridos">
                                    <?php foreach (InsumoService::MATERIAIS_SUGERIDOS as $mat): ?>
                                        <option value="<?= e($mat) ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                            <div class="col-12">
                                <label for="cor" class="form-label small text-muted-lumen mb-1">Cor / Acabamento</label>
                                <input type="text"
                                       id="cor"
                                       name="cor"
                                       class="form-control form-control-sm"
                                       placeholder="Ex.: Preto Fosco, Dourado Silk..."
                                       value="<?= e($editando['cor'] ?? '') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="custo_referencia" class="form-label small text-gold" id="labelCustoRef">
                                Custo / kg (R$)
                            </label>
                            <div class="input-group">
                                <span class="input-group-text">R$</span>
                                <input type="text"
                                       id="custo_referencia"
                                       name="custo_referencia"
                                       class="form-control"
                                       data-mask="tnumeric"
                                       data-decimals="2"
                                       value="<?= e(format_number_br((float) ($editando['custo_referencia'] ?? 0), 2)) ?>">
                            </div>
                            <div class="small text-muted-lumen mt-1" id="previewCustoBase"></div>
                        </div>
                        <div class="col-6">
                            <label for="estoque_minimo" class="form-label small text-gold" id="labelEstMin">
                                Alerta Mínimo (g)
                            </label>
                            <div class="input-group">
                                <input type="text"
                                       id="estoque_minimo"
                                       name="estoque_minimo"
                                       class="form-control"
                                       data-mask="tnumeric"
                                       data-decimals="0"
                                       value="<?= e(format_number_br((float) ($editando['estoque_minimo'] ?? 250), 0)) ?>">
                                <span class="input-group-text" id="sufixoEstMin">g</span>
                            </div>
                        </div>
                    </div>

                    <?php if (!$editando): ?>
                        <!-- Estoque Inicial (lança ENTRADA real no ledger via EstoqueService) -->
                        <div class="p-2 rounded bg-black bg-opacity-25 border border-warning border-opacity-25 mb-3">
                            <div class="small text-gold fw-semibold mb-2">
                                <i class="bi bi-box-arrow-in-down me-1"></i>Estoque Inicial (Opcional)
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-7">
                                    <label for="estoque_inicial_qtd" class="form-label small text-muted-lumen mb-1">Quantidade</label>
                                    <input type="text"
                                           id="estoque_inicial_qtd"
                                           name="estoque_inicial_qtd"
                                           class="form-control form-control-sm"
                                           data-mask="tnumeric"
                                           data-decimals="3"
                                           value="0,000">
                                </div>
                                <div class="col-5">
                                    <label for="estoque_inicial_unidade" class="form-label small text-muted-lumen mb-1">Unidade</label>
                                    <select id="estoque_inicial_unidade" name="estoque_inicial_unidade" class="form-select form-select-sm">
                                        <option value="kg" selected>kg</option>
                                        <option value="g">g</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-2">
                                <label for="estoque_inicial_local_id" class="form-label small text-muted-lumen mb-1">Local de Entrada</label>
                                <select id="estoque_inicial_local_id" name="estoque_inicial_local_id" class="form-select form-select-sm">
                                    <?php foreach ($locaisAtivos as $loc): ?>
                                        <option value="<?= (int) $loc['id'] ?>" <?= (int) $loc['id'] === $oficinaPadraoId ? 'selected' : '' ?>>
                                            <?= e($loc['nome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="small text-muted-lumen" id="previewEstoqueInicial">
                                Conversão automática: <strong class="text-gold-bright">0 g</strong>
                            </div>
                        </div>
                    <?php endif; ?>

                    <button type="submit" class="btn btn-gold w-100">
                        <i class="bi bi-check2-circle me-1"></i>
                        <?= $editando ? 'Salvar Alterações' : 'Cadastrar Insumo' ?>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Listagem & Filtros -->
    <div class="col-lg-8">
        <div class="lumen-card mb-3">
            <div class="p-3">
                <form method="GET" action="insumos.php" class="row g-2 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label small text-muted-lumen mb-1" for="filtroBusca">Buscar</label>
                        <input type="text"
                               id="filtroBusca"
                               name="busca"
                               class="form-control form-control-sm"
                               placeholder="Nome, marca, cor, material ou SKU..."
                               value="<?= e($filtros['busca']) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small text-muted-lumen mb-1" for="filtroNatureza">Natureza</label>
                        <select id="filtroNatureza" name="natureza" class="form-select form-select-sm">
                            <option value="">Todas</option>
                            <?php foreach (InsumoService::NATUREZAS_INSUMO as $k => $v): ?>
                                <option value="<?= e($k) ?>" <?= $filtros['natureza'] === $k ? 'selected' : '' ?>>
                                    <?= e($v) ?>
                                </option>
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
                        <button type="submit" class="btn btn-sm btn-outline-gold w-100">
                            <i class="bi bi-search"></i>
                        </button>
                        <?php if ($filtros['busca'] !== '' || $filtros['natureza'] !== '' || $filtros['incluir_inativos']): ?>
                            <a href="insumos.php" class="btn btn-sm btn-outline-secondary" title="Limpar filtros">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <div class="lumen-card">
            <div class="lumen-card-header">
                <h3 class="lumen-card-title">
                    <i class="bi bi-layers me-2"></i>Catálogo de Insumos &amp; Saldos
                </h3>
                <span class="badge badge-gold"><?= count($insumos) ?> itens</span>
            </div>
            <div class="table-responsive">
                <table class="table table-lumen table-hover">
                    <thead>
                        <tr>
                            <th>Insumo / Especificação</th>
                            <th class="text-end">Custo Ref.</th>
                            <th class="text-end">Saldo Atual</th>
                            <th class="text-end">Valor Est.</th>
                            <th class="text-end">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($insumos)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-4 text-muted-lumen">
                                    Nenhum insumo encontrado. Cadastre seu primeiro filamento ou insumo ao lado!
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($insumos as $item): ?>
                                <?php
                                $ativo = (int) $item['ativo'] === 1;
                                $saldoBase = (float) $item['saldo_total_base'];
                                $abaixoMin = !empty($item['abaixo_minimo']);
                                $unidadeBase = (string) $item['unidade_base_codigo'];
                                $unidadeCusto = (string) $item['unidade_custo_codigo'];
                                ?>
                                <tr class="<?= $ativo ? '' : 'opacity-50' ?>">
                                    <td>
                                        <div class="fw-semibold d-flex align-items-center gap-2 flex-wrap">
                                            <span><?= e($item['nome']) ?></span>
                                            <?php if (!empty($item['sku'])): ?>
                                                <span class="badge bg-secondary bg-opacity-25 text-muted-lumen small">
                                                    <?= e($item['sku']) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!$ativo): ?>
                                                <span class="badge bg-secondary">Inativo</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="small text-muted-lumen mt-1 d-flex flex-wrap gap-1">
                                            <?php if (!empty($item['marca'])): ?>
                                                <span class="badge bg-dark border border-secondary border-opacity-50 text-light">
                                                    <?= e($item['marca']) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($item['tipo_material'])): ?>
                                                <span class="badge badge-gold">
                                                    <?= e($item['tipo_material']) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($item['cor'])): ?>
                                                <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">
                                                    <?= e($item['cor']) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if (empty($item['marca']) && empty($item['tipo_material']) && empty($item['cor'])): ?>
                                                <span><?= e(InsumoService::NATUREZAS_INSUMO[$item['natureza']] ?? $item['natureza']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-end small">
                                        <div class="fw-semibold text-light">
                                            <?= e(format_brl((float) $item['custo_referencia'])) ?>
                                            <span class="text-muted-lumen">/ <?= e($unidadeCusto) ?></span>
                                        </div>
                                        <?php if ($unidadeCusto !== $unidadeBase): ?>
                                            <div class="text-muted-lumen">
                                                R$ <?= e(format_number_br((float) $item['custo_por_base'], 3)) ?> / <?= e($unidadeBase) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="fw-semibold <?= $abaixoMin ? 'text-danger' : 'text-gold-bright' ?>">
                                            <?= e(format_quantidade($saldoBase, $unidadeBase)) ?>
                                        </div>
                                        <?php if ($abaixoMin): ?>
                                            <span class="badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-25 small">
                                                <i class="bi bi-exclamation-triangle me-1"></i>
                                                Mín: <?= e(format_quantidade((float) $item['estoque_minimo'], $unidadeBase)) ?>
                                            </span>
                                        <?php elseif ((float) $item['estoque_minimo'] > 0): ?>
                                            <div class="small text-muted-lumen">
                                                Mín: <?= e(format_quantidade((float) $item['estoque_minimo'], $unidadeBase)) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end small text-net fw-semibold">
                                        <?= e(format_brl((float) $item['valor_estoque_estimado'])) ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="btn-group btn-group-sm">
                                            <?php if ($ativo): ?>
                                                <button type="button"
                                                        class="btn btn-gold btn-abrir-entrada"
                                                        title="Lançar entrada rápida de estoque"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#modalEntradaRapida"
                                                        data-id="<?= (int) $item['id'] ?>"
                                                        data-nome="<?= e($item['nome']) ?>"
                                                        data-unidade-base="<?= e($unidadeBase) ?>"
                                                        data-unidade-custo="<?= e($unidadeCusto) ?>"
                                                        data-custo="<?= e(format_number_br((float) $item['custo_referencia'], 2)) ?>"
                                                        data-saldo="<?= e((string) $saldoBase) ?>">
                                                    <i class="bi bi-plus-lg"></i>
                                                </button>
                                            <?php endif; ?>
                                            <a href="insumos.php?editar=<?= (int) $item['id'] ?>"
                                               class="btn btn-outline-gold"
                                               title="Editar insumo">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <form method="POST" action="insumos.php" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="acao" value="alternar_ativo">
                                                <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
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
    </div>
</div>

<!-- Modal de Entrada Rápida (Compra / Reposição com Conversão Kg <-> g ao vivo) -->
<div class="modal fade" id="modalEntradaRapida" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content lumen-card lumen-card-gold">
            <form method="POST" action="insumos.php">
                <?= csrf_field() ?>
                <input type="hidden" name="acao" value="entrada_rapida">
                <input type="hidden" name="insumo_id" id="modalInsumoId" value="">

                <div class="modal-header border-secondary border-opacity-25">
                    <h5 class="modal-title text-gold">
                        <i class="bi bi-box-arrow-in-down me-2"></i>Entrada Rápida de Estoque
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3 p-2 rounded bg-black bg-opacity-25">
                        <div class="small text-muted-lumen">Insumo selecionado</div>
                        <div class="fw-semibold text-light" id="modalInsumoNome">—</div>
                        <div class="small text-muted-lumen">
                            Saldo atual: <strong id="modalSaldoAtual" class="text-gold">0 g</strong>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="modalQuantidade" class="form-label small text-gold">Quantidade *</label>
                            <input type="text"
                                   id="modalQuantidade"
                                   name="quantidade"
                                   class="form-control"
                                   data-mask="tnumeric"
                                   data-decimals="3"
                                   value="1,000"
                                   required>
                        </div>
                        <div class="col-5">
                            <label for="modalUnidade" class="form-label small text-gold">Unidade *</label>
                            <select id="modalUnidade" name="unidade" class="form-select"></select>
                        </div>
                    </div>

                    <div class="alert alert-dark border border-warning border-opacity-25 py-2 small mb-3">
                        <div>Entrada convertida: <strong id="modalPreviewEntrada" class="text-gold-bright">—</strong></div>
                        <div>Novo saldo previsto: <strong id="modalPreviewNovoSaldo" class="text-net">—</strong></div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="modalCustoRef" class="form-label small text-gold" id="modalLabelCusto">Custo / kg (R$)</label>
                            <div class="input-group">
                                <span class="input-group-text">R$</span>
                                <input type="text"
                                       id="modalCustoRef"
                                       name="custo_referencia"
                                       class="form-control"
                                       data-mask="tnumeric"
                                       data-decimals="2"
                                       value="0,00">
                            </div>
                        </div>
                        <div class="col-6">
                            <label for="modalLocalId" class="form-label small text-gold">Local de Destino *</label>
                            <select id="modalLocalId" name="local_destino_id" class="form-select" required>
                                <?php foreach ($locaisAtivos as $loc): ?>
                                    <option value="<?= (int) $loc['id'] ?>" <?= (int) $loc['id'] === $oficinaPadraoId ? 'selected' : '' ?>>
                                        <?= e($loc['nome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="modalAtualizarCusto" name="atualizar_custo" value="1">
                        <label class="form-check-label small text-muted-lumen" for="modalAtualizarCusto">
                            Atualizar custo de referência padrão deste insumo
                        </label>
                    </div>

                    <div>
                        <label for="modalObs" class="form-label small text-gold">Observação</label>
                        <input type="text"
                               id="modalObs"
                               name="observacao"
                               class="form-control form-control-sm"
                               placeholder="Ex.: Compra fornecedor X, 1 rolo lacrado...">
                    </div>
                </div>

                <div class="modal-footer border-secondary border-opacity-25">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-gold">
                        <i class="bi bi-check2-circle me-1"></i>Confirmar Entrada
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$pageScripts = <<<'HTML'
<script>
(function () {
    const UNIDADES_POR_BASE = {
        g:  { custo: 'kg', fatorCusto: 1000, minPadrao: 250, opcoes: [{ cod: 'kg', fator: 1000, dec: 3 }, { cod: 'g', fator: 1, dec: 0 }] },
        ml: { custo: 'L',  fatorCusto: 1000, minPadrao: 250, opcoes: [{ cod: 'L',  fator: 1000, dec: 3 }, { cod: 'ml', fator: 1, dec: 0 }] },
        cm: { custo: 'm',  fatorCusto: 100,  minPadrao: 100, opcoes: [{ cod: 'm',  fator: 100,  dec: 2 }, { cod: 'cm', fator: 1, dec: 0 }] },
        UN: { custo: 'UN', fatorCusto: 1,    minPadrao: 5,   opcoes: [{ cod: 'UN', fator: 1,    dec: 0 }] }
    };

    function formatarBase(qtdBase, unBase) {
        if (unBase === 'g') {
            return window.LumenNumeric.formatMassa(qtdBase);
        }
        const trim = (s) => s.replace(/,0+$/, '').replace(/(,\d*?[1-9])0+$/, '$1');
        if (unBase === 'ml' && Math.abs(qtdBase) >= 1000) {
            return `${trim(window.LumenNumeric.format(qtdBase / 1000, 3))} L (${trim(window.LumenNumeric.format(qtdBase, 2))} ml)`;
        }
        if (unBase === 'cm' && Math.abs(qtdBase) >= 100) {
            return `${trim(window.LumenNumeric.format(qtdBase / 100, 2))} m (${trim(window.LumenNumeric.format(qtdBase, 2))} cm)`;
        }
        return `${trim(window.LumenNumeric.format(qtdBase, 2))} ${unBase}`;
    }

    // ---- Formulário principal de cadastro/edição ----
    const selUnBase = document.getElementById('unidade_base_codigo');
    const lblCustoRef = document.getElementById('labelCustoRef');
    const lblEstMin = document.getElementById('labelEstMin');
    const sufixoEstMin = document.getElementById('sufixoEstMin');
    const inpCustoRef = document.getElementById('custo_referencia');
    const previewCustoBase = document.getElementById('previewCustoBase');

    const inpIniQtd = document.getElementById('estoque_inicial_qtd');
    const selIniUn = document.getElementById('estoque_inicial_unidade');
    const previewIni = document.getElementById('previewEstoqueInicial');

    function sincronizarUnidadesForm() {
        const unBase = selUnBase.value;
        const cfg = UNIDADES_POR_BASE[unBase] || UNIDADES_POR_BASE.UN;

        lblCustoRef.textContent = `Custo / ${cfg.custo} (R$)`;
        lblEstMin.textContent = `Alerta Mínimo (${unBase})`;
        sufixoEstMin.textContent = unBase;

        if (selIniUn && inpIniQtd) {
            selIniUn.innerHTML = cfg.opcoes
                .map((op) => `<option value="${op.cod}" data-fator="${op.fator}" data-dec="${op.dec}">${op.cod}</option>`)
                .join('');
            atualizarMascaraInicial();
        }
        atualizarPreviewCusto();
    }

    function atualizarPreviewCusto() {
        const unBase = selUnBase.value;
        const cfg = UNIDADES_POR_BASE[unBase] || UNIDADES_POR_BASE.UN;
        const custo = window.LumenNumeric.parse(inpCustoRef.value);

        if (cfg.fatorCusto > 1 && custo > 0) {
            const porBase = custo / cfg.fatorCusto;
            previewCustoBase.textContent = `Equivale a R$ ${window.LumenNumeric.format(porBase, 3)} / ${unBase}`;
        } else {
            previewCustoBase.textContent = '';
        }
    }

    function atualizarMascaraInicial() {
        if (!selIniUn || !inpIniQtd) return;
        const opt = selIniUn.selectedOptions[0];
        if (!opt) return;
        inpIniQtd.dataset.decimals = opt.dataset.dec || '0';
        window.LumenNumeric.formatInput(inpIniQtd);
        atualizarPreviewInicial();
    }

    function atualizarPreviewInicial() {
        if (!selIniUn || !inpIniQtd || !previewIni) return;
        const unBase = selUnBase.value;
        const opt = selIniUn.selectedOptions[0];
        const fator = parseFloat(opt?.dataset.fator || '1');
        const qtd = window.LumenNumeric.parse(inpIniQtd.value);
        const qtdBase = qtd * fator;

        previewIni.innerHTML = `Conversão automática: <strong class="text-gold-bright">${formatarBase(qtdBase, unBase)}</strong>`;
    }

    selUnBase.addEventListener('change', sincronizarUnidadesForm);
    inpCustoRef.addEventListener('input', atualizarPreviewCusto);
    if (selIniUn && inpIniQtd) {
        selIniUn.addEventListener('change', atualizarMascaraInicial);
        inpIniQtd.addEventListener('input', atualizarPreviewInicial);
    }
    sincronizarUnidadesForm();

    // ---- Modal de Entrada Rápida ----
    let modalEstado = { unBase: 'g', saldoAtual: 0 };
    const modalId = document.getElementById('modalInsumoId');
    const modalNome = document.getElementById('modalInsumoNome');
    const modalSaldoAtual = document.getElementById('modalSaldoAtual');
    const modalQtd = document.getElementById('modalQuantidade');
    const modalUn = document.getElementById('modalUnidade');
    const modalLabelCusto = document.getElementById('modalLabelCusto');
    const modalCusto = document.getElementById('modalCustoRef');
    const modalPrevEnt = document.getElementById('modalPreviewEntrada');
    const modalPrevNovo = document.getElementById('modalPreviewNovoSaldo');

    function atualizarPreviewModal() {
        const opt = modalUn.selectedOptions[0];
        const fator = parseFloat(opt?.dataset.fator || '1');
        const qtd = window.LumenNumeric.parse(modalQtd.value);
        const entradaBase = qtd * fator;
        const novoSaldo = modalEstado.saldoAtual + entradaBase;

        modalPrevEnt.textContent = formatarBase(entradaBase, modalEstado.unBase);
        modalPrevNovo.textContent = formatarBase(novoSaldo, modalEstado.unBase);
    }

    document.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-abrir-entrada');
        if (!btn) return;

        const unBase = btn.dataset.unidadeBase || 'g';
        const unCusto = btn.dataset.unidadeCusto || 'kg';
        const cfg = UNIDADES_POR_BASE[unBase] || UNIDADES_POR_BASE.UN;

        modalEstado = {
            unBase,
            saldoAtual: parseFloat(btn.dataset.saldo || '0'),
        };

        modalId.value = btn.dataset.id || '';
        modalNome.textContent = btn.dataset.nome || '—';
        modalSaldoAtual.textContent = formatarBase(modalEstado.saldoAtual, unBase);
        modalLabelCusto.textContent = `Custo / ${unCusto} (R$)`;
        modalCusto.value = btn.dataset.custo || '0,00';

        modalUn.innerHTML = cfg.opcoes
            .map((op) => `<option value="${op.cod}" data-fator="${op.fator}" data-dec="${op.dec}">${op.cod}</option>`)
            .join('');

        const firstOpt = modalUn.selectedOptions[0];
        modalQtd.dataset.decimals = firstOpt?.dataset.dec || '0';
        modalQtd.value = firstOpt?.dataset.dec === '3' ? '1,000' : (firstOpt?.dataset.dec === '2' ? '1,00' : '1');
        atualizarPreviewModal();
    });

    modalUn.addEventListener('change', () => {
        const opt = modalUn.selectedOptions[0];
        modalQtd.dataset.decimals = opt?.dataset.dec || '0';
        window.LumenNumeric.formatInput(modalQtd);
        atualizarPreviewModal();
    });

    modalQtd.addEventListener('input', atualizarPreviewModal);
})();
</script>
HTML;

require LUMEN_ROOT . '/src/Views/layout/footer.php';
