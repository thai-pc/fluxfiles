<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors packages/core/db/migrations/0010_binary_disk_owner.mysql.sql. MySQL's
 * default collation is case-insensitive, so `owner = 'alice'` also matched rows
 * owned by `Alice` (owner_only, trash and audit filters) and two BYOB disk names
 * differing only in case shared rows. PostgreSQL and SQLite already compare bytes.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'fluxfiles_file_metadata' => ['disk' => 'VARCHAR(64) NOT NULL', 'owner' => 'VARCHAR(191) NULL'],
        'fluxfiles_directories' => ['disk' => 'VARCHAR(64) NOT NULL'],
        'fluxfiles_trash' => ['disk' => 'VARCHAR(64) NOT NULL', 'owner' => 'VARCHAR(191) NULL'],
        'fluxfiles_audit_log' => ['disk' => 'VARCHAR(64) NOT NULL', 'owner' => 'VARCHAR(191) NULL'],
        'fluxfiles_legal_holds' => ['disk' => 'VARCHAR(64) NOT NULL'],
        'fluxfiles_audit_chain_head' => ['disk' => 'VARCHAR(64) NOT NULL'],
        'fluxfiles_rate_limits' => ['identifier' => 'VARCHAR(191) NOT NULL'],
    ];

    public function up(): void
    {
        $this->apply('utf8mb4_bin');
    }

    public function down(): void
    {
        $this->apply('utf8mb4_unicode_ci');
    }

    private function apply(string $collation): void
    {
        $conn = DB::connection(config('fluxfiles.db_connection'));
        if (!in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $schema = $conn->getSchemaBuilder();
        foreach (self::COLUMNS as $table => $cols) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            $parts = [];
            foreach ($cols as $col => $def) {
                [$type, $null] = explode(' ', $def, 2);
                $parts[] = "MODIFY {$col} {$type} CHARACTER SET utf8mb4 COLLATE {$collation} {$null}";
            }
            $conn->statement('ALTER TABLE ' . $conn->getTablePrefix() . $table . ' ' . implode(', ', $parts));
        }
    }
};
