<?php

declare(strict_types=1);

/*
 * FluxFiles core performance baseline: seed data, mint tokens, time the API, report static payload.
 * Driven by scripts/perf/run.sh; every mode can also be run on its own (see README.md).
 *
 *   php bench.php seed     --dir=<abs dir>                 seed one tenant prefix
 *   php bench.php index    [--out=setup.json]              index the local disk (one index batch)
 *   php bench.php dbimport [--out=setup.json]              JSON index -> DB (one transaction)
 *   php bench.php token    --prefix=<p>                    print a JWT (secret from PERF_SECRET)
 *   php bench.php api      --base=<url> --prefix=<p> --dir=<abs prefix dir> --url-base=<disk url> --backend=json|db
 *                          [--runs=30] [--warmup=3] --out=<file.json>
 *   php bench.php payload  --out=<file.json> [--ui=<ui.json>]
 *
 * Only CLI. Never reads the checkout's .env: the secret arrives through PERF_SECRET, and `index` /
 * `dbimport` load only the .env of run.sh's throwaway copy (PERF_CORE), which holds just that secret.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = realpath(__DIR__ . '/../..');
// run.sh points PERF_CORE at its throwaway copy of packages/core; standalone use falls back to the checkout.
$core = (string) (getenv('PERF_CORE') ?: $repo . '/packages/core');
require_once $core . '/vendor/autoload.php';

$mode = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) {
        $opt[$m[1]] = $m[2] ?? '1';
    }
}

function fail(string $msg): never
{
    fwrite(STDERR, "bench: {$msg}\n");
    exit(1);
}

function need(array $opt, string $k): string
{
    if (!isset($opt[$k]) || $opt[$k] === '') {
        fail("--{$k} is required");
    }
    return $opt[$k];
}

// ---------------------------------------------------------------------------------------------
// seed
// ---------------------------------------------------------------------------------------------

/**
 * One tenant prefix:
 *   f1k/   1 000 files (every 25th a 1600x1200 JPEG > 200 KB, so the grid thumbnails go through /img)
 *   f10k/ 10 000 files (every 250th a JPEG)
 *   imgs/  40 JPEGs for the cold /img measurement (each one is transformed once)
 *   up/    upload target
 *   meta/  a few files that get title/alt/tags metadata
 * Text files are 200 B - 4 KB, extensions rotate (txt/md/csv/json/log). Deterministic content.
 */
function seed(string $dir): void
{
    if (is_dir($dir) && (new FilesystemIterator($dir))->valid()) {
        fail("seed dir {$dir} is not empty");
    }
    $t0 = microtime(true);
    @mkdir($dir, 0777, true);
    $jpg = makeJpeg();
    $exts = ['txt', 'md', 'csv', 'json', 'log'];
    $text = static function (int $i) use ($exts): array {
        $ext = $exts[$i % count($exts)];
        $len = 200 + (($i * 7919) % 3900);
        $line = "row {$i} lorem ipsum dolor sit amet consectetur adipiscing elit\n";
        return [$ext, substr(str_repeat($line, intdiv($len, strlen($line)) + 1), 0, $len)];
    };
    foreach ([['f1k', 1000, 25], ['f10k', 10000, 250]] as [$name, $count, $every]) {
        @mkdir("{$dir}/{$name}", 0777, true);
        $w = strlen((string) $count);
        for ($i = 1; $i <= $count; $i++) {
            $base = sprintf('file-%0' . max(5, $w) . 'd', $i);
            if ($i % $every === 0) {
                file_put_contents("{$dir}/{$name}/{$base}.jpg", $jpg);
            } else {
                [$ext, $body] = $text($i);
                file_put_contents("{$dir}/{$name}/{$base}.{$ext}", $body);
            }
        }
    }
    @mkdir("{$dir}/imgs", 0777, true);
    for ($i = 1; $i <= 40; $i++) {
        file_put_contents(sprintf('%s/imgs/img-%02d.jpg', $dir, $i), $jpg);
    }
    @mkdir("{$dir}/up", 0777, true);
    @mkdir("{$dir}/meta", 0777, true);
    for ($i = 1; $i <= 5; $i++) {
        file_put_contents("{$dir}/meta/doc-{$i}.txt", "metadata target {$i}\n");
    }
    echo "seeded {$dir}\n";
    recordSetup($GLOBALS['opt'], 'seed_s', round(microtime(true) - $t0, 2));
}

