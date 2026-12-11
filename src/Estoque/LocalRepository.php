<?php

declare(strict_types=1);

namespace Lumen\Estoque;

use InvalidArgumentException;
use Lumen\Core\Database;
use PDO;

final class LocalRepository
{
    public const TIPOS_VALIDOS = [
        'OFICINA'  => 'Oficina (Produção)',
        'DEPOSITO' => 'Depósito Interno',
        'LOJA'     => 'Loja Consignada',
        'TERCEIRO' => 'Terceiro / Parceiro',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Lista locais com resumo de estoque (quantidade de peças e massa total em gramas).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listar(bool $apenasAtivos = false): array
    {
        $where = $apenasAtivos ? 'WHERE l.ativo = 1' : '';

        $sql = "
            SELECT
                l.*,
                COALESCE(SUM(CASE WHEN p.natureza = 'PRODUTO' THEN s.quantidade ELSE 0 END), 0) AS total_pecas,
                COALESCE(SUM(CASE WHEN p.natureza = 'INSUMO' AND p.unidade_base_codigo = 'g' THEN s.quantidade ELSE 0 END), 0) AS total_massa_g,
                COUNT(DISTINCT CASE WHEN s.quantidade > 0 THEN s.produto_id END) AS itens_com_saldo
            FROM locais l
            LEFT JOIN saldos_estoque s ON s.local_id = l.id
            LEFT JOIN produtos p ON p.id = s.produto_id AND p.ativo = 1
            {$where}
            GROUP BY l.id
            ORDER BY
                CASE l.tipo WHEN 'OFICINA' THEN 1 WHEN 'DEPOSITO' THEN 2 WHEN 'LOJA' THEN 3 ELSE 4 END,
                l.nome ASC
        ";

        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buscarPorId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM locais WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Retorna o primeiro local ativo do tipo OFICINA (padrão para produção e entrada de filamentos).
     *
     * @return array<string, mixed>|null
     */
    public function buscarOficinaPadrao(): ?array
    {
        $stmt = $this->pdo->query(
            "SELECT * FROM locais WHERE ativo = 1 ORDER BY CASE WHEN tipo = 'OFICINA' THEN 0 ELSE 1 END, id ASC LIMIT 1"
        );
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $dados
     */
    public function salvar(array $dados, ?int $id = null): int
    {
        $nome = trim((string) ($dados['nome'] ?? ''));
        $tipo = strtoupper(trim((string) ($dados['tipo'] ?? 'LOJA')));
        $comissao = (float) ($dados['percentual_comissao'] ?? 0);
        $responsavel = trim((string) ($dados['responsavel'] ?? '')) ?: null;
        $telefone = trim((string) ($dados['telefone'] ?? '')) ?: null;
        $observacoes = trim((string) ($dados['observacoes'] ?? '')) ?: null;

        if ($nome === '') {
            throw new InvalidArgumentException('O nome do local é obrigatório.');
        }

        if (!array_key_exists($tipo, self::TIPOS_VALIDOS)) {
            throw new InvalidArgumentException('Tipo de local inválido.');
        }

        if ($comissao < 0 || $comissao > 100) {
            throw new InvalidArgumentException('O percentual de comissão deve estar entre 0% e 100%.');
        }

        // Verifica duplicidade de nome
        $sqlDup = 'SELECT id FROM locais WHERE LOWER(nome) = LOWER(:nome)';
        $paramsDup = [':nome' => $nome];
        if ($id !== null) {
            $sqlDup .= ' AND id != :id';
            $paramsDup[':id'] = $id;
        }
        $stmtDup = $this->pdo->prepare($sqlDup);
        $stmtDup->execute($paramsDup);
        if ($stmtDup->fetchColumn() !== false) {
            throw new InvalidArgumentException("Já existe um local cadastrado com o nome \"{$nome}\".");
        }

        if ($id === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO locais (nome, tipo, percentual_comissao, responsavel, telefone, observacoes)
                 VALUES (:nome, :tipo, :comissao, :responsavel, :telefone, :observacoes)'
            );
            $stmt->execute([
                ':nome'        => $nome,
                ':tipo'        => $tipo,
                ':comissao'    => $comissao,
                ':responsavel' => $responsavel,
                ':telefone'    => $telefone,
                ':observacoes' => $observacoes,
            ]);

            return (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare(
            'UPDATE locais
             SET nome = :nome,
                 tipo = :tipo,
                 percentual_comissao = :comissao,
                 responsavel = :responsavel,
                 telefone = :telefone,
                 observacoes = :observacoes
             WHERE id = :id'
        );
        $stmt->execute([
            ':nome'        => $nome,
            ':tipo'        => $tipo,
            ':comissao'    => $comissao,
            ':responsavel' => $responsavel,
            ':telefone'    => $telefone,
            ':observacoes' => $observacoes,
            ':id'          => $id,
        ]);

        return $id;
    }

    public function alternarAtivo(int $id): bool
    {
        $local = $this->buscarPorId($id);
        if ($local === null) {
            throw new InvalidArgumentException('Local não encontrado.');
        }

        $novoStatus = ((int) $local['ativo'] === 1) ? 0 : 1;
        $stmt = $this->pdo->prepare('UPDATE locais SET ativo = :ativo WHERE id = :id');
        $stmt->execute([':ativo' => $novoStatus, ':id' => $id]);

        return $novoStatus === 1;
    }
}
