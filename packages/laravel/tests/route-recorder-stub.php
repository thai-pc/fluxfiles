<?php

/**
 * A recording stand-in for Laravel's Route facade, for the smoke test (which runs on core's
 * autoload alone; CI never installs illuminate/*). It covers only what RouteTable calls:
 * Route::match(), Route::prefix()->match() and ->withoutMiddleware(). Each registration lands
 * in Route::$log so a test can read the routes the adapter REALLY registers, rather than
 * pattern-matching its source.
 */

declare(strict_types=1);

namespace Illuminate\Support\Facades;

final class Route
{
    /** @var list<RecordedRoute> */
    public static array $log = [];

    /** @param list<string> $methods */
    public static function match(array $methods, string $uri, $action): RecordedRoute
    {
        return self::$log[] = new RecordedRoute($methods, '', $uri, $action);
    }

    public static function prefix(string $prefix): PendingPrefix
    {
        return new PendingPrefix($prefix);
    }
}

final class PendingPrefix
{
    public function __construct(private string $prefix)
    {
    }

    /** @param list<string> $methods */
    public function match(array $methods, string $uri, $action): RecordedRoute
    {
        return Route::$log[] = new RecordedRoute($methods, $this->prefix, $uri, $action);
    }
}

final class RecordedRoute
{
    /** @var list<string> */
    public array $without = [];

    /** @param list<string> $methods */
    public function __construct(public array $methods, public string $prefix, public string $uri, public $action)
    {
    }

    /** @param list<string>|string $middleware */
    public function withoutMiddleware($middleware): self
    {
        $this->without = array_merge($this->without, (array) $middleware);
        return $this;
    }
}
