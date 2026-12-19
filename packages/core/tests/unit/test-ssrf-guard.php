<?php

/**
 * Unit tests for FluxFiles\SsrfGuard — the SSRF denylist + URL validation used by
 * URL import (and the BYOB endpoint check). Deterministic: every case uses a
 * literal / numeric-obfuscated IP or a static rule, so NO network is touched.
 *
 * Usage: php tests/unit/test-ssrf-guard.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\SsrfGuard;
use FluxFiles\ApiException;

$green = "\033[32m"; $red = "\033[31m"; $yellow = "\033[33m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertFalse($c, string $m = ''): void { if ($c) throw new \RuntimeException($m ?: 'expected false'); }
/** Assert assertSafeUrl throws with a given error code. */
function assertBlocked(string $url, ?string $code = null, ?array $allowlist = null): void
{
    try {
        SsrfGuard::assertSafeUrl($url, $allowlist);
        throw new \RuntimeException("expected block for {$url}");
    } catch (ApiException $e) {
        if ($code !== null && $e->getErrorCode() !== $code) {
            throw new \RuntimeException("for {$url}: expected code {$code}, got " . $e->getErrorCode());
        }
        assertTrue($e->getHttpCode() === 422, "for {$url}: expected 422");
    }
}

echo "\n{$cyan}══ SsrfGuard ══{$reset}\n";

echo "{$yellow}► isPublicIp — genuinely public addresses pass{$reset}\n";
foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34', '140.82.121.3',
          '2606:4700:4700::1111', '2001:4860:4860::8888'] as $ip) {
    test("public IP {$ip} passes", function () use ($ip) { assertTrue(SsrfGuard::isPublicIp($ip), $ip); });
}

echo "{$yellow}► isPublicIp — private / reserved / metadata blocked{$reset}\n";
$blockedIps = [
    'loopback v4'      => '127.0.0.1',
    'loopback edge'    => '127.255.255.254',
    'private 10/8'     => '10.1.2.3',
    'private 172.16/12'=> '172.16.5.9',
    'private 192.168'  => '192.168.1.100',
    'link-local'       => '169.254.13.37',
    'cloud metadata'   => '169.254.169.254',
    'CGNAT 100.64/10'  => '100.64.0.1',
    'this network'     => '0.0.0.0',
    'IPv6 loopback'    => '::1',
    'IPv6 ULA fd00'    => 'fd00::1',
    'IPv6 link-local'  => 'fe80::1',
    'mapped v4 loopback' => '::ffff:127.0.0.1',
    'mapped v4 metadata' => '::ffff:169.254.169.254',
];
foreach ($blockedIps as $label => $ip) {
    test("blocked: {$label} ({$ip})", function () use ($ip) { assertFalse(SsrfGuard::isPublicIp($ip), $ip); });
}

test('isPublicIp: a non-IP string is not public', function () {
    assertFalse(SsrfGuard::isPublicIp('not-an-ip'));
    assertFalse(SsrfGuard::isPublicIp(''));
});

echo "{$yellow}► assertSafeUrl — scheme / format rejections{$reset}\n";
foreach (['file:///etc/passwd', 'ftp://example.com/x', 'gopher://evil/', 'dict://x:11/', 'jar:http://x!/'] as $u) {
    test("scheme rejected: {$u}", function () use ($u) { assertBlocked($u); });
}
test('malformed URL rejected', function () { assertBlocked('http://', null); assertBlocked('::::', null); });
test('credentials in URL rejected', function () { assertBlocked('http://user:pass@example.com/x', 'url_invalid'); });
test('a Unicode (IDN) host is refused: curl would resolve its punycode form and skip the DNS pin', function () {
    assertBlocked("http://b\u{00FC}cher.example/x", 'url_invalid');
    $threw = false;
    try { SsrfGuard::curlOptionsForIps("http://b\u{00FC}cher.example/x", ['93.184.216.34']); } catch (ApiException $e) { $threw = true; }
    assertTrue($threw, 'curlOptionsForIps must not pin a Unicode host');
    assertTrue(isset(SsrfGuard::curlOptionsForIps('http://xn--bcher-kva.example/x', ['93.184.216.34'])[CURLOPT_RESOLVE]), 'the ASCII spelling still pins');
});

