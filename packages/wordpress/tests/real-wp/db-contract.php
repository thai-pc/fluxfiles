<?php

/**
 * The DB metadata contract (core's tests/support/db-metadata-contract.php) inside a real
 * WordPress: the real $wpdb, the real dbDelta() schema, the plugin as the release zip ships
 * it. Run by db-contract.sh through `wp eval-file`; prints PASS/FAIL lines and exits
 * non-zero on a failure.
 */

if (!class_exists('FluxFilesDbMetadataHandler')) {
    fwrite(STDERR, "the FluxFiles plugin is not active\n");
    exit(2);
}
global $wpdb;
if (!FluxFilesDbSchema::install()) {
    fwrite(STDERR, 'FluxFilesDbSchema::install() failed: ' . get_option('fluxfiles_db_error') . "\n");
    exit(2);
}
foreach (FluxFilesDbSchema::tableNames() as $table) {
    $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
}

$root = sys_get_temp_dir() . '/fx_contract_' . getmypid();
@mkdir($root, 0775, true);
$dm = new \FluxFiles\DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/fx']]);

require '/fx-support/db-metadata-contract.php';
$tests = fx_db_contract_tests(new FluxFilesDbMetadataHandler($dm), 'local', $dm, $root);

$tests['real $wpdb: a failing statement throws SqlException instead of returning false'] = function () {
    try {
        (new FluxFilesWpdbExecutor())->select('SELECT * FROM fluxfiles_no_such_table WHERE a = ?', ['x']);
        throw new \RuntimeException('no exception');
    } catch (\FluxFiles\Db\SqlException $e) {
        fxc_ok(str_contains($e->getMessage(), 'fluxfiles_no_such_table'), 'the database error is in the message: ' . $e->getMessage());
    }
};
$tests['real $wpdb: % and quotes in values survive prepare() and the placeholder escape'] = function () use ($dm) {
    $h = new FluxFilesDbMetadataHandler($dm);
    $h->save('pct', "50% off/it's.txt", ['title' => "100% \"real\" 'quotes' \\ back"]);
    $row = $h->get('pct', "50% off/it's.txt");
    fxc_eq("100% \"real\" 'quotes' \\ back", $row['title'] ?? null, 'title');
    fxc_eq(["50% off/it's.txt"], array_column($h->search('pct', '100% "real"'), 'file_key'), 'search with % and quotes');
};
$tests['real $wpdb: the schema is binary on disk/owner/path (case-sensitive owners and paths)'] = function () use ($dm) {
    $h = new FluxFilesDbMetadataHandler($dm);
    $h->save('casew', 'Docs/a.txt', ['title' => 'x', 'uploaded_by' => 'Alice']);
    $h->save('casew', 'docs/a.txt', ['title' => 'y', 'uploaded_by' => 'alice']);
    fxc_eq(['Alice', 'alice'], [$h->get('casew', 'Docs/a.txt')['uploaded_by'] ?? null, $h->get('casew', 'docs/a.txt')['uploaded_by'] ?? null], 'two rows');
    fxc_eq(1, $h->deleteChildren('casew', 'Docs'), 'one row under Docs/');
};

$passed = 0;
$failed = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "  PASS {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  FAIL {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}
exec('rm -rf ' . escapeshellarg($root));
echo "\nreal WordPress ({$wpdb->db_server_info()}): {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
