<?php

declare(strict_types=1);

/**
 * Autoload the PAID MODULES.
 *
 * Composer cannot do this for us. The modules are private packages, so
 * `composer require fluxfiles/share` has nothing to resolve against; they arrive as a
 * signed zip that `fluxfiles update <module>` unpacks into `vendor/fluxfiles/<module>/`.
 * A directory dropped into vendor/ is invisible to Composer's generated maps — it only
 * knows what is in composer.json — so without this a customer could pay, install
 * correctly, and still be told `501 module_not_installed`, with nothing to suggest why.
 *
 * This lives in its OWN file, separate from `autoload.php`, because the two have to
 * reach different callers. `autoload.php` is the standalone entrypoint helper: only
 * `api/index.php`, `embed.php` and `bin/fluxfiles` require it. Everything that consumes
 * core as a library — the Laravel proxy, and the WordPress plugin, which loads
 * `vendor/autoload.php` — never touches it. Registering the module autoloader there
 * meant the fix shipped for core-standalone only, and the two hero SKUs stayed dead on
 * the channel `ROADMAP.md` calls the hero channel. Composer's `autoload.files` pulls
 * this file in for every consumer; `autoload.php` requires it for the standalone path.
 * `require_once` on both sides means it registers exactly once either way.
 *
 * It deliberately does NOT require the Composer autoloader — that is `autoload.php`'s
 * job, and doing it here would recurse (Composer includes `autoload.files` from inside
 * `vendor/autoload.php` itself).
 */

// Required by path, not through Composer: this file runs from inside vendor/autoload.php's
// own `autoload.files` pass (and from autoload.php), so it must not depend on the class map.
// Guarded: when a second copy of core is loaded into the same process (two plugins that each
// bundle one), the first copy's class wins instead of a fatal "cannot redeclare".
if (!class_exists(\FluxFiles\ModuleAutoloader::class, false)) {
    require_once __DIR__ . '/api/ModuleAutoloader.php';
}
// The data-dir base (ModuleAutoloader::bases()) needs these two; this file can run before
// Composer's class loader is usable (a second copy of core in one process), so load them here.
if (!class_exists(\FluxFiles\ModulePaths::class, false)) {
    require_once __DIR__ . '/api/ModulePaths.php';
}
if (!class_exists(\FluxFiles\DataDir::class, false)) {
    require_once __DIR__ . '/api/DataDir.php';
}

// Only the layouts a real install produces (see ModuleAutoloader). Registering again, from
// here or from a host that adds its own bases, never installs a second autoloader.
\FluxFiles\ModuleAutoloader::register([
    __DIR__ . '/../../fluxfiles/',     // installed as a dependency → host vendor/
    __DIR__ . '/vendor/fluxfiles/',    // standalone / git clone / Docker image / WP plugin bundle
]);
// FLUXFILES_MODULES_PATH (an operator-chosen dir, e.g. a Docker volume) is searched first by
// ModuleAutoloader itself, read lazily because .env loads after this file. Same precedence
// as ModulePaths, which decides where `fluxfiles update` installs.
