<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;

/**
 * The standalone request's input: the JSON body and the query string. One implementation,
 * used by the handlers here and by index.php's remaining routes (its jsonBody()/jsonBodyAll()
 * delegate to it). The WordPress build does not ship this directory: the plugin reads its
 * input through WP_REST_Request.
 */
final class Input
{
    /** Keys that carry numbers or a list rather than text; every other field is a string. */
    private const NON_TEXT = ['x', 'y', 'width', 'height', 'part_number', 'ttl', 'parts'];

    /**
     * The full decoded JSON body (for routes with optional fields).
     *
     * @return array<string,mixed>
     */
    public static function json(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body)) {
            throw new ApiException('Invalid JSON body', 400, 'invalid_json');
        }
        return $body;
    }

    /**
     * The decoded JSON body when there is one, else []: for routes whose every field is
     * optional, where an empty body (a cron's bare `curl -X POST`) means `{}`.
     *
     * @return array<string,mixed>
     */
    public static function optionalJson(): array
    {
        $b = json_decode((string) (file_get_contents('php://input') ?: '{}'), true);
        return is_array($b) ? $b : [];
    }

    /**
     * The required JSON fields, in order: a missing one is `400 missing_param`, a non-scalar
     * one `400 invalid_param`; text fields come back as strings.
     *
     * @return list<mixed>
     */
    public static function fields(string ...$keys): array
    {
        $body = self::json();
        $result = [];
        foreach ($keys as $key) {
            if (!isset($body[$key])) {
                throw new ApiException("Missing required field: {$key}", 400, 'missing_param', ['field' => $key]);
            }
            $value = $body[$key];
            if ($key === 'parts') {
                if (!is_array($value)) {
                    throw new ApiException("Invalid field: {$key}", 400, 'invalid_param', ['field' => $key]);
                }
            } elseif (!is_scalar($value)) {
                throw new ApiException("Invalid field: {$key}", 400, 'invalid_param', ['field' => $key]);
            } elseif (!in_array($key, self::NON_TEXT, true)) {
                $value = is_bool($value) ? ($value ? '1' : '') : (string) $value;
            }
            $result[] = $value;
        }
        return $result;
    }

    /** A query-string value as text; $default when absent or not a scalar (?x[]=1). */
    public static function query(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? null;
        return is_scalar($v) ? (string) $v : $default;
    }
}