/** A 1600x1200 noisy JPEG (~0.5-1 MB): realistic decode/resize cost for /img. */
function makeJpeg(): string
{
    if (!function_exists('imagecreatetruecolor')) {
        fail('the gd extension is required to seed images');
    }
    mt_srand(42);
    $tile = imagecreatetruecolor(400, 300);
    for ($y = 0; $y < 300; $y++) {
        for ($x = 0; $x < 400; $x++) {
            imagesetpixel($tile, $x, $y, (mt_rand(0, 255) << 16) | (mt_rand(0, 255) << 8) | mt_rand(0, 255));
        }
    }
    $im = imagecreatetruecolor(1600, 1200);
    for ($ty = 0; $ty < 4; $ty++) {
        for ($tx = 0; $tx < 4; $tx++) {
            imagecopy($im, $tile, $tx * 400, $ty * 300, 0, 0, 400, 300);
        }
    }
    imagefilledrectangle($im, 200, 200, 900, 700, 0x3366cc);
    ob_start();
    imagejpeg($im, null, 90);
    return (string) ob_get_clean();
}

// ---------------------------------------------------------------------------------------------
// index
// ---------------------------------------------------------------------------------------------

/**
 * `bin/fluxfiles index` for the seeded disk, but inside ONE index batch. The CLI as shipped calls
 * indexFile() + trackParents() per file outside a batch, so each file re-reads and rewrites the
 * disk-wide _fluxfiles/index.json (+ .bak): O(n^2), minutes for 11k files. Env comes from run.sh.
 */
function indexDisk(array $opt): void
{
    global $core;
    \FluxFiles\EnvBootstrap::load([$core]);
    $dm = new \FluxFiles\DiskManager(\FluxFiles\DiskConfig::load($core . '/config/disks.php'));
    $meta = new \FluxFiles\StorageMetadataHandler($dm);
    $t = microtime(true);
    $stats = $meta->withIndexBatch('local', fn() => (new \FluxFiles\ExistingFileIndexer($dm, $meta))->index(['disk' => 'local']));
    $s = round(microtime(true) - $t, 2);
    fprintf(STDERR, "indexed %d files, %d folders in %.1fs\n", $stats['files_indexed'], $stats['folders_indexed'], $s);
    recordSetup($opt, 'index_json_s', $s);
}

/**
 * scripts/migrate-json-to-db.php, but inside one transaction: the shipped script upserts row by
 * row in autocommit, i.e. one fsync'd SQLite commit per file (~90 s for 11k rows here).
 */
function dbImport(array $opt): void
{
    global $core;
    \FluxFiles\EnvBootstrap::load([$core]);
    $conn = \FluxFiles\Db\Connection::fromEnv();
    (new \FluxFiles\Db\MigrationRunner($conn))->migrate($core . '/db/migrations');
    $dm = new \FluxFiles\DiskManager(\FluxFiles\DiskConfig::load($core . '/config/disks.php'));
    $migrator = new \FluxFiles\Db\JsonToDbMigrator($dm, new \FluxFiles\StorageMetadataHandler($dm), new \FluxFiles\Db\DbMetadataHandler($conn, $dm));
    $t = microtime(true);
    $conn->pdo()->beginTransaction();
    $r = $migrator->migrate('local');
    $conn->pdo()->commit();
    $s = round(microtime(true) - $t, 2);
    fprintf(STDERR, "imported %d file rows into the DB in %.1fs\n", $r['file_metadata']['insert'] ?? 0, $s);
    recordSetup($opt, 'import_db_s', $s);
}

function recordSetup(array $opt, string $key, $value): void
{
    if (empty($opt['out'])) {
        return;
    }
    $cur = is_file($opt['out']) ? (json_decode((string) file_get_contents($opt['out']), true) ?: []) : [];
    $cur[$key] = $value;
    file_put_contents($opt['out'], json_encode($cur, JSON_PRETTY_PRINT) . "\n");
}

// ---------------------------------------------------------------------------------------------
// token
// ---------------------------------------------------------------------------------------------

