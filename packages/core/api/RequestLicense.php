<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The licence for ONE request: resolved on the first get(), the same object after.
 *
 * Every gate (ModuleRegistry::require(), the scanner closures, LicenseStatus) used to call
 * ModuleRegistry::license(), i.e. LicenseManager::fromEnv() with its Ed25519 verify: once per
 * gate, and twice per scanned file in a loop (an extract of N entries cost 1 + 2N verifies).
 * This object makes it one. Only the verify is shared; each gate still runs where it did, so
 * the lazy, fail-closed scanner contract in FileManagerFactory is unchanged.
 *
 * It is an INSTANCE on the request's object graph (RouteContext, FileManagerFactory::wire(),
 * ModuleHost), never a static, so a long-lived host (php -S, Octane, RoadRunner, Swoole) drops
 * it with the request and can't carry an expired or swapped licence into the next one. There is
 * deliberately no fingerprint, TTL or clock logic: the lifetime is the request. Consequences:
 *  - the licence resolver (ModuleRegistry::setLicenseResolver()) is consulted on the first
 *    get() of each instance; a change in the middle of a request is not seen (intended);
 *  - a resolver that throws gives NoLicense for the rest of this request only (that is what
 *    ModuleRegistry::license() returns), so one request never mixes two licences;
 *  - ModuleRegistry::license() itself stays uncached.
 * Design: docs/design/CLAIM-REGISTRY-DESIGN.md section 5.
 */
final class RequestLicense
{
    private ?LicenseCheckInterface $license;

    /** @param LicenseCheckInterface|null $fixed a ready licence (tests, a host that already holds one); null = resolve lazily */
    public function __construct(?LicenseCheckInterface $fixed = null)
    {
        $this->license = $fixed;
    }

    /** ModuleRegistry::license() on the first call, the same object after. */
    public function get(): LicenseCheckInterface
    {
        return $this->license ??= ModuleRegistry::license();
    }
}
