<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Every external tool FluxFiles runs (Ghostscript, ffmpeg, tesseract, clamdscan) goes
 * through here: one audited place that finds an executable WITHOUT a shell and runs an
 * ARGUMENT ARRAY (no shell, so no metacharacter injection) with ProcessEnv::minimal()
 * (no secrets inherited). Callers treat "not available" exactly like a missing binary,
 * so a build that swaps this class for one that never finds anything (the WordPress
 * plugin) degrades PDF optimize, posters and tool probes the same way.
 */
final class ExternalProcess
{
    public const CAPTURE_NONE = 0;
    public const CAPTURE_STDOUT = 1;
    /** stdout and stderr, interleaved. */
    public const CAPTURE_MERGED = 2;

    /** True when this build can run external tools at all (functions present and not disabled). */
    public static function supported(): bool
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $fn) {
            if (!function_exists($fn)) {
                return false;
            }
        }
        return true;
    }

    /** Absolute path of an executable named $name (common locations, then $PATH), or null. No shell involved. */
    public static function find(string $name): ?string
    {
        if ($name === '' || strpbrk($name, "/\\\0") !== false) {
            return null;
        }
        foreach (["/usr/bin/{$name}", "/usr/local/bin/{$name}", "/opt/homebrew/bin/{$name}", "/bin/{$name}"] as $cand) {
            if (@is_executable($cand)) {
                return $cand;
            }
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            // A relative entry ('.', 'bin') would resolve against the CWD: skip it.
            if ($dir !== '' && $dir[0] === '/' && @is_executable($dir . '/' . $name)) {
                return $dir . '/' . $name;
            }
        }
        return null;
    }

    /**
     * Run $argv (argv[0] is the executable) and wait at most $timeoutSec (SIGKILL after).
     * stdin and any stream not captured are /dev/null.
     *
     * @param list<string> $argv
     * @return array{exit:int,timed_out:bool,output:string}|null null = could not be started
     */
    public static function run(array $argv, float $timeoutSec, int $capture = self::CAPTURE_NONE): ?array
    {
        if ($argv === [] || !self::supported()) {
            return null;
        }
        $desc = [
            0 => ['file', '/dev/null', 'r'],
            1 => $capture === self::CAPTURE_NONE ? ['file', '/dev/null', 'w'] : ['pipe', 'w'],
            2 => $capture === self::CAPTURE_MERGED ? ['redirect', 1] : ['file', '/dev/null', 'w'],
        ];
        $proc = @proc_open($argv, $desc, $pipes, null, ProcessEnv::minimal());
        if (!is_resource($proc)) {
            return null;
        }
        $reader = $capture === self::CAPTURE_NONE ? null : $pipes[1];
        if ($reader !== null) {
            stream_set_blocking($reader, false);
        }
        $out = '';
        $exit = -1;
        $timedOut = false;
        $start = microtime(true);
        while (true) {
            if ($reader !== null) {
                $chunk = fread($reader, 8192);
                if ($chunk !== false && $chunk !== '') {
                    $out .= $chunk;
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                // Capture the exit code HERE: polling proc_get_status reaps the
                // child, so a later proc_close() would return -1, not the real code.
                $exit = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) - $start > $timeoutSec) {
                proc_terminate($proc, 9);
                $timedOut = true;
                break;
            }
            usleep(20000);
        }
        if ($reader !== null) {
            if (!$timedOut) {
                $out .= (string) stream_get_contents($reader);
            }
            fclose($reader);
        }
        proc_close($proc);
        return ['exit' => $exit, 'timed_out' => $timedOut, 'output' => $out];
    }
}
