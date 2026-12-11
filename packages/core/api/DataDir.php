<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment (not user input); core is a WordPress-independent library

/**
 * The persistent directory for operator state that must survive a redeploy: installed
 * paid modules (`<dir>/modules`) and, later, the activated licence key. Never inside
 * `vendor/`, which `composer install` and a new Docker image rebuild.
 * (Design: docs/design/ACTIVATION-UX-DESIGN.md §1.)
 *
 * First match wins:
 *   1. `FLUXFILES_STORAGE_PATH`, when absolute: the standalone server's and the Docker
 *      image's runtime-state directory (the volume the guide mounts).
 *   2. Core installed as a Composer dependency: `<project>/storage/fluxfiles` when the
 *      project has a `storage/` directory (Laravel's convention and the Laravel adapter's
 *      default `storage_path`).
 *   3. Standalone (git clone, release zip, Docker image): core's own `storage/`.
 *   null: a Composer project with no `storage/` and no `FLUXFILES_STORAGE_PATH` (the
 *   caller falls back to today's vendor location and says what to set), and always inside
 *   WordPress (the plugin keeps its own module folders).
 */
final class DataDir
{
    /** @param array<string,mixed>|null $env defaults to $_ENV */
    public static function path(?array $env = null, ?string $coreRoot = null): ?string
    {
        if (defined('ABSPATH')) {
            return null;
        }
        $env = $env ?? $_ENV;
        $coreRoot = rtrim($coreRoot ?? dirname(__DIR__), '/\\');
        $explicit = ModuleAutoloader::normalizeEnv(trim((string) ($env['FLUXFILES_STORAGE_PATH'] ?? '')));
        if ($explicit !== null) {
            return rtrim($explicit, '/\\');
        }
        $hostVendorBase = ModulePaths::hostBase($coreRoot);
        if ($hostVendorBase !== null) {
            $project = dirname($hostVendorBase, 2);           // <project>/vendor/fluxfiles → <project>
            return is_dir($project . '/storage') ? $project . '/storage/fluxfiles' : null;
        }
        return $coreRoot . '/storage';
    }

    /** `<data dir>/modules`, or null when there is no data dir. @param array<string,mixed>|null $env */
    public static function modulesDir(?array $env = null, ?string $coreRoot = null): ?string
    {
        $dir = self::path($env, $coreRoot);
        return $dir === null ? null : $dir . '/modules';
    }
}
