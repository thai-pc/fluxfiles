<?php

declare(strict_types=1);

namespace FluxFiles\Laravel;

use FluxFiles\Db\Dialect;
use FluxFiles\Db\MysqlDialect;
use FluxFiles\Db\PgsqlDialect;
use FluxFiles\Db\SqlException;
use FluxFiles\Db\SqlExecutor;
use FluxFiles\Db\SqliteDialect;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Core's DB metadata handler on a Laravel connection (docs/design/ONE-SQL-HANDLER-DESIGN.md).
 * Tables are this package's migrations: `fluxfiles_<name>` behind the connection's prefix.
 * Transactions go through the connection, so a write inside the app's own DB::transaction()
 * becomes a savepoint instead of an error.
 */
final class LaravelSqlExecutor implements SqlExecutor
{
    private const TABLES = ['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'];

    private ?Dialect $dialect = null;

    public function __construct(private ?string $connection = null)
    {
    }

    private function conn(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    public function dialect(): Dialect
    {
        if ($this->dialect === null) {
            $driver = $this->conn()->getDriverName();
            $this->dialect = match ($driver) {
                'mysql', 'mariadb' => new MysqlDialect(),
                'pgsql' => new PgsqlDialect(),
                'sqlite' => new SqliteDialect(),
                default => throw new SqlException("FluxFiles' DB backend does not support the '{$driver}' driver (mysql, mariadb, pgsql, sqlite)"),
            };
        }
        return $this->dialect;
    }

    public function table(string $name): string
    {
        if (!in_array($name, self::TABLES, true)) {
            throw new SqlException("unknown table '{$name}'");
        }
        $table = $this->conn()->getTablePrefix() . 'fluxfiles_' . $name;
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            throw new SqlException('the connection\'s table prefix must be letters, digits and underscores');
        }
        return $table;
    }

    public function select(string $sql, array $params = []): array
    {
        try {
            return array_map(static fn ($row): array => (array) $row, $this->conn()->select($sql, $params));
        } catch (\Throwable $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function execute(string $sql, array $params = []): int
    {
        try {
            return $this->conn()->affectingStatement($sql, $params);
        } catch (\Throwable $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function beginExclusive(): void
    {
        try {
            $this->conn()->beginTransaction();
        } catch (\Throwable $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function commit(): void
    {
        try {
            $this->conn()->commit();
        } catch (\Throwable $e) {
            throw new SqlException($e->getMessage(), 0, $e);
        }
    }

    public function rollback(): void
    {
        try {
            $this->conn()->rollBack();
        } catch (\Throwable) {
            // nothing open, or already rolled back
        }
    }
}
