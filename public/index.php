<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Lumen\Core\Database;
use Lumen\Estoque\UnidadeRepository;

$pdo = Database::connection();
$unidadeRepo = new UnidadeRepository($pdo);

// Diagnóstico em tempo real do núcleo SQLite + ERP
$fkAtivo = (int) $pdo->query('PRAGMA foreign_keys;')->fetchColumn() === 1;
$journalMode = (string) $pdo->query('PRAGMA journal_mode;')->fetchColumn();
$tabelas = $pdo->query(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);
$triggers = $pdo->query(
    "SELECT name FROM sqlite_master WHERE type = 'trigger' ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);
$locais = $pdo->query('SELECT id, nome, tipo, percentual_comissao FROM locais WHERE ativo = 1 ORDER BY nome')->fetchAll();
$unidades = $unidadeRepo->listarTodas();

$pageTitle = 'Painel Gerencial';
$pageSubtitle = 'Resumo financeiro, estoque global e diagnóstico do núcleo ERP';

require LUMEN_ROOT . '/src/Views/layout/header.php';
?>

<!-- Preview dos Indicadores Financeiros (Sprint 6 conectará aos dados reais de movimentações) -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="kpi-card kpi-gross">
            <div class="kpi-label">Faturamento Bruto (Mês)</div>
            <div class="kpi-value text-gross"><?= e(format_brl(0.0)) ?></div>
            <div class="small text-muted-lumen mt-1">Vendas diretas e consignadas</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="kpi-card kpi-commission">
            <div class="kpi-label">Comissões de Lojas</div>
            <div class="kpi-value text-commission"><?= e(format_brl(0.0)) ?></div>
            <div class="small text-muted-lumen mt-1">Retenção parceiros consignados</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="kpi-card kpi-net">
            <div class="kpi-label">Saldo Líquido</div>
            <div class="kpi-value text-net"><?= e(format_brl(0.0)) ?></div>
            <div class="small text-muted-lumen mt-1">Receita líquida após comissões</div>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Diagnóstico do Banco SQLite + ERP Core -->
    <div class="col-lg-7">
        <div class="lumen-card lumen-card-gold h-100">
            <div class="lumen-card-header">
                <h3 class="lumen-card-title">
                    <i class="bi bi-database-check me-2"></i>Status do Núcleo ERP &amp; SQLite
                </h3>
                <span class="badge <?= $fkAtivo ? 'bg-success' : 'bg-danger' ?>">
                    FK: <?= $fkAtivo ? 'ON' : 'OFF' ?>
                </span>
            </div>
            <div class="p-3">
                <div class="row g-2 mb-3 small">
                    <div class="col-sm-4">
                        <div class="p-2 rounded bg-black bg-opacity-25">
                            <div class="text-muted-lumen">Tabelas criadas</div>
                            <div class="fs-5 fw-bold text-gold"><?= count($tabelas) ?></div>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-2 rounded bg-black bg-opacity-25">
                            <div class="text-muted-lumen">Triggers ativos</div>
                            <div class="fs-5 fw-bold text-gold"><?= count($triggers) ?></div>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-2 rounded bg-black bg-opacity-25">
                            <div class="text-muted-lumen">Journal Mode</div>
                            <div class="fs-5 fw-bold text-uppercase text-net"><?= e($journalMode) ?></div>
                        </div>
                    </div>
                </div>

                <h4 class="h6 text-gold mb-2">Unidades de Medida Cadastradas (Global)</h4>
                <div class="table-responsive mb-3">
                    <table class="table table-lumen table-sm">
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Nome</th>
                                <th>Grandeza</th>
                                <th>Base</th>
                                <th class="text-end">Fator</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unidades as $u): ?>
                                <tr>
                                    <td><span class="badge badge-gold"><?= e($u['codigo']) ?></span></td>
                                    <td><?= e($u['nome']) ?></td>
                                    <td class="text-muted-lumen"><?= e($u['grandeza']) ?></td>
                                    <td><?= e($u['unidade_base_codigo']) ?></td>
                                    <td class="text-end"><?= e(format_number_br((float) $u['fator_para_base'], 2, true)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <h4 class="h6 text-gold mb-2">Locais Ativos</h4>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($locais as $local): ?>
                        <span class="badge badge-gold py-2 px-3">
                            <i class="bi bi-building me-1"></i>
                            <?= e($local['nome']) ?> (<?= e($local['tipo']) ?>)
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Laboratório Interativo da Máscara TNumeric + Conversão Kg <-> g -->
    <div class="col-lg-5">
        <div class="lumen-card h-100">
            <div class="lumen-card-header">
                <h3 class="lumen-card-title">
                    <i class="bi bi-sliders me-2"></i>Validação TNumeric &amp; Kg ⇄ g
                </h3>
                <button type="button" id="btnAddDynamicInput" class="btn btn-sm btn-outline-gold">
                    <i class="bi bi-plus-lg"></i> Input Dinâmico
                </button>
            </div>
            <div class="p-3">
                <p class="small text-muted-lumen">
                    Teste a digitação <strong>direita → esquerda</strong> com cursor travado e a conversão em tempo real para gramas.
                </p>

                <div class="mb-3">
                    <label class="form-label small text-gold" for="demoMassa">Quantidade de Filamento</label>
                    <div class="input-group">
                        <input type="text"
                               id="demoMassa"
                               class="form-control"
                               data-mask="tnumeric"
                               data-decimals="3"
                               value="1,000">
                        <select id="demoUnidade" class="form-select" style="max-width: 95px;">
                            <option value="kg" selected>kg</option>
                            <option value="g">g</option>
                        </select>
                    </div>
                    <div class="small mt-2 text-muted-lumen">
                        Armazenado no banco: <strong id="demoPreviewBase" class="text-gold-bright">1 kg (1.000 g)</strong>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small text-gold" for="demoPreco">Preço / Custo (R$)</label>
                    <div class="input-group">
                        <span class="input-group-text">R$</span>
                        <input type="text"
                               id="demoPreco"
                               class="form-control"
                               data-mask="tnumeric"
                               data-decimals="2"
                               value="129,90">
                    </div>
                </div>

                <div id="dynamicInputsContainer" class="d-flex flex-column gap-2"></div>
            </div>
        </div>
    </div>
</div>

<?php
$pageScripts = <<<'HTML'
<script>
(function () {
    const inputMassa = document.getElementById('demoMassa');
    const selectUnidade = document.getElementById('demoUnidade');
    const previewBase = document.getElementById('demoPreviewBase');
    const btnAdd = document.getElementById('btnAddDynamicInput');
    const container = document.getElementById('dynamicInputsContainer');

    function atualizarPreview() {
        const valor = window.LumenNumeric.parse(inputMassa.value);
        const gramas = selectUnidade.value === 'kg' ? valor * 1000 : valor;
        previewBase.textContent = window.LumenNumeric.formatMassa(gramas);
    }

    inputMassa.addEventListener('input', atualizarPreview);
    selectUnidade.addEventListener('change', () => {
        inputMassa.dataset.decimals = selectUnidade.value === 'kg' ? '3' : '0';
        window.LumenNumeric.formatInput(inputMassa);
        atualizarPreview();
    });

    let count = 0;
    btnAdd.addEventListener('click', () => {
        count += 1;
        const wrapper = document.createElement('div');
        wrapper.className = 'input-group input-group-sm';
        wrapper.innerHTML = `
            <span class="input-group-text">Dinâmico #${count}</span>
            <input type="text" class="form-control" data-mask="tnumeric" data-decimals="2" value="0,00">
        `;
        container.appendChild(wrapper);
    });

    atualizarPreview();
})();
</script>
HTML;

require LUMEN_ROOT . '/src/Views/layout/footer.php';
