<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- core is a WordPress-independent library; wp_parse_url() does not exist outside WordPress

/**
 * SSRF guard for server-side outbound fetches (URL import, and the BYOB custom
 * endpoint check via CredentialEncryptor).
 *
 * The job: never let a user-supplied URL/host cause the server to connect to a
 * loopback, link-local, private, or otherwise-reserved address — the classic
 * SSRF targets (cloud metadata at 169.254.169.254, internal services, etc.).
 *
 * Layers:
 *   - assertSafeUrl()  — pre-fetch: parse, scheme allowlist, no creds, optional
 *                        host allowlist, resolve EVERY A/AAAA + numeric-obfuscated
 *                        form, and reject if any resolves to a non-public IP.
 *   - assertConnectedIpSafe() — post-connect: re-check the IP curl actually
 *                        connected to (defends DNS rebinding / redirect tricks).
 *   - isPublicIp()     — the shared IP denylist used by both this guard and the
 *                        BYOB endpoint check.
 */
final class SsrfGuard
{
    /**
     * Hosts ("host" or "host:port") allowed past the IP denylist, set by
     * in-process test code to reach a local fixture server.
     *
     * @var string[]
     */
    public static array $allowTestHosts = [];

    /**
     * The same escape hatch, but for production: populated from the operator's
     * FLUXFILES_SSRF_ALLOW_HOSTS env var (see index.php). Legit use is an SFTP
     * server on the operator's own private network.
     *
     * Kept separate from $allowTestHosts so neither list's contents can be
     * mistaken for the other's provenance, and so a test can clear its own
     * entries without disturbing an operator allowlist.
     *
     * Either list only waives the *pre-connect* public-IP requirement for the
     * named host. The post-connect backstop (assertConnectedIpSafe) stays on for
     * every fetch: it is scoped to the addresses that host actually resolved to,
     * never switched off globally.
     *
     * @var string[]
     */
    public static array $allowHosts = [];

    /**
     * Apply the operator's FLUXFILES_SSRF_ALLOW_HOSTS value (comma-separated
     * host[:port]). Called by core's index.php and CLI, and by both adapters.
     */
    public static function setAllowHosts(string $raw): void
    {
        self::$allowHosts = array_values(array_map('strtolower', array_filter(array_map('trim', explode(',', $raw)))));
    }

    /**
     * Both allowlists as one lowercase list.
     *
     * @return string[]
     */
    private static function allowedHosts(): array
    {
        return array_merge(self::$allowTestHosts, self::$allowHosts);
    }

