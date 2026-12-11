<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Lumen\Estoque\LocalRepository;

$localRepo = new LocalRepository();

// Processamento de ações POST (Criar, Atualizar, Ativar/Inativar)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf_verify($_POST['_csrf_token'] ?? null);
        $acao = (string) ($_POST['acao'] ?? '');

        if ($acao === 'salvar') {
            $id = !empty($_POST['id']) ? (int) $_POST['id'] : null;
            $localRepo->salvar([
                'nome'                => $_POST['nome'] ?? '',
                'tipo'                => $_POST['tipo'] ?? 'LOJA',
                'percentual_comissao' => parse_br_number($_POST['percentual_comissao'] ?? '0'),
                'responsavel'         => $_POST['responsavel'] ?? '',
                'telefone'            => $_POST['telefone'] ?? '',
                'observacoes'         => $_POST['observacoes'] ?? '',
            ], $id);

            flash('success', $id ? 'Local atualizado com sucesso.' : 'Novo local cadastrado com sucesso.');
            redirect('locais.php');
        }

        if ($acao === 'alternar_ativo') {
            $id = (int) ($_POST['id'] ?? 0);
            $ficouAtivo = $localRepo->alternarAtivo($id);
            flash('info', $ficouAtivo ? 'Local reativado com sucesso.' : 'Local inativado (histórico preservado).');
            redirect('locais.php');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
        $editParam = !empty($_POST['id']) ? '?editar=' . (int) $_POST['id'] : '';
        redirect('locais.php' . $editParam);
    }
}

$locais = $localRepo->listar(false);
$editando = null;
if (!empty($_GET['editar'])) {
    $editando = $localRepo->buscarPorId((int) $_GET['editar']);
}

// Indicadores rápidos de locais
$totalAtivos = 0;
$totalLojas = 0;
$pecasOficina = 0.0;
$pecasLojas = 0.0;

foreach ($locais as $loc) {
    if ((int) $loc['ativo'] === 1) {
        $totalAtivos++;
        if ($loc['tipo'] === 'LOJA') {
            $totalLojas++;
        }
    }
    if (in_array($loc['tipo'], ['OFICINA', 'DEPOSITO'], true)) {
        $pecasOficina += (float) $loc['total_pecas'];
    } else {
        $pecasLojas += (float) $loc['total_pecas'];
    }
}

$pageTitle = 'Locais & Lojas Consignadas';
$pageSubtitle = 'Gestão de depósitos internos, oficina de produção e parceiros consignados';

require LUMEN_ROOT . '/src/Views/layout/header.php';
?>

