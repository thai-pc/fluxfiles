<?php

/**
 * The WordPress build swaps core classes for the files in packages/wordpress/core-overrides/
 * (scripts/build-wordpress.sh). An override must keep the class's public API, or a core
 * caller breaks only in the plugin. This compares public methods (name, parameters,
 * return type) and constants against core's class, and checks the stub spawns nothing.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};

$dir = __DIR__ . '/../../../wordpress/core-overrides';

/** Reflect a class file in a fresh PHP process (the override reuses core's class name). */
$shape = static function (string $file): ?array {
    $code = 'require ' . var_export($file, true) . ';'
        . '$out = [];'
        . '$f = static function (ReflectionClass $r) { $m = [];'
        . ' foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $x) {'
        . '  $p = []; foreach ($x->getParameters() as $a) { $p[] = ($a->getType() ?? "") . " $" . $a->getName() . ($a->isOptional() ? "?" : ""); }'
        . '  $m[$x->getName()] = ($x->isStatic() ? "static " : "") . "(" . implode(", ", $p) . "): " . ($x->getReturnType() ?? ""); }'
        . ' ksort($m); $c = $r->getConstants(); ksort($c); return ["methods" => $m, "consts" => $c]; };'
        . '$cls = "FluxFiles\\\\" . basename(' . var_export($file, true) . ', ".php");'
        . 'echo json_encode($f(new ReflectionClass($cls)));';
    $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $j = json_decode((string) $out, true);
    return is_array($j) ? $j : null;
};

$overrides = glob($dir . '/*.php') ?: [];
$check('there are overrides', $overrides !== []);
foreach ($overrides as $file) {
    $name = basename($file);
    $core = __DIR__ . '/../../api/' . $name;
    $check("$name: a core class exists", is_file($core));
    $a = $shape($core);
    $b = $shape($file);
    $check("$name: both load", $a !== null && $b !== null);
    if ($a !== null && $b !== null) {
        $check("$name: same public methods", $a['methods'] === $b['methods']);
        $check("$name: same constants", $a['consts'] === $b['consts']);
    }
}

// The process stub never finds or starts anything.
$stub = (string) file_get_contents($dir . '/ExternalProcess.php');
$check('stub has no process function', preg_match('/\b(?:proc_open|shell_exec|popen|passthru|exec|system)\s*\(/', $stub) !== 1);

// The WarnThrottle override keeps its state in a transient (no file), once per window.
$code = 'namespace { $GLOBALS["t"] = []; '
    . 'function get_transient($k) { return $GLOBALS["t"][$k] ?? false; } '
    . 'function set_transient($k, $v, $ttl) { $GLOBALS["t"][$k] = $v; return true; } } '
    . 'namespace { require ' . var_export($dir . '/WarnThrottle.php', true) . '; '
    . '$a = \\FluxFiles\\WarnThrottle::due("k", 60); $b = \\FluxFiles\\WarnThrottle::due("k", 60); $c = \\FluxFiles\\WarnThrottle::due("other", 60); '
    . 'echo json_encode([$a, $b, $c, count($GLOBALS["t"])]); }';
$proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = is_resource($proc) ? stream_get_contents($pipes[1]) : '';
if (is_resource($proc)) { fclose($pipes[1]); fclose($pipes[2]); proc_close($proc); }
$check('WarnThrottle override: transient-backed, once per window per key', $out === '[true,false,true,2]');
$wt = (string) file_get_contents($dir . '/WarnThrottle.php');
$check('WarnThrottle override writes no file', preg_match('/\b(?:touch|file_put_contents|fopen|mkdir)\s*\(/', $wt) !== 1);

// The TempDir override: WordPress helpers, <host>/<purpose>, null when the host has none.
$root = sys_get_temp_dir() . '/ffov-' . bin2hex(random_bytes(4));
$code = 'namespace { function untrailingslashit($s) { return rtrim($s, "/\\\\"); } '
    . 'function get_temp_dir() { return sys_get_temp_dir() . "/"; } '
    . 'function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); } '
    . 'function wp_is_writable($d) { return is_writable($d); } } '
    . 'namespace { require ' . var_export($dir . '/TempDir.php', true) . '; '
    . '$r = ' . var_export($root, true) . '; '
    . '\\FluxFiles\\TempDir::useLockHost(fn () => $r . "/"); $a = \\FluxFiles\\TempDir::lockDir("locks"); '
    . '\\FluxFiles\\TempDir::useLockHost(fn () => null); $b = \\FluxFiles\\TempDir::lockDir("locks"); '
    . 'echo json_encode([$a === $r . "/locks" && is_dir($a), $b, \\FluxFiles\\TempDir::path() === rtrim(sys_get_temp_dir(), "/")]); }';
$proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = is_resource($proc) ? stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]) : '';
if (is_resource($proc)) { fclose($pipes[1]); fclose($pipes[2]); proc_close($proc); }
$check('TempDir override: lock dir under the host, null without one, temp = get_temp_dir()', trim((string) $out) === '[true,null,true]');
@rmdir($root . '/locks');
@rmdir($root);

exit($fail ? 1 : 0);
