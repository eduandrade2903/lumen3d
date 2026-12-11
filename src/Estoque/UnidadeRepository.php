<?php

declare(strict_types=1);

namespace Lumen\Estoque;

use Lumen\Core\Database;
use PDO;

final class UnidadeRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listarTodas(): array
    {
        $stmt = $this->pdo->query(
            'SELECT codigo, nome, grandeza, unidade_base_codigo, fator_para_base
             FROM unidades_medida
             ORDER BY grandeza, fator_para_base ASC'
        );

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listarPorGrandeza(string $grandeza): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT codigo, nome, grandeza, unidade_base_codigo, fator_para_base
             FROM unidades_medida
             WHERE grandeza = :grandeza
             ORDER BY fator_para_base ASC'
        );
        $stmt->execute([':grandeza' => $grandeza]);

        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buscarPorCodigo(string $codigo): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT codigo, nome, grandeza, unidade_base_codigo, fator_para_base
             FROM unidades_medida
             WHERE codigo = :codigo'
        );
        $stmt->execute([':codigo' => $codigo]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Converte uma quantidade de qualquer unidade cadastrada para sua unidade base.
     */
    public function converterParaBase(float $quantidade, string $codigoUnidade): float
    {
        $unidade = $this->buscarPorCodigo($codigoUnidade);
        if ($unidade === null) {
            throw new \InvalidArgumentException("Unidade de medida não encontrada: {$codigoUnidade}");
        }

        return converter_para_base($quantidade, (float) $unidade['fator_para_base']);
    }
}
