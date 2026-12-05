<?php

/**
 * TempDir (host-overridable scratch dir) and ExternalProcess (shell-free lookup + run).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ExternalProcess;
use FluxFiles\TempDir;

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};

// ---- TempDir ----------------------------------------------------------------
$check('defaults to the system temp dir', realpath(TempDir::path()) === realpath(sys_get_temp_dir()));
$host = sys_get_temp_dir() . '/fluxfiles-tempdir-test-' . bin2hex(random_bytes(4));
mkdir($host, 0700, true);
TempDir::useHost(static fn (): string => $host . '/');
$check('host dir wins, trailing slash trimmed', TempDir::path() === $host);
$f = TempDir::file('fft_');
$check('file() lands in the host dir', is_string($f) && realpath(dirname($f)) === realpath($host) && is_file($f));
if (is_string($f)) {
    unlink($f);
}
TempDir::useHost(static fn (): string => '');
$check('an empty host answer falls back', realpath(TempDir::path()) === realpath(sys_get_temp_dir()));
TempDir::useHost(null);
$check('cleared host falls back', realpath(TempDir::path()) === realpath(sys_get_temp_dir()));
rmdir($host);

// ---- ExternalProcess --------------------------------------------------------
$check('find: a name with a slash is refused', ExternalProcess::find('../bin/sh') === null);
$check('find: missing tool', ExternalProcess::find('fluxfiles-no-such-tool-xyz') === null);
if (ExternalProcess::supported() && is_executable('/bin/sh')) {
    $sh = ExternalProcess::find('sh');
    $check('find: sh', $sh !== null && is_executable($sh));
    $r = ExternalProcess::run(['/bin/sh', '-c', 'printf out; printf err >&2; exit 3'], 5, ExternalProcess::CAPTURE_MERGED);
    $check('run: exit code + merged output', $r !== null && $r['exit'] === 3 && !$r['timed_out'] && str_contains($r['output'], 'out') && str_contains($r['output'], 'err'));
    $r = ExternalProcess::run(['/bin/sh', '-c', 'printf out; printf err >&2'], 5, ExternalProcess::CAPTURE_STDOUT);
    $check('run: stdout only', $r !== null && $r['output'] === 'out');
    $r = ExternalProcess::run(['/bin/sh', '-c', 'sleep 5'], 0.3);
    $check('run: timeout kills', $r !== null && $r['timed_out']);
    putenv('FLUXFILES_SECRET=leak');
    $r = ExternalProcess::run(['/bin/sh', '-c', 'printf "%s" "${FLUXFILES_SECRET:-none}"'], 5, ExternalProcess::CAPTURE_STDOUT);
    putenv('FLUXFILES_SECRET');
    $check('run: the environment is not inherited', $r !== null && $r['output'] === 'none');
    $check('run: missing binary -> null or failure', (ExternalProcess::run(['/nonexistent/tool'], 2)['exit'] ?? 1) !== 0);
}

exit($fail ? 1 : 0);
