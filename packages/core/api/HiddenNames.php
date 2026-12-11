<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment (not user input); core is a WordPress-independent library

/**
 * FLUXFILES_HIDDEN_NAMES: file and folder names the operator keeps out of sight
 * (`_thumbs`, `Thumbs.db`, `__MACOSX`). Comma-separated, exact name at any depth,
 * case-insensitive, no wildcards. Such entries are left out of listings, search and
 * the usage folders, and nothing can be created under those names.
 *
 * It tidies the UI; it is NOT access control. A hidden file is still reachable by
 * its path or URL, still counts against the quota and moves with its folder.
 */
final class HiddenNames
{
    /** True when any segment of $path is a hidden name. */
    public static function matches(string $path, string $prefix = ''): bool
    {
        $raw = (string) ($_ENV['FLUXFILES_HIDDEN_NAMES'] ?? '');
        if ($raw === '') {
            return false;
        }
        $names = array_filter(array_map('trim', explode(',', mb_strtolower($raw))), 'strlen');
        // The tenant's own prefix is never judged, or it could hide its whole tree.
        $path = trim($path, '/');
        $prefix = trim($prefix, '/');
        if ($prefix !== '' && str_starts_with($path . '/', $prefix . '/')) {
            $path = (string) substr($path, strlen($prefix));
        }
        foreach (explode('/', mb_strtolower($path)) as $segment) {
            if ($segment !== '' && in_array($segment, $names, true)) {
                return true;
            }
        }
        return false;
    }
}
