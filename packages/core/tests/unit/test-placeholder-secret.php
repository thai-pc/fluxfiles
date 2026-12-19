<?php

/**
 * The public placeholder secret from .env.example must never sign or verify a token
 * (phase-4 audit 2026-12-19, F1): the JWT middleware, which every host (standalone, Laravel,
 * WordPress) goes through, and the PHP mint helper both refuse it.
 *
 * Usage: php packages/core/tests/unit/test-placeholder-secret.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../embed.php';

use FluxFiles\ApiException;
use FluxFiles\JwtCompat;
use FluxFiles\JwtMiddleware;
use FluxFiles\PublicContext;

$errors = 0;
$n = 0;
$check = static function (bool $ok, string $what) use (&$errors, &$n): void {
    $n++;
    if ($ok) { echo "  \033[32m✓\033[0m {$what}\n"; return; }
    echo "  \033[31m✗ {$what}\033[0m\n";
    $errors++;
};

$ph = PublicContext::DEFAULT_SECRET;
$check(strlen($ph) >= 32, 'the placeholder is long enough for HS256, so only an explicit check can stop it');

$forged = JwtCompat::encode(['sub' => 'x', 'perms' => ['read', 'write', 'delete', 'audit'], 'disks' => ['local'], 'prefix' => '', 'exp' => time() + 600], $ph);
$code = null;
try { JwtMiddleware::handle($forged, $ph); } catch (ApiException $e) { $code = $e->getCode(); }
$check($code === 500, 'a token signed with the placeholder is refused by the middleware (500, not configured)');

$real = str_repeat('k', 40);
$ok = JwtCompat::encode(['sub' => 'x', 'perms' => ['read'], 'disks' => ['local'], 'prefix' => '', 'exp' => time() + 600], $real);
$check(JwtMiddleware::handle($ok, $real)->userId === 'x', 'a real secret still works');

$threw = false;
try { fluxfiles_token(['user' => 'u', 'secret' => $ph]); } catch (\RuntimeException $e) { $threw = str_contains($e->getMessage(), 'placeholder'); }
$check($threw, 'the PHP mint helper refuses the placeholder');

echo "\n" . ($errors === 0 ? "\033[32mAll {$n} checks passed\033[0m" : "\033[31m{$errors} of {$n} checks failed\033[0m") . "\n";
exit($errors === 0 ? 0 : 1);