function secret(): string
{
    $s = (string) getenv('PERF_SECRET');
    if (strlen($s) < 32) {
        fail('PERF_SECRET (>= 32 bytes) must be set');
    }
    return $s;
}

function token(string $prefix): string
{
    return \FluxFiles\JwtCompat::encode([
        'sub' => 'perf-user',
        'iat' => time(),
        'exp' => time() + 4 * 3600,
        'perms' => ['read', 'write', 'delete'],
        'disks' => ['local'],
        'prefix' => $prefix,
        'max_upload' => 64,
    ], secret());
}

// ---------------------------------------------------------------------------------------------
// api
// ---------------------------------------------------------------------------------------------

final class Client
{
    private $ch;

    public function __construct(private string $base, private string $token)
    {
        $this->ch = curl_init();
    }

    /** @return array{status:int, us:int, bytes:int, body:string, type:string} */
    public function req(string $method, string $path, $body = null, bool $auth = true, array $headers = []): array
    {
        $ch = $this->ch;
        curl_reset($ch);
        $h = $headers;
        if ($auth) {
            $h[] = 'Authorization: Bearer ' . $this->token;
        }
        $h[] = 'Origin: ' . $this->base; // CSRF check is Origin-based
        $h[] = 'Expect:'; // no 100-continue: php -S never answers it and curl would stall 1 s on bodies > 1 MB
        $o = [
            CURLOPT_URL => str_starts_with($path, 'http') ? $path : $this->base . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_ENCODING => '',
            CURLOPT_PROXY => '', // never through a proxy from the caller's environment
        ];
        if (is_array($body) && isset($body['__multipart'])) {
            unset($body['__multipart']);
            $o[CURLOPT_POSTFIELDS] = $body;
        } elseif ($body !== null) {
            $h[] = 'Content-Type: application/json';
            $o[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $o[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $o);
        $raw = curl_exec($ch);
        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'us' => (int) curl_getinfo($ch, CURLINFO_TOTAL_TIME_T),
            'bytes' => (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD_T),
            'body' => (string) $raw,
            'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        ];
    }
}

function stats(array $us, array $bytes): array
{
    sort($us);
    $n = count($us);
    $pct = static fn(float $p): float => $us[max(0, (int) ceil($p * $n) - 1)] / 1000;
    sort($bytes);
    return [
        'n' => $n,
        'p50_ms' => round($pct(0.50), 2),
        'p95_ms' => round($pct(0.95), 2),
        'mean_ms' => round(array_sum($us) / $n / 1000, 2),
        'min_ms' => round($us[0] / 1000, 2),
        'max_ms' => round($us[$n - 1] / 1000, 2),
        'bytes' => $bytes[intdiv(count($bytes), 2)],
    ];
}

/**
 * Run one scenario: $make($i) returns [method, path, body?, auth?, headers?]; $before($i) runs
 * untimed before each request (e.g. dropping a cache). Index $i counts warmup runs too.
 */
function measure(Client $c, string $name, int $warmup, int $runs, callable $make, ?callable $before = null): array
{
    $us = [];
    $bytes = [];
    $type = '';
    $t0 = microtime(true);
    for ($i = 0; $i < $warmup + $runs; $i++) {
        if ($before) {
            $before($i);
        }
        $r = $make($i);
        $res = $c->req($r[0], $r[1], $r[2] ?? null, $r[3] ?? true, $r[4] ?? []);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            fail("{$name}: HTTP {$res['status']} for {$r[1]}: " . substr($res['body'], 0, 300));
        }
        if ($i >= $warmup) {
            $us[] = $res['us'];
            $bytes[] = $res['bytes'];
            $type = $res['type'];
        }
    }
    $s = stats($us, $bytes);
    $s['content_type'] = $type;
    fprintf(STDERR, "  %-22s p50 %8.2f ms  p95 %8.2f ms  (%d B, %.1fs)\n", $name, $s['p50_ms'], $s['p95_ms'], $s['bytes'], microtime(true) - $t0);
    return $s;
}

function api(array $opt): void
{
    $base = rtrim(need($opt, 'base'), '/');
    $prefix = need($opt, 'prefix');
    $dir = need($opt, 'dir');
    $backend = need($opt, 'backend');
    $staticUrl = rtrim(need($opt, 'url-base'), '/') . '/' . $prefix . '/meta/doc-2.txt';
    $runs = max(1, (int) ($opt['runs'] ?? 30));
    $warmup = max(0, (int) ($opt['warmup'] ?? 3));
    $c = new Client($base, token($prefix));
    $json = static fn(array $r): array => json_decode($r['body'], true) ?? [];
    $q = static fn(array $p): string => http_build_query($p, '', '&', PHP_QUERY_RFC3986);
    $listQ = static fn(string $path, array $extra = []): string => '/api/fm/list?' . $q(array_merge([
        'disk' => 'local', 'path' => $path, 'limit' => 200, 'sort' => 'date', 'order' => 'desc', // the UI's default view
        'type' => 'all', 'compact_srcset' => 1,
    ], $extra));

    fprintf(STDERR, "API bench [%s] %s, %d runs + %d warmup\n", $backend, $base, $runs, $warmup);

    // Setup (untimed): metadata to read back, the page-2 cursors, the /img URLs.
    $r = $c->req('PUT', '/api/fm/metadata', ['disk' => 'local', 'key' => 'meta/doc-1.txt',
        'title' => 'Perf doc', 'alt_text' => 'alt', 'caption' => 'caption', 'tags' => ['perf', 'bench']]);
    if ($r['status'] !== 200) {
        fail('metadata PUT failed: ' . $r['status'] . ' ' . substr($r['body'], 0, 200));
    }
    $cursor = [];
    foreach (['f1k', 'f10k'] as $f) {
        $r = $c->req('GET', $listQ($f));
        $cursor[$f] = $json($r)['data']['next_cursor'] ?? null;
        if (!$cursor[$f]) {
            fail("no next_cursor for {$f}: " . substr($r['body'], 0, 300));
        }
    }
    $r = $c->req('GET', $listQ('imgs', ['limit' => 0]));
    $imgs = [];
    foreach (($json($r)['data'] ?? []) as $row) {
        if (!empty($row['img_base'])) {
            $imgs[] = $row['img_base'] . '&width=400';
        }
    }
    if (count($imgs) < $warmup + $runs) {
        fail('need ' . ($warmup + $runs) . ' images with img_base in imgs/, got ' . count($imgs));
    }
    $accept = ['Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8'];
    $usageCache = rtrim($dir, '/') . '/_fluxfiles/usage-v2.json';
    $c->req('GET', '/api/fm/usage?disk=local'); // prime the usage cache

    $tag = bin2hex(random_bytes(3));
    $small = static fn(int $i): string => random_bytes(10 * 1024);
    $big = random_bytes(5 * 1024 * 1024);
    $tmp = tempnam(sys_get_temp_dir(), 'ffperf');
    register_shutdown_function(static function () use ($tmp): void {
        @unlink($tmp); // also when fail() exits mid-run
    });
    $upload = static function (string $name, string $bytes) use ($tmp): array {
        file_put_contents($tmp, $bytes);
        return ['POST', '/api/fm/upload', ['__multipart' => 1, 'disk' => 'local', 'path' => 'up',
            'file' => new CURLFile($tmp, 'application/octet-stream', $name)]];
    };

    $W = $warmup;
    $N = $runs;
    $res = [];
    $res['floor_static_file'] = measure($c, 'floor_static_file', $W, $N, fn() => ['GET', $staticUrl, null, false]);
    $res['floor_public_api'] = measure($c, 'floor_public_api', $W, $N, fn() => ['GET', '/api/fm/lang', null, false]);
    $res['trivial_auth'] = measure($c, 'trivial_auth', $W, $N, fn() => ['GET', '/api/fm/modules/unavailable']);
    foreach (['f1k' => '1k', 'f10k' => '10k'] as $f => $label) {
        $res["list_{$label}_p1"] = measure($c, "list_{$label}_p1", $W, $N, fn() => ['GET', $listQ($f)]);
        $res["list_{$label}_p2"] = measure($c, "list_{$label}_p2", $W, $N, fn() => ['GET', $listQ($f, ['cursor' => $cursor[$f]])]);
        $res["list_{$label}_name"] = measure($c, "list_{$label}_name", $W, $N, fn() => ['GET', $listQ($f, ['sort' => 'name', 'order' => 'asc'])]);
    }
    // The unpaged legacy listing (limit=0) only for 1k: at 10k it is a 5 MB response and ~2 s a call.
    $res['list_1k_all'] = measure($c, 'list_1k_all', $W, $N, fn() => ['GET', $listQ('f1k', ['limit' => 0])]);
    $res['list_tree_dirs'] = measure($c, 'list_tree_dirs', $W, $N, fn() => ['GET', $listQ('', ['dirs_only' => 1])]);
    $res['search_hit'] = measure($c, 'search_hit', $W, $N, fn() => ['GET', '/api/fm/search?' . $q(['disk' => 'local', 'q' => 'file-0042', 'limit' => 200])]);
    $res['search_miss'] = measure($c, 'search_miss', $W, $N, fn() => ['GET', '/api/fm/search?' . $q(['disk' => 'local', 'q' => 'zz-no-such-name', 'limit' => 200])]);
    $res['search_folders'] = measure($c, 'search_folders', $W, $N, fn() => ['GET', '/api/fm/search-folders?' . $q(['disk' => 'local', 'q' => 'f1', 'limit' => 200])]);
    $res['usage_cached'] = measure($c, 'usage_cached', $W, $N, fn() => ['GET', '/api/fm/usage?disk=local']);
    $res['usage_cold'] = measure($c, 'usage_cold', $W, $N, fn() => ['GET', '/api/fm/usage?disk=local'], fn() => @unlink($usageCache));
    $res['metadata_get'] = measure($c, 'metadata_get', $W, $N, fn() => ['GET', '/api/fm/metadata?' . $q(['disk' => 'local', 'key' => 'meta/doc-1.txt'])]);
    $res['meta_stat'] = measure($c, 'meta_stat', $W, $N, fn() => ['GET', '/api/fm/meta?' . $q(['disk' => 'local', 'path' => 'f10k/file-05001.md'])]);
    $res['upload_10kb'] = measure($c, 'upload_10kb', $W, $N, fn($i) => $upload("s-{$tag}-{$i}.txt", $small($i)));
    $res['upload_5mb'] = measure($c, 'upload_5mb', $W, $N, fn($i) => $upload("b-{$tag}-{$i}.txt", substr_replace($big, pack('N', $i) . $tag, 0, 7)));
    $res['img_cold_400'] = measure($c, 'img_cold_400', $W, $N, fn($i) => ['GET', $imgs[$i], null, false, $accept]);
    $res['img_warm_400'] = measure($c, 'img_warm_400', $W, $N, fn() => ['GET', $imgs[0], null, false, $accept]);
    @unlink($tmp);

    $out = ['backend' => $backend, 'runs' => $runs, 'warmup' => $warmup, 'results' => $res];
    file_put_contents(need($opt, 'out'), json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

// ---------------------------------------------------------------------------------------------
// payload (static)
// ---------------------------------------------------------------------------------------------

function payload(array $opt): void
{
    global $core;
    $gz = static fn(string $b): int => strlen(gzencode($b, 6));
    $files = [
        'public/index.html', 'assets/fm.min.js', 'assets/fm.min.css', 'assets/fm.js', 'assets/fm.css',
        'assets/vendor/alpine/alpine.min.js',
    ];
    $out = ['files' => [], 'lines' => []];
    foreach ($files as $f) {
        $b = (string) @file_get_contents("{$core}/{$f}");
        $out['files'][$f] = ['raw' => strlen($b), 'gzip' => $gz($b)];
    }
    foreach (['api/FileManager.php', 'api/index.php', 'assets/fm.js', 'assets/fm.css', 'public/index.html'] as $f) {
        $out['lines'][$f] = count(file("{$core}/{$f}"));
    }
    file_put_contents(need($opt, 'out'), json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

match ($mode) {
    'seed' => seed(need($opt, 'dir')),
    'index' => indexDisk($opt),
    'dbimport' => dbImport($opt),
    'token' => print(token(need($opt, 'prefix'))),
    'api' => api($opt),
    'payload' => payload($opt),
    default => fail('usage: bench.php seed|token|api|payload [--options]'),
};
