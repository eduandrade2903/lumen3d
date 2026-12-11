<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Painel';
$pageSubtitle = $pageSubtitle ?? 'Lumen 3D Manager — ERP de Estoque & Produção';
$flashes = get_flashes();
?>
<!DOCTYPE html>
<html lang="pt-BR" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — Lumen 3D Manager</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/lumen-theme.css" rel="stylesheet">
</head>
<body class="lumen-body">
<div class="lumen-wrapper">
    <!-- Sidebar de Navegação ERP -->
    <aside class="lumen-sidebar no-print">
        <div class="lumen-brand">
            <h1 class="lumen-brand-title">
                <i class="bi bi-diamond-half"></i>
                <span>Lumen 3D</span>
            </h1>
            <div class="lumen-brand-sub">ERP Estoque &amp; Produção</div>
        </div>

        <nav class="lumen-nav flex-grow-1 overflow-auto pb-3">
            <div class="lumen-nav-section">Visão Geral</div>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('index.php') ?>" href="index.php">
                        <i class="bi bi-speedometer2"></i> Painel
                    </a>
                </li>
            </ul>

            <div class="lumen-nav-section">Núcleo ERP / Estoque</div>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('locais.php') ?> <?= is_file(LUMEN_ROOT . '/public/locais.php') ? '' : 'disabled' ?>" href="locais.php">
                        <i class="bi bi-geo-alt"></i> Locais &amp; Lojas
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('insumos.php') ?> <?= is_file(LUMEN_ROOT . '/public/insumos.php') ? '' : 'disabled' ?>" href="insumos.php">
                        <i class="bi bi-disc"></i> Insumos &amp; Filamentos
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('produtos.php') ?> <?= is_file(LUMEN_ROOT . '/public/produtos.php') ? '' : 'disabled' ?>" href="produtos.php">
                        <i class="bi bi-box-seam"></i> Produtos &amp; Ficha Técnica
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('movimentacoes.php') ?> <?= is_file(LUMEN_ROOT . '/public/movimentacoes.php') ? '' : 'disabled' ?>" href="movimentacoes.php">
                        <i class="bi bi-arrow-left-right"></i> Movimentações
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('inventario.php') ?> <?= is_file(LUMEN_ROOT . '/public/inventario.php') ? '' : 'disabled' ?>" href="inventario.php">
                        <i class="bi bi-clipboard-check"></i> Inventário
                    </a>
                </li>
            </ul>

            <div class="lumen-nav-section">Comercial &amp; Relatórios</div>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('romaneio.php') ?> <?= is_file(LUMEN_ROOT . '/public/romaneio.php') ? '' : 'disabled' ?>" href="romaneio.php">
                        <i class="bi bi-receipt-cutoff"></i> Romaneio
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= active_nav('relatorios.php') ?> <?= is_file(LUMEN_ROOT . '/public/relatorios.php') ? '' : 'disabled' ?>" href="relatorios.php">
                        <i class="bi bi-graph-up-arrow"></i> Relatórios
                    </a>
                </li>
            </ul>
        </nav>

        <div class="p-3 border-top border-secondary border-opacity-25 small text-muted-lumen">
            <div class="d-flex justify-content-between align-items-center">
                <span>PHP <?= e(PHP_VERSION) ?></span>
                <span class="badge badge-gold">SQLite WAL</span>
            </div>
        </div>
    </aside>

    <!-- Conteúdo Principal -->
    <div class="lumen-main">
        <header class="lumen-topbar no-print">
            <div>
                <h2 class="h5 mb-0 fw-semibold text-light"><?= e($pageTitle) ?></h2>
                <div class="small text-muted-lumen"><?= e($pageSubtitle) ?></div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge badge-gold">
                    <i class="bi bi-calendar3 me-1"></i><?= e(date('d/m/Y')) ?>
                </span>
            </div>
        </header>

        <main class="lumen-content">
            <?php foreach ($flashes as $flash): ?>
                <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
                    <?= e($flash['message']) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
                </div>
            <?php endforeach; ?>
