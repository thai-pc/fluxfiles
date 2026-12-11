# One SQL handler: core's DB metadata handler on all three hosts

> Status: **built** (2026-12-11): stage 1 in core-v1.11.0, Laravel in laravel-v1.2.0, WordPress in the next plugin release. Part of the 2.0 plan (phase 3, item 2). Owner decision 2026-12-11: all three hosts, WordPress included.
> Free/core record; nothing here concerns a paid module's own design.

## Problem

The opt-in DB storage backend (`FLUXFILES_STORAGE_BACKEND=db`, `docs/design/DB-STORAGE-MIGRATION-DESIGN.md`) is implemented three times. Each implements `MetadataRepositoryInterface` + `MigrationImportInterface` with about 37 methods:

| host | class | lines | SQL through |
|---|---|---|---|
| core | `FluxFiles\Db\DbMetadataHandler` | 912 | PDO (`Db\Connection`) + `Db\Dialect` |
| Laravel | `FluxFiles\Laravel\LaravelDbMetadataHandler` | 813 | the query builder |
| WordPress | `FluxFilesDbMetadataHandler` | 1054 | `$wpdb`, literal SQL |

The shared trait `Db\MetadataRowLogic` holds the row logic, but the SQL is three hand-kept copies, and they have drifted. A method-by-method comparison (2026-12-11) found:

- **Search and folder search:** Laravel and WordPress skip the `HiddenNames` filter. Laravel's file search also skips `FileManager::isGuardKey`.
- **Laravel upserts are not atomic** (`updateOrInsert` = SELECT then INSERT/UPDATE). Two first writes that race throw a unique-key error. Core and WordPress upsert in one statement.
- **WordPress errors never throw** (`$wpdb` returns `false`):
  - every write fails silently;
  - `renameChildren` and `renameDirPrefix` COMMIT partial work when a statement fails;
  - `addHold`'s fallback fails without a log line.
- **WordPress null handling:**
  - `insertDirectoriesPreservingTimestamp` stores a null timestamp as 0;
  - `insertAuditEntries` stores a null `content_hash` as `''`, so the second such row collides on the unique index and is dropped.
- **WordPress fetches every column as a string**, so `size`, `width`, `height`, `modified` and `created` come back as strings from `getBulk()` and `search()`.
- **Laravel insert-or-ignore:**
  - its multi-row `insertOrIgnore` can exceed the bind limit on large maps;
  - on SQLite it ignores every constraint (NOT NULL included), not only the unique key.
- **Laravel on SQLite:** the chained `audit()` takes a deferred transaction and its lock is a no-op, so concurrent writers can drop an entry after one retry. Core serialises with `BEGIN IMMEDIATE`.

The tests drifted too:
- The Laravel test builds its own schema instead of running its migrations.
- The WordPress MySQL test uses a schema that differs from `FluxFilesDbSchema` (no binary collation, no audit chain tables), and a `$wpdb` shim that throws where real `$wpdb` does not.
- Only the BYOB isolation scenario (`tests/support/byob-isolation.php`) runs against all three.

## Goal

- One SQL implementation: core's `DbMetadataHandler`, run by all three hosts. Each host supplies only how SQL is executed and what the tables are called.
- One contract test suite, run against every host on SQLite, MySQL and PostgreSQL where the host supports them. On each host it runs against that host's real schema: its migrations or `FluxFilesDbSchema`.
- The behaviour differences above end, settled on core's behaviour except where a section below says otherwise.

Non-goals:
- Changing the schema of an existing install. Each host keeps its own migrations and table names; no data is migrated.
- The rate limiter. Laravel already runs core's `RateLimiterDbStorage` through `LaravelPdoConnection`; WordPress keeps `FluxFilesRateLimiterStorage` for now. It can move onto the same seam later, as a separate change.

## The seam: `Db\SqlExecutor`

`DbMetadataHandler` stops taking a `Connection` and takes an executor:

```php
interface SqlExecutor
{
    public function dialect(): Dialect;
    /** A table's real name on this host, a plain [A-Za-z0-9_] identifier: 'file_metadata' → file_metadata, wp_fluxfiles_file_metadata, ... */
    public function table(string $name): string;
    /** @param list<scalar|null> $params  `?` placeholders, in order */
    public function select(string $sql, array $params = []): array;          // list of assoc rows
    public function execute(string $sql, array $params = []): int;           // affected rows
    public function beginExclusive(): void;                                   // a write transaction that serialises writers
    public function commit(): void;
    public function rollback(): void;                                         // best effort, never throws
}
```

Rules every executor follows (the contract suite checks them):
- **Errors throw.** A failed statement raises `Db\SqlException` (a `RuntimeException`); nothing returns `false`.
- **Placeholders are `?` only.** Values are bound, never interpolated, and `null` binds as SQL NULL.
- **No numeric casts.** Fetched values may come back as strings or ints; the handler casts every numeric column itself when it maps a row. Hosts then agree whatever their driver returns.

