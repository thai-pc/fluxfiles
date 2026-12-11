<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Repairs what 2026_09_01 got wrong on MySQL/MariaDB before it was fixed
 * (docs/design/ONE-SQL-HANDLER-DESIGN.md, "Schema fixes"):
 *   - its MODIFY to utf8mb4_bin dropped NOT NULL from `path`;
 *   - on the `mariadb` driver (Laravel 11+) it skipped the binary collation and the
 *     path index altogether, so path comparisons were case-insensitive there.
 * Idempotent: it re-states the column and creates the index only when it is missing.
 * PostgreSQL and SQLite were never affected.
 */
return new class extends Migration
{
    private const TABLES = ['fluxfiles_file_metadata', 'fluxfiles_directories'];

    public function up(): void
    {
        $conn = DB::connection(config('fluxfiles.db_connection'));
        if (!in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $schema = $conn->getSchemaBuilder();
        foreach (self::TABLES as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            $prefixed = $conn->getTablePrefix() . $table;
            $conn->statement("ALTER TABLE {$prefixed} MODIFY path TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL");
            $indexed = $conn->selectOne(
                'SELECT COUNT(*) AS n FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$prefixed, 'path']
            );
            if ((int) ($indexed->n ?? 0) === 0) {
                $conn->statement("CREATE INDEX idx_{$prefixed}_disk_path ON {$prefixed} (disk, path(191))");
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the repaired shape is the one 2026_09_01 always meant to create.
    }
};