echo "{$yellow}► assertSafeUrl — SSRF targets (literal + obfuscated, no network){$reset}\n";
$ssrf = [
    'loopback'         => 'http://127.0.0.1/',
    'loopback :port'   => 'http://127.0.0.1:9000/admin',
    'private 10.x'     => 'http://10.0.0.5/',
    'private 192.168'  => 'https://192.168.0.1/',
    'metadata IP'      => 'http://169.254.169.254/latest/meta-data/',
    'CGNAT'            => 'http://100.64.1.1/',
    'IPv6 loopback'    => 'http://[::1]/',
    'IPv6 ULA'         => 'http://[fd00::1]/',
    'decimal IP'       => 'http://2130706433/',       // = 127.0.0.1
    'hex IP'           => 'http://0x7f000001/',        // = 127.0.0.1
    'localhost name'   => 'http://localhost/',
    'sub.localhost'    => 'http://api.localhost/',
    '.local mDNS'      => 'http://printer.local/',
    '.internal'        => 'http://db.internal/',
];
foreach ($ssrf as $label => $u) {
    test("SSRF blocked: {$label}", function () use ($u) { assertBlocked($u, 'ssrf_blocked'); });
}

echo "{$yellow}► host allowlist (glob){$reset}\n";
test('hostMatchesAllowlist: exact + wildcard + bare', function () {
    assertTrue(SsrfGuard::hostMatchesAllowlist('unsplash.com', ['unsplash.com']));
    assertTrue(SsrfGuard::hostMatchesAllowlist('images.unsplash.com', ['*.unsplash.com']));
    assertTrue(SsrfGuard::hostMatchesAllowlist('unsplash.com', ['*.unsplash.com']), 'wildcard covers bare');
    assertFalse(SsrfGuard::hostMatchesAllowlist('evil.com', ['*.unsplash.com', 'pexels.com']));
    assertFalse(SsrfGuard::hostMatchesAllowlist('notunsplash.com', ['*.unsplash.com']), 'no suffix-confusion');
    assertFalse(SsrfGuard::hostMatchesAllowlist('unsplash.com.evil.com', ['*.unsplash.com']));
});
test('assertSafeUrl: host not in allowlist is rejected before any DNS', function () {
    // Reject happens before resolution → deterministic, no network.
    assertBlocked('http://evil.example/x', 'host_not_allowed', ['*.unsplash.com']);
});

echo "{$yellow}► isPublicIp — IPv6 spellings of a blocked address{$reset}\n";
// These are all the SAME addresses as the dotted-quad forms above. A string
// compare only catches the canonical "::ffff:127.0.0.1" spelling, and PHP's
// NO_PRIV_RANGE|NO_RES_RANGE filter does not reject mapped addresses at all —
// so every other spelling here used to be judged public.
$v6Blocked = [
    'mapped loopback, hex'      => '::ffff:7f00:1',
    'mapped loopback, expanded' => '0:0:0:0:0:ffff:127.0.0.1',
    'mapped loopback, dotted'   => '::ffff:127.0.0.1',
    'mapped metadata'           => '::ffff:a9fe:a9fe',
    'mapped RFC1918'            => '::ffff:c0a8:0101',
    'mapped CGNAT'              => '::ffff:6440:1',
    'compat loopback'           => '::127.0.0.1',
    '6to4 loopback'             => '2002:7f00:1::',
    '6to4 metadata'             => '2002:a9fe:a9fe::',
    'NAT64 loopback'            => '64:ff9b::7f00:1',
    'NAT64 metadata'            => '64:ff9b::a9fe:a9fe',
    'loopback expanded'         => '0:0:0:0:0:0:0:1',
    'unspecified expanded'      => '0:0:0:0:0:0:0:0',
];
foreach ($v6Blocked as $label => $ip) {
    test("v6 blocked: {$label} ({$ip})", function () use ($ip) { assertFalse(SsrfGuard::isPublicIp($ip), $ip); });
}
test('a mapped/6to4 wrapper around a PUBLIC v4 is still public', function () {
    assertTrue(SsrfGuard::isPublicIp('::ffff:8.8.8.8'), 'mapped 8.8.8.8');
    assertTrue(SsrfGuard::isPublicIp('::ffff:808:808'), 'mapped 8.8.8.8, hex');
    assertTrue(SsrfGuard::isPublicIp('2002:808:808::'), '6to4 of 8.8.8.8');
    assertTrue(SsrfGuard::isPublicIp('64:ff9b::808:808'), 'NAT64 of 8.8.8.8');
});

