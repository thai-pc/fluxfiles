<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the module id travels in the JSON error envelope and is never rendered as HTML

/**
 * The hook wiring every FileManager host needs: quota, stream secret, upload
 * optimizer, AI tagger, version keeper/purger/mover, virus scanner, DLP scanner,
 * webhook dispatcher.
 *
 * index.php and both proxy adapters each built this by hand and drifted (the
 * adapters wired the AI tagger only on `ai_auto_tag`, forgot hooks when a new one
 * landed, kept `?? false` shims for old cores). One implementation means a new
 * hook is wired for every host at once. wireForPublic() reuses the same pieces for
 * a recipient request (ModuleHost::forPublic()), so an Intake drop gets the quota and
 * scanners core's own uploads get. Modules are resolved through
 * ModuleRegistry::classFor(), never by class name, so ModuleRegistry::register() holds.
 *
 * Two kinds of hook, deliberately wired differently:
 *
 *  - PASSIVE hooks (version purger/mover): wired whenever the module is installed
 *    and licensed, whatever the acting token says — history is written by one
 *    token and outlives it, so a delete by a token WITHOUT `allow_versioning` must
 *    still erase it, and a rename must still re-key it.
 *  - FAIL-CLOSED hooks (virus, DLP): wired ONLY on the token's claim, and the
 *    ModuleRegistry::require() gate runs INSIDE the callback, lazily, on the first
 *    write that needs a scan. That is load-bearing: a tenant with
 *    `allow_virus_scan` but a missing/unlicensed module must get 501/402/403 on
 *    upload instead of silently unscanned files, while plain reads still work.
 *    Resolving the module here instead would either break reads or (if the check
 *    were skipped) fail OPEN. Do not "optimise" the gate out of the closure.
 */
final class FileManagerFactory
{
    /**
     * Wire every hook onto $fm and return it.
     *
     * @param string $streamSecret enables gated-local / `img_base` URLs in list()
     *        (the /stream and /img routes mint tokens with it). Unconditional, as in core.
     * @param AiTagger|null $aiTagger already-built tagger, or null for none. The
     *        host decides the gating: core wires it whenever an AI provider is
     *        configured, the proxies only on `ai_auto_tag`.
     */
    public static function wire(
        FileManager $fm,
        Claims $claims,
        DiskManager $diskManager,
        MetadataRepositoryInterface $metaRepo,
        #[\SensitiveParameter] string $streamSecret,
        ?AiTagger $aiTagger = null,
        ?RequestLicense $license = null
    ): FileManager {
        $license ??= new RequestLicense();
        self::wireBase($fm, $diskManager, $metaRepo, $streamSecret);

        if ($aiTagger !== null) {
            $fm->setAiTagger($aiTagger);
        }

        // On-upload auto-optimize (FREE/core). Wire the optimizer hook when the token
        // asks for it (`auto_optimize`). The module does the work; FileManager records
        // the savings + renames to .webp.
        if ($claims->autoOptimize) {
            $optimizeModule = new OptimizeModule();
            $fm->setUploadOptimizer(static function (string $bytes, int $quality) use ($optimizeModule) {
                return $optimizeModule->optimizeBytes($bytes, $quality);
            });
        }

        self::wireVersioning($fm, $claims, $diskManager, $metaRepo, $license);
        self::wireScanners($fm, $claims, $license);
        $fm->markFactoryWired();

        return $fm;
    }

    /**
     * Webhook dispatcher (paid module): a signed HTTP POST on file events. Non-null
     * only when the token carries a `webhook_url` + `allow_webhooks` AND the module is
     * installed + licensed. Event-driven = stateless: it fires on the request that
     * caused the event (no scheduler/queue). Best-effort — a webhook failure never
     * breaks the operation. The host decides WHEN to call it (core: after the
     * response is flushed).
     *
     * $fm/$diskManager/$metaRepo (all three, the request's own) let a level-2 module
     * receive a ModuleHost; a caller that omits them gets the by-name dispatch.
     *
     * @return (callable(string $event, array $context):void)|null
     */
    public static function webhookDispatcher(
        Claims $claims,
        #[\SensitiveParameter] string $secret,
        ?RequestLicense $license = null,
        ?FileManager $fm = null,
        ?DiskManager $diskManager = null,
        ?MetadataRepositoryInterface $metaRepo = null
    ): ?callable {
        if (!$claims->allowWebhooks || $claims->webhookUrl === '') {
            return null;
        }
        $webhooksClass = ModuleRegistry::classFor('webhooks');
        if ($webhooksClass === null || !($license ?? new RequestLicense())->get()->licensed('webhooks')) {
            return null;
        }
        $webhooks = new $webhooksClass();
        // Level 2 needs the request's host, so only a caller that passes its FileManager and
        // stores (core's index.php) can use it; the adapters still dispatch by name.
        if ($fm !== null && $diskManager !== null && $metaRepo !== null
            && self::level2($webhooks, Module\WebhookEvents::class)) {
            return static function (string $event, array $context) use ($webhooks, $fm, $claims, $diskManager, $metaRepo, $secret) {
                // Best-effort and at-most-once: a module that throws must never break (or
                // double the body of) a request whose write already succeeded. No retry.
                try {
                    $webhooks->dispatchWithHost(ModuleHost::for($fm, $claims, $diskManager, $metaRepo, null, null, $secret), $event, $context);
                } catch (\Throwable $e) {
                    Log::warn('FluxFiles: webhook dispatch failed - ' . $e->getMessage());
                }
            };
        }
        // level-1, remove in 2.0
        return static function (string $event, array $context) use ($webhooks, $claims, $secret) {
            if (!is_callable([$webhooks, 'dispatch'])) {
                // A module too old (or level-2 only, called by an adapter that has no host yet):
                // webhooks are best-effort, so this stays a no-op, but say so once an hour.
                self::warnHourly('webhooks-no-dispatch', "FluxFiles: the 'webhooks' module has no by-name dispatch() and this host cannot give it a ModuleHost yet; webhook events are not delivered");
                return;
            }
            try {
                $webhooks->dispatch($claims, $secret, $event, $context);
            } catch (\Throwable $e) {
                Log::warn('FluxFiles: webhook dispatch failed - ' . $e->getMessage());
            }
        };
    }

