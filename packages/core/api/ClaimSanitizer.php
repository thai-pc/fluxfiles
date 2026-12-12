<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Shared sanitizers for JWT claim values (see docs/design/CLAIM-REGISTRY-DESIGN.md).
 * Pure and static: no I/O, no state.
 */
final class ClaimSanitizer
{
    /**
     * An http(s) URL claim (terminal_pty_url, pdf_tools_url, office_url, esign_url,
     * share/intake base and brand URLs, webhook_url): trimmed, and kept only when it
     * starts with `http://` or `https://` (`$httpsOnly` = `https://` alone), else ''.
     * Anything else (javascript:, data:, a non-string value) never reaches an iframe
     * src, an href or an outbound request.
     *
     * 1.x rule, unchanged from the per-claim copies this replaced: only the prefix is
     * checked. Claims::sanitizeNotifyAppUrl() is the stricter variant (length, no
     * whitespace/quotes/brackets) that the design moves every URL claim to in 2.0.
     */
    public static function httpUrl(mixed $v, bool $httpsOnly = false): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return preg_match($httpsOnly ? '#^https://#i' : '#^https?://#i', $v) === 1 ? $v : '';
    }
}
