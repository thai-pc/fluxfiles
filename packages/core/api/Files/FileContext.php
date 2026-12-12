<?php

declare(strict_types=1);

namespace FluxFiles\Files;

use FluxFiles\AiTagger;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\ImageOptimizer;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\QuotaManager;

/**
 * What FileManager and the services split out of it share: the request's
 * dependencies and the wired hooks. One instance per FileManager.
 *
 * Plain state, no behaviour. The hooks are fail-closed closures that resolve the
 * module gate lazily (see FileManagerFactory), so they are stored as given and
 * never invoked here.
 *
 * @internal Not part of the public API: reach it through FileManager's setters
 *           and FileManager::wiring().
 */
final class FileContext
{
    public DiskManager $disks;

    public Claims $claims;

    public MetadataRepositoryInterface $meta;

    public ImageOptimizer $imageOptimizer;

    public ?QuotaManager $quotaManager = null;

    public ?AiTagger $aiTagger = null;

    /** @var callable|null On-upload image optimizer: fn(string $bytes, int $quality): ?array{data,ext}.
     *            Set ONLY when the paid Optimize module is installed + licensed, so the
     *            free core never optimizes (the `auto_optimize` claim is inert without it). */
    public $uploadOptimizer = null;

    /** @var string Secret for minting per-file stream tokens (gated local media). '' = feature off. */
    public string $streamSecret = '';

    /** @var array<string,string> See Files\MediaUrl::mediaTokenByob(). */
    public array $mediaByobBlobs = [];

    /** @var string Base path prepended to minted stream/img URLs. Default matches standalone's
     *            and Laravel's real route mount (`/api/fm`, root-relative to the iframe's own
     *            origin). WordPress overrides this to its REST-namespaced absolute URL
     *            (`rest_url('fluxfiles/v1') . '/api/fm'`) via setApiBasePath(), since its
     *            REST API is never reachable at a bare root path. */
    public string $apiBasePath = '/api/fm';

    /** @var callable|null Snapshot the current bytes of a file about to be overwritten,
     *            for the paid Versioning module. `fn(string $disk, string $scopedKey, $fs): void`.
     *            Set ONLY when the module is installed + licensed, so the free core keeps
     *            no versions. Called before an overwrite in putContent / upload. */
    public $versionKeeper = null;

    /** @var callable|null Erase all version history of a file being permanently deleted,
     *            for the paid Versioning module. `fn(string $disk, string $scopedKey, $fs): void`.
     *            Set ONLY when the module is installed + licensed. Without this, `/delete`
     *            would remove the live file but leave a restorable version behind — not
     *            actually permanent. Called from delete() for the single-file case. */
    public $versionPurger = null;

    /** @var callable|null Relocate the version history of a file whose key changes,
     *            for the paid Versioning module. `fn(string $disk, string $fromScopedKey,
     *            string $toScopedKey, $fs): void`. Set ONLY when the module is installed +
     *            licensed. Versions are stored under a hash of the scoped key, so without
     *            this a rename/move orphans the history under the OLD key forever — never
     *            listed, never purged. Called from rename() / move() / restore(). */
    public $versionMover = null;

    /** @var callable|null Virus scan of a locally-staged file, for the paid Virus module:
     *            `fn(string $localPath): array{clean:bool, threat:?string}`. Set ONLY when
     *            the `allow_virus_scan` claim is on — and the wiring layer resolves the
     *            module gate INSIDE the callback, so a tenant who asked for scanning but
     *            has no working scanner gets an error on write rather than silently
     *            unscanned files. Never set → no scan, no cost. */
    public $virusScanner = null;

    /** @var callable|null PII scan of a locally-staged file, for the paid DLP module:
     *            `fn(string $localPath, string $name): array{clean:bool, entities:string[]}`.
     *            Set ONLY when the `allow_dlp_scan` claim is on — same "resolve the
     *            module/licence gate INSIDE the callback" contract as $virusScanner,
     *            so a tenant who asked for scanning but has no working engine gets an
     *            error on write rather than silently unscanned files. Extension/size
     *            eligibility (§2.1 of fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md) is checked in
     *            assertNoPii() BEFORE this is ever invoked. Never set → no scan, no cost. */
    public $dlpScanner = null;

    public function __construct(DiskManager $disks, Claims $claims, MetadataRepositoryInterface $meta)
    {
        $this->disks = $disks;
        $this->claims = $claims;
        $this->meta = $meta;
        // Per-tenant variant widths come from the token (null = built-in defaults).
        $this->imageOptimizer = new ImageOptimizer($claims->variants);
    }

    /**
     * The wired hooks and settings by name (the former FileManager property names).
     * For adapter smokes and tests that used to read them by reflection.
     *
     * @return array<string,mixed>
     */
    public function wiring(): array
    {
        return [
            'quotaManager'   => $this->quotaManager,
            'aiTagger'       => $this->aiTagger,
            'uploadOptimizer' => $this->uploadOptimizer,
            'streamSecret'   => $this->streamSecret,
            'apiBasePath'    => $this->apiBasePath,
            'versionKeeper'  => $this->versionKeeper,
            'versionPurger'  => $this->versionPurger,
            'versionMover'   => $this->versionMover,
            'virusScanner'   => $this->virusScanner,
            'dlpScanner'     => $this->dlpScanner,
        ];
    }
}