echo "{$yellow}► isPublicIp — special-purpose ranges (explicit CIDR denylist){$reset}\n";
$specialBlocked = [
    'IETF protocol 192.0.0/24'  => '192.0.0.8',
    'TEST-NET-1'                => '192.0.2.10',
    '6to4 relay anycast'        => '192.88.99.1',
    'benchmarking 198.18/15 lo' => '198.18.0.1',
    'benchmarking 198.18/15 hi' => '198.19.255.254',
    'TEST-NET-2'                => '198.51.100.7',
    'TEST-NET-3'                => '203.0.113.9',
    'multicast low'             => '224.0.0.1',
    'multicast high'            => '239.255.255.250',
    'reserved 240/4'            => '240.0.0.1',
    'broadcast'                 => '255.255.255.255',
    'v6 local-use NAT64'        => '64:ff9b:1::1',
    'v6 local-use NAT64 edge'   => '64:ff9b:1:ffff::1',
    'v6 SIIT ::ffff:0:0:0/96'   => '::ffff:0:0:1',
    'v6 site-local fec0'        => 'fec0::1',
    'v6 site-local febf'        => 'feff::1',
    'v6 discard 100::/64'       => '100::1',
    'v6 multicast ff02'         => 'ff02::1',
    'v6 multicast ff00'         => 'ff00::1',
];
foreach ($specialBlocked as $label => $ip) {
    test("special blocked: {$label} ({$ip})", function () use ($ip) { assertFalse(SsrfGuard::isPublicIp($ip), $ip); });
}
test('addresses just outside the special-purpose ranges stay public', function () {
    foreach (['192.0.1.1', '192.0.3.1', '198.17.255.255', '198.20.0.1', '198.51.101.1', '203.0.114.1', '223.255.255.255',
              '64:ff9b:2::1', '100:0:0:1::1', '2606:4700::1'] as $ip) {
        assertTrue(SsrfGuard::isPublicIp($ip), $ip);
    }
});

echo "{$yellow}► assertConnectedIpSafe — allowlist narrows, never disables{$reset}\n";
test('an allowlisted host does not switch the backstop off for other addresses', function () {
    // The bug: any non-empty allowlist made assertConnectedIpSafe() return
    // early for EVERY fetch, re-opening plain DNS rebinding tenant-wide.
    SsrfGuard::$allowHosts = ['sftp.internal.example:22'];
    try {
        // A private address that is NOT the one this fetch was pinned to must
        // still be rejected, even though an allowlist exists.
        assertFalse(SsrfGuard::isPublicIp('10.0.0.5'), 'unrelated private IP is still not public');
        $r = new ReflectionMethod(SsrfGuard::class, 'sameIp');
        assertTrue($r->invoke(null, '::ffff:127.0.0.1', '127.0.0.1'), 'sameIp compares by value, not spelling');
        assertFalse($r->invoke(null, '10.0.0.5', '10.0.0.6'), 'different addresses are not the same');
    } finally {
        SsrfGuard::$allowHosts = [];
    }
});

