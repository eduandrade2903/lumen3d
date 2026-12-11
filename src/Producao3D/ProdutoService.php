<?php

declare(strict_types=1);

namespace Lumen\Producao3D;

use InvalidArgumentException;
use Lumen\Core\Database;
use Lumen\Estoque\EstoqueService;
use PDO;

/**
 * Serviço de Produtos Finais, Ficha Técnica (BOM) e Produção 3D.
 * Suporta Peça Única e Peça Montada, agrupa consumo por insumo/cor e
 * executa abate de produção de forma atômica via EstoqueService.
 */
final class ProdutoService
{
    public const NATUREZAS_PRODUTO = [
        'PRODUTO' => 'Produto Final (Produção 3D)',
        'REVENDA' => 'Produto de Revenda',
    ];

    public const MODOS_PRODUCAO = [
        'UNICA'   => 'Peça Única',
        'MONTADA' => 'Peça Montada (Múltiplas Partes)',
    ];

    private PDO $pdo;
    private EstoqueService $estoqueService;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->estoqueService = new EstoqueService($this->pdo);
    }

    /**
     * Lista produtos finais com saldos separados (Oficina/Interno vs. Lojas/Consignado),
     * especificações 3D e contagem de itens na ficha técnica.
     *
     * @param array<string, mixed> $filtros
     * @return array<int, array<string, mixed>>
     */
    public function listar(array $filtros = []): array
    {
        $conditions = ["p.natureza IN ('PRODUTO', 'REVENDA')"];
        $params = [];

        if (empty($filtros['incluir_inativos'])) {
            $conditions[] = 'p.ativo = 1';
        }

        if (!empty($filtros['modo']) && array_key_exists((string) $filtros['modo'], self::MODOS_PRODUCAO)) {
            $conditions[] = 'd.modo_producao = :modo';
            $params[':modo'] = (string) $filtros['modo'];
        }

        if (!empty($filtros['busca'])) {
            $conditions[] = '(p.nome LIKE :busca OR p.sku LIKE :busca)';
            $params[':busca'] = '%' . trim((string) $filtros['busca']) . '%';
        }

        $where = implode(' AND ', $conditions);

        $sql = "
            SELECT
                p.*,
                COALESCE(d.modo_producao, 'UNICA') AS modo_producao,
                COALESCE(d.peso_total_g, 0) AS peso_total_g,
                COALESCE(d.tempo_impressao_min, 0) AS tempo_impressao_min,
                (SELECT COUNT(*) FROM ficha_tecnica ft WHERE ft.produto_id = p.id) AS total_linhas_ficha,
                COALESCE(SUM(CASE WHEN l.tipo IN ('OFICINA', 'DEPOSITO') THEN s.quantidade ELSE 0 END), 0) AS saldo_oficina,
                COALESCE(SUM(CASE WHEN l.tipo IN ('LOJA', 'TERCEIRO') THEN s.quantidade ELSE 0 END), 0) AS saldo_lojas,
                COALESCE(SUM(s.quantidade), 0) AS saldo_total
            FROM produtos p
            LEFT JOIN produtos_detalhes_3d d ON d.produto_id = p.id
            LEFT JOIN saldos_estoque s ON s.produto_id = p.id
            LEFT JOIN locais l ON l.id = s.local_id
            WHERE {$where}
            GROUP BY p.id
            ORDER BY p.ativo DESC, p.nome ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $custo = (float) $row['custo_referencia'];
            $venda = (float) $row['preco_venda'];
            $row['margem_valor'] = $venda - $custo;
            $row['margem_percentual'] = $venda > 0 ? (($venda - $custo) / $venda) * 100.0 : 0.0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Carrega um produto completo com detalhes 3D, linhas da ficha técnica e consumo agrupado.
     *
     * @return array<string, mixed>|null
     */
    public function buscarPorId(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                p.*,
                COALESCE(d.modo_producao, 'UNICA') AS modo_producao,
                COALESCE(d.peso_total_g, 0) AS peso_total_g,
                COALESCE(d.tempo_impressao_min, 0) AS tempo_impressao_min
             FROM produtos p
             LEFT JOIN produtos_detalhes_3d d ON d.produto_id = p.id
             WHERE p.id = :id AND p.natureza IN ('PRODUTO', 'REVENDA')"
        );
        $stmt->execute([':id' => $id]);
        $produto = $stmt->fetch();

        if ($produto === false) {
            return null;
        }

        $stmtFicha = $this->pdo->prepare(
            'SELECT
                ft.id,
                ft.insumo_id,
                ft.parte_nome,
                ft.quantidade_base,
                ft.tempo_min,
                i.nome AS insumo_nome,
                i.unidade_base_codigo,
                i.custo_referencia,
                uc.fator_para_base AS fator_unidade_custo,
                d3.marca,
                d3.tipo_material,
                d3.cor
             FROM ficha_tecnica ft
             INNER JOIN produtos i ON i.id = ft.insumo_id
             INNER JOIN unidades_medida uc ON uc.codigo = i.unidade_custo_codigo
             LEFT JOIN produtos_detalhes_3d d3 ON d3.produto_id = i.id
             WHERE ft.produto_id = :produto_id
             ORDER BY ft.id ASC'
        );
        $stmtFicha->execute([':produto_id' => $id]);
        $produto['ficha_tecnica'] = $stmtFicha->fetchAll();
        $produto['consumo_agrupado'] = $this->agruparConsumoFicha($id, 1.0);
        $produto['saldos_locais'] = $this->estoqueService->listarSaldosPorLocal($id);

        return $produto;
    }

    /**
     * Agrupa o consumo da ficha técnica por insumo/filamento para dedução de estoque.
     * Essencial para Peça Montada (ex.: Cabeça + Base usando o mesmo filamento Preto).
     *
     * @return array<int, array<string, mixed>>
     */
    public function agruparConsumoFicha(int $produtoId, float $quantidadePecas = 1.0): array
    {
        if ($quantidadePecas <= 0) {
            throw new InvalidArgumentException('A quantidade de peças deve ser maior que zero.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT
                ft.insumo_id,
                i.nome AS insumo_nome,
                i.unidade_base_codigo,
                i.custo_referencia,
                uc.fator_para_base AS fator_unidade_custo,
                d3.marca,
                d3.tipo_material,
                d3.cor,
                SUM(ft.quantidade_base) AS qtd_base_unitaria,
                GROUP_CONCAT(ft.parte_nome, ", ") AS partes
             FROM ficha_tecnica ft
             INNER JOIN produtos i ON i.id = ft.insumo_id
             INNER JOIN unidades_medida uc ON uc.codigo = i.unidade_custo_codigo
             LEFT JOIN produtos_detalhes_3d d3 ON d3.produto_id = i.id
             WHERE ft.produto_id = :produto_id
             GROUP BY ft.insumo_id
             ORDER BY i.nome ASC'
        );
        $stmt->execute([':produto_id' => $produtoId]);
        $rows = $stmt->fetchAll();

        $resultado = [];
        foreach ($rows as $row) {
            $qtdUnit = (float) $row['qtd_base_unitaria'];
            $qtdTotal = round($qtdUnit * $quantidadePecas, 4);
            $fatorCusto = max(0.0001, (float) $row['fator_unidade_custo']);
            $custoUnitBase = (float) $row['custo_referencia'] / $fatorCusto;

            $resultado[] = [
                'insumo_id'           => (int) $row['insumo_id'],
                'insumo_nome'         => (string) $row['insumo_nome'],
                'unidade_base_codigo' => (string) $row['unidade_base_codigo'],
                'marca'               => $row['marca'],
                'tipo_material'       => $row['tipo_material'],
                'cor'                 => $row['cor'],
                'partes'              => $row['partes'],
                'qtd_base_unitaria'   => $qtdUnit,
                'qtd_base_total'      => $qtdTotal,
                'custo_unit_base'     => $custoUnitBase,
                'custo_total'         => round($qtdTotal * $custoUnitBase, 2),
            ];
        }

        return $resultado;
    }

    /**
     * Salva produto final + detalhes 3D + ficha técnica completa em transação PDO.
     * Recalcula peso total, tempo total e custo de materiais no servidor.
     *
     * @param array<string, mixed> $dados
     * @param array<int, array<string, mixed>> $itensFicha
     */
    public function salvar(array $dados, array $itensFicha = [], ?int $id = null): int
    {
        $nome = trim((string) ($dados['nome'] ?? ''));
        $sku = trim((string) ($dados['sku'] ?? '')) ?: null;
        $natureza = strtoupper(trim((string) ($dados['natureza'] ?? 'PRODUTO')));
        $modoProducao = strtoupper(trim((string) ($dados['modo_producao'] ?? 'UNICA')));
        $precoVenda = max(0.0, round((float) ($dados['preco_venda'] ?? 0), 2));
        $estoqueMinimo = max(0.0, round((float) ($dados['estoque_minimo'] ?? 0), 2));
        $tempoUnicoMin = max(0, (int) ($dados['tempo_unico_min'] ?? 0));
        $pesoManualG = max(0.0, round((float) ($dados['peso_manual_g'] ?? 0), 2));
        $custoManual = max(0.0, round((float) ($dados['custo_manual'] ?? 0), 2));

        if ($nome === '') {
            throw new InvalidArgumentException('O nome do produto é obrigatório.');
        }

        if (!array_key_exists($natureza, self::NATUREZAS_PRODUTO)) {
            throw new InvalidArgumentException('Natureza de produto inválida.');
        }

        if (!array_key_exists($modoProducao, self::MODOS_PRODUCAO)) {
            throw new InvalidArgumentException('Modo de produção inválido.');
        }

        // Valida unicidade do SKU
        if ($sku !== null) {
            $sqlSku = 'SELECT id FROM produtos WHERE LOWER(sku) = LOWER(:sku)';
            $paramsSku = [':sku' => $sku];
            if ($id !== null) {
                $sqlSku .= ' AND id != :id';
                $paramsSku[':id'] = $id;
            }
            $stmtSku = $this->pdo->prepare($sqlSku);
            $stmtSku->execute($paramsSku);
            if ($stmtSku->fetchColumn() !== false) {
                throw new InvalidArgumentException("O SKU \"{$sku}\" já está em uso por outro item.");
            }
        }

        // Normaliza e valida as linhas da ficha técnica buscando metadados reais dos insumos
        $linhasValidadas = [];
        $pesoCalculadoG = 0.0;
        $tempoPartesMin = 0;
        $custoCalculado = 0.0;

        $stmtInsumo = $this->pdo->prepare(
            "SELECT p.id, p.unidade_base_codigo, p.custo_referencia, uc.fator_para_base
             FROM produtos p
             INNER JOIN unidades_medida uc ON uc.codigo = p.unidade_custo_codigo
             WHERE p.id = :id AND p.natureza IN ('INSUMO', 'EMBALAGEM', 'ACESSORIO')"
        );

        foreach ($itensFicha as $linha) {
            $insumoId = (int) ($linha['insumo_id'] ?? 0);
            $qtdBase = round((float) ($linha['quantidade_base'] ?? 0), 4);
            $parteNome = $modoProducao === 'MONTADA'
                ? (trim((string) ($linha['parte_nome'] ?? '')) ?: null)
                : null;
            $tempoParte = $modoProducao === 'MONTADA'
                ? max(0, (int) ($linha['tempo_min'] ?? 0))
                : 0;

            if ($insumoId <= 0 || $qtdBase <= 0) {
                continue;
            }

            if ($modoProducao === 'MONTADA' && $parteNome === null) {
                throw new InvalidArgumentException('No modo Peça Montada, informe o nome de cada parte (ex.: Cabeça, Corpo, Base).');
            }

            $stmtInsumo->execute([':id' => $insumoId]);
            $insumoDb = $stmtInsumo->fetch();
            if ($insumoDb === false) {
                throw new InvalidArgumentException("Insumo ID #{$insumoId} não encontrado ou inválido para ficha técnica.");
            }

            if ($insumoDb['unidade_base_codigo'] === 'g') {
                $pesoCalculadoG += $qtdBase;
            }

            $fatorCusto = max(0.0001, (float) $insumoDb['fator_para_base']);
            $custoCalculado += ($qtdBase / $fatorCusto) * (float) $insumoDb['custo_referencia'];
            $tempoPartesMin += $tempoParte;

            $linhasValidadas[] = [
                'insumo_id'       => $insumoId,
                'parte_nome'      => $parteNome,
                'quantidade_base' => $qtdBase,
                'tempo_min'       => $tempoParte,
            ];
        }

        $pesoTotalFinal = !empty($linhasValidadas) ? round($pesoCalculadoG, 2) : $pesoManualG;
        $tempoTotalFinal = $modoProducao === 'MONTADA' ? $tempoPartesMin : $tempoUnicoMin;
        $custoFinal = !empty($linhasValidadas) ? round($custoCalculado, 2) : $custoManual;

        return Database::transaction(function (PDO $pdo) use (
            $id,
            $sku,
            $nome,
            $natureza,
            $custoFinal,
            $precoVenda,
            $estoqueMinimo,
            $modoProducao,
            $pesoTotalFinal,
            $tempoTotalFinal,
            $linhasValidadas
        ): int {
            if ($id === null) {
                $stmt = $pdo->prepare(
                    "INSERT INTO produtos
                        (sku, nome, natureza, unidade_base_codigo, custo_referencia, unidade_custo_codigo, preco_venda, estoque_minimo, controla_estoque)
                     VALUES
                        (:sku, :nome, :natureza, 'UN', :custo, 'UN', :preco, :est_min, 1)"
                );
                $stmt->execute([
                    ':sku'      => $sku,
                    ':nome'     => $nome,
                    ':natureza' => $natureza,
                    ':custo'    => $custoFinal,
                    ':preco'    => $precoVenda,
                    ':est_min'  => $estoqueMinimo,
                ]);
                $produtoId = (int) $pdo->lastInsertId();
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE produtos
                     SET sku = :sku,
                         nome = :nome,
                         natureza = :natureza,
                         custo_referencia = :custo,
                         preco_venda = :preco,
                         estoque_minimo = :est_min
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':sku'      => $sku,
                    ':nome'     => $nome,
                    ':natureza' => $natureza,
                    ':custo'    => $custoFinal,
                    ':preco'    => $precoVenda,
                    ':est_min'  => $estoqueMinimo,
                    ':id'       => $id,
                ]);
                $produtoId = $id;
            }

            // Upsert da extensão 1:1 de domínio 3D
            $stmt3d = $pdo->prepare(
                'INSERT INTO produtos_detalhes_3d (produto_id, modo_producao, peso_total_g, tempo_impressao_min)
                 VALUES (:produto_id, :modo, :peso, :tempo)
                 ON CONFLICT (produto_id) DO UPDATE SET
                    modo_producao = excluded.modo_producao,
                    peso_total_g = excluded.peso_total_g,
                    tempo_impressao_min = excluded.tempo_impressao_min'
            );
            $stmt3d->execute([
                ':produto_id' => $produtoId,
                ':modo'       => $modoProducao,
                ':peso'       => $pesoTotalFinal,
                ':tempo'      => $tempoTotalFinal,
            ]);

            // Substitui a ficha técnica de forma atômica
            $stmtDel = $pdo->prepare('DELETE FROM ficha_tecnica WHERE produto_id = :produto_id');
            $stmtDel->execute([':produto_id' => $produtoId]);

            if (!empty($linhasValidadas)) {
                $stmtIns = $pdo->prepare(
                    'INSERT INTO ficha_tecnica (produto_id, insumo_id, parte_nome, quantidade_base, tempo_min)
                     VALUES (:produto_id, :insumo_id, :parte_nome, :qtd_base, :tempo_min)'
                );
                foreach ($linhasValidadas as $item) {
                    $stmtIns->execute([
                        ':produto_id' => $produtoId,
                        ':insumo_id'  => $item['insumo_id'],
                        ':parte_nome' => $item['parte_nome'],
                        ':qtd_base'   => $item['quantidade_base'],
                        ':tempo_min'  => $item['tempo_min'],
                    ]);
                }
            }

            return $produtoId;
        });
    }

    /**
     * Registra uma Ordem de Produção:
     * 1) Lança CONSUMO_PRODUCAO agrupado por filamento/insumo no local de produção (quando $abaterFicha = true)
     * 2) Lança ENTRADA da peça pronta no local de destino
     * Tudo na mesma operação e transação PDO!
     */
    public function registrarProducao(
        int $produtoId,
        int $localProducaoId,
        float $quantidadePecas,
        bool $abaterFicha = true,
        bool $permitirSaldoNegativo = false,
        ?string $observacao = null,
        ?string $dataMovimentacao = null
    ): int {
        $produto = $this->buscarPorId($produtoId);
        if ($produto === null) {
            throw new InvalidArgumentException('Produto final não encontrado.');
        }

        if ($quantidadePecas <= 0) {
            throw new InvalidArgumentException('A quantidade produzida deve ser maior que zero.');
        }

        $consumoAgrupado = $abaterFicha ? $this->agruparConsumoFicha($produtoId, $quantidadePecas) : [];

        // Valida saldo dos insumos antes de iniciar a gravação
        if ($abaterFicha && !$permitirSaldoNegativo && !empty($consumoAgrupado)) {
            $faltas = [];
            foreach ($consumoAgrupado as $item) {
                $saldoAtual = $this->estoqueService->consultarSaldo($item['insumo_id'], $localProducaoId);
                if ($saldoAtual + 0.0001 < $item['qtd_base_total']) {
                    $faltas[] = sprintf(
                        '%s (necessário: %s, disponível: %s)',
                        $item['insumo_nome'],
                        format_quantidade($item['qtd_base_total'], $item['unidade_base_codigo']),
                        format_quantidade($saldoAtual, $item['unidade_base_codigo'])
                    );
                }
            }

            if (!empty($faltas)) {
                throw new InvalidArgumentException(
                    'Saldo insuficiente para abater a ficha técnica neste local: ' . implode('; ', $faltas) . '.'
                );
            }
        }

        $obsBase = trim((string) ($observacao ?? ''));
        $obsOperacao = sprintf(
            'Produção de %s UN de %s%s',
            format_number_br($quantidadePecas, 2, true),
            $produto['nome'],
            $obsBase !== '' ? " — {$obsBase}" : ''
        );

        $movimentacoes = [];
        $custoTotalInsumos = 0.0;

        foreach ($consumoAgrupado as $item) {
            $custoTotalInsumos += $item['custo_total'];
            $movimentacoes[] = [
                'tipo'            => 'CONSUMO_PRODUCAO',
                'produto_id'      => $item['insumo_id'],
                'local_origem_id' => $localProducaoId,
                'quantidade'      => $item['qtd_base_total'],
                'valor_unitario'  => round($item['custo_unit_base'], 4),
                'valor_bruto'     => $item['custo_total'],
                'valor_liquido'   => $item['custo_total'],
                'observacao'      => "Consumo p/ produção: {$produto['nome']} ({$quantidadePecas} UN)",
            ];
        }

        $custoUnitarioPeca = $custoTotalInsumos > 0
            ? round($custoTotalInsumos / $quantidadePecas, 4)
            : (float) $produto['custo_referencia'];
        $valorBrutoEntrada = round($custoUnitarioPeca * $quantidadePecas, 2);

        $movimentacoes[] = [
            'tipo'             => 'ENTRADA',
            'produto_id'       => $produtoId,
            'local_destino_id' => $localProducaoId,
            'quantidade'       => $quantidadePecas,
            'valor_unitario'   => $custoUnitarioPeca,
            'valor_bruto'      => $valorBrutoEntrada,
            'valor_liquido'    => $valorBrutoEntrada,
            'observacao'       => $obsOperacao,
        ];

        $codigoDoc = 'OP-' . date('Ymd-His') . '-' . random_int(10, 99);

        return $this->estoqueService->registrarOperacao(
            [
                'codigo_documento' => $codigoDoc,
                'tipo_operacao'    => 'PRODUCAO',
                'data_operacao'    => $dataMovimentacao ?: date('Y-m-d H:i:s'),
                'local_origem_id'  => $abaterFicha && !empty($consumoAgrupado) ? $localProducaoId : null,
                'local_destino_id' => $localProducaoId,
                'observacao'       => $obsOperacao,
            ],
            $movimentacoes
        );
    }

    public function alternarAtivo(int $id): bool
    {
        $produto = $this->buscarPorId($id);
        if ($produto === null) {
            throw new InvalidArgumentException('Produto não encontrado.');
        }

        $novoStatus = ((int) $produto['ativo'] === 1) ? 0 : 1;
        $stmt = $this->pdo->prepare('UPDATE produtos SET ativo = :ativo WHERE id = :id');
        $stmt->execute([':ativo' => $novoStatus, ':id' => $id]);

        return $novoStatus === 1;
    }
}