The implementations:

| executor | where | `table()` | transactions |
|---|---|---|---|
| `Db\PdoExecutor` | core (wraps `Connection`) | bare names (`file_metadata`), as core's migrations create them | `Connection::beginExclusive()`: `BEGIN IMMEDIATE` on SQLite |
| `Laravel\LaravelSqlExecutor` | Laravel | the connection's table prefix + `fluxfiles_<name>` (refused unless it is a plain identifier) | the connection's own `beginTransaction()`, so a call inside the app's `DB::transaction()` becomes a savepoint instead of throwing; `BEGIN IMMEDIATE` semantics on SQLite are not available there (the deferred behaviour of today) |
| `WpdbExecutor` | WordPress plugin | `$wpdb->prefix . 'fluxfiles_' . <name>` (per blog on multisite) | `START TRANSACTION` / `COMMIT` / `ROLLBACK` through `$wpdb->query()` |

`Connection` remains the PDO factory for core and for the tools that need raw PDO: the migrations, export/import, the S3 repairer and the rate limiter. `DbMetadataHandler` no longer references it.

### WordPress: `WpdbExecutor`

This is the one place where dynamic SQL meets `$wpdb`. It reverses part of the 2026-12-05 change (commit 22c424aa), which made every statement a literal passed straight to `$wpdb->prepare()`. The owner chose this trade on 2026-12-11. The executor keeps the reversal small and visible:

- **One class, one call site.** Every statement runs through a single `run(string $sql, array $params)`. It turns each `?` outside a quoted string into `%s`, or `%d` for an int, or the literal `NULL` for a null. It doubles every other `%` (as `prepare()` requires), then calls `$wpdb->prepare()` with the values and runs the result with `$wpdb->get_results()` or `$wpdb->query()`.
  - Identifiers never pass through placeholders: `table()` builds them from `$wpdb->prefix` and a fixed list of table names (anything else throws), and the dialect quotes them.
  - The SQL text itself comes only from `DbMetadataHandler`'s own string building; no request value reaches it.
- **Errors.** After each statement, if `$wpdb->last_error` is non-empty, it throws `SqlException`. This replaces today's silent failures, and the handler's own try/catch blocks (audit retry, hold scope fallback) behave as they do on core.
- **Plugin Check.** The executor carries one `phpcs:ignore` per `$wpdb` call, naming the sniffs (`WordPress.DB.PreparedSQL.NotPrepared`, `WordPress.DB.DirectDatabaseQuery.DirectQuery`, `WordPress.DB.DirectDatabaseQuery.NoCaching`), with the reason in plain words: the SQL is built by the plugin's own code, every value is a `%s`/`%d` placeholder, and the result is passed to `prepare()`. No other file gains an ignore. The release check stays: Plugin Check 0/0 (also with experimental checks) on the exact zip before any `wordpress-v` tag.
- **The zip.**
  - `DbMetadataHandler`, `Dialect`, `MysqlDialect` and `PrefixMatch` ship again. None of them opens a connection.
  - `Connection`, `PgsqlDialect`, `SqliteDialect` and the PDO tooling stay out (WordPress is MySQL/MariaDB only).
  - `build-wordpress.sh` and `check-wp-dist.php` change to match; `check-wp-dist.php` additionally fails if `new \PDO` or `PDO::` appears anywhere in the zip.

### Per-host settings the handler takes

- **S3 breadcrumb** (`object_uuid`, HEAD + CopyObject on the first save of an S3 object). It exists for `S3MetadataRepairer`, which only core ships. The constructor takes it as a flag:
  - core reads `FLUXFILES_DB_S3_BREADCRUMB` (default on, as today);
  - Laravel and WordPress pass off, so their S3 disks do no extra requests.

  Turning it on for the adapters is a later decision, together with a repair command for them.
- **Byte-exact path comparison.** Core relies on the binary collation of `path`. WordPress's schema adds that collation only when the site has a charset (`FluxFilesDbSchema`, `{$bin}`), and wraps comparisons in `CAST(... AS BINARY)` for the case it does not. `PrefixMatch` gains a dialect hook so the WordPress executor's dialect (a `MysqlDialect` subclass) keeps the CAST. The other hosts keep plain comparisons.

## Behaviour decisions

The rule is "core's behaviour wins". Each case below says what changes for which host.

