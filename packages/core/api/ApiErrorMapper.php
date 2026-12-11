<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The one mapping from a thrown error to the API's JSON envelope, shared by core's
 * router and the Laravel and WordPress proxies so all three answer alike:
 *
 *   ApiException                         → its status / error / error_code / error_params
 *   Flysystem corrupted path / traversal → 400 name_invalid (a name the caller sent)
 *   TypeError                            → 400 invalid_param (`?disk[]=x`: bad input, not a crash)
 *   anything else                        → 500 server_error, logged, nothing internal leaked
 */
final class ApiErrorMapper
{
    /** @return array{0:int, 1:array<string,mixed>} [HTTP status, response body] */
    public static function fromThrowable(\Throwable $e): array
    {
        if ($e instanceof ApiException) {
            $body = ['data' => null, 'error' => $e->getMessage()];
            if ($e->getErrorCode() !== null) {
                $body['error_code'] = $e->getErrorCode();
            }
            if ($e->getErrorParams()) {
                $body['error_params'] = $e->getErrorParams();
            }
            return [$e->getHttpCode(), $body];
        }
        if ($e instanceof \League\Flysystem\CorruptedPathDetected || $e instanceof \League\Flysystem\PathTraversalDetected) {
            return [400, ['data' => null, 'error' => 'Name contains invalid characters', 'error_code' => 'name_invalid']];
        }
        if ($e instanceof \TypeError) {
            Log::warn('FluxFiles: malformed parameter type — ' . $e->getMessage());
            return [400, ['data' => null, 'error' => 'Invalid request parameter', 'error_code' => 'invalid_param']];
        }
        Log::warn('FluxFiles Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        return [500, ['data' => null, 'error' => 'Internal server error', 'error_code' => 'server_error']];
    }
}
