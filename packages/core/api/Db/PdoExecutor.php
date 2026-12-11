<?php

declare(strict_types=1);

namespace FluxFiles\Db;

/**
 * SqlExecutor over a PDO Connection: core's own tables, which core's migrations create
 * with bare names (file_metadata, directories, ...).
 */
class PdoExecutor implements SqlExecutor
{
    private const TABLES = ['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'];

    /** @var array<string,\PDOStatement> the last few prepared statements, so a loop prepares once */
    private array $stmts = [];

    public function __construct(private Connection $db)
    {
    }

    /** The PDO the cached statements belong to: a host that reconnects hands out a new one. */
    private ?\PDO $stmtsPdo = null;

    private function stmt(string $sql): \PDOStatement
    {
        $pdo = $this->db->pdo();
        if ($pdo !== $this->stmtsPdo) {
            $this->stmts = [];
            $this->stmtsPdo = $pdo;
        }
        if (!isset($this->stmts[$sql])) {
            if (count($this->stmts) >= 32) {
                array_shift($this->stmts);
            }
            $this->stmts[$sql] = $pdo->prepare($sql);
        }
        return $this->stmts[$sql];
    }

    public function dialect(): Dialect
    {
        return $this->db->dialect();
    }

    public function table(string $name): string
    {
        if (!in_array($name, self::TABLES, true)) {
            throw new SqlException("unknown table '{$name}'");
        }
        return $name;
    }

    public function select(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->stmt($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            return $rows;
        } catch (\PDOException $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function execute(string $sql, array $params = []): int
    {
        try {
            $stmt = $this->stmt($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function beginExclusive(): void
    {
        try {
            $this->db->beginExclusive();
        } catch (\PDOException $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function commit(): void
    {
        try {
            $this->db->commit();
        } catch (\PDOException $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function rollback(): void
    {
        $this->db->rollback();
    }
}
