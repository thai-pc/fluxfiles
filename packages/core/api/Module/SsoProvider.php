<?php

declare(strict_types=1);

namespace FluxFiles\Module;

/**
 * The paid `sso` module's three PRE-AUTH routes. There is no token yet, hence no Claims,
 * FileManager or ModuleHost: the methods take only the request values, so level 1 and
 * level 2 share the signatures. Core gates them with ModuleRegistry::requireServer() plus
 * FLUXFILES_SSO_ENABLED, then checks this interface.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface SsoProvider
{
    /** Start the round trip: validate $redirect, 302 to the IdP. */
    public function login(string $redirect): void;

    /** The IdP's return: verify state and id_token, 302 to the UI with the sealed boot fragment. */
    public function callback(string $code, string $state): void;

    /** Trade the one-time boot token for the access JWT. @return array<string,mixed> */
    public function exchange(#[\SensitiveParameter] string $bootToken): array;
}
