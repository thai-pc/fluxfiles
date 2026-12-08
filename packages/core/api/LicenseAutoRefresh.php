<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.WP.AlternativeFunctions -- server-local runtime state of the core library, which also runs outside WordPress

/**
 * Opt-in, in-process licence key refresh for MONTHLY (`enforcement: subscription`) keys,
 * for installs where the `fluxfiles license refresh` cron is missing or misconfigured.
 *
 * Off unless `FLUXFILES_LICENSE_AUTO_REFRESH` is truthy. When on, a standalone request
 * (api/index.php) that finds the effective key within {@see WINDOW} of its `expires` (or
 * already past it) registers a shutdown function. That function flushes the response
 * (`fastcgi_finish_request()` when the SAPI has it) and only then asks the vendor licence
 * server for the newest key, through exactly the CLI's path ({@see LicenseKeyFile::refresh()}:
 * offline verification, strictly newer, anchored to the env key, atomic store). So:
 *
 *   - never on the request path: the visitor's response is already sent;
 *   - at most one attempt per {@see INTERVAL} per installation (a {@see WarnThrottle}
 *     marker, which restarts the window even when the attempt fails) and never two at once
 *     (a non-blocking flock in {@see TempDir::lockDir()});
 *   - every error is swallowed; a failure is logged at most once per {@see INTERVAL}.
 *
 * It phones home only when opted in AND near expiry. The WordPress build leaves this class
 * out (FluxFiles Pro has its own cron refresh; scripts/build-wordpress.sh).
 */
final class LicenseAutoRefresh
{
    /** Start trying this long before `expires` (and keep trying after it, through the grace). */
    public const WINDOW = 7 * 86400;
    /** At most one attempt per installation in this many seconds. */
    public const INTERVAL = 6 * 3600;

    /** Is the opt-in set (and the general kill switch FLUXFILES_LICENSE_REFRESH=false not)? */
    public static function enabled(array $env): bool
    {
        $on = in_array(strtolower(trim((string) ($env['FLUXFILES_LICENSE_AUTO_REFRESH'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
        $off = in_array(strtolower(trim((string) ($env['FLUXFILES_LICENSE_REFRESH'] ?? ''))), ['false', '0', 'off', 'no'], true);
        return $on && !$off;
    }

    /**
     * Is the effective key a monthly one that is within the window of `expires` (or past it)?
     * Cheap: one stat() of the key file plus an offline signature check.
     */
    public static function needed(array $env, ?int $now = null): bool
    {
        $raw = isset($env['FLUXFILES_LICENSE_KEY']) ? (string) $env['FLUXFILES_LICENSE_KEY'] : '';
        if (LicenseKeyFile::clean($raw) === '') {
            return false;
        }
        $lm = new LicenseManager(LicenseKeyFile::effectiveKey($env));
        $exp = $lm->expiresAt();
        return $lm->isVerified()
            && $lm->enforcement() === 'subscription'
            && $lm->modules() !== []
            && $exp !== null
            && $exp - ($now ?? time()) <= self::WINDOW;
    }

    /**
     * Called once per request. Registers the post-response attempt when everything above
     * holds; returns whether it did. Never throws.
     *
     * @param (callable(string,string,array<string,string>,?string,int):array<string,mixed>)|null $http test seam
     * @param (callable(callable():void):mixed)|null $register test seam, default register_shutdown_function
     */
    public static function schedule(array $env, ?callable $http = null, ?int $now = null, ?callable $register = null): bool
    {
        try {
            if (!self::enabled($env) || !self::needed($env, $now)) {
                return false;
            }
            ($register ?? 'register_shutdown_function')(static function () use ($env, $http): void {
                // Flush first: the visitor must not wait for the licence server.
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                ignore_user_abort(true);
                self::attempt($env, $http);
            });
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The attempt itself (public for tests). Returns the {@see LicenseKeyFile::refresh()}
     * outcome, or 'skipped' (lock held, throttled, no usable lock dir) / 'error'.
     *
     * @param (callable(string,string,array<string,string>,?string,int):array<string,mixed>)|null $http
     */
    public static function attempt(array $env, ?callable $http = null): string
    {
        $lock = null;
        try {
            $dir = TempDir::lockDir('license-refresh');
            if ($dir === null) {
                return 'skipped';
            }
            $lock = @fopen($dir . '/auto.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                return 'skipped';   // another request is already refreshing
            }
            // One installation = one key file. The marker restarts its window on a failure too,
            // so a dead licence server is asked at most every INTERVAL, not on every request.
            $id = hash('sha256', LicenseKeyFile::path($env) . '|' . LicenseKeyFile::anchor((string) ($env['FLUXFILES_LICENSE_KEY'] ?? '')));
            if (!WarnThrottle::due('license-auto-refresh:' . $id, self::INTERVAL)) {
                return 'skipped';
            }
            if ($http === null) {
                if (!class_exists(CurlTransport::class)) {
                    return 'skipped';
                }
                $http = [new CurlTransport(5, LicenseRefresh::MAX_RESPONSE), 'request'];
            }
            @set_time_limit(20);
            $res = LicenseKeyFile::refresh($env, $http, true);
            if (!in_array($res['outcome'], ['refreshed', 'current', 'nothing'], true)
                && WarnThrottle::due('license-auto-refresh-warn:' . $id, self::INTERVAL)) {
                // The message never contains the key (LicenseKeyFile::refresh guarantees it).
                Log::warn('automatic licence refresh: ' . $res['outcome'] . ' - ' . $res['message']);
            }
            return $res['outcome'];
        } catch (\Throwable $e) {
            try {
                Log::warn('automatic licence refresh failed: ' . get_class($e));
            } catch (\Throwable) {
                // nothing more to do
            }
            return 'error';
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }
}
