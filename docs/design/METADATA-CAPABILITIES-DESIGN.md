# Metadata capabilities: narrow interfaces instead of `instanceof` and `method_exists`

> Status: **built** (2026-12-11): §1–§2 in PR 428, §3 in the `ReservedPaths` PR; ships with the next core release. Part of the 2.0 plan (phase 3, item 3). Follows [ONE-SQL-HANDLER-DESIGN.md](ONE-SQL-HANDLER-DESIGN.md).
> Free/core record; nothing here concerns a paid module's own design.

## Problem

`FileManager` and a few callers talk to the metadata backend through `MetadataRepositoryInterface`, but some operations exist on only one backend. Today the code asks which class it has, or whether a method happens to exist:

| Where | Check | Calls |
|---|---|---|
| `Files\Trash::trashScoped()` | `instanceof StorageMetadataHandler` | `assertTrashWritable()` |
| `FileManager::chunkInitMetadata()` | `!instanceof StorageMetadataHandler` → `[]` | (the owner header at multipart initiate) |
| `FileManager::beginIndexBatch()` / `endIndexBatch()` | `instanceof StorageMetadataHandler` | `beginIndexBatch()` / `endIndexBatch()` |
| `FileManager::bulkTick()` | `instanceof StorageMetadataHandler` | `checkpointIndexBatch()` |
| `FileManager::assertOwnsTree()` | `instanceof StorageMetadataHandler` | `indexOwners()`, then a per-key `get()` |
| `FileManager::copyMetadata()` / `moveMetadata()` | `method_exists(…, 'copyIndexEntry')` | `copyIndexEntry()` |
| `FileManager::s3WriteConfig()` | `method_exists(…, 's3WriteMetadata')` | `s3WriteMetadata()` |
| `AuditLogStorage::list()`, `ComplianceHandlers` (fixity) | `method_exists(…, 'readAuditWindow')` | `readAuditWindow()`, else `readAudit()` |
| `index.php` `ff_usage_index_info()` | `method_exists(…, 'indexBytes')` | `indexBytes()` |

This causes three problems:

1. **`instanceof` on a concrete class** ties `FileManager` to the JSON backend. A subclass, or a wrapper such as a caching or counting decorator, silently loses the behaviour. The test doubles that extend `StorageMetadataHandler` keep it only because they extend that class.
2. **`method_exists` is invisible to static analysis and to the signature test.** `test-metadata-repository-interface.php` checks that both backends match the interface, but these methods are not in it. Their signatures have already drifted: `s3WriteMetadata(string, string, array $data)` in JSON and `array $data = []` in DB. A typo in the string would silently switch the feature off.
3. **The reserved-path rule lives in `FileManager`.** It is `FileManager::isReservedKey()`, `isReservedSystemPath()`, `isGuardKey()` and `SYSTEM_PREFIXES`. The metadata handlers, `QuotaManager` and `ExistingFileIndexer` all reach into `FileManager` statics to use it. The DB trait `Db\MetadataRowLogic::isReservedPath()` still has its own **case-sensitive** copy, which is the drift the `isReservedKey()` docblock warns about: `_FLUXFILES/…`, `_fluxfiles.` and `_FLUXF~1` pass it.

## Decision

### 1. What every backend implements moves into `MetadataRepositoryInterface`

Both in-repo backends already implement three of the methods: `StorageMetadataHandler` and `DbMetadataHandler`, which the Laravel and WordPress handlers extend since the one-SQL-handler work. They become part of the interface, the `method_exists` checks and their fallbacks go, and the signature test covers them:

```php
/** Copy the index entry (hash, mime, size, dims) from src to dst. $objectMoved: the bytes already moved server-side. */
public function copyIndexEntry(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $objectMoved = false, bool $fresh = false): void;

/** S3 `Metadata` headers for the write that creates $key, or null when the backend adds none. */
public function s3WriteMetadata(string $disk, string $key, array $data = []): ?array;

/** Audit entries with created_at >= $since (null: all), the newest $limit of them, oldest first. */
public function readAuditWindow(string $disk, ?int $since = null, ?int $limit = null, ?string $userId = null): array;
```

