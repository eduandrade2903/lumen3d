<?php

declare(strict_types=1);

namespace Lumen\Core;

use PDO;
use RuntimeException;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $dbPath = LUMEN_DB_PATH;
        $dir = dirname($dbPath);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Não foi possível criar o diretório do banco de dados: {$dir}");
        }

        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        // Obrigatório a cada conexão no SQLite: ativa integridade referencial, WAL e timeout
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        self::$pdo = $pdo;
        self::ensureSchemaInitialized($pdo);

        return self::$pdo;
    }

    /**
     * Executa uma unidade de trabalho dentro de uma transação PDO segura.
     * Suporta chamadas aninhadas (apenas a transação mais externa controla commit/rollback).
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connection();
        $startedHere = !$pdo->inTransaction();

        if ($startedHere) {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback($pdo);

            if ($startedHere && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($startedHere && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Aplica o schema.sql automaticamente caso o banco ainda esteja vazio.
     */
    private static function ensureSchemaInitialized(PDO $pdo): void
    {
        $stmt = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'unidades_medida'"
        );

        if ($stmt && $stmt->fetchColumn() !== false) {
            return;
        }

        if (!is_file(LUMEN_SCHEMA_PATH)) {
            throw new RuntimeException('Arquivo schema.sql não encontrado em: ' . LUMEN_SCHEMA_PATH);
        }

        $sql = file_get_contents(LUMEN_SCHEMA_PATH);
        if ($sql === false) {
            throw new RuntimeException('Falha ao ler o arquivo schema.sql.');
        }

        $pdo->exec($sql);
    }
}
