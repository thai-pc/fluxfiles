<?php

defined('ABSPATH') || exit;

/**
 * Creates/upgrades the wp_fluxfiles_* tables for the "db" storage backend via
 * dbDelta() — idempotent and diff-aware, so no separate migrations-tracking
 * table is needed here (unlike core standalone/Laravel). Column shapes mirror
 * packages/core/db/migrations/0001-0004_*.sql exactly (MySQL-resolved —
 * WordPress is always MySQL/MariaDB, no dialect branching needed).
 *
 * dbDelta()'s regex-based parser is strict: two spaces before
 * PRIMARY KEY/KEY/UNIQUE KEY, one column/key per line, never an inline
 * PRIMARY KEY inside a column definition, lowercase unquoted identifiers (no
 * backticks). Getting any of these wrong makes dbDelta silently skip the
 * offending line instead of erroring.
 *
 * Portable to every MySQL/MariaDB WordPress supports (MySQL 5.5.5+): no JSON
 * columns (LONGTEXT holds the same encoded strings; nothing queries inside them),
 * the binary collation follows the site's own charset, and every index stays under
 * InnoDB's 767-byte key limit of MySQL 5.6 / MariaDB 10.1 without large prefixes
 * (utf8mb4 = 4 bytes a character, hence the column prefixes below).
 */
class FluxFilesDbSchema
{
    /** Bump whenever the SQL below changes; drives the admin_init upgrade check. */
    public const VERSION = '1.7.0';

    /** Retry a failed install at most this often from a request (seconds). */
    private const RETRY_AFTER = 300;

    /**
     * Indexes whose definition changed in 1.6.0 (prefix lengths): dropped on upgrade so
     * dbDelta recreates them, since it adds missing indexes but never alters one.
     */
    private const REBUILT_INDEXES = [
        'file_metadata' => ['disk_owner', 'disk_path'],
        'directories' => ['disk_path'],
        'trash' => ['disk_owner'],
        'audit_log' => ['disk_owner_created_at', 'disk_action_created_at'],
        'rate_limits' => ['identifier_bucket_ts'],
    ];

    /**
     * Every table this schema creates for the CURRENT blog (uninstall drops them).
     *
     * @return string[]
     */
    public static function tableNames(): array
    {
        global $wpdb;
        $names = ['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds', 'rate_limits'];
        return array_map(static fn (string $n): string => $wpdb->prefix . 'fluxfiles_' . $n, $names);
    }

    /**
     * Create/upgrade the tables. Returns false — leaving the schema version unrecorded,
     * so it is tried again, and the reason in `fluxfiles_db_error` for the admin
     * notice — when any table is missing afterwards. Prints nothing: errors are
     * suppressed while dbDelta runs (activation output is "unexpected output").
     */
    public static function install(): bool
    {
        global $wpdb;

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $charsetCollate = $wpdb->get_charset_collate();
        // Byte-wise comparison for paths, in the site's own charset (utf8mb4_bin would
        // be refused on a utf8 / latin1 site).
        $charset = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($wpdb->charset ?? '')));
        $bin = $charset !== '' ? ' COLLATE ' . $charset . '_bin' : '';
        $tFileMeta = $wpdb->prefix . 'fluxfiles_file_metadata';
        $tDirs = $wpdb->prefix . 'fluxfiles_directories';
        $tTrash = $wpdb->prefix . 'fluxfiles_trash';
        $tAudit = $wpdb->prefix . 'fluxfiles_audit_log';
        // Head of the tamper-evident audit chain, one row per disk (AuditChain).
        $tChainHead = $wpdb->prefix . 'fluxfiles_audit_chain_head';
        $tHolds = $wpdb->prefix . 'fluxfiles_legal_holds';
        // Sliding-window hits for the rate limiter (FluxFilesRateLimiterStorage).
        $tRate = $wpdb->prefix . 'fluxfiles_rate_limits';

        $sql = "CREATE TABLE {$tFileMeta} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  disk varchar(64){$bin} NOT NULL,
  owner varchar(191){$bin} NULL,
  path TEXT{$bin} NOT NULL,
  path_hash char(64) NOT NULL,
  title text NULL,
  alt_text text NULL,
  caption text NULL,
  tags text NULL,
  mime varchar(191) NULL,
  size bigint(20) NULL,
  width int(11) NULL,
  height int(11) NULL,
  file_hash varchar(64) NULL,
  watermarked smallint(6) NULL,
  object_uuid varchar(64) NULL,
  created_at bigint(20) NULL,
  modified_at bigint(20) NULL,
  extra longtext NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY disk_path_hash (disk,path_hash),
  KEY disk_owner (disk,owner(100)),
  KEY disk_file_hash (disk,file_hash),
  KEY disk_path (disk,path(100))
) {$charsetCollate};