    /**
     * A FileManager for a recipient request (an Intake portal drop): no main JWT, the
     * acting claims are $owner's (decoded from the portal token). Quota, stream secret
     * and the fail-closed virus/DLP scanners are wired exactly like wire(), so an
     * anonymous sender is held to the operator's own limits and scan policy. Version
     * hooks follow the same rule as wire(): the passive purger/mover whenever the module
     * is installed + licensed (a drop that overwrites still re-keys/erases history), the
     * keeper only on the owner's `allow_versioning`. Optimizer and AI tagger are
     * operator-request features and stay off. Backs ModuleHost::forPublic().
     */
    public static function wireForPublic(
        Claims $owner,
        DiskManager $diskManager,
        MetadataRepositoryInterface $metaRepo,
        #[\SensitiveParameter] string $streamSecret,
        ?RequestLicense $license = null
    ): FileManager {
        $license ??= new RequestLicense();
        $fm = new FileManager($diskManager, $owner, $metaRepo);
        self::wireBase($fm, $diskManager, $metaRepo, $streamSecret);
        self::wireVersioning($fm, $owner, $diskManager, $metaRepo, $license);
        self::wireScanners($fm, $owner, $license);
        $fm->markFactoryWired();
        return $fm;
    }

    /** Quota + stream secret: every host, operator or recipient. */
    private static function wireBase(
        FileManager $fm,
        DiskManager $diskManager,
        MetadataRepositoryInterface $metaRepo,
        #[\SensitiveParameter] string $streamSecret
    ): void {
        $fm->setQuotaManager((new QuotaManager($diskManager))->setMetadata($metaRepo));
        // Enables gated-local media: file URLs on a `private => true` local disk become
        // tokened /api/fm/stream links, and list() emits img_base for /api/fm/img.
        $fm->setStreamSecret($streamSecret);
    }

    /**
     * The PASSIVE version hooks (see the class docblock) plus the claim-gated keeper.
     * Resolved through ModuleRegistry::classFor(), never a class name.
     */
    private static function wireVersioning(
        FileManager $fm,
        Claims $claims,
        DiskManager $diskManager,
        MetadataRepositoryInterface $metaRepo,
        RequestLicense $license
    ): void {
        // File versioning (paid module). Two halves with different gates:
        //  · housekeeping (purger + mover) runs whenever the module is installed +
        //    licensed, REGARDLESS of this token's claim. History is written by one
        //    token and outlives it — a `/delete` or rename by a token WITHOUT
        //    `allow_versioning` used to leave the history behind under the old path,
        //    where it was restorable after a "permanent" delete and got listed on the
        //    next file created at that path (another user's, even).
        //  · the keeper (new snapshots) only when the token asks (`allow_versioning`),
        //    so the free core and unlicensed tenants keep no versions.
        // The metadata repository is passed through so the module reads the file's
        // owner from the configured backend (DB mode included) — that owner is the
        // identity version history is bound to (see VersioningModule::lineage()).
        $versioningClass = ModuleRegistry::classFor('versioning');
        if ($versioningClass !== null
            && $license->get()->licensed('versioning')) {
            $versioning = new $versioningClass();
            if (self::level2($versioning, Module\VersionHooks::class)) {
                // One host for the request, built on the first hook that fires.
                $host = null;
                $hostFn = static function () use (&$host, $fm, $claims, $diskManager, $metaRepo): ModuleHost {
                    return $host ??= ModuleHost::for($fm, $claims, $diskManager, $metaRepo);
                };
                if ($claims->allowVersioning) {
                    $fm->setVersionKeeper(static function (string $d, string $key, $fs) use ($versioning, $hostFn) {
                        $versioning->keepWithHost($hostFn(), $d, $key, $fs);
                    });
                }
                $fm->setVersionPurger(static function (string $d, string $key, $fs) use ($versioning, $hostFn) {
                    $versioning->purgeWithHost($hostFn(), $d, $key, $fs);
                });
                $fm->setVersionMover(static function (string $d, string $from, string $to, $fs) use ($versioning, $hostFn) {
                    $versioning->moveWithHost($hostFn(), $d, $from, $to, $fs);
                });
                return;
            }
            // level-1, remove in 2.0: the by-name hooks. A module without keep/purge logs once an
            // hour and skips (these hooks are best-effort history, never a gate) instead of a PHP Error.
            if ($claims->allowVersioning) {
                $fm->setVersionKeeper(static function (string $d, string $key, $fs) use ($versioning, $claims, $diskManager, $metaRepo) {
                    if (!is_callable([$versioning, 'keep'])) {
                        self::warnHourly('versioning-no-keep', "FluxFiles: the 'versioning' module has no keep(); no version was saved. Update the module");
                        return;
                    }
                    $versioning->keep($fs, $key, $claims, $diskManager, $d, $metaRepo);
                });
            }
            // Erase version history on permanent delete, so `/delete` can't be undone via
            // a restore of a version saved before it — see VersioningModule::purge().
            $fm->setVersionPurger(static function (string $d, string $key, $fs) use ($versioning, $diskManager) {
                if (!is_callable([$versioning, 'purge'])) {
                    self::warnHourly('versioning-no-purge', "FluxFiles: the 'versioning' module has no purge(); version history was not erased. Update the module");
                    return;
                }
                $versioning->purge($fs, $key, $diskManager, $d);
            });
            // Re-key version history on rename/move so it follows the file instead of
            // being orphaned under the old path's hash. is_callable: an older installed
            // module predates move() — keep/purge still work without it.
            if (is_callable([$versioning, 'move'])) {
                $fm->setVersionMover(static function (string $d, string $from, string $to, $fs) use ($versioning, $diskManager, $metaRepo) {
                    $versioning->move($fs, $from, $to, $diskManager, $d, $metaRepo);
                });
            }
        }
    }

