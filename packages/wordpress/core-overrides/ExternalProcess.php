<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The WordPress build's replacement for core's ExternalProcess (scripts/build-wordpress.sh
 * copies it over api/ExternalProcess.php). The plugin never starts an external program:
 * no executable is ever found and nothing can be run, so PDF optimisation, PDF/video posters
 * and the tool probes in About report the tool as missing, exactly as on a server without
 * Ghostscript or ffmpeg. Same public API as core's class.
 */
final class ExternalProcess
{
    public const CAPTURE_NONE = 0;
    public const CAPTURE_STDOUT = 1;
    /** stdout and stderr, interleaved. */
    public const CAPTURE_MERGED = 2;

    /** This build runs no external tools. */
    public static function supported(): bool
    {
        return false;
    }

    /** Always null: no executable is looked up. */
    public static function find(string $name): ?string
    {
        return null;
    }

    /**
     * @param list<string> $argv
     * @return array{exit:int,timed_out:bool,output:string}|null always null: nothing is started
     */
    public static function run(array $argv, float $timeoutSec, int $capture = self::CAPTURE_NONE): ?array
    {
        return null;
    }
}