CREATE TABLE {$tDirs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  disk varchar(64){$bin} NOT NULL,
  path TEXT{$bin} NOT NULL,
  path_hash char(64) NOT NULL,
  created_at bigint(20) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY disk_path_hash (disk,path_hash),
  KEY disk_path (disk,path(100))
) {$charsetCollate};

CREATE TABLE {$tTrash} (
  disk varchar(64){$bin} NOT NULL,
  id varchar(64) NOT NULL,
  owner varchar(191){$bin} NULL,
  original_key text NOT NULL,
  basename varchar(512) NULL,
  is_dir smallint(6) DEFAULT 0,
  size bigint(20) NULL,
  deleted_at bigint(20) NULL,
  variants longtext NULL,
  meta longtext NULL,
  files longtext NULL,
  dirs longtext NULL,
  PRIMARY KEY  (disk,id),
  KEY disk_owner (disk,owner(100)),
  KEY disk_deleted_at (disk,deleted_at)
) {$charsetCollate};

CREATE TABLE {$tAudit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  disk varchar(64){$bin} NOT NULL,
  owner varchar(191){$bin} NULL,
  action varchar(191) NOT NULL,
  file_key text NULL,
  ip varchar(64) NULL,
  user_agent text NULL,
  detail text NULL,
  created_at bigint(20) NOT NULL,
  content_hash char(64) NULL,
  prev_hash char(64) NULL,
  entry_hash char(64) NULL,
  PRIMARY KEY  (id),
  KEY disk_owner_created_at (disk,owner(100),created_at),
  KEY disk_created_at (disk,created_at),
  KEY disk_action_created_at (disk,action(100),created_at),
  UNIQUE KEY disk_content_hash (disk,content_hash)
) {$charsetCollate};

CREATE TABLE {$tHolds} (
  disk varchar(64){$bin} NOT NULL,
  id varchar(64) NOT NULL,
  path TEXT{$bin} NOT NULL,
  is_dir smallint(6) DEFAULT 0,
  reason text NULL,
  placed_by varchar(191) NULL,
  placed_at bigint(20) NULL,
  released_at bigint(20) NULL,
  released_by varchar(191) NULL,
  release_reason text NULL,
  placed_by_scope text NULL,
  PRIMARY KEY  (disk,id),
  KEY disk_released_at (disk,released_at)
) {$charsetCollate};

CREATE TABLE {$tChainHead} (
  disk varchar(64){$bin} NOT NULL,
  head_hash char(64) NOT NULL,
  PRIMARY KEY  (disk)
) {$charsetCollate};