    /** A level-2 module: it implements $interface AND declares API level 2 (never by the interface alone). */
    private static function level2(object $module, string $interface): bool
    {
        return $module instanceof $interface && ModuleHost::levelOf($module::class) >= 2;
    }

    /**
     * 501 module_update_required when a level-1 module lacks the method core is about to call,
     * or (with $args) requires more arguments than core passes. A wrong parameter TYPE is still a
     * refusal (a TypeError, 400), never a skipped scan.
     */
    private static function assertCallable(object $module, string $method, string $id, ?int $args = null): void
    {
        $ok = is_callable([$module, $method]);
        if ($ok && $args !== null) {
            $r = new \ReflectionMethod($module, $method);
            $ok = $r->getNumberOfRequiredParameters() <= $args; // PHP ignores extra arguments
        }
        if (!$ok) {
            throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
        }
    }

    /** Log $msg at most once an hour per $key (a per-request hook must not flood the log). */
    private static function warnHourly(string $key, string $msg): void
    {
        if (WarnThrottle::due($key, 3600)) {
            Log::warn($msg);
        }
    }

    /**
     * The FAIL-CLOSED scanners (see the class docblock): wired on the claim only, and the
     * module gate runs lazily inside each callback. Do not resolve the module here.
     */
    private static function wireScanners(FileManager $fm, Claims $claims, RequestLicense $license): void
    {
        // Virus scan (paid module). Wired whenever the token asks for it — and ONLY on the
        // claim, unlike the passive versioning hooks, because this one is fail-closed: the
        // module/licence gate runs INSIDE the callback (lazily, on the first write that
        // needs a scan) so a tenant with `allow_virus_scan` but no installed/licensed
        // module gets 501/402/403 on upload instead of silently unscanned files. Resolving
        // it here instead would break plain reads for the same tenant.
        if ($claims->allowVirusScan) {
            $fm->setVirusScanner(static function (string $localPath) use ($claims, $license): array {
                $virus = ModuleRegistry::require('virus', $license->get(), $claims);
                // Fail closed: an installed, licensed, claim-on module that cannot scan REFUSES
                // the write (501), it never lets the file through unscanned.
                if (!$virus instanceof Module\VirusScanner) { // level-1, remove in 2.0
                    self::assertCallable($virus, 'scanPath', 'virus', 1);
                }
                return $virus->scanPath($localPath);
            });
        }

        // DLP / PII scan (paid module, Enterprise bundle). Same lazy-gate-inside-callback
        // contract as virus scanning above: wired only when the token asks for it
        // (`allow_dlp_scan`), and ModuleRegistry::require() resolves install/license/claim
        // on the first eligible write rather than here, so a plain read never pays the
        // gate cost. See fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md.
        if ($claims->allowDlpScan) {
            $fm->setDlpScanner(static function (string $localPath, string $name) use ($claims, $license): array {
                $dlp = ModuleRegistry::require('dlp', $license->get(), $claims);
                // Fail closed, as for virus above.
                if (!$dlp instanceof Module\DlpScanner) { // level-1, remove in 2.0
                    self::assertCallable($dlp, 'scanPath', 'dlp', 3);
                }
                return $dlp->scanPath($localPath, $claims->dlpEntityTypes, $claims->dlpMinScore);
            });
        }
    }
}