test('setAllowHosts parses the operator value; empty clears it', function () {
    SsrfGuard::setAllowHosts(' Sftp.Example.COM , 10.0.0.5:2222,,');
    if (SsrfGuard::$allowHosts !== ['sftp.example.com', '10.0.0.5:2222']) { throw new \RuntimeException(json_encode(SsrfGuard::$allowHosts)); }
    SsrfGuard::setAllowHosts('');
    if (SsrfGuard::$allowHosts !== []) { throw new \RuntimeException('not cleared'); }
});

test('the allow-list reaches every SFTP and S3 check, honouring the port', function () {
    $ok = static function (callable $f, string $label): void { $f(); };
    $refused = static function (callable $f, string $label): void {
        try { $f(); } catch (ApiException $e) { return; }
        throw new \RuntimeException("{$label}: expected a refusal");
    };
    SsrfGuard::setAllowHosts('10.0.0.5:2222,nas.local,10.0.0.6:9000');
    try {
        $ok(fn () => SsrfGuard::assertHostSafe('10.0.0.5', 2222), 'host:port match');
        $refused(fn () => SsrfGuard::assertHostSafe('10.0.0.5', 22), 'other port');
        $refused(fn () => SsrfGuard::assertHostSafe('10.0.0.7', 2222), 'other host');
        $refused(fn () => SsrfGuard::assertHostSafe('printer.local', 22), 'unlisted .local');
        \FluxFiles\CredentialEncryptor::validate('s', ['driver' => 'sftp', 'host' => '10.0.0.5', 'port' => 2222, 'username' => 'u', 'password' => 'p']);
        $refused(fn () => \FluxFiles\CredentialEncryptor::validate('s', ['driver' => 'sftp', 'host' => '10.0.0.5', 'username' => 'u', 'password' => 'p']), 'default port 22');
        $s3 = ['driver' => 's3', 'region' => 'r', 'bucket' => 'b', 'key' => 'k', 'secret' => 's'];
        if (\FluxFiles\CredentialEncryptor::validate('b', $s3 + ['endpoint' => 'http://10.0.0.6:9000']) !== '10.0.0.6') {
            throw new \RuntimeException('listed S3 endpoint should pin to its IP');
        }
        $refused(fn () => \FluxFiles\CredentialEncryptor::validate('b', $s3 + ['endpoint' => 'http://10.0.0.6:80']), 'S3 other port');
        $refused(fn () => \FluxFiles\CredentialEncryptor::validate('b', $s3 + ['endpoint' => 'http://10.0.0.8:9000']), 'S3 other host');
    } finally {
        SsrfGuard::setAllowHosts('');
    }
});

test('assertConnectedIpSafe accepts a string IP and (for the released Webhooks module) a CurlHandle', function () {
    $refused = static function (callable $f, string $label): void {
        try { $f(); } catch (ApiException $e) { if ($e->getErrorCode() === 'ssrf_blocked') { return; } }
        throw new \RuntimeException("expected ssrf_blocked: {$label}");
    };
    SsrfGuard::assertConnectedIpSafe('93.184.216.34');
    SsrfGuard::assertConnectedIpSafe('');
    $refused(fn () => SsrfGuard::assertConnectedIpSafe('10.0.0.1'), 'private string IP');
    // A handle that never connected reports an empty PRIMARY_IP: nothing to check, like ''.
    $ch = curl_init('http://example.invalid/');
    SsrfGuard::assertConnectedIpSafe($ch);
    SsrfGuard::assertConnectedIpSafe($ch, ['10.0.0.1']);
    // A handle that really connected to loopback (local listener, no request needed beyond connect).
    $srv = stream_socket_server('tcp://127.0.0.1:0');
    $addr = stream_socket_get_name($srv, false);
    $ch = curl_init('http://' . $addr . '/');
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => 1, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    fclose($srv);
    $refused(fn () => SsrfGuard::assertConnectedIpSafe($ch), 'handle connected to loopback');
    SsrfGuard::assertConnectedIpSafe($ch, ['127.0.0.1']);
});

echo "{$cyan}──────────────{$reset}\n";
echo "  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