CREATE TABLE {$tRate} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  identifier varchar(191){$bin} NOT NULL,
  bucket varchar(16) NOT NULL,
  ts bigint(20) NOT NULL,
  PRIMARY KEY  (id),
  KEY identifier_bucket_ts (identifier(150),bucket,ts),
  KEY bucket_ts (bucket,ts)
) {$charsetCollate};";

        $previous = get_option('fluxfiles_db_version');
        $suppressed = $wpdb->suppress_errors(true);
        try {
            if (is_string($previous) && $previous !== '' && version_compare($previous, '1.6.0', '<')) {
                self::dropRebuiltIndexes();
            }
            dbDelta($sql);
            $why = (string) ($wpdb->last_error ?? '');
        } finally {
            $wpdb->suppress_errors($suppressed);
        }

        $missing = [];
        foreach (self::tableNames() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check right after dbDelta; must not be cached
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                $missing[] = $table;
            }
        }
        if ($missing !== []) {
            update_option('fluxfiles_db_error', implode(', ', $missing) . ($why !== '' ? ' — ' . $why : ''), false);
            set_transient('fluxfiles_db_retry', 1, self::RETRY_AFTER);
            return false;
        }
        if (is_string($previous) && $previous !== '' && version_compare($previous, '1.7.0', '<') && $bin !== ''
            && !self::binaryKeyColumns($bin)) {
            // Leave the old version recorded so the conversion is tried again.
            update_option('fluxfiles_db_error', 'binary collation upgrade' . ($wpdb->last_error ? ' — ' . $wpdb->last_error : ''), false);
            set_transient('fluxfiles_db_retry', 1, self::RETRY_AFTER);
            return false;
        }
        update_option('fluxfiles_db_version', self::VERSION);
        delete_option('fluxfiles_db_error');
        delete_transient('fluxfiles_db_retry');
        if (is_string($previous) && $previous !== '' && version_compare($previous, '1.6.0', '<') && class_exists('FluxFilesPlugin')) {
            // Up to 1.5.0 the JSON-file limiter kept its counters in the storage root.
            FluxFilesPlugin::removeLegacyRateLimitFiles();
        }
        return true;
    }

    /**
     * Before 1.7.0 the disk/owner/identifier columns used the site's default collation,
     * which is case-insensitive: `owner = 'alice'` also matched `Alice`'s rows (owner_only,
     * trash and audit filters). dbDelta compares column types only, never collations, so
     * switch them to the binary collation here, once.
     */
    private static function binaryKeyColumns(string $bin): bool
    {
        global $wpdb;
        $collation = trim(str_replace('COLLATE', '', $bin));
        // table => [column => shape]; one prepared statement per column.
        $columns = [
            'file_metadata' => ['disk' => 'disk', 'owner' => 'owner'],
            'directories' => ['disk' => 'disk'],
            'trash' => ['disk' => 'disk', 'owner' => 'owner'],
            'audit_log' => ['disk' => 'disk', 'owner' => 'owner'],
            'audit_chain_head' => ['disk' => 'disk'],
            'legal_holds' => ['disk' => 'disk'],
            'rate_limits' => ['identifier' => 'identifier'],
        ];
        $suppressed = $wpdb->suppress_errors(true);
        try {
            foreach ($columns as $name => $cols) {
                $table = $wpdb->prefix . 'fluxfiles_' . $name;
                foreach ($cols as $col => $shape) {
                    if ($shape === 'disk') {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-off collation upgrade of the plugin's own table
                        $ok = $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY %i varchar(64) COLLATE %i NOT NULL', $table, $col, $collation));
                    } elseif ($shape === 'owner') {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-off collation upgrade of the plugin's own table
                        $ok = $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY %i varchar(191) COLLATE %i NULL', $table, $col, $collation));
                    } else {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-off collation upgrade of the plugin's own table
                        $ok = $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY %i varchar(191) COLLATE %i NOT NULL', $table, $col, $collation));
                    }
                    if ($ok === false) {
                        return false;
                    }
                }
            }
        } finally {
            $wpdb->suppress_errors($suppressed);
        }
        return true;
    }

    /** Drop the pre-1.6.0 indexes REBUILT_INDEXES lists, where they exist. */
    private static function dropRebuiltIndexes(): void
    {
        global $wpdb;
        foreach (self::REBUILT_INDEXES as $name => $indexes) {
            $table = $wpdb->prefix . 'fluxfiles_' . $name;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema inspection during install
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                continue;
            }
            foreach ($indexes as $index) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema inspection during install
                if ($wpdb->get_var($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index)) !== null) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta cannot alter an index; it recreates it right after
                    $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP INDEX %i', $table, $index));
                }
            }
        }
    }

    /**
     * admin_init fallback — dbDelta never re-runs automatically after a
     * plugin update (WordPress doesn't reliably re-fire activation hooks on
     * auto-update), so this catches schema upgrades on the next admin page
     * load instead of requiring a manual deactivate/reactivate.
     */
    public static function maybeUpgrade(): void
    {
        if (get_option('fluxfiles_db_version') !== self::VERSION && get_transient('fluxfiles_db_retry') === false) {
            // Front-end requests can arrive in parallel right after an update: one
            // runs the install (dbDelta, index rebuilds), the others skip it.
            $now = time();
            if (!add_option('fluxfiles_db_installing', $now, '', false)) {
                if ((int) get_option('fluxfiles_db_installing', 0) > $now - 120) {
                    return;
                }
                // Stale lock (a crashed install): take it over.
                update_option('fluxfiles_db_installing', $now, false);
            }
            try {
                self::install();
            } finally {
                delete_option('fluxfiles_db_installing');
            }
        }
    }
}
