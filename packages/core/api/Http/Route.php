<?php

declare(strict_types=1);

namespace FluxFiles\Http;

/** One `/api/fm/*` route of {@see RouteManifest}. */
final class Route
{
    /** @param array{core:true,laravel:true|string,wordpress:true|string} $hosts true, or the reason a host does not serve it */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $op,
        public readonly string $auth,
        public readonly ?string $bucket,
        public readonly ?string $audit,
        public readonly ?string $module,
        public readonly array $hosts,
    ) {
    }

    public function servedBy(string $host): bool
    {
        return ($this->hosts[$host] ?? false) === true;
    }

    public function mutating(): bool
    {
        return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }
}
