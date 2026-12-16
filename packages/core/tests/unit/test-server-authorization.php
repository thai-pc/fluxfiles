<?php

/**
 * JwtMiddleware::serverAuthorization(): the first NON-empty of HTTP_AUTHORIZATION and
 * REDIRECT_HTTP_AUTHORIZATION (Apache + CGI/FastCGI re-exposes the header under the second).
 *
 * Usage: php tests/unit/test-server-authorization.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtMiddleware;

$failed = 0;
function check(string $name, $expected, $actual): void
{
    global $failed;
    if ($expected === $actual) { echo "  PASS {$name}\n"; return; }
    echo "  FAIL {$name}: expected " . json_encode($expected) . ' got ' . json_encode($actual) . "\n";
    $failed++;
}

check('plain header', 'Bearer a', JwtMiddleware::serverAuthorization(['HTTP_AUTHORIZATION' => 'Bearer a']));
check('redirect spelling', 'Bearer b', JwtMiddleware::serverAuthorization(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer b']));
check('plain wins', 'Bearer a', JwtMiddleware::serverAuthorization(['HTTP_AUTHORIZATION' => 'Bearer a', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer b']));
check('empty plain does not mask redirect', 'Bearer b', JwtMiddleware::serverAuthorization(['HTTP_AUTHORIZATION' => '', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer b']));
check('nothing', '', JwtMiddleware::serverAuthorization([]));
check('non-string ignored', '', JwtMiddleware::serverAuthorization(['HTTP_AUTHORIZATION' => ['x']]));
check('the twin is not read by standalone core', '', JwtMiddleware::serverAuthorization(['HTTP_X_FLUXFILES_AUTHORIZATION' => 'Bearer c']));

exit($failed === 0 ? 0 : 1);
