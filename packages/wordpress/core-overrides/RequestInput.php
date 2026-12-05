<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The WordPress build's replacement for core's RequestInput (scripts/build-wordpress.sh
 * copies it over api/RequestInput.php): the same public API, but every request variable is
 * unslashed and sanitized with WordPress's own functions at the point it is read.
 */
final class RequestInput
{
    private const USER_AGENT_MAX = 512;

    /** The peer address, or '' when absent / not a valid IPv4/IPv6 literal. */
    public static function remoteIp(): string
    {
        $raw = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : '';
        return self::ip($raw);
    }

    /** The User-Agent header, control characters stripped and capped. */
    public static function userAgent(): string
    {
        $raw = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))
            : '';
        return self::cleanUserAgent($raw);
    }

    /** @param mixed $value */
    public static function ip($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }

    /** @param mixed $value */
    public static function cleanUserAgent($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        $value = trim($value);
        return function_exists('mb_strcut') ? mb_strcut($value, 0, self::USER_AGENT_MAX, 'UTF-8') : substr($value, 0, self::USER_AGENT_MAX);
    }
}
