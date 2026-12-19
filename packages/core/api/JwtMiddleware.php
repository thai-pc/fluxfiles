<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

class JwtMiddleware
{
    public static function handle(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): Claims
    {
        // The placeholder shipped in .env.example is public: a token signed with it is forgeable by anyone.
        if ($secret === PublicContext::DEFAULT_SECRET) {
            throw new ApiException('FLUXFILES_SECRET is not configured', 500);
        }
        try {
            $payload = JwtCompat::decode($token, $secret);
        } catch (\Exception $e) {
            \FluxFiles\Log::warn('FluxFiles JWT error: ' . $e->getMessage());
            throw new ApiException('Invalid or expired token', 401, 'token_invalid');
        }

        self::assertAccessToken($payload);
        self::assertExpiry($payload);

        return Claims::fromJwtPayload($payload, $secret);
    }

    /**
     * Require a numeric `exp`. php-jwt only checks `exp` when it is present, so a
     * token minted without one would never expire. Every builder (embed.php,
     * node, python, Laravel, WordPress) always sets it, so a missing/non-numeric
     * `exp` means a hand-rolled or tampered token — refuse it like a bad one.
     */
    private static function assertExpiry(object $payload): void
    {
        if (!isset($payload->exp) || (!is_int($payload->exp) && !is_float($payload->exp))) {
            throw new ApiException('Invalid or expired token', 401, 'token_invalid');
        }
    }

    /**
     * Refuse anything that is NOT a main API access token.
     *
     * Every narrow, single-purpose token FluxFiles hands to an untrusted party is
     * signed with the same FLUXFILES_SECRET (StreamToken `t=stream`, ImageToken
     * `t=img`, ShareGrant `t=share_grant`, the share link `t=share`, the intake
     * portal `t=intake`). They are only safe because their OWN endpoint enforces
     * them — a share link's password, download cap, expiry and revocation all live
     * in `/api/fm/share/*`. Without this check a recipient could replay the share
     * token as `Authorization: Bearer` on `/api/fm/content`, `/zip` or `/presign`
     * and read the file with none of that enforcement (and revocation, which only
     * deletes the storage record, would not stop them until the JWT expired).
     *
     * The rule is positive: a main access token never carries a type marker. The
     * legacy `share` / `intake` booleans are checked too, so tokens minted before
     * the `t` marker existed are refused as well.
     */
    private static function assertAccessToken(object $payload): void
    {
        if (isset($payload->t) || !empty($payload->share) || !empty($payload->intake)) {
            throw new ApiException(
                'This token is not an API access token',
                403,
                'token_not_access'
            );
        }
    }

    /**
     * The Authorization value from the server vars: the first NON-empty of HTTP_AUTHORIZATION
     * and REDIRECT_HTTP_AUTHORIZATION (Apache with CGI/FastCGI + a rewrite rule re-exposes the
     * header under the second name, and an empty first one must not mask it).
     *
     * @param array<string, mixed> $server
     */
    public static function serverAuthorization(array $server): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (isset($server[$key]) && is_string($server[$key]) && $server[$key] !== '') {
                return $server[$key];
            }
        }
        return '';
    }

    /**
     * The bearer token inside an Authorization header value. The caller reads the
     * header (api/index.php for standalone): this class never touches superglobals.
     *
     * @param mixed $header
     */
    public static function tokenFromHeader($header): string
    {
        if (!is_string($header)) {
            $header = '';
        }

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            throw new ApiException('Missing or malformed Authorization header', 401, 'token_missing');
        }

        return $matches[1];
    }
}
