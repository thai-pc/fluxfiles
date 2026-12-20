<?php

declare(strict_types=1);

namespace FluxFiles\Laravel;

use FluxFiles\JwtCompat;
use Illuminate\Contracts\Auth\Authenticatable;

class FluxFilesManager
{
    /**
     * Generate a JWT token for FluxFiles.
     *
     * @param string|int|Authenticatable $user
     */
    public function token(
        $user,
        array $overrides = []
    ): string {
        $secret = config('fluxfiles.secret');

        if (empty($secret)) {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }

        $userId = $user instanceof Authenticatable
            ? (string) $user->getAuthIdentifier()
            : (string) $user;

        $defaults = config('fluxfiles.defaults');
        $now = time();

        // Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE
        // the base payload array, because `perms` already has an unconditional
        // default baked into that array below — a plain "set if absent" guard
        // running afterward would never fire for it.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => $userId,
            'iat'         => $now,
            'exp'         => $now + ($overrides['ttl'] ?? $defaults['ttl']),
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaults['perms']),
            'disks'       => $overrides['disks'] ?? $defaults['disks'],
            'prefix'      => $overrides['prefix'] ?? $defaults['prefix'],
            'max_upload'  => $overrides['max_upload'] ?? $defaults['max_upload'],
            'allowed_ext' => $overrides['allowed_ext'] ?? $defaults['allowed_ext'],
            'max_storage' => $overrides['max_storage'] ?? $defaults['max_storage'],
            'max_files'   => $overrides['max_files'] ?? $defaults['max_files'] ?? 0,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);

        return JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * Copy the optional per-tenant override claims into a payload when present.
     * Keeps tokens lean (omitted keys inherit the server defaults).
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     */
    /** @param array<string,mixed> $payload */
    private static function applyEditionPreset(array &$payload, ?string $edition): void
    {
        if ($edition === null || $edition === '') {
            // No edition on this call: the site default (FLUXFILES_DEFAULT_EDITION, core >= 1.20).
            $edition = \FluxFiles\TokenBuilder::defaultEdition();
            if ($edition === null) {
                return;
            }
        }
        $alias = Editions::aliasOf($edition);
        if ($alias !== null) {
            trigger_error(sprintf("FluxFiles: edition '%s' is deprecated, use '%s'.", strtolower(trim($edition)), $alias), E_USER_DEPRECATED);
        }
        $claims = Editions::preset($edition);
        if ($claims === null) {
            throw new \InvalidArgumentException(sprintf(
                'FluxFiles: unknown edition "%s" (valid: %s).',
                $edition,
                implode(', ', Editions::names())
            ));
        }
        foreach ($claims as $k => $v) {
            if (!array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    /**
     * A role preset's raw claim map, from core's shared TokenBuilder.
     *
     * @return array<string,mixed>
     */
    private static function rolePreset(?string $role): array
    {
        return \FluxFiles\TokenBuilder::rolePreset($role);
    }

    /**
     * Seal the webhook HMAC key into `webhook_secret_enc` right before encoding (a JWT is
     * signed, not encrypted). Needs core >= 1.1.3; on an older core a supplied secret is
     * refused rather than ever being emitted in plaintext.
     */
    private static function sealWebhook(array $payload, string $secret): array
    {
        return \FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, $secret);
    }

    /**
     * Edition preset, role bundle, then the per-call options. The option-to-claim
     * forwarding is core's TokenBuilder (shared with WordPress); only the two rules that
     * need this app (the public intake link, the timezone) stay here.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     * @param array<string,mixed> $roleDefaults
     */
    private static function applyTenantOverrides(array &$payload, array $overrides, array $roleDefaults = []): void
    {
        self::applyEditionPreset($payload, isset($overrides['edition']) ? (string) $overrides['edition'] : null);
        \FluxFiles\TokenBuilder::applyRoleDefaults($payload, $roleDefaults);
        \FluxFiles\TokenBuilder::applyOverrides($payload, $overrides, [
            static function (array &$p, array $o): void {
                if (empty($o['intake_base_url']) && !empty($p['allow_intake'])) {
                    $p['intake_base_url'] = self::publicLinkUrl('intake.html');
                }
            },
            static function (array &$p, array $o): void {
                if (empty($p['notify_timezone']) && !empty($p['notify_to'])) {
                    $p['notify_timezone'] = (string) config('app.timezone', 'UTC');
                }
            },
        ]);
    }

    /**
     * Generate a token for the currently authenticated user: the per-user claims
     * resolver's policy (see claimsFor()) with $overrides merged on top.
     */
    public function tokenForUser(array $overrides = []): string
    {
        // Implicit mint: the resolver IS the per-user policy, and `$overrides` only
        // refine it. Without one the bare config defaults would apply (prefix '',
        // read/write/delete for every logged-in user), so refuse. For a deliberately
        // explicit token call FluxFiles::token($user, [...]) instead.
        if (!$this->hasClaimsResolver()) {
            throw self::resolverRequired();
        }
        return $this->tokenForResolvedUser($this->currentUser(), $overrides);
    }

    /**
     * tokenForUser() for views: null (and a server-side log line) instead of an
     * exception when no claims resolver is configured, so a template can render a
     * safe message rather than a 500 or — worse — a token. A resolver that throws
     * to refuse a user still propagates.
     */
    public function tokenForUserOrNull(array $overrides = []): ?string
    {
        try {
            return $this->tokenForUser($overrides);
        } catch (ClaimsResolverRequired $e) {
            error_log('FluxFiles: ' . $e->getMessage());
            return null;
        }
    }

    private static function resolverRequired(): ClaimsResolverRequired
    {
        return new ClaimsResolverRequired(
            'No token issued: configure fluxfiles.claims_resolver (or FluxFiles::resolveClaimsUsing()) '
            . 'so each user gets a scoped token, or mint one explicitly with FluxFiles::token($user, [...]). '
            . 'The config `defaults` are never applied to a signed-in user implicitly.'
        );
    }

    /**
     * token() for $user with the claims resolver's policy as the base layer and
     * $overrides on top. Every IMPLICIT mint path (component, directive, refresh
     * route, session fallback) goes through here, so none of them can hand out
     * the bare config defaults when the operator has a per-user policy.
     *
     * @param string|int|Authenticatable $user
     */
    public function tokenForResolvedUser($user, array $overrides = []): string
    {
        // No resolver: token() would fill perms/prefix/owner_only from the config
        // defaults whatever the overrides carry (a `locale` or `disks` override says
        // nothing about scope). Explicit mints go through token().
        if (!$this->hasClaimsResolver()) {
            throw self::resolverRequired();
        }
        return $this->token($user, self::mergeOverrides($this->claimsFor($user), $overrides));
    }

    /**
     * Register the per-user claims resolver at runtime (takes precedence over the
     * `fluxfiles.claims_resolver` config key). Unlike a closure in config, this
     * survives `php artisan config:cache`. Pass null to unregister.
     *
     * @param (callable(Authenticatable): array<string,mixed>)|null $resolver
     */
    public function resolveClaimsUsing(?callable $resolver): void
    {
        $this->claimsResolver = $resolver;
    }

    /** True when a per-user claims resolver is registered (runtime or config). */
    public function hasClaimsResolver(): bool
    {
        return $this->resolver() !== null;
    }

    /**
     * The resolver's overrides for $user ([] when none is registered). Fails
     * closed: a resolver that returns a non-array is a misconfiguration, not
     * "no restrictions".
     *
     * @param string|int|Authenticatable $user
     * @return array<string,mixed>
     */
    public function claimsFor($user): array
    {
        $resolver = $this->resolver();
        if ($resolver === null) {
            return [];
        }
        if (!$user instanceof Authenticatable) {
            throw new \RuntimeException('The FluxFiles claims resolver needs an authenticated user object, not an id.');
        }
        $claims = $resolver($user);
        if (!is_array($claims)) {
            throw new \RuntimeException('The FluxFiles claims resolver must return an array of token overrides.');
        }
        return $claims;
    }

    /**
     * A refresh ticket for the default `onTokenRefresh` hook: the overrides a page
     * rendered its token with, HMAC-signed and bound to $user, so `GET
     * /api/fm/token` re-mints the SAME scope instead of a broader one. Not a
     * credential — the refresh route still requires the Laravel session — and it
     * reveals nothing the JWT on the same page doesn't already carry.
     *
     * @param string|int|Authenticatable $user
     */
    public function refreshTicket($user, array $overrides = []): string
    {
        // The ticket is rendered into the page, so the end user can read it: the overrides (a
        // webhook secret, a path prefix) are sealed with the app key, not just signed.
        $body = self::b64url((string) json_encode([
            'sub' => self::userId($user),
            'exp' => time() + max(60, (int) config('fluxfiles.refresh_ticket_ttl', 43200)),
            'e'   => $this->sealOverrides((string) json_encode($overrides, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $body . '.' . self::b64url(hash_hmac('sha256', $body, $this->ticketKey(), true));
    }

    /** AES-256-GCM under a key derived from the ticket key, so the page's reader cannot read the overrides. */
    private function sealOverrides(string $plain): string
    {
        $key = hash_hkdf('sha256', $this->ticketKey(), 32, 'fluxfiles-refresh-ticket-seal');
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new \RuntimeException('Could not seal the refresh ticket.');
        }
        return self::b64url($iv . $tag . $ct);
    }

    private function openOverrides(string $sealed): ?string
    {
        $raw = base64_decode(strtr($sealed, '-_', '+/'), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return null;
        }
        $key = hash_hkdf('sha256', $this->ticketKey(), 32, 'fluxfiles-refresh-ticket-seal');
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    /** refreshTicket() for the currently authenticated user. */
    public function refreshTicketForUser(array $overrides = []): string
    {
        return $this->refreshTicket($this->currentUser(), $overrides);
    }

    /**
     * Verify a refresh ticket for $user and return the overrides it carries.
     * Throws on a bad signature, an expired ticket, or one issued to another user.
     *
     * @param string|int|Authenticatable $user
     * @return array<string,mixed>
     */
    public function verifyRefreshTicket($user, string $ticket): array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \RuntimeException('Malformed refresh ticket.');
        }
        $mac = self::b64url(hash_hmac('sha256', $parts[0], $this->ticketKey(), true));
        if (!hash_equals($mac, $parts[1])) {
            throw new \RuntimeException('Invalid refresh ticket signature.');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || (!is_string($data['e'] ?? null) && !is_array($data['o'] ?? null))) {
            throw new \RuntimeException('Malformed refresh ticket.');
        }
        if ((int) ($data['exp'] ?? 0) < time()) {
            throw new \RuntimeException('Refresh ticket expired.');
        }
        if (!hash_equals(self::userId($user), (string) ($data['sub'] ?? ''))) {
            throw new \RuntimeException('Refresh ticket was issued to another user.');
        }
        if (is_string($data['e'] ?? null)) {
            $plain = $this->openOverrides($data['e']);
            $o = $plain === null ? null : json_decode($plain, true);
            if (!is_array($o)) {
                throw new \RuntimeException('Malformed refresh ticket.');
            }
            return $o;
        }
        // A ticket minted before 1.6.2 (plain `o`, still signed): honoured until it expires (12 h by default).
        return $data['o'];
    }

    /** @var (callable(Authenticatable): array<string,mixed>)|null */
    private $claimsResolver = null;

    /** The registered resolver as a callable, or null. Runtime registration wins over config. */
    private function resolver(): ?callable
    {
        if ($this->claimsResolver !== null) {
            return $this->claimsResolver;
        }
        $cfg = config('fluxfiles.claims_resolver');
        if ($cfg === null || $cfg === '' || $cfg === false) {
            return null;
        }
        if (is_string($cfg) && class_exists($cfg)) {
            $obj = function_exists('app') ? app($cfg) : new $cfg();
            if ($obj instanceof ClaimsResolver) {
                return [$obj, 'resolve'];
            }
            if (is_callable($obj)) {
                return $obj;
            }
            throw new \RuntimeException("fluxfiles.claims_resolver class {$cfg} must implement " . ClaimsResolver::class . ' or be invokable.');
        }
        if (is_callable($cfg)) {
            return $cfg;
        }
        // Misconfigured is not "no resolver": falling back to the config defaults
        // here would re-open exactly the hole the resolver exists to close.
        throw new \RuntimeException('fluxfiles.claims_resolver must be a class name, an invokable or a callable.');
    }

    /**
     * Resolver policy + explicit overrides. Shallow, except the `claims` escape
     * hatch, whose maps are merged so an override can't silently drop a claim the
     * resolver set there.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $top
     * @return array<string,mixed>
     */
    private static function mergeOverrides(array $base, array $top): array
    {
        $merged = array_replace($base, $top);
        if (is_array($base['claims'] ?? null) && is_array($top['claims'] ?? null)) {
            $merged['claims'] = array_replace($base['claims'], $top['claims']);
        }
        return $merged;
    }

    private function currentUser(): Authenticatable
    {
        $user = auth()->user();
        if (!$user) {
            throw new \RuntimeException('No authenticated user.');
        }
        return $user;
    }

    /** @param string|int|Authenticatable $user */
    private static function userId($user): string
    {
        return $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : (string) $user;
    }

    /** Ticket MAC key, derived so it can never be confused with the JWT signing key. */
    private function ticketKey(): string
    {
        $secret = (string) config('fluxfiles.secret');
        if ($secret === '') {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }
        return hash_hmac('sha256', 'fluxfiles/laravel/refresh-ticket/v2', $secret, true);
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Generate a BYOB (Bring Your Own Bucket) token.
     *
     * @param string|int|Authenticatable $user
     * @param array $byobDisks Map of disk name => S3 config array
     * @param array $overrides Optional overrides (perms, prefix, ttl, etc.)
     */
    public function tokenWithByob(
        $user,
        array $byobDisks,
        array $overrides = []
    ): string {
        $secret = config('fluxfiles.secret');

        if (empty($secret)) {
            throw new \RuntimeException('FLUXFILES_SECRET is not configured.');
        }

        $userId = $user instanceof Authenticatable
            ? (string) $user->getAuthIdentifier()
            : (string) $user;

        $defaults = config('fluxfiles.defaults');
        $now = time();

        // Encrypt BYOB disk configs
        $encryptedDisks = [];
        foreach ($byobDisks as $name => $config) {
            \FluxFiles\CredentialEncryptor::validate($name, $config);
            $encryptedDisks[$name] = \FluxFiles\CredentialEncryptor::encrypt($config, $secret);
        }

        // Merge server disks + BYOB disk names
        $serverDisks = $overrides['disks'] ?? $defaults['disks'];
        $allDisks = array_merge($serverDisks, array_keys($byobDisks));

        // Role preset — see the identical early-resolution note in token() above.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => $userId,
            'iat'         => $now,
            'exp'         => $now + ($overrides['ttl'] ?? 1800), // shorter TTL for BYOB
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaults['perms']),
            'disks'       => $allDisks,
            'prefix'      => $overrides['prefix'] ?? $defaults['prefix'],
            'max_upload'  => $overrides['max_upload'] ?? $defaults['max_upload'],
            'allowed_ext' => $overrides['allowed_ext'] ?? $defaults['allowed_ext'],
            'max_storage' => $overrides['max_storage'] ?? $defaults['max_storage'],
            'max_files'   => $overrides['max_files'] ?? $defaults['max_files'] ?? 0,
            'byob_disks'  => $encryptedDisks,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);

        return JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * Get the FluxFiles endpoint URL.
     */
    public function endpoint(): string
    {
        $mode = config('fluxfiles.mode');

        if ($mode === 'standalone') {
            return rtrim(config('fluxfiles.endpoint'), '/');
        }

        // Proxy mode: derive from app URL + route prefix
        return rtrim(config('app.url'), '/');
    }

    /**
     * Get the iframe source URL.
     */
    public function iframeSrc(): string
    {
        return $this->endpoint() . '/public/index.html';
    }

    /**
     * Get the SDK script URL.
     */
    public function sdkUrl(): string
    {
        return $this->endpoint() . '/fluxfiles.js';
    }

    /**
     * License status/edition/enforcement summary, for use outside a request
     * context (e.g. a scheduled Artisan command or a host app's own admin
     * panel) where `FluxFilesController::license()`'s `GET /api/fm/license`
     * route can't be called — that route requires a `Claims` object built
     * from an authenticated HTTP request, which doesn't exist here.
     *
     * This is a direct in-process call, not an HTTP proxy of that route.
     * Core is a regular Composer dependency of this package in BOTH
     * `proxy` and `standalone` `config('fluxfiles.mode')`, so
     * `\FluxFiles\LicenseManager` is always available class-side — unlike
     * endpoint()/iframeSrc() above, this method needs no mode branching.
     *
     * @return array{edition:string,status:string,enforcement:string,modules:array<int,string>,expires:?int,days_left:?int,updates_allowed:bool}
     */
    public function licenseInfo(): array
    {
        return \FluxFiles\LicenseManager::fromEnv()->info();
    }

    /**
     * Put the FLUXFILES_* server env captured in `fluxfiles.server_env` back into
     * $_ENV for every key the real environment does not already carry. Core and the
     * paid modules read their settings (license, engine endpoints, kill switches)
     * from $_ENV/getenv(), which `php artisan config:cache` empties of anything that
     * only lived in .env. Never overwrites a value that is already set, never
     * touches a non-FLUXFILES_ key. Returns how many keys it filled.
     *
     * @param array<mixed,mixed> $captured
     */
    public static function seedServerEnv(array $captured): int
    {
        $filled = 0;
        foreach ($captured as $key => $value) {
            if (!is_string($key) || strncmp($key, 'FLUXFILES_', 10) !== 0 || !is_scalar($value)) {
                continue;
            }
            if (array_key_exists($key, $_ENV) || getenv($key) !== false) {
                continue;
            }
            $_ENV[$key] = (string) $value;
            $filled++;
        }
        return $filled;
    }

    /**
     * The public URL of a bundled recipient page (share.html / intake.html), with
     * the one-shot token attached. Served from this app's own site root by
     * FluxFilesController::publicPage() (registered outside the FluxFilesAuth
     * group), mirroring WordPress's FluxFilesPlugin::publicLinkUrl().
     */
    public static function publicLinkUrl(string $page, string $token = ''): string
    {
        $base = rtrim(config('app.url'), '/') . '/public/' . $page;

        // Token omitted = the BASE url, which is what the *_base_url claims carry:
        // the module appends `&token=…` itself, so a base that already had one
        // would produce two and resolve the wrong (first) value.
        return $token !== '' ? $base . '?token=' . urlencode($token) : $base;
    }
}