| area | after the change | changes for |
|---|---|---|
| hidden names in search / folder search | filtered (`HiddenNames::matches`), guard keys excluded | Laravel, WordPress: hidden entries no longer appear |
| upserts | one atomic statement per dialect | Laravel: no unique-key error on a race |
| insert-or-ignore | per row, ignoring only the unique-key conflict | Laravel: no bind-limit overflow, NOT NULL is enforced on SQLite |
| SQL errors | throw | WordPress: failures surface (logged by callers) instead of being lost; a failed rename rolls back |
| NULLs | stored as NULL (timestamps, `content_hash`) | WordPress |
| numeric columns | ints on every host | WordPress (were strings) |
| chained audit on SQLite | serialised (`BEGIN IMMEDIATE`) on core; Laravel keeps a deferred transaction (see the executor table) | none |
| `existingAuditContentHashes` | one `IN (...)` query per 500 hashes, each hash once | WordPress (was one query per hash, duplicates repeated); core/Laravel (chunked) |
| `getBulk` | 500 keys per query | WordPress (was a fixed 128-slot list) |
| S3 breadcrumb | as today (core on, adapters off) | none |
| JSON key order in trash/holds | whatever the column type keeps (MySQL `JSON` reorders) | none: the column types do not change |

`purgeAuditBefore` does not archive before deleting on any host, and returns `archives_deleted => 0`. That is unchanged here; it belongs to the audit-export module's archive work, not to this refactor.

## Schema fixes found along the way

These do not move data and ship with the host's own PR:

- **Laravel migration `2026_09_01`** runs two raw statements without the connection's table prefix: the path index and the `utf8mb4_bin` MODIFY. Both fail on a prefixed connection. The MODIFY also drops `NOT NULL` from `path`, and both check `mysql` only, not `mariadb`. A new migration repairs installs that are already migrated; the old one is fixed for fresh installs.
- **WordPress `FluxFilesDbSchema`**: `trash.is_dir` and `legal_holds.is_dir` stay nullable. Core's handler always writes 0 or 1, so the difference is not observable, and dbDelta does not reliably change a column's nullability. *(Dropped while building.)*

## Stages (one PR each)

1. **Core seam.** Add `SqlExecutor`, `SqlException`, `PdoExecutor`, move `DbMetadataHandler` onto the executor and add the explicit numeric casts. Extract the SQLite unit tests into a host-neutral contract suite (`tests/support/db-metadata-contract.php`) and run it on core over SQLite, MySQL and PostgreSQL. No behaviour change on core.
   *As built:*
   - `DbMetadataHandler` takes `SqlExecutor|Connection`; a `Connection` is wrapped in a `PdoExecutor`, so no caller changed.
   - `PdoExecutor` keeps the last 32 prepared statements per PDO object, so the loops still prepare once.
   - `tests/support/db-metadata-contract.php` has the 41 host-neutral tests moved out of the SQLite suite plus 10 new ones: int typing, LIKE metacharacters, byte-exact prefixes, hidden names, NULL directory times, audit import and dedupe over 600 hashes, the audit window, the chain, holds, trash.
   - On PostgreSQL the contract found a bug that predates this work: `CHAR(64)` pads the chain start's `''` to 64 spaces, so the first audit entry of every disk failed to verify. `MetadataRowLogic` now trims the two hashes on read.
2. **Laravel.**
   - Add `LaravelSqlExecutor`. `LaravelDbMetadataHandler` becomes a thin subclass of core's handler, kept for its constructor signature and class name, which the controller, the notify command and the migration command use.
   - Fix the migrations.
   - The Laravel test runs the contract suite against the real migrations on SQLite (Capsule), plus a prefixed connection.
   - Release order: core tag first, then the Laravel floor bump; `check-adapter-core-floor.sh` enforces it.
   *As built:*
   - `LaravelDbMetadataHandler` is now a subclass of core's handler, 26 lines long (it was 813), run through `LaravelSqlExecutor`. The executor uses the connection's own `select`/`affectingStatement`/transaction methods and the table names `getTablePrefix() . 'fluxfiles_' . <name>`. It accepts the `mysql`, `mariadb`, `pgsql` and `sqlite` drivers and refuses any other.
   - The Laravel DB test runs the contract on the schema the shipped migrations create, on SQLite plain and prefixed, and on MySQL and PostgreSQL in the `db-mysql` / `db-postgres` CI jobs. In PostgreSQL the tables get their own schema, because index names there are per schema and core's suite shares the database.
   - `2026_09_01` is fixed:
     - it adds the table prefix to its raw statements;
     - it handles `mariadb`;
     - its `path` stays NOT NULL.

     With the old file, a prefixed connection fails the migration run.
   - `2026_12_11_000000_repair_fluxfiles_path_columns` repairs existing MySQL/MariaDB installs. A MySQL test breaks an install the old way and checks that the repair, run twice, restores it.
