<?php

declare(strict_types=1);

namespace Lumen\Estoque;

use InvalidArgumentException;
use Lumen\Core\Database;
use PDO;

/**
 * Motor global de movimentações e saldos do ERP.
 * Toda alteração de estoque DEVE passar por este serviço para garantir:
 * - Ledger imutável em `movimentacoes`
 * - Atualização automática de `saldos_estoque` pelos triggers SQLite
 * - Transações atômicas em operações compostas (produção, inventário, romaneio)
 * - Snapshot financeiro histórico (bruto, comissão, líquido)
 */
final class EstoqueService
{
    public const TIPOS_MOVIMENTACAO = [
        'ENTRADA',
        'SAIDA',
        'TRANSFERENCIA',
        'VENDA',
        'CONSUMO_PRODUCAO',
        'AJUSTE_INVENTARIO',
        'ESTORNO',
    ];

    public const TIPOS_OPERACAO = [
        'PRODUCAO',
        'COMPRA',
        'VENDA',
        'TRANSFERENCIA',
        'CONSIGNACAO',
        'INVENTARIO',
        'AVULSA',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Registra uma operação composta (cabeçalho + múltiplas movimentações) de forma atômica.
     *
     * @param array<string, mixed> $operacao
     * @param array<int, array<string, mixed>> $movimentacoes
     */
    public function registrarOperacao(array $operacao, array $movimentacoes): int
    {
        if (empty($movimentacoes)) {
            throw new InvalidArgumentException('Uma operação de estoque precisa ter ao menos uma movimentação.');
        }

        $tipoOp = strtoupper(trim((string) ($operacao['tipo_operacao'] ?? 'AVULSA')));
        if (!in_array($tipoOp, self::TIPOS_OPERACAO, true)) {
            throw new InvalidArgumentException("Tipo de operação inválido: {$tipoOp}");
        }

        return Database::transaction(function (PDO $pdo) use ($operacao, $movimentacoes, $tipoOp): int {
            $dataOp = !empty($operacao['data_operacao'])
                ? (string) $operacao['data_operacao']
                : date('Y-m-d H:i:s');

            $codigoDoc = !empty($operacao['codigo_documento'])
                ? trim((string) $operacao['codigo_documento'])
                : null;

            $stmt = $pdo->prepare(
                'INSERT INTO operacoes_estoque
                    (codigo_documento, tipo_operacao, data_operacao, local_origem_id, local_destino_id, observacao)
                 VALUES
                    (:codigo, :tipo, :data_op, :origem, :destino, :obs)'
            );
            $stmt->execute([
                ':codigo'  => $codigoDoc,
                ':tipo'    => $tipoOp,
                ':data_op' => $dataOp,
                ':origem'  => !empty($operacao['local_origem_id']) ? (int) $operacao['local_origem_id'] : null,
                ':destino' => !empty($operacao['local_destino_id']) ? (int) $operacao['local_destino_id'] : null,
                ':obs'     => !empty($operacao['observacao']) ? trim((string) $operacao['observacao']) : null,
            ]);

            $operacaoId = (int) $pdo->lastInsertId();

            foreach ($movimentacoes as $mov) {
                $mov['operacao_id'] = $operacaoId;
                $mov['data_movimentacao'] = $mov['data_movimentacao'] ?? $dataOp;
                $this->registrarMovimentacao($mov);
            }

            return $operacaoId;
        });
    }

    /**
     * Registra uma movimentação individual no ledger. Os triggers do SQLite
     * atualizam `saldos_estoque` automaticamente após o INSERT.
     *
     * @param array<string, mixed> $dados
     */
    public function registrarMovimentacao(array $dados): int
    {
        $tipo = strtoupper(trim((string) ($dados['tipo'] ?? '')));
        if (!in_array($tipo, self::TIPOS_MOVIMENTACAO, true)) {
            throw new InvalidArgumentException("Tipo de movimentação inválido: {$tipo}");
        }

        $produtoId = (int) ($dados['produto_id'] ?? 0);
        if ($produtoId <= 0) {
            throw new InvalidArgumentException('Item/produto inválido para movimentação.');
        }

        $origemId = !empty($dados['local_origem_id']) ? (int) $dados['local_origem_id'] : null;
        $destinoId = !empty($dados['local_destino_id']) ? (int) $dados['local_destino_id'] : null;

        if ($origemId === null && $destinoId === null) {
            throw new InvalidArgumentException('Informe ao menos um local de origem ou destino.');
        }

        if ($origemId !== null && $destinoId !== null && $origemId === $destinoId) {
            throw new InvalidArgumentException('O local de origem e o local de destino não podem ser iguais.');
        }

        $quantidade = round((float) ($dados['quantidade'] ?? 0), 4);
        if ($quantidade <= 0) {
            throw new InvalidArgumentException('A quantidade movimentada deve ser maior que zero.');
        }

        $valorUnitario = max(0.0, round((float) ($dados['valor_unitario'] ?? 0), 4));
        $valorBruto = isset($dados['valor_bruto'])
            ? max(0.0, round((float) $dados['valor_bruto'], 2))
            : round($valorUnitario * $quantidade, 2);

        $percentualComissao = max(0.0, min(100.0, round((float) ($dados['percentual_comissao'] ?? 0), 2)));
        $valorComissao = isset($dados['valor_comissao'])
            ? max(0.0, round((float) $dados['valor_comissao'], 2))
            : round($valorBruto * ($percentualComissao / 100.0), 2);

        $valorLiquido = isset($dados['valor_liquido'])
            ? round((float) $dados['valor_liquido'], 2)
            : round($valorBruto - $valorComissao, 2);

        $dataMov = !empty($dados['data_movimentacao'])
            ? (string) $dados['data_movimentacao']
            : date('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO movimentacoes
                (operacao_id, data_movimentacao, tipo, produto_id, local_origem_id, local_destino_id,
                 quantidade, valor_unitario, valor_bruto, percentual_comissao, valor_comissao, valor_liquido, observacao)
             VALUES
                (:operacao_id, :data_mov, :tipo, :produto_id, :origem_id, :destino_id,
                 :quantidade, :valor_unitario, :valor_bruto, :perc_comissao, :valor_comissao, :valor_liquido, :obs)'
        );

        $stmt->execute([
            ':operacao_id'    => !empty($dados['operacao_id']) ? (int) $dados['operacao_id'] : null,
            ':data_mov'       => $dataMov,
            ':tipo'           => $tipo,
            ':produto_id'     => $produtoId,
            ':origem_id'      => $origemId,
            ':destino_id'     => $destinoId,
            ':quantidade'     => $quantidade,
            ':valor_unitario' => $valorUnitario,
            ':valor_bruto'    => $valorBruto,
            ':perc_comissao'  => $percentualComissao,
            ':valor_comissao' => $valorComissao,
            ':valor_liquido'  => $valorLiquido,
            ':obs'            => !empty($dados['observacao']) ? trim((string) $dados['observacao']) : null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Retorna o saldo atual (na unidade base) de um item em um local específico ou consolidado.
     */
    public function consultarSaldo(int $produtoId, ?int $localId = null): float
    {
        if ($localId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COALESCE(quantidade, 0) FROM saldos_estoque WHERE produto_id = :produto_id AND local_id = :local_id'
            );
            $stmt->execute([':produto_id' => $produtoId, ':local_id' => $localId]);
            return (float) ($stmt->fetchColumn() ?: 0);
        }

        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(quantidade), 0) FROM saldos_estoque WHERE produto_id = :produto_id'
        );
        $stmt->execute([':produto_id' => $produtoId]);
        return (float) ($stmt->fetchColumn() ?: 0);
    }

    /**
     * Retorna os saldos detalhados por local para um item.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listarSaldosPorLocal(int $produtoId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.local_id, l.nome AS local_nome, l.tipo AS local_tipo, s.quantidade, s.atualizado_em
             FROM saldos_estoque s
             INNER JOIN locais l ON l.id = s.local_id
             WHERE s.produto_id = :produto_id AND ABS(s.quantidade) > 0.0001
             ORDER BY l.nome ASC'
        );
        $stmt->execute([':produto_id' => $produtoId]);
        return $stmt->fetchAll();
    }
}
