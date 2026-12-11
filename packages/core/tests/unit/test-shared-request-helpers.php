<?php

/**
 * Helpers core's router shares with the Laravel and WordPress proxies, so all three
 * answer alike: ApiErrorMapper (error → JSON envelope), RateLimiterFactory::keyFor
 * (per-tenant bucket key) and QueryLimit::clamp (search page size).
 *
 * Usage: php tests/unit/test-shared-request-helpers.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiErrorMapper;
use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\Log;
use FluxFiles\QueryLimit;
use FluxFiles\RateLimiterFactory;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  \033[32mPASS\033[0m {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  \033[31mFAIL\033[0m {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . 'expected ' . json_encode($expected) . ' got ' . json_encode($actual));
    }
}

$logged = [];
Log::setSink(function (string $m) use (&$logged): void { $logged[] = $m; });

function claims(string $sub, string $prefix): Claims
{
    return new Claims($sub, ['read'], ['local'], $prefix, 10, null, 0);
}

echo "\n\033[36mShared request helpers\033[0m\n\n";

test('ApiException keeps status, message, code and params', function () {
    [$s, $b] = ApiErrorMapper::fromThrowable(new ApiException('Too big', 413, 'quota_exceeded', ['max' => '5MB']));
    eq(413, $s);
    eq(['data' => null, 'error' => 'Too big', 'error_code' => 'quota_exceeded', 'error_params' => ['max' => '5MB']], $b);
});

test('ApiException without code or params leaves those keys out', function () {
    [$s, $b] = ApiErrorMapper::fromThrowable(new ApiException('Nope', 403));
    eq(403, $s);
    eq(['data' => null, 'error' => 'Nope'], $b);
});

test('Flysystem path errors are the caller\'s input: 400 name_invalid', function () {
    eq([400, ['data' => null, 'error' => 'Name contains invalid characters', 'error_code' => 'name_invalid']],
        ApiErrorMapper::fromThrowable(\League\Flysystem\PathTraversalDetected::forPath('../x')));
    eq(400, ApiErrorMapper::fromThrowable(\League\Flysystem\CorruptedPathDetected::forPath("a\0b"))[0]);
});

test('a TypeError is bad input: 400 invalid_param, logged', function () use (&$logged) {
    $logged = [];
    [$s, $b] = ApiErrorMapper::fromThrowable(new \TypeError('array given'));
    eq(400, $s);
    eq('invalid_param', $b['error_code']);
    eq(1, count($logged), 'logged once');
});

test('anything else is a 500 that leaks nothing and is logged', function () use (&$logged) {
    $logged = [];
    [$s, $b] = ApiErrorMapper::fromThrowable(new \RuntimeException('SQLSTATE secret detail at /srv/x.php'));
    eq(500, $s);
    eq(['data' => null, 'error' => 'Internal server error', 'error_code' => 'server_error'], $b);
    eq(1, count($logged));
    eq(true, str_contains($logged[0], 'SQLSTATE'), 'the detail goes to the log, not the body');
});

test('keyFor: an unscoped token keeps its plain sub', function () {
    eq('7', RateLimiterFactory::keyFor(claims('7', '')));
});

test('keyFor: two tenants with the same sub get different buckets', function () {
    $a = RateLimiterFactory::keyFor(claims('1', 'tenant-a'));
    $b = RateLimiterFactory::keyFor(claims('1', 'tenant-b'));
    eq(false, $a === $b);
    eq(true, str_starts_with($a, '1@'));
    eq($a, RateLimiterFactory::keyFor(claims('1', '/tenant-a/')), 'slashes do not change the key');
});

test('keyFor: a deep prefix still fits the DB limiter column (191)', function () {
    eq(true, strlen(RateLimiterFactory::keyFor(claims('u', str_repeat('very-deep/', 60) . 'x'))) <= 191);
});

test('QueryLimit::clamp: default, range and junk', function () {
    eq(50, QueryLimit::clamp(null));
    eq(50, QueryLimit::clamp(''));
    eq(50, QueryLimit::clamp(['x']), 'an array is not a number');
    eq(200, QueryLimit::clamp('1000000'), 'capped');
    eq(1, QueryLimit::clamp('-5'));
    eq(1, QueryLimit::clamp('0'));
    eq(120, QueryLimit::clamp('120'));
});

test('core\'s router uses the shared helpers (no private copy)', function () {
    $src = file_get_contents(__DIR__ . '/../../api/index.php');
    // The route handlers moved out of index.php (route manifest stage 3) are part of the router.
    $handlers = implode("\n", array_map('file_get_contents', glob(__DIR__ . '/../../api/Http/Handlers/*.php')));
    eq(true, str_contains($src, 'RateLimiterFactory::keyFor($claims)'), 'keyFor');
    eq(true, substr_count($src . $handlers, 'QueryLimit::clamp(') >= 2, 'search + search-folders');
    eq(2, substr_count($src, 'ApiErrorMapper::fromThrowable($e)'), 'both catch blocks');
    eq(false, str_contains($src . $handlers, "\$_GET['limit'] ?? 50"), 'a limit read without QueryLimit');
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
