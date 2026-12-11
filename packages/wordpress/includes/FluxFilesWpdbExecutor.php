<?php

defined('ABSPATH') || exit;

use FluxFiles\Db\Dialect;
use FluxFiles\Db\SqlException;
use FluxFiles\Db\SqlExecutor;

/**
 * Core's DB metadata handler (\FluxFiles\Db\DbMetadataHandler) on WordPress's $wpdb
 * (docs/design/ONE-SQL-HANDLER-DESIGN.md). This is the plugin's one place where SQL
 * built outside the call site meets $wpdb, so it is kept small and strict:
 *
 *   - The SQL text comes only from DbMetadataHandler's own string building. Its
 *     identifiers are table() names (the site prefix plus a fixed list) and fixed
 *     column names; no request value ever becomes part of the SQL text.
 *   - Every value goes through $wpdb->prepare(): each `?` placeholder becomes %d (int,
 *     bool) or %s (anything else). A null becomes the SQL keyword NULL, which prepare()
 *     cannot produce.
 *   - A statement that fails throws SqlException ($wpdb itself only returns false), so a
 *     failed write is never silently lost and a failed rename rolls back.
 */
final class FluxFilesWpdbExecutor implements SqlExecutor
{
    private const TABLES = ['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'];

    private string $prefix;
    private ?Dialect $dialect = null;

    public function __construct()
    {
        global $wpdb;
        // Fixed per handler, like the hand-written handler before it: on multisite, the
        // blog the request runs as.
        $this->prefix = (string) $wpdb->prefix;
    }

    public function dialect(): Dialect
    {
        return $this->dialect ??= new FluxFilesWpdbDialect();
    }

    public function table(string $name): string
    {
        if (!in_array($name, self::TABLES, true)) {
            throw new SqlException('unknown table ' . esc_html($name));
        }
        $table = $this->prefix . 'fluxfiles_' . $name;
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            throw new SqlException('the site table prefix must be letters, digits and underscores');
        }
        return $table;
    }

    public function select(string $sql, array $params = []): array
    {
        global $wpdb;
        $query = self::prepared($sql, $params);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query is the return value of $wpdb->prepare() (self::prepared()): the SQL text is built by FluxFiles' own metadata handler from fixed table and column names, and every value is a %s/%d placeholder. Metadata reads must not be cached: the next request depends on the last write.
        $rows = $wpdb->get_results($query, ARRAY_A);
        self::throwOnError($sql);
        return is_array($rows) ? $rows : [];
    }

    public function execute(string $sql, array $params = []): int
    {
        global $wpdb;
        $query = self::prepared($sql, $params);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query is the return value of $wpdb->prepare() (self::prepared()): the SQL text is built by FluxFiles' own metadata handler from fixed table and column names, and every value is a %s/%d placeholder. Writes to the plugin's own tables; nothing to cache.
        $result = $wpdb->query($query);
        self::throwOnError($sql);
        if ($result === false) {
            throw new SqlException('the database refused a FluxFiles metadata statement');
        }
        return (int) $result;
    }

    public function beginExclusive(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control around writes to the plugin's own tables.
        $wpdb->query('START TRANSACTION');
        self::throwOnError('START TRANSACTION');
    }

    public function commit(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control around writes to the plugin's own tables.
        $wpdb->query('COMMIT');
        self::throwOnError('COMMIT');
    }

    public function rollback(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control around writes to the plugin's own tables; best effort, nothing to report.
        $wpdb->query('ROLLBACK');
    }

    /**
     * Turn core's `?` placeholders into $wpdb->prepare() ones and prepare. Outside
     * quoted strings, each `?` becomes %d for an int or bool, %s for any other value, or
     * the keyword NULL for a null. Every other `%` is doubled, as prepare() requires.
     *
     * @param list<scalar|null> $params
     */
    public static function prepared(string $sql, array $params): string
    {
        global $wpdb;
        [$text, $values] = self::translate($sql, $params);
        if ($values === []) {
            return str_replace('%%', '%', $text);
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $text is FluxFiles' own SQL with one %s/%d per value (see translate()); this call is what binds the values.
        return (string) $wpdb->prepare($text, ...$values);
    }

    /**
     * The pure half of prepared(), unit-tested without a database.
     *
     * @param list<scalar|null> $params
     * @return array{0: string, 1: list<int|string>}
     */
    public static function translate(string $sql, array $params): array
    {
        $out = '';
        $values = [];
        $i = 0;
        $quote = '';
        $len = strlen($sql);
        for ($p = 0; $p < $len; $p++) {
            $c = $sql[$p];
            if ($quote !== '') {
                $out .= $c === '%' ? '%%' : $c;
                if ($c === '\\' && $p + 1 < $len) {
                    $p++;
                    $out .= $sql[$p] === '%' ? '%%' : $sql[$p];
                } elseif ($c === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $out .= $c;
            } elseif ($c === '%') {
                $out .= '%%';
            } elseif ($c === '?') {
                if (!array_key_exists($i, $params)) {
                    throw new SqlException('more placeholders than values');
                }
                $v = $params[$i++];
                if ($v === null) {
                    $out .= 'NULL';
                } elseif (is_int($v) || is_bool($v)) {
                    $out .= '%d';
                    $values[] = (int) $v;
                } else {
                    $out .= '%s';
                    $values[] = (string) $v;
                }
            } else {
                $out .= $c;
            }
        }
        if ($quote !== '') {
            throw new SqlException('unterminated quoted string');
        }
        if ($i !== count($params)) {
            throw new SqlException('more values than placeholders');
        }
        return [$out, $values];
    }

    private static function throwOnError(string $sql): void
    {
        global $wpdb;
        if ((string) $wpdb->last_error !== '') {
            throw new SqlException('FluxFiles metadata query failed: ' . esc_html((string) $wpdb->last_error) . ' [' . esc_html((string) strtok($sql, ' ')) . ']');
        }
    }
}