3. **WordPress.**
   - Add `WpdbExecutor`. `FluxFilesDbMetadataHandler` becomes a thin subclass, and its old SQL is deleted.
   - Change the build and check-wp-dist, and fix the schema.
   - The env-gated MySQL test runs the contract suite on the real `FluxFilesDbSchema` through a `$wpdb` stand-in that behaves like `$wpdb`: real `prepare()` placeholder rules, `last_error`, no exceptions. CI already runs that job against MySQL.
   - Before the PR merges: Plugin Check 0/0 on the built zip, and activation on an old-DB site. The next `wordpress-v` release carries it.

### As built (WordPress)

- **Handler and executor.** `FluxFilesDbMetadataHandler` is a 26-line subclass of core's handler, run through `FluxFilesWpdbExecutor`. The old literal-SQL handler (1054 lines) is gone. `FluxFilesWpdbDialect` (a `MysqlDialect` that implements core's new `BinaryCompareDialect`) keeps the `CAST(... AS BINARY)` prefix comparisons.
- **Translation.** `FluxFilesWpdbExecutor::translate()` turns `?` into `%d`/`%s`, or the keyword `NULL` for a null. It does this only outside quoted strings and doubles every other `%`. It refuses a count mismatch or an unterminated quote.
- **Annotations.** There are four `phpcs:ignore` lines, one per `$wpdb` call site, each with its reason.
- **Errors.** A non-empty `$wpdb->last_error` throws `SqlException`.
- **The zip.**
  - `DbMetadataHandler`, `Dialect`, `MysqlDialect`, `PrefixMatch` and `BinaryCompareDialect` now ship.
  - `Connection`, `PdoExecutor`, `PgsqlDialect` and `SqliteDialect` do not.
  - `check-wp-dist.php` now refuses any `PDO`-named class or constant in shipped code. It uses a token scan, so comments do not count, and the selftest has three new planted violations.
  - To keep `PdoExecutor` out of the handler, core gained `Connection::executor()` (core-v1.11.0).
- **Tests.**
  - The WordPress smoke tests the executor: translation, NULL, `%` in values, and that a failed statement throws and a failed rename rolls back.
  - The MySQL test builds the real `FluxFilesDbSchema::install()` schema through a `$wpdb` shim that returns false and sets `last_error` like `$wpdb`, and runs the contract.
  - `tests/real-wp/db-contract.sh` runs the contract inside a real WordPress: official images, the release zip, `wp eval-file`. It passed 54/54 on MariaDB 11 and MySQL 8. CI runs it on MySQL 8 in the `wp-dist-guard` job.
  - Plugin Check on the built zip: see the PR.
- **Floor.** The plugin's `fluxfiles/fluxfiles` floor is now `^1.11.0`. That also retired its old path-only route parity test.

## Risks

| risk | mitigation |
|---|---|
| A WordPress.org reviewer objects to SQL built outside the call site | One executor class, honest annotations, every value through `prepare()`, identifiers from a fixed list; Plugin Check 0/0 before release. If a review asks for literals again, the WordPress executor is the only file to revisit, and the handler is unaffected |
| `$wpdb` placeholder rules (`%` escaping, no NULL) mangle a value | The translation lives in one function with its own unit test (quotes, `%` in SQL and in values, NULL, ints, `?` inside a string literal); the contract suite runs LIKE patterns containing `%`, `_` and `\` through it |
| Errors that used to be silent on WordPress now throw into callers | Core's callers already handle throws from core and Laravel; the WordPress smoke and the MySQL contract run cover the paths; audit writes keep swallowing after one retry, as on core |
| The Laravel table prefix is applied twice or not at all | The executor adds `getTablePrefix()` once; a contract run on a prefixed connection |
| A subtle SQL difference on MySQL vs SQLite | The contract suite runs on SQLite (every host), MySQL (core and WordPress jobs) and PostgreSQL (core job) |

## Tests

- `tests/support/db-metadata-contract.php`: one host-neutral suite. It takes a factory that returns a fresh handler and a schema-reset callback, and covers:
  - every interface method;
  - `copyIndexEntry`, `getBulk` over 1200 keys, `existingAuditContentHashes` and `insertDirectoriesPreservingTimestamp` (no host tests these today);
  - LIKE metacharacters in paths;
  - byte-exact prefixes;
  - hidden names;
  - the audit chain;
  - holds with and without `placed_by_scope`;
  - NULL round-trips;
  - integer typing.
- Runs:
  - core SQLite (unit loop);
  - core MySQL and PostgreSQL (the `db-mysql` and `db-postgres` jobs);
  - Laravel SQLite with real migrations, unprefixed and prefixed;
  - WordPress MySQL on the real schema (the WordPress DB job).
- `WpdbExecutor` translation unit test (no database).
- The BYOB isolation scenario keeps running on all three.
- The source scan in `test-db-byob-isolation.php` that requires `rowDisk` first in each handler shrinks to core's handler.
