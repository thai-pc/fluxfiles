<?php

declare(strict_types=1);

namespace FluxFiles\Db;

/**
 * How DbMetadataHandler runs SQL on a host (docs/design/ONE-SQL-HANDLER-DESIGN.md):
 * PdoExecutor for core, the Laravel connection, $wpdb for WordPress. The handler
 * builds every statement; an executor only binds, runs and fetches.
 *
 * Contract (the DB metadata contract suite holds every executor to it):
 *   - a failed statement throws SqlException; nothing returns false;
 *   - placeholders are `?` only, values are always bound, and null binds as SQL NULL;
 *   - fetched values may be strings or ints: the handler casts numeric columns itself.
 */
interface SqlExecutor
{
    public function dialect(): Dialect;

    /**
     * The host's real name for one of the backend's tables ('file_metadata',
     * 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'):
     * a plain [A-Za-z0-9_] identifier the SQL can use as is.
     */
    public function table(string $name): string;

    /**
     * @param list<scalar|null> $params
     * @return list<array<string,mixed>>
     */
    public function select(string $sql, array $params = []): array;

    /**
     * @param list<scalar|null> $params
     * @return int affected rows
     */
    public function execute(string $sql, array $params = []): int;

    /** Start a write transaction that serialises writers (BEGIN IMMEDIATE on SQLite). */
    public function beginExclusive(): void;

    public function commit(): void;

    /** Best effort; never throws. */
    public function rollback(): void;
}
