<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

final class RateLimiterFactory
{
    /** @var null|callable(int, int, int): RateLimiterStorageInterface */
    private static $host = null;

    /**
     * Let the embedding host own every limiter make() hands out, including the ones
     * core builds on its own (public share/intake routes, notice caps, media). The
     * WordPress plugin keeps rate state in its own `$wpdb` table this way, so nothing
     * is written under the plugin's storage directory. Null restores the env choice.
     *
     * @param null|callable(int $readLimit, int $writeLimit, int $windowSeconds): RateLimiterStorageInterface $factory
     */
    public static function useHost(?callable $factory): void
    {
        self::$host = $factory;
    }

    /**
     * The bucket key for a token, the same in core and every adapter. `sub` alone is
     * not unique across tenants (two tenants can both have user "1"), so a scoped
     * token's buckets are keyed on sub + a hash of its prefix: one tenant cannot use
     * up another's limits. An unscoped token keeps the plain sub key. Hashed because
     * the DB limiter stores the key in a VARCHAR(191) and sub + a deep prefix can be
     * longer than that.
     */
    public static function keyFor(Claims $claims): string
    {
        $prefix = trim($claims->pathPrefix, '/');
        return $prefix === '' ? (string) $claims->userId : $claims->userId . '@' . substr(hash('sha256', $prefix), 0, 24);
    }

    /**
     * The limiter the host registered (useHost()), else the one the env selects:
     * DB-backed when FLUXFILES_STORAGE_BACKEND=db (over $dbConn, or one built from
     * FLUXFILES_DB_*), else the JSON-file one.
     */
    public static function make(
        int $readLimit,
        int $writeLimit,
        int $windowSeconds = 60,
        ?\FluxFiles\Db\Connection $dbConn = null
    ): RateLimiterStorageInterface {
        if (self::$host !== null) {
            return (self::$host)($readLimit, $writeLimit, $windowSeconds);
        }
        $backend = $_ENV['FLUXFILES_STORAGE_BACKEND'] ?? 'json';
        if ($backend === 'db') {
            return self::makeDb($dbConn ?? \FluxFiles\Db\Connection::fromEnv(), $readLimit, $writeLimit, $windowSeconds);
        }

        $storagePath = rtrim($_ENV['FLUXFILES_STORAGE_PATH'] ?? (__DIR__ . '/../storage'), '/');
        return self::makeFile($storagePath, $readLimit, $writeLimit, $windowSeconds);
    }

    /**
     * The DB-backed limiter over an explicit connection, whatever the env says.
     * For hosts that run their own backend selection (the Laravel/WordPress proxies
     * decide "db mode" from their own config, not FLUXFILES_STORAGE_BACKEND) and can
     * build a `Db\Connection` from their DSN.
     */
    public static function makeDb(
        \FluxFiles\Db\Connection $dbConn,
        int $readLimit,
        int $writeLimit,
        int $windowSeconds = 60,
        string $table = 'rate_limits'
    ): RateLimiterStorageInterface {
        return new \FluxFiles\Db\RateLimiterDbStorage($dbConn, $readLimit, $writeLimit, $windowSeconds, $table);
    }

    /** The JSON-file limiter under $storagePath (its `rate_limit.json` + shard dir). */
    public static function makeFile(
        string $storagePath,
        int $readLimit,
        int $writeLimit,
        int $windowSeconds = 60
    ): RateLimiterStorageInterface {
        return new RateLimiterFileStorage(rtrim($storagePath, '/') . '/rate_limit.json', $readLimit, $writeLimit, $windowSeconds);
    }
}
