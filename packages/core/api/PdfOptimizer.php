<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles, flock and atomic rename on storage-resident state cannot go through WP_Filesystem/wp_delete_file

/**
 * PDF compression via Ghostscript (downsamples embedded images). Availability-gated:
 * when the `gs` binary is absent the optimize endpoint reports the feature
 * unavailable (501) rather than failing per file.
 *
 * Security: the only shell-out in the optimize path. Hardened by —
 *   - ExternalProcess runs an ARGUMENT ARRAY (no shell), so no flag/metachar injection;
 *   - a fixed flag set + a whitelisted `-dPDFSETTINGS` level (never user-controlled);
 *   - `-dSAFER` (Ghostscript's own sandbox: no arbitrary file/pipe access);
 *   - temp-file I/O under the system temp dir, cleaned up in finally;
 *   - a hard wall-clock timeout (the process is killed if it overruns);
 *   - an output sanity check (valid %PDF, non-empty, actually smaller).
 */
final class PdfOptimizer
{
    /** Ghostscript -dPDFSETTINGS presets, smallest → largest output. */
    private const LEVELS = ['screen', 'ebook', 'printer', 'prepress', 'default'];
    private const LEVEL_DEFAULT = 'ebook';

    /** Hard ceiling on a single Ghostscript run. */
    private const TIMEOUT_SEC = 60;

    /** @var string|null|false memoized resolved binary path (false = not looked up). */
    private static $binary = false;

    /**
     * Oldest Ghostscript we will run on an uploaded PDF. -dSAFER is the only thing
     * between a hostile PDF and the server, and older releases have published
     * SAFER bypasses; a too-old gs is treated exactly like a missing one.
     */
    public const MIN_GS_VERSION = '10.05.0';

    /**
     * Locate a `gs` binary that is new enough (MIN_GS_VERSION), or null when
     * Ghostscript isn't installed or is too old to trust with untrusted PDFs.
     */
    public static function binary(): ?string
    {
        if (self::$binary !== false) {
            return self::$binary;
        }
        $found = ExternalProcess::find('gs');
        if ($found !== null) {
            $version = self::version($found);
            if ($version === null || version_compare($version, self::MIN_GS_VERSION, '<')) {
                \FluxFiles\Log::warn('FluxFiles: Ghostscript ' . ($version ?? '(unknown version)') . ' is older than '
                    . self::MIN_GS_VERSION . ' — PDF optimize/posters are disabled until it is upgraded.');
                $found = null;
            }
        }
        return self::$binary = $found;
    }

    /** `gs --version` → "10.07.1", or null when it can't be read. */
    private static function version(string $gs): ?string
    {
        $res = ExternalProcess::run([$gs, '--version'], 10, ExternalProcess::CAPTURE_STDOUT);
        $out = $res === null || $res['timed_out'] ? '' : trim($res['output']);
        return preg_match('/^\d+\.\d+(\.\d+)?$/', $out) ? $out : null;
    }

    public static function available(): bool
    {
        return self::binary() !== null;
    }

    /** True when the bytes look like a PDF (magic header). */
    public static function isPdf(string $bytes): bool
    {
        return strncmp($bytes, '%PDF-', 5) === 0;
    }

    /**
     * Compress a PDF. Returns the optimized bytes, or null when Ghostscript is
     * unavailable, the input isn't a PDF, the run fails/times out, or there's no
     * size gain. Never throws.
     */
    public function optimize(string $pdfBytes, string $level = self::LEVEL_DEFAULT): ?string
    {
        $gs = self::binary();
        if ($gs === null || !self::isPdf($pdfBytes)) {
            return null;
        }
        $level = in_array($level, self::LEVELS, true) ? $level : self::LEVEL_DEFAULT;

        $in  = TempDir::file('ffpdf_in_');
        $out = TempDir::file('ffpdf_out_');
        if ($in === false || $out === false) {
            if ($in !== false) { @unlink($in); }
            if ($out !== false) { @unlink($out); }
            return null;
        }

        try {
            if (@file_put_contents($in, $pdfBytes) === false) {
                return null;
            }

            // Fixed, audited argument array — no shell, nothing user-controlled but
            // the (whitelisted) level and the temp paths we created.
            $args = [
                $gs,
                '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER',
                '-sDEVICE=pdfwrite',
                '-dCompatibilityLevel=1.4',
                '-dPDFSETTINGS=/' . $level,
                '-dDownsampleColorImages=true',
                '-dDownsampleGrayImages=true',
                '-dDownsampleMonoImages=true',
                '-dDetectDuplicateImages=true',
                '-o', $out,
                $in,
            ];

            $res = ExternalProcess::run($args, self::TIMEOUT_SEC);
            if ($res === null || $res['timed_out'] || $res['exit'] !== 0 || !is_file($out)) {
                return null;
            }
            $result = (string) @file_get_contents($out);

            // Sanity: a valid, non-empty PDF that's actually smaller than the input.
            if ($result === '' || !self::isPdf($result) || strlen($result) >= strlen($pdfBytes)) {
                return null;
            }
            return $result;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }
}
