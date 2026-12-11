<?php

declare(strict_types=1);

namespace Lumen\Producao3D;

use InvalidArgumentException;
use Lumen\Core\Database;
use Lumen\Estoque\EstoqueService;
use Lumen\Estoque\LocalRepository;
use Lumen\Estoque\UnidadeRepository;
use PDO;

/**
 * Serviço de gestão de Insumos, Filamentos, Resinas, Embalagens e Acessórios.
 * Conecta o catálogo global (`produtos`) à extensão 3D (`produtos_detalhes_3d`)
 * e delega toda entrada de estoque ao `EstoqueService`.
 */
final class InsumoService
{
    public const NATUREZAS_INSUMO = [
        'INSUMO'    => 'Insumo / Filamento',
        'EMBALAGEM' => 'Embalagem',
        'ACESSORIO' => 'Acessório / Hardware',
    ];

    public const MATERIAIS_SUGERIDOS = [
        'PLA',
        'PLA+',
        'PLA Silk',
        'PETG',
        'ABS',
        'ASA',
        'TPU',
        'Resina Standard',
        'Resina ABS-Like',
        'Outro',
    ];

    private PDO $pdo;
    private EstoqueService $estoqueService;
    private UnidadeRepository $unidadeRepo;
    private LocalRepository $localRepo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->estoqueService = new EstoqueService($this->pdo);
        $this->unidadeRepo = new UnidadeRepository($this->pdo);
        $this->localRepo = new LocalRepository($this->pdo);
    }

    /**
     * Lista insumos com saldo consolidado, detalhes 3D e valor estimado em estoque.
     *
     * @param array<string, mixed> $filtros
     * @return array<int, array<string, mixed>>
     */
    public function listar(array $filtros = []): array
    {
        $conditions = ["p.natureza IN ('INSUMO', 'EMBALAGEM', 'ACESSORIO')"];
        $params = [];

        if (empty($filtros['incluir_inativos'])) {
            $conditions[] = 'p.ativo = 1';
        }

        if (!empty($filtros['natureza']) && array_key_exists((string) $filtros['natureza'], self::NATUREZAS_INSUMO)) {
            $conditions[] = 'p.natureza = :natureza';
            $params[':natureza'] = (string) $filtros['natureza'];
        }

        if (!empty($filtros['material'])) {
            $conditions[] = 'd.tipo_material = :material';
            $params[':material'] = (string) $filtros['material'];
        }

        if (!empty($filtros['busca'])) {
            $conditions[] = '(p.nome LIKE :busca OR p.sku LIKE :busca OR d.marca LIKE :busca OR d.cor LIKE :busca OR d.tipo_material LIKE :busca)';
            $params[':busca'] = '%' . trim((string) $filtros['busca']) . '%';
        }

        $where = implode(' AND ', $conditions);

        $sql = "
            SELECT
                p.*,
                d.marca,
                d.tipo_material,
                d.cor,
                ub.grandeza AS grandeza_base,
                uc.fator_para_base AS fator_unidade_custo,
                COALESCE(SUM(s.quantidade), 0) AS saldo_total_base
            FROM produtos p
            LEFT JOIN produtos_detalhes_3d d ON d.produto_id = p.id
            INNER JOIN unidades_medida ub ON ub.codigo = p.unidade_base_codigo
            INNER JOIN unidades_medida uc ON uc.codigo = p.unidade_custo_codigo
            LEFT JOIN saldos_estoque s ON s.produto_id = p.id
            WHERE {$where}
            GROUP BY p.id
            ORDER BY p.ativo DESC, p.natureza ASC, p.nome ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $saldoBase = (float) $row['saldo_total_base'];
            $fatorCusto = max(0.0001, (float) $row['fator_unidade_custo']);
            $custoRef = (float) $row['custo_referencia'];

            $row['custo_por_base'] = $custoRef / $fatorCusto;
            $row['valor_estoque_estimado'] = max(0.0, ($saldoBase / $fatorCusto) * $custoRef);
            $row['abaixo_minimo'] = ((float) $row['estoque_minimo'] > 0)
                && ($saldoBase < (float) $row['estoque_minimo']);
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buscarPorId(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                p.*,
                d.marca,
                d.tipo_material,
                d.cor,
                ub.grandeza AS grandeza_base,
                uc.fator_para_base AS fator_unidade_custo
             FROM produtos p
             LEFT JOIN produtos_detalhes_3d d ON d.produto_id = p.id
             INNER JOIN unidades_medida ub ON ub.codigo = p.unidade_base_codigo
             INNER JOIN unidades_medida uc ON uc.codigo = p.unidade_custo_codigo
             WHERE p.id = :id AND p.natureza IN ('INSUMO', 'EMBALAGEM', 'ACESSORIO')"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        $row['saldos_locais'] = $this->estoqueService->listarSaldosPorLocal($id);
        $row['saldo_total_base'] = $this->estoqueService->consultarSaldo($id);

        return $row;
    }

    /**
     * Calcula indicadores consolidados para o topo da tela de Insumos.
     *
     * @return array<string, mixed>
     */
    public function resumoIndicadores(): array
    {
        $ativos = $this->listar(['incluir_inativos' => false]);

        $reservaFilamentosG = 0.0;
        $valorEstimado = 0.0;
        $abaixoMinimo = 0;

        foreach ($ativos as $item) {
            if ($item['natureza'] === 'INSUMO' && $item['unidade_base_codigo'] === 'g') {
                $reservaFilamentosG += max(0.0, (float) $item['saldo_total_base']);
            }
            $valorEstimado += (float) $item['valor_estoque_estimado'];
            if (!empty($item['abaixo_minimo'])) {
                $abaixoMinimo++;
            }
        }

        return [
            'total_ativos'         => count($ativos),
            'reserva_filamentos_g' => $reservaFilamentosG,
            'valor_estimado'       => $valorEstimado,
            'abaixo_minimo'        => $abaixoMinimo,
        ];
    }

    /**
     * Cadastra ou atualiza um insumo + extensão 3D + entrada inicial opcional via EstoqueService.
     *
     * @param array<string, mixed> $dados
     */
    public function salvar(array $dados, ?int $id = null): int
    {
        $nome = trim((string) ($dados['nome'] ?? ''));
        $sku = trim((string) ($dados['sku'] ?? '')) ?: null;
        $natureza = strtoupper(trim((string) ($dados['natureza'] ?? 'INSUMO')));
        $unidadeBaseCodigo = trim((string) ($dados['unidade_base_codigo'] ?? 'g'));
        $custoRef = max(0.0, (float) ($dados['custo_referencia'] ?? 0));
        $estoqueMinimo = max(0.0, (float) ($dados['estoque_minimo'] ?? 0));

        $marca = trim((string) ($dados['marca'] ?? '')) ?: null;
        $tipoMaterial = trim((string) ($dados['tipo_material'] ?? '')) ?: null;
        $cor = trim((string) ($dados['cor'] ?? '')) ?: null;

        if ($nome === '') {
            throw new InvalidArgumentException('O nome do insumo é obrigatório.');
        }

        if (!array_key_exists($natureza, self::NATUREZAS_INSUMO)) {
            throw new InvalidArgumentException('Natureza de insumo inválida.');
        }

        $unidadeBase = $this->unidadeRepo->buscarPorCodigo($unidadeBaseCodigo);
        if ($unidadeBase === null) {
            throw new InvalidArgumentException("Unidade base inválida: {$unidadeBaseCodigo}");
        }

        // Garante que unidade_base_codigo sempre armazene a base real da grandeza (ex.: kg -> g)
        $unidadeBaseReal = (string) $unidadeBase['unidade_base_codigo'];

        // Unidade padrão de referência de custo por grandeza (ex.: g -> kg, ml -> L, UN -> UN)
        $unidadeCustoPadrao = match ($unidadeBaseReal) {
            'g'  => 'kg',
            'ml' => 'L',
            'cm' => 'm',
            default => $unidadeBaseReal,
        };
        $unidadeCustoCodigo = trim((string) ($dados['unidade_custo_codigo'] ?? '')) ?: $unidadeCustoPadrao;
        $unidadeCusto = $this->unidadeRepo->buscarPorCodigo($unidadeCustoCodigo);
        if ($unidadeCusto === null || $unidadeCusto['unidade_base_codigo'] !== $unidadeBaseReal) {
            $unidadeCustoCodigo = $unidadeCustoPadrao;
            $unidadeCusto = $this->unidadeRepo->buscarPorCodigo($unidadeCustoCodigo);
        }

        // Impede trocar a unidade base de um item que já possui movimentações no ledger
        if ($id !== null) {
            $atual = $this->buscarPorId($id);
            if ($atual !== null && $atual['unidade_base_codigo'] !== $unidadeBaseReal) {
                $stmtMov = $this->pdo->prepare('SELECT 1 FROM movimentacoes WHERE produto_id = :id LIMIT 1');
                $stmtMov->execute([':id' => $id]);
                if ($stmtMov->fetchColumn() !== false) {
                    throw new InvalidArgumentException(
                        'Não é possível alterar a unidade base de um item que já possui movimentações registradas.'
                    );
                }
            }
        }

        // Valida unicidade de SKU quando preenchido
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

        return Database::transaction(function (PDO $pdo) use (
            $id,
            $sku,
            $nome,
            $natureza,
            $unidadeBaseReal,
            $custoRef,
            $unidadeCustoCodigo,
            $unidadeCusto,
            $estoqueMinimo,
            $marca,
            $tipoMaterial,
            $cor,
            $dados
        ): int {
            if ($id === null) {
                $stmt = $pdo->prepare(
                    'INSERT INTO produtos
                        (sku, nome, natureza, unidade_base_codigo, custo_referencia, unidade_custo_codigo, preco_venda, estoque_minimo, controla_estoque)
                     VALUES
                        (:sku, :nome, :natureza, :un_base, :custo, :un_custo, 0, :est_min, 1)'
                );
                $stmt->execute([
                    ':sku'      => $sku,
                    ':nome'     => $nome,
                    ':natureza' => $natureza,
                    ':un_base'  => $unidadeBaseReal,
                    ':custo'    => $custoRef,
                    ':un_custo' => $unidadeCustoCodigo,
                    ':est_min'  => $estoqueMinimo,
                ]);
                $produtoId = (int) $pdo->lastInsertId();
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE produtos
                     SET sku = :sku,
                         nome = :nome,
                         natureza = :natureza,
                         unidade_base_codigo = :un_base,
                         custo_referencia = :custo,
                         unidade_custo_codigo = :un_custo,
                         estoque_minimo = :est_min
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':sku'      => $sku,
                    ':nome'     => $nome,
                    ':natureza' => $natureza,
                    ':un_base'  => $unidadeBaseReal,
                    ':custo'    => $custoRef,
                    ':un_custo' => $unidadeCustoCodigo,
                    ':est_min'  => $estoqueMinimo,
                    ':id'       => $id,
                ]);
                $produtoId = $id;
            }

            // Upsert da extensão 1:1 de domínio 3D
            $stmt3d = $pdo->prepare(
                'INSERT INTO produtos_detalhes_3d (produto_id, marca, tipo_material, cor)
                 VALUES (:produto_id, :marca, :material, :cor)
                 ON CONFLICT (produto_id) DO UPDATE SET
                    marca = excluded.marca,
                    tipo_material = excluded.tipo_material,
                    cor = excluded.cor'
            );
            $stmt3d->execute([
                ':produto_id' => $produtoId,
                ':marca'      => $marca,
                ':material'   => $tipoMaterial,
                ':cor'        => $cor,
            ]);

            // Se for um cadastro novo com estoque inicial > 0, lança ENTRADA auditável no ledger
            $estoqueInicialQtd = (float) ($dados['estoque_inicial_qtd'] ?? 0);
            if ($id === null && $estoqueInicialQtd > 0) {
                $unidadeInicial = trim((string) ($dados['estoque_inicial_unidade'] ?? $unidadeBaseReal));
                $localId = !empty($dados['estoque_inicial_local_id'])
                    ? (int) $dados['estoque_inicial_local_id']
                    : (int) (($this->localRepo->buscarOficinaPadrao())['id'] ?? 0);

                if ($localId <= 0) {
                    throw new InvalidArgumentException('Nenhum local ativo encontrado para lançar o estoque inicial.');
                }

                $unInicialObj = $this->unidadeRepo->buscarPorCodigo($unidadeInicial);
                if ($unInicialObj === null || $unInicialObj['unidade_base_codigo'] !== $unidadeBaseReal) {
                    throw new InvalidArgumentException('A unidade do estoque inicial não é compatível com a unidade do insumo.');
                }

                $qtdBase = converter_para_base($estoqueInicialQtd, (float) $unInicialObj['fator_para_base']);
                $fatorCusto = max(0.0001, (float) ($unidadeCusto['fator_para_base'] ?? 1));
                $custoUnitBase = $custoRef / $fatorCusto;
                $valorBruto = round($qtdBase * $custoUnitBase, 2);

                $this->estoqueService->registrarMovimentacao([
                    'tipo'            => 'ENTRADA',
                    'produto_id'      => $produtoId,
                    'local_destino_id'=> $localId,
                    'quantidade'      => $qtdBase,
                    'valor_unitario'  => round($custoUnitBase, 4),
                    'valor_bruto'     => $valorBruto,
                    'valor_liquido'   => $valorBruto,
                    'observacao'      => sprintf(
                        'Estoque inicial cadastrado (%s %s)',
                        format_number_br($estoqueInicialQtd, 3, true),
                        $unidadeInicial
                    ),
                ]);
            }

            return $produtoId;
        });
    }

    /**
     * Lança uma entrada rápida de estoque (ex.: compra de rolo de 1 kg ou 500 g) convertendo para a unidade base.
     */
    public function registrarEntradaRapida(
        int $insumoId,
        int $localDestinoId,
        float $quantidadeInformada,
        string $unidadeInformada,
        ?float $custoReferenciaInformado = null,
        bool $atualizarCustoCadastro = false,
        ?string $observacao = null
    ): int {
        $insumo = $this->buscarPorId($insumoId);
        if ($insumo === null) {
            throw new InvalidArgumentException('Insumo não encontrado.');
        }

        if ($quantidadeInformada <= 0) {
            throw new InvalidArgumentException('Informe uma quantidade maior que zero.');
        }

        $unidadeObj = $this->unidadeRepo->buscarPorCodigo($unidadeInformada);
        if ($unidadeObj === null || $unidadeObj['unidade_base_codigo'] !== $insumo['unidade_base_codigo']) {
            throw new InvalidArgumentException('Unidade informada incompatível com a grandeza deste insumo.');
        }

        $qtdBase = converter_para_base($quantidadeInformada, (float) $unidadeObj['fator_para_base']);
        $custoRef = ($custoReferenciaInformado !== null && $custoReferenciaInformado >= 0)
            ? $custoReferenciaInformado
            : (float) $insumo['custo_referencia'];

        $fatorCusto = max(0.0001, (float) $insumo['fator_unidade_custo']);
        $custoUnitBase = $custoRef / $fatorCusto;
        $valorBruto = round($qtdBase * $custoUnitBase, 2);

        $unidadeBaseCodigo = (string) $insumo['unidade_base_codigo'];

        return Database::transaction(function (PDO $pdo) use (
            $insumoId,
            $localDestinoId,
            $qtdBase,
            $custoUnitBase,
            $valorBruto,
            $custoRef,
            $atualizarCustoCadastro,
            $quantidadeInformada,
            $unidadeInformada,
            $unidadeBaseCodigo,
            $observacao
        ): int {
            if ($atualizarCustoCadastro && $custoRef > 0) {
                $stmt = $pdo->prepare('UPDATE produtos SET custo_referencia = :custo WHERE id = :id');
                $stmt->execute([':custo' => $custoRef, ':id' => $insumoId]);
            }

            $obsFinal = trim((string) ($observacao ?? ''));
            $detalheUnidade = sprintf(
                'Entrada rápida (%s %s = %s)',
                format_number_br($quantidadeInformada, 3, true),
                $unidadeInformada,
                format_quantidade($qtdBase, $unidadeBaseCodigo)
            );
            $obsCompleta = $obsFinal !== '' ? "{$detalheUnidade} — {$obsFinal}" : $detalheUnidade;

            return $this->estoqueService->registrarOperacao(
                [
                    'tipo_operacao'    => 'COMPRA',
                    'local_destino_id' => $localDestinoId,
                    'observacao'       => $obsCompleta,
                ],
                [
                    [
                        'tipo'             => 'ENTRADA',
                        'produto_id'       => $insumoId,
                        'local_destino_id' => $localDestinoId,
                        'quantidade'       => $qtdBase,
                        'valor_unitario'   => round($custoUnitBase, 4),
                        'valor_bruto'      => $valorBruto,
                        'valor_liquido'    => $valorBruto,
                        'observacao'       => $obsCompleta,
                    ],
                ]
            );
        });
    }

    public function alternarAtivo(int $id): bool
    {
        $insumo = $this->buscarPorId($id);
        if ($insumo === null) {
            throw new InvalidArgumentException('Insumo não encontrado.');
        }

        $novoStatus = ((int) $insumo['ativo'] === 1) ? 0 : 1;
        $stmt = $this->pdo->prepare('UPDATE produtos SET ativo = :ativo WHERE id = :id');
        $stmt->execute([':ativo' => $novoStatus, ':id' => $id]);

        return $novoStatus === 1;
    }
}