    /**
     * Is this host (optionally host:port) one the operator or a test allowlisted?
     * Callers that do their own resolution/pinning use this to decide whether to
     * pass their pinned address to assertConnectedIpSafe() as an allowance.
     */
    public static function isAllowlistedHost(string $host, $port = null): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return false;
        }
        $allowed = self::allowedHosts();
        return in_array($host, $allowed, true)
            || ($port !== null && in_array($host . ':' . $port, $allowed, true));
    }

    /**
     * True only for a genuinely public, routable address. Rejects loopback,
     * link-local, private (RFC1918 / ULA), CGNAT, the "this" network, cloud
     * metadata, the special-purpose / documentation / benchmarking / multicast /
     * reserved ranges in DENY_V4 / DENY_V6, and IPv4-mapped IPv6 wrappers around
     * any of those.
     */
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]'); // strip IPv6 brackets if present

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // Explicit singletons the range filter misses / we always block.
            if ($ip === '169.254.169.254' || $ip === '0.0.0.0') {
                return false;
            }
            // RFC1918 + PHP's reserved set (0/8, 127/8, 169.254/16, …). Which other
            // special-purpose ranges that filter covers differs by PHP version, so
            // DENY_V4 below lists them explicitly instead of relying on it.
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
            // CGNAT 100.64.0.0/10 — NOT covered by PHP's reserved filter.
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)) {
                return false;
            }
            return !self::inAnyCidr(inet_pton($ip), self::DENY_V4);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // Judge the 16-byte value, never the spelling. "::ffff:7f00:1",
            // "0:0:0:0:0:ffff:127.0.0.1" and "::ffff:127.0.0.1" are the same
            // address; a string compare only catches the last one, and PHP's
            // NO_PRIV_RANGE|NO_RES_RANGE filter does not reject mapped addresses
            // at all — so every one of those spellings used to read as public.
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) {
                return false;
            }

            // Loopback (::1) and the unspecified address (::).
            if ($bin === str_repeat("\0", 15) . "\1" || $bin === str_repeat("\0", 16)) {
                return false;
            }

            // Special-purpose IPv6 ranges, explicit rather than left to PHP's reserved
            // filter. None of them overlaps the wrappers unwrapped below.
            if (self::inAnyCidr($bin, self::DENY_V6)) {
                return false;
            }

            // IPv4-mapped (::ffff:0:0/96) — unwrap and judge the v4 address.
            if (strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
                return self::isPublicIp(inet_ntop(substr($bin, 12)));
            }
            // IPv4-compatible (::a.b.c.d, deprecated but still routed by some stacks).
            if (strncmp($bin, str_repeat("\0", 12), 12) === 0) {
                return self::isPublicIp(inet_ntop(substr($bin, 12)));
            }
            // 6to4 (2002::/16) embeds its v4 address in bytes 2-5.
            if (strncmp($bin, "\x20\x02", 2) === 0) {
                return self::isPublicIp(inet_ntop(substr($bin, 2, 4)));
            }
            // NAT64 well-known prefix (64:ff9b::/96) embeds its v4 in the last 4.
            if (strncmp($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8), 12) === 0) {
                return self::isPublicIp(inet_ntop(substr($bin, 12)));
            }

            // Blocks ULA (fc00::/7), link-local (fe80::/10), and reserved ranges.
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
            return true;
        }

        return false; // not an IP at all
    }

    /** IPv4 special-purpose ranges (IANA registry) that are never a public destination. */
    private const DENY_V4 = [
        '0.0.0.0/8', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** IPv6 special-purpose ranges: local-use NAT64, SIIT, site-local, discard-only, multicast. */
    private const DENY_V6 = [
        '64:ff9b:1::/48', '::ffff:0:0:0/96', 'fec0::/10', '100::/64', 'ff00::/8',
    ];

    /**
     * Is the packed address inside any of the CIDRs? Address and CIDR must be the
     * same family (4 or 16 bytes); unparseable input counts as non-public.
     *
     * @param string[] $cidrs
     */
    private static function inAnyCidr(string|false $bin, array $cidrs): bool
    {
        if ($bin === false) {
            return true;
        }
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = (int) $bits;
            $full = intdiv($bits, 8);
            if ($full > 0 && strncmp($bin, $netBin, $full) !== 0) {
                continue;
            }
            $rem = $bits % 8;
            if ($rem === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($bin[$full]) & $mask) === (ord($netBin[$full]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /**
     * All IP addresses a host could connect to: a literal IP, a numeric-obfuscated
     * IPv4 (decimal/hex), the OS resolver result, and every A + AAAA record.
     * Returns [] when nothing resolves.
     */
    public static function resolveHostIps(string $host): array
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return [];
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];

        // Numeric obfuscation: http://2130706433/ or http://0x7f000001/ → 127.0.0.1
        $numeric = self::numericHostToIpv4($host);
        if ($numeric !== null) {
            $ips[] = $numeric;
        }

        // OS resolver — also normalizes some inet_aton obfuscations, plus the A record.
        $resolved = @gethostbyname($host);
        if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP)) {
            $ips[] = $resolved;
        }

        // Explicit A + AAAA (covers IPv6 / multi-record, which gethostbyname misses).
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type) ?: [];
            foreach ($records as $r) {
                foreach (['ip', 'ipv6'] as $k) {
                    if (!empty($r[$k]) && filter_var($r[$k], FILTER_VALIDATE_IP)) {
                        $ips[] = $r[$k];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /** Decimal/hex integer host → dotted IPv4, or null if not numeric. */
    private static function numericHostToIpv4(string $host): ?string
    {
        if (preg_match('/^\d+$/', $host)) {
            $n = (float) $host; // (float) avoids 32-bit int overflow on the comparison
            if ($n >= 0 && $n <= 4294967295) {
                return long2ip((int) $n);
            }
        }
        if (preg_match('/^0x[0-9a-f]+$/i', $host)) {
            $n = hexdec(substr($host, 2));
            if (is_int($n) || $n <= 4294967295) {
                return long2ip((int) $n);
            }
        }
        return null;
    }

    /** Glob host allowlist: exact or `*.example.com` (matches sub.example.com). */
    public static function hostMatchesAllowlist(string $host, array $patterns): bool
    {
        $host = strtolower(trim($host, '[]'));
        foreach ($patterns as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === '') {
                continue;
            }
            if ($pattern === $host) {
                return true;
            }
            if (strncmp($pattern, '*.', 2) === 0) {
                $suffix = substr($pattern, 1);            // ".example.com"
                $bare   = substr($pattern, 2);            // "example.com"
                if ($host === $bare) {
                    return true;                          // *.example.com also covers example.com
                }
                if (strlen($host) > strlen($suffix)
                    && substr($host, -strlen($suffix)) === $suffix
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Pre-fetch validation of a user-supplied URL. Throws ApiException on any
     * SSRF / policy violation; returns the resolved IPs on success.
     *
     * @param string[]|null $allowlist Optional host glob allowlist (JWT claim).
     */
    public static function assertSafeUrl(string $url, ?array $allowlist = null): array
    {
        $url = trim($url);
        $parts = @parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new ApiException('Invalid URL', 422, 'url_invalid');
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new ApiException('Only http(s) URLs can be imported', 422, 'url_scheme_denied');
        }
        // user:pass@host can smuggle credentials or confuse parsers — reject.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ApiException('Credentials in the URL are not allowed', 422, 'url_invalid');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '') {
            throw new ApiException('Invalid URL', 422, 'url_invalid');
        }
        if (!self::isPlainHost($host)) {
            throw new ApiException(
                preg_match('/[\x80-\xff]/', $host) === 1 ? 'Use the ASCII (punycode) form of the host name' : 'Invalid URL',
                422,
                'url_invalid'
            );
        }

        // Obvious internal names (some resolvers map these to loopback).
        if ($host === 'localhost'
            || self::hasSuffix($host, '.localhost')
            || self::hasSuffix($host, '.local')
            || self::hasSuffix($host, '.internal')
        ) {
            throw new ApiException('This URL host is not allowed', 422, 'ssrf_blocked');
        }

        if ($allowlist !== null && $allowlist !== []
            && !self::hostMatchesAllowlist($host, $allowlist)
        ) {
            throw new ApiException('This URL host is not in the import allowlist', 422, 'host_not_allowed');
        }

        // Allowlisted host (operator env var, or a test fixture) — waives the
        // public-IP requirement for THIS host only. The post-connect backstop
        // still runs; see assertConnectedIpSafe().
        $allowed = self::allowedHosts();
        if ($allowed !== []) {
            $hostPort = $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if (in_array($host, $allowed, true) || in_array($hostPort, $allowed, true)) {
                // Resolve anyway so the caller can pin curl and so the
                // post-connect check has the exact set of addresses to accept.
                $resolved = self::resolveHostIps($host);
                return $resolved !== [] ? $resolved : [$host];
            }
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            throw new ApiException('Could not resolve the URL host', 422, 'fetch_failed');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new ApiException('URL resolves to a private or reserved address', 422, 'ssrf_blocked');
            }
        }
        return $ips;
    }

    /**
     * True when curl uses this host exactly as written: an IPv6 literal, or ASCII letters, digits,
     * dot, hyphen and underscore. curl percent-decodes a host and turns a Unicode one into punycode
     * before looking it up, so a check or a CURLOPT_RESOLVE pin made on the written form would be for
     * a different name, and curl would do its own lookup at connect time.
     */
    public static function isPlainHost(string $host): bool
    {
        if (str_contains($host, ':')) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
        return preg_match('/^[a-z0-9._-]+$/i', $host) === 1;
    }

    /** Pin curl to the addresses already checked, preserving the URL host for TLS. */
    public static function curlOptionsForIps(string $url, array $ips): array
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        if (!self::isPlainHost(trim($host, '[]'))) {
            // The pin is keyed by this spelling but curl would look up a rewritten one: it would be skipped.
            throw new ApiException('Could not pin the URL host', 422, 'fetch_failed');
        }
        $addresses = [];
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new ApiException('Could not pin the URL host', 422, 'fetch_failed');
            }
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if ($host === '' || $addresses === []) {
            throw new ApiException('Could not pin the URL host', 422, 'fetch_failed');
        }
        // A proxy can resolve the original hostname itself, bypassing the pin.
        return [CURLOPT_PROXY => '', CURLOPT_RESOLVE => [$host . ':' . $port . ':' . implode(',', $addresses)]];
    }

    /**
     * Assert a bare host (no scheme) resolves only to public addresses — the
     * SFTP-disk equivalent of assertSafeUrl, so an SFTP disk can't be aimed at a
     * loopback / RFC1918 / link-local / CGNAT / cloud-metadata target. Throws
     * ApiException(422, ssrf_blocked) otherwise. Returns the resolved IPs.
     *
     * @return list<string>
     */
    public static function assertHostSafe(string $host, ?int $port = null): array
    {
        $host = strtolower(trim($host, " \t[]"));
        if ($host === '') {
            throw new ApiException('SFTP host is required', 422, 'ssrf_blocked');
        }
        // Allowlisted (shared with assertSafeUrl): before the name checks, since a
        // private-network server is exactly what an operator lists (`nas.local`).
        if (self::isAllowlistedHost($host, $port)) {
            $resolved = self::resolveHostIps($host);
            return $resolved !== [] ? $resolved : [$host];
        }
        if ($host === 'localhost'
            || self::hasSuffix($host, '.localhost')
            || self::hasSuffix($host, '.local')
            || self::hasSuffix($host, '.internal')
        ) {
            throw new ApiException('This SFTP host is not allowed', 422, 'ssrf_blocked');
        }
        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            throw new ApiException('Could not resolve the SFTP host', 422, 'ssrf_blocked');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new ApiException('SFTP host resolves to a private or reserved address', 422, 'ssrf_blocked');
            }
        }
        return $ips;
    }

    /**
     * Post-connect re-check: the IP curl actually connected to must still be
     * public. Defends DNS rebinding and any redirect that slipped a private hop.
     *
     * $allowedIps narrows, rather than disables, the check: it is the set
     * assertSafeUrl()/assertHostSafe() already vetted (or waived) for THIS
     * fetch, so an allowlisted private host stays reachable while every other
     * address is still judged. Passing null keeps the plain public-IP rule.
     *
     * This used to return early whenever an allowlist was non-empty, which
     * switched the rebinding backstop off globally — one allowlisted private
     * SFTP host disarmed it for every tenant's outbound fetch.
     *
     * @param \CurlHandle|string $chOrIp The address the HTTP client reported it connected to
     *                   (cURL: CURLINFO_PRIMARY_IP); '' = nothing to check. A cURL handle is
     *                   still accepted (the released Webhooks module passes one): its
     *                   CURLINFO_PRIMARY_IP is read here.
     * @param string[]|null $allowedIps Addresses this fetch was pinned to.
     */
    public static function assertConnectedIpSafe(\CurlHandle|string $chOrIp, ?array $allowedIps = null): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the connected IP of a handle the caller made (SSRF backstop); no request is made here
        $ip = $chOrIp instanceof \CurlHandle ? (string) curl_getinfo($chOrIp, CURLINFO_PRIMARY_IP) : $chOrIp;
        if ($ip === '') {
            return;
        }
        $ip = trim($ip, '[]');
        if ($allowedIps !== null) {
            foreach ($allowedIps as $allowed) {
                if (self::sameIp($ip, (string) $allowed)) {
                    return;
                }
            }
        }
        if (!self::isPublicIp($ip)) {
            throw new ApiException('Connection resolved to a private or reserved address', 422, 'ssrf_blocked');
        }
    }

    /**
     * Compare two addresses by value, so spelling differences don't matter —
     * including an IPv4-mapped wrapper, since curl reports the connected
     * address in whichever family the socket used while the pin may hold the
     * other spelling of the same host.
     */
    private static function sameIp(string $a, string $b): bool
    {
        $pa = self::canonicalizeIp($a);
        $pb = self::canonicalizeIp($b);
        return $pa !== null && $pb !== null && $pa === $pb;
    }

    /** Packed form of an address, with ::ffff:0:0/96 unwrapped to its 4 bytes. */
    private static function canonicalizeIp(string $ip): ?string
    {
        $bin = @inet_pton(trim($ip, '[]'));
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            return substr($bin, 12);
        }
        return $bin;
    }

    private static function hasSuffix(string $haystack, string $suffix): bool
    {
        return strlen($haystack) >= strlen($suffix)
            && substr($haystack, -strlen($suffix)) === $suffix;
    }
}