<!-- KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="kpi-card">
            <div class="kpi-label">Locais Ativos</div>
            <div class="kpi-value text-gold"><?= $totalAtivos ?></div>
            <div class="small text-muted-lumen">Total cadastrado: <?= count($locais) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-commission">
            <div class="kpi-label">Lojas Consignadas</div>
            <div class="kpi-value text-commission"><?= $totalLojas ?></div>
            <div class="small text-muted-lumen">Parceiros ativos</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-net">
            <div class="kpi-label">Peças (Oficina / Interno)</div>
            <div class="kpi-value text-net"><?= e(format_number_br($pecasOficina, 0)) ?> <span class="fs-6 fw-normal">UN</span></div>
            <div class="small text-muted-lumen">Estoque próprio</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card kpi-gross">
            <div class="kpi-label">Peças (Lojas / Consignado)</div>
            <div class="kpi-value text-gross"><?= e(format_number_br($pecasLojas, 0)) ?> <span class="fs-6 fw-normal">UN</span></div>
            <div class="small text-muted-lumen">Em terceiros / lojas</div>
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
                    <?= $editando ? 'Editar Local' : 'Novo Local / Loja' ?>
                </h3>
                <?php if ($editando): ?>
                    <a href="locais.php" class="btn btn-sm btn-outline-secondary">Cancelar</a>
                <?php endif; ?>
            </div>
            <div class="p-3">
                <form method="POST" action="locais.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="acao" value="salvar">
                    <?php if ($editando): ?>
                        <input type="hidden" name="id" value="<?= (int) $editando['id'] ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="nome" class="form-label small text-gold">Nome do Local *</label>
                        <input type="text"
                               id="nome"
                               name="nome"
                               class="form-control"
                               required
                               maxlength="120"
                               placeholder="Ex.: Loja Shopping Centro"
                               value="<?= e($editando['nome'] ?? '') ?>">
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="tipo" class="form-label small text-gold">Tipo *</label>
                            <select id="tipo" name="tipo" class="form-select" required>
                                <?php $tipoAtual = $editando['tipo'] ?? 'LOJA'; ?>
                                <?php foreach (LocalRepository::TIPOS_VALIDOS as $chave => $rotulo): ?>
                                    <option value="<?= e($chave) ?>" <?= $tipoAtual === $chave ? 'selected' : '' ?>>
                                        <?= e($rotulo) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-5">
                            <label for="percentual_comissao" class="form-label small text-gold">Comissão (%)</label>
                            <div class="input-group">
                                <input type="text"
                                       id="percentual_comissao"
                                       name="percentual_comissao"
                                       class="form-control"
                                       data-mask="tnumeric"
                                       data-decimals="2"
                                       value="<?= e(format_number_br((float) ($editando['percentual_comissao'] ?? 0), 2)) ?>">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                    </div>

                    <div class="small text-muted-lumen mb-3">
                        <i class="bi bi-info-circle text-gold me-1"></i>
                        Alterar a comissão aqui afeta apenas vendas futuras — vendas passadas preservam o snapshot histórico.
                    </div>

                    <div class="mb-3">
                        <label for="responsavel" class="form-label small text-gold">Responsável (Romaneio)</label>
                        <input type="text"
                               id="responsavel"
                               name="responsavel"
                               class="form-control"
                               placeholder="Nome do contato ou gerente"
                               value="<?= e($editando['responsavel'] ?? '') ?>">
                    </div>

                    <div class="mb-3">
                        <label for="telefone" class="form-label small text-gold">Telefone / WhatsApp</label>
                        <input type="text"
                               id="telefone"
                               name="telefone"
                               class="form-control"
                               placeholder="(11) 99999-9999"
                               value="<?= e($editando['telefone'] ?? '') ?>">
                    </div>

                    <div class="mb-3">
                        <label for="observacoes" class="form-label small text-gold">Observações / Endereço</label>
                        <textarea id="observacoes"
                                  name="observacoes"
                                  rows="2"
                                  class="form-control"
                                  placeholder="Detalhes de acerto, dia de fechamento, endereço..."><?= e($editando['observacoes'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-gold w-100">
                        <i class="bi bi-check2-circle me-1"></i>
                        <?= $editando ? 'Salvar Alterações' : 'Cadastrar Local' ?>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Listagem de Locais -->
    <div class="col-lg-8">
        <div class="lumen-card">
            <div class="lumen-card-header">
                <h3 class="lumen-card-title">
                    <i class="bi bi-building me-2"></i>Locais Cadastrados
                </h3>
                <span class="badge badge-gold"><?= count($locais) ?> registros</span>
            </div>
            <div class="table-responsive">
                <table class="table table-lumen table-hover">
                    <thead>
                        <tr>
                            <th>Local</th>
                            <th>Tipo</th>
                            <th class="text-end">Comissão</th>
                            <th class="text-end">Saldo Atual</th>
                            <th class="text-center">Status</th>
                            <th class="text-end">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($locais)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted-lumen">
                                    Nenhum local cadastrado ainda.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($locais as $loc): ?>
                                <?php
                                $ativo = (int) $loc['ativo'] === 1;
                                $badgeTipo = match ($loc['tipo']) {
                                    'OFICINA'  => 'badge-gold',
                                    'DEPOSITO' => 'bg-info bg-opacity-25 text-info border border-info border-opacity-25',
                                    'LOJA'     => 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-25',
                                    default    => 'bg-secondary bg-opacity-25 text-light',
                                };
                                ?>
                                <tr class="<?= $ativo ? '' : 'opacity-50' ?>">
                                    <td>
                                        <div class="fw-semibold"><?= e($loc['nome']) ?></div>
                                        <?php if (!empty($loc['responsavel']) || !empty($loc['telefone'])): ?>
                                            <div class="small text-muted-lumen">
                                                <?= e($loc['responsavel'] ?? '') ?>
                                                <?= (!empty($loc['responsavel']) && !empty($loc['telefone'])) ? ' • ' : '' ?>
                                                <?= e($loc['telefone'] ?? '') ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= $badgeTipo ?>">
                                            <?= e(LocalRepository::TIPOS_VALIDOS[$loc['tipo']] ?? $loc['tipo']) ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <?php if ((float) $loc['percentual_comissao'] > 0): ?>
                                            <span class="text-commission fw-semibold">
                                                <?= e(format_number_br((float) $loc['percentual_comissao'], 2, true)) ?>%
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted-lumen">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end small">
                                        <div>
                                            <strong class="text-light"><?= e(format_number_br((float) $loc['total_pecas'], 0)) ?> UN</strong>
                                            <span class="text-muted-lumen">peças</span>
                                        </div>
                                        <?php if ((float) $loc['total_massa_g'] > 0): ?>
                                            <div class="text-gold">
                                                <?= e(format_massa((float) $loc['total_massa_g'])) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge <?= $ativo ? 'bg-success bg-opacity-25 text-success' : 'bg-secondary bg-opacity-25 text-secondary' ?>">
                                            <?= $ativo ? 'Ativo' : 'Inativo' ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <div class="btn-group btn-group-sm">
                                            <a href="locais.php?editar=<?= (int) $loc['id'] ?>"
                                               class="btn btn-outline-gold"
                                               title="Editar local">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <form method="POST" action="locais.php" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="acao" value="alternar_ativo">
                                                <input type="hidden" name="id" value="<?= (int) $loc['id'] ?>">
                                                <button type="submit"
                                                        class="btn btn-outline-secondary"
                                                        title="<?= $ativo ? 'Inativar local' : 'Reativar local' ?>">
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

<?php require LUMEN_ROOT . '/src/Views/layout/footer.php'; ?>
