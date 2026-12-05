<?php

defined('ABSPATH') || exit;

use FluxFiles\ApiException;
use FluxFiles\RateLimiterStorageInterface;

/**
 * Sliding-window rate limiter over `$wpdb` — the WordPress twin of core's
 * Db\RateLimiterDbStorage (same hits table shape, same semantics).
 *
 * Core's class needs a PDO connection and an unprefixed `rate_limits` table;
 * WordPress only hands out `$wpdb` and keeps every plugin table under
 * `$wpdb->prefix`, so this adapter implements the same RateLimiterStorageInterface
 * on `{prefix}fluxfiles_rate_limits`. It is the plugin's only limiter, in both
 * storage modes, and core's own limiters are routed here through
 * RateLimiterFactory::useHost(): rate state never touches the filesystem
 * (WordPress.org review). When the table cannot be used even after a self-heal,
 * FluxFilesTransientRateLimiter (options table / object cache) takes over.
 */
class FluxFilesRateLimiterStorage implements RateLimiterStorageInterface
{
    private $wpdb;
    private string $table;
    private int $readLimit;
    private int $writeLimit;
    private int $windowSeconds;
    private ?RateLimiterStorageInterface $fallback;
    private static bool $healTried = false;
    private static int $lastLogged = 0;

    /** The plugin's limiter: this table, degrading to transients. */
    public static function make(int $readLimit, int $writeLimit, int $windowSeconds = 60): self
    {
        return new self($readLimit, $writeLimit, $windowSeconds, new FluxFilesTransientRateLimiter($readLimit, $writeLimit, $windowSeconds));
    }

    /**
     * @param ?RateLimiterStorageInterface $fallback Used when the table can't be
     *        used even after a self-heal attempt (so a missing table never turns
     *        every API call into a 500). Null = fail closed with a 500.
     */
    public function __construct(int $readLimit, int $writeLimit, int $windowSeconds = 60, ?RateLimiterStorageInterface $fallback = null)
    {
        $this->fallback = $fallback;
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->table = $wpdb->prefix . 'fluxfiles_rate_limits';
        $this->readLimit = $readLimit;
        $this->writeLimit = $writeLimit;
        $this->windowSeconds = $windowSeconds;
    }

    public function check(string $identifier, string $actionType): void
    {
        $r = $this->attempt($identifier, $actionType);
        if ($r === null && !self::$healTried && class_exists('FluxFilesDbSchema') && get_transient('fluxfiles_db_retry') === false) {
            // The table is gone although the schema version says it exists
            // (dropped, restored from a partial backup): recreate it once and retry.
            self::$healTried = true;
            try {
                \FluxFilesDbSchema::install();
            } catch (\Throwable $e) {
                // fall through to the fallback below
            }
            $r = $this->attempt($identifier, $actionType);
        }
        if ($r === null) {
            if ($this->fallback === null) {
                throw new ApiException('Rate limiter unavailable', 500);
            }
            if (time() - self::$lastLogged >= 60) {
                self::$lastLogged = time();
                FluxFilesPlugin::debugLog('FluxFiles: DB rate limiter unavailable (' . $this->table . '), using transients: ' . $this->wpdb->last_error);
            }
            $this->fallback->check($identifier, $actionType);
            return;
        }
        if ($r === true) {
            if (!headers_sent()) {
                header('Retry-After: ' . $this->windowSeconds);
            }
            throw new ApiException('Too many requests. Please try again later.', 429, 'rate_limited');
        }
        // 1%-probabilistic sweep of this bucket, best-effort. Scoped by bucket: buckets
        // with a longer window (the daily notice cap) share the table and must not be
        // swept by a 60 s limiter.
        if (random_int(1, 100) === 1) {
            $db = $this->wpdb;
            $db->query($db->prepare('DELETE FROM %i WHERE bucket = %s AND ts < %d', $this->table, $actionType, time() - $this->windowSeconds));
        }
    }

    /** @return ?bool true = over the limit, false = counted, null = the table could not be used */
    private function attempt(string $identifier, string $actionType): ?bool
    {
        $limit = $actionType === 'read' ? $this->readLimit : $this->writeLimit;
        $now = time();
        $windowStart = $now - $this->windowSeconds;
        $db = $this->wpdb;

        // On an empty key InnoDB takes only gap locks, so two first hits that both run a
        // locking read and then INSERT deadlock (1213). A per-key named lock serialises
        // them instead, and the key's hits are read before the transaction opens, so no
        // locking read is involved at any isolation level. (No READ COMMITTED: InnoDB
        // refuses it under binlog_format=STATEMENT, error 1665.)
        $lockName = 'fxrl_' . sha1($this->table . '|' . json_encode([$identifier, $actionType]));
        $got = $db->get_var($db->prepare('SELECT GET_LOCK(%s, 10)', $lockName));
        if ($got === null) {
            return null;   // the query itself failed: treat like an unusable table
        }
        if ((int) $got !== 1) {
            // Busy, not broken: don't reinstall the schema or fall back, just push back.
            if (!headers_sent()) {
                header('Retry-After: 1');
            }
            throw new ApiException('Too many requests. Please try again later.', 429, 'rate_limited');
        }
        try {
            return $this->attemptLocked($identifier, $actionType, $limit, $now, $windowStart);
        } finally {
            $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    /** @return ?bool */
    private function attemptLocked(string $identifier, string $actionType, int $limit, int $now, int $windowStart): ?bool
    {
        $db = $this->wpdb;

        // Autocommit, non-locking read, after GET_LOCK so it sees the previous holder's
        // commit. Inside a transaction InnoDB would turn it into a shared gap lock under
        // SERIALIZABLE and distinct-key first hits would deadlock.
        $rows = $db->get_results($db->prepare(
            'SELECT id, ts FROM %i WHERE identifier = %s AND bucket = %s',
            $this->table,
            $identifier,
            $actionType
        ), ARRAY_A);
        if (!is_array($rows) || ($db->last_error ?? '') !== '') {
            return null;
        }
        $expired = [];
        $count = 0;
        foreach ($rows as $row) {
            if ((int) $row['ts'] <= $windowStart) {
                $expired[] = (int) $row['id'];
            } else {
                $count++;
            }
        }

        $db->query('START TRANSACTION');
        $limited = false;
        $ok = true;
        if ($expired) {
            // Expired rows go by primary key, never by range (no gap locks), 50 per query
            // through a fixed literal IN list (the last chunk is padded with its first id).
            foreach (array_chunk($expired, 50) as $ids) {
                $ids = array_pad($ids, 50, $ids[0]);
                if ($db->query($db->prepare(
                    'DELETE FROM %i WHERE id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)',
                    $this->table,
                    ...$ids
                )) === false) {
                    $ok = false;
                    break;
                }
            }
        }
        if ($ok) {
            if ($count >= $limit) {
                $limited = true;
            } else {
                $ok = $db->query($db->prepare(
                    'INSERT INTO %i (identifier, bucket, ts) VALUES (%s, %s, %d)',
                    $this->table,
                    $identifier,
                    $actionType,
                    $now
                )) !== false;
            }
        }
        if (!$ok) {
            $db->query('ROLLBACK');
            return null;
        }
        $db->query('COMMIT');
        return $limited;
    }
}
