<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The environment handed to every external tool FluxFiles runs (Ghostscript,
 * ffmpeg, …). A child process started with a null $env passes the WHOLE parent
 * environment through — and in a container or 12-factor deploy that is where
 * FLUXFILES_SECRET, cloud keys and database passwords live. Several of those
 * tools parse untrusted uploads, so one exploited parser would read every secret.
 * They get only what they need to run instead.
 */
final class ProcessEnv
{
    /** @return array<string,string> */
    public static function minimal(): array
    {
        $tmp = TempDir::path();
        $path = getenv('PATH');
        $home = getenv('HOME');
        return [
            'PATH'   => is_string($path) && $path !== '' ? $path : '/usr/local/bin:/usr/bin:/bin',
            // The tools only need somewhere writable.
            'HOME'   => is_string($home) && $home !== '' ? $home : $tmp,
            'TMPDIR' => $tmp,
            'LANG'   => 'C.UTF-8',
        ];
    }
}