The JSON backend's `s3WriteMetadata` takes the `= []` default, which aligns the signatures.

`MetadataRepositoryInterface` is internal: the [integration contract](../reference/INTEGRATION-CONTRACT.md) lists the metadata handlers under "Not covered". Widening it is therefore allowed in a minor release. The only other implementers are two test doubles (`test-owner-only.php`, `test-visibility.php`), and they get the three methods.

### 2. What only the JSON backend has becomes a capability interface

These go in the new namespace `FluxFiles\Metadata\` (`api/Metadata/`). Each interface describes one ability, not one backend, and `StorageMetadataHandler` implements all four:

| Interface | Methods | Why only the JSON backend |
|---|---|---|
| `Metadata\IndexBatching` | `beginIndexBatch(disk)`, `endIndexBatch(disk)`, `checkpointIndexBatch(disk)` | A batch holds the disk-wide index lock and writes `index.json` / `dirs.json` / `trash.json` once. The DB backend writes per row inside its own transactions. |
| `Metadata\TrashPreflight` | `assertTrashWritable(disk)` | A corrupt `trash.json` must refuse a trash before anything moves. A DB table cannot be corrupt in that way. |
| `Metadata\IndexOwnerLookup` | `indexOwners(disk, keys): array<string,?string>` | A cheap bulk pre-check from the index, which is then confirmed per key with `get()`, because the index can disagree with the sidecar or S3 header. On DB, `getBulk()` is already authoritative. |
| `Metadata\IndexSizeReport` | `indexBytes(disk): ?int` | The usage dashboard reports the size of the JSON index to suggest the DB backend. |
| `Metadata\StrictRead` | `getStrict(disk, key): ?array` | Added later: ownership checks and S3 rewrites must tell a failed `HeadObject` from "no metadata". Without it `get()` is used; the DB backend's `get()` already throws. |
| `Metadata\StrictOwner` | `getOwnerStrict(disk, key): ?string` | Added later: an `owner_only` check needs only the owner, which on S3 is in the headers; `getStrict()` may also read the index to complete a long field. |
| `Metadata\IndexSnapshot` | `withIndexSnapshot(disk, fn)` | Added later: a folder trash snapshots many files and reads the index at most once. |

The callers test for the ability:

```php
if ($this->meta instanceof IndexBatching) { $this->meta->beginIndexBatch($disk); }
```

**`chunkInitMetadata()`** is the one check that is about *where the owner lives*, not about a method. It gets a marker interface, `Metadata\OwnerInObjectHeaders`, with no methods, which `StorageMetadataHandler` implements. The JSON backend keeps `uploaded_by` in the S3 object's headers, so the multipart initiate has to carry it: the completion cannot self-copy an object larger than 5 GiB to add it later. The DB backend keeps the owner in its row and keeps returning `[]`. This refactor does not change the behaviour. Whether the DB backend should also send its breadcrumb at initiate is a separate question, noted under follow-ups.

### 3. `ReservedPaths` leaves `FileManager`

The new class is `FluxFiles\ReservedPaths` (`api/ReservedPaths.php`, `final`, static only). It is the single home of the rule:

| New | Was |
|---|---|
| `ReservedPaths::SYSTEM_DIRS = ['_fluxfiles', '_variants']` | `FileManager::SYSTEM_PREFIXES` (private) |
| `ReservedPaths::isReservedKey(string $key): bool` | `FileManager::isReservedKey()`: case-insensitive, Windows aliases (trailing dot/space, `:stream`, 8.3 names) |
| `ReservedPaths::isReserved(string $key): bool` | `FileManager::isReservedSystemPath()`: the above plus the `*.meta.json` legacy-sidecar shape. It never used `$this`. |
| `ReservedPaths::isGuardKey(array $diskConfig, string $key): bool` | `FileManager::isGuardKey()`: host guard files (`hidden_files`, the upload-root guard) |

The callers change as follows:
- `StorageMetadataHandler`, `QuotaManager`, `ExistingFileIndexer`, `DbMetadataHandler` and `FileManager`'s own call sites call `ReservedPaths` directly.
- **`Db\MetadataRowLogic::isReservedPath()` drops its case-sensitive copy** and calls `ReservedPaths::isReservedKey()`. This is a hardening change. On the DB backend, the folder index and search stop accepting case or alias variants of `_fluxfiles/` and `_variants/`, matching the JSON backend. Writes to such paths were already refused by `assertNotSystem()`, which is case-insensitive, so no stored row should match. A key planted directly on the storage could, and the existing-file indexer already skipped those.

`FileManager::isReservedKey()`, `isReservedSystemPath()` and `isGuardKey()` remain as one-line `@deprecated` delegates. The paid `backup` module calls `$fm->isReservedSystemPath()`, and a module installed against an older floor must keep loading. They are removed in the release after every module's core floor includes `ReservedPaths`, which phase 3.4 (versioned module contract) moves anyway.

The dev router `router.php` keeps its own inline `_fluxfiles` segment check. It denies the URL before it loads `api/index.php` for that branch, and it deliberately does not block `_variants/`, so it is a different rule.

### Not in scope

- `FileManagerFactory`'s `method_exists($versioning, 'move')` is a module-API probe, not a metadata one. It belongs to phase 3.4.
- Versioning's `new StorageMetadataHandler()` fallback belongs to phase 3.4 as well.
- The `StorageMetadataHandler::INTERNAL_WRITE` constant is used by `audit-export` and mirrored in share, intake and versioning. It stays where it is.

## Plan (one PR each, CI green before the next)

1. **This design** and its allowlist entry in `test-no-paid-specs-public.php`.
2. **Interface widening and capabilities:**
   - add the three methods to `MetadataRepositoryInterface` and to the two test doubles;
   - add `api/Metadata/{IndexBatching,TrashPreflight,IndexOwnerLookup,IndexSizeReport,OwnerInObjectHeaders}.php`, implemented by `StorageMetadataHandler`;
   - replace the six `instanceof` and four `method_exists` checks.
   - Add `test-metadata-capabilities.php` (unit). It asserts:
     - JSON implements all five capability interfaces and DB none;
     - no `instanceof StorageMetadataHandler` or `method_exists($…meta…` remains under `api/` (a grep guard, like the `Dotenv::create` guard);
     - a decorator that implements `IndexBatching` gets batched.
   - Behaviour must be identical. The existing integration tests already cover it: lockless batch and owner, legal hold, bulk tick, the DB contract suite, and the S3 header tests.
3. **`ReservedPaths`:**
   - move the rule, delegate the old `FileManager` statics, and switch every caller;
   - make `MetadataRowLogic` use it;
   - extend `test-reserved-path.php`: the rule cases run against `ReservedPaths`, plus parity with the deprecated delegates and DB-index cases for `_FLUXFILES/x`, `_fluxfiles./x` and `_FLUXF~1/x` on SQLite;
   - the folder listing (`hiddenFromListing`) and the JSON `dirs.json` reader, which compared to a literal `_fluxfiles`, use the rule too;
   - a guard requires every `isReserved*`/`isInternal*`/`isSystem*` helper under `api/` to go through `ReservedPaths`.
   - Verify the WordPress build (whole `api/` is copied; `check-wp-dist.php`) and the adapter floor guard. The Laravel and WordPress handlers inherit everything from `DbMetadataHandler`.
4. **CHANGELOG** under the next core release. Internal refactor; the only behaviour change is the DB-index reserved-path hardening in step 3.

## Follow-ups (not in this work)

- DB backend plus S3 breadcrumb at multipart initiate: decide whether `chunkInitMetadata()` should send `s3WriteMetadata()` for the DB backend too, so the completion's breadcrumb write needs no self-copy. This needs a >5 GiB S3 test before it changes.
- Remove the `FileManager` reserved-path delegates once every module floor is at or above the release that ships `ReservedPaths`.
