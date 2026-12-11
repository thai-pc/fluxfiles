<?php

/**
 * Shared scenario: a DB metadata handler keys BYOB rows by storage location, so two
 * tokens that give one disk name to different buckets never share rows. Run by the
 * core (SQLite), Laravel (SQLite) and WordPress (MySQL) handler tests.
 *
 *   $make(array $byob): MetadataRepositoryInterface — a handler for one request whose
 *       DiskManager has an operator disk `local` plus these BYOB disks;
 *   $storedDisks(): list<string> — every distinct `disk` value in any metadata table.
 *
 * @return array<string, callable(): void> test name => body (throws on failure)
 */

declare(strict_types=1);

function fx_byob_bucket(string $name): array
{
    return ['driver' => 's3', 'bucket' => $name, 'region' => 'us-east-1', 'endpoint' => 'https://s3.example.test',
        'key' => 'AKIA' . $name, 'secret' => 'secret-' . $name];
}

function fx_byob_check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function fx_byob_eq($expected, $actual, string $msg): void
{
    fx_byob_check($expected === $actual, $msg . ': expected ' . json_encode($expected) . ' got ' . json_encode($actual));
}

/** Exercise every write path of a handler on one disk. */
function fx_byob_populate($h, string $disk, string $tag): void
{
    $h->save($disk, 'docs/photo.jpg', ['title' => "secret {$tag}", 'uploaded_by' => "owner-{$tag}", 'size' => 10]);
    $h->indexFile($disk, 'docs/other.txt', ['size' => 3, 'uploaded_by' => "owner-{$tag}"]);
    $h->saveHash($disk, 'docs/photo.jpg', str_repeat($tag === 'A' ? 'a' : 'b', 64));
    $h->trackParents($disk, 'docs/deep/file.txt');
    $h->addTrash($disk, "trash-{$tag}", ['original_key' => "gone-{$tag}.txt", 'disk' => $disk, 'basename' => "gone-{$tag}.txt",
        'size' => 1, 'deleted_at' => 1, 'deleted_by' => "owner-{$tag}"]);
    $h->addHold($disk, "hold-{$tag}", ['path' => 'docs/photo.jpg', 'placed_by' => 'admin', 'placed_at' => 1]);
    $h->audit($disk, 'upload', ['user_id' => "owner-{$tag}", 'file_key' => 'docs/photo.jpg']);
}

function fx_byob_isolation_tests(callable $make, callable $storedDisks): array
{
    $_ENV['FLUXFILES_DB_S3_BREADCRUMB'] = 'false'; // no S3 calls: these buckets don't exist
    $a = $make(['tenant' => fx_byob_bucket('bucket-a')]);
    $b = $make(['tenant' => fx_byob_bucket('bucket-b')]);
    fx_byob_populate($a, 'tenant', 'A');

    return [
        'BYOB: same disk name, different bucket: B sees none of A\'s metadata or index' => function () use ($b) {
            fx_byob_eq(null, $b->get('tenant', 'docs/photo.jpg'), 'get');
            fx_byob_eq([], array_filter($b->getBulk('tenant', ['docs/photo.jpg', 'docs/other.txt'])), 'getBulk');
            fx_byob_eq([], $b->search('tenant', 'secret'), 'search');
            fx_byob_eq([], $b->searchFolders('tenant', 'deep'), 'searchFolders');
            fx_byob_eq(null, $b->findByHash('tenant', str_repeat('a', 64)), 'findByHash');
            fx_byob_eq([], $b->dirsCreated('tenant'), 'dirsCreated');
        },
        'BYOB: … nor A\'s trash, legal holds or audit log' => function () use ($b) {
            fx_byob_eq([], $b->allTrash('tenant'), 'allTrash');
            fx_byob_eq(null, $b->getTrash('tenant', 'trash-A'), 'getTrash');
            fx_byob_eq([], $b->allHolds('tenant'), 'allHolds');
            fx_byob_eq(0, $b->countActiveHolds('tenant'), 'countActiveHolds');
            fx_byob_eq(null, $b->holdBlocking('tenant', 'docs/photo.jpg'), 'A\'s hold blocks B\'s file');
            fx_byob_eq([], $b->readAudit('tenant'), 'readAudit');
        },
        'BYOB: B\'s writes land in its own rows; A\'s are untouched' => function () use ($a, $b) {
            fx_byob_populate($b, 'tenant', 'B');
            fx_byob_eq('secret A', $a->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'A keeps its title');
            fx_byob_eq('secret B', $b->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'B has its own');
            fx_byob_eq(['trash-A'], array_map('strval', array_keys($a->allTrash('tenant'))), 'A trash');
            fx_byob_eq(1, count($a->readAudit('tenant')), 'A audit');
            $b->deleteChildren('tenant', 'docs');
            $b->deleteDirPrefix('tenant', 'docs');
            fx_byob_eq('secret A', $a->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'B deleting its tree removed A\'s row');
        },
        'BYOB: the same bucket under another name, or with rotated credentials, shares the rows' => function () use ($make) {
            fx_byob_eq('secret A', $make(['renamed' => fx_byob_bucket('bucket-a')])->get('renamed', 'docs/photo.jpg')['title'] ?? null, 'renamed');
            $rotated = fx_byob_bucket('bucket-a');
            $rotated['secret'] = 'rotated';
            fx_byob_eq('secret A', $make(['tenant' => $rotated])->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'rotated secret');
        },
        'BYOB: no row under the bare name; keys are byob:<40 hex> and fit the column' => function () use ($storedDisks) {
            $disks = $storedDisks();
            fx_byob_check(!in_array('tenant', $disks, true), 'a row keyed by the bare name "tenant"');
            foreach ($disks as $d) {
                fx_byob_check($d === 'local' || preg_match('/^byob:[0-9a-f]{40}$/', (string) $d) === 1, "unexpected disk key {$d}");
            }
        },
        'BYOB: callers see their own disk name in trash, hold and audit entries' => function () use ($a) {
            fx_byob_eq('tenant', $a->getTrash('tenant', 'trash-A')['disk'] ?? null, 'trash');
            fx_byob_eq('tenant', $a->getHold('tenant', 'hold-A')['disk'] ?? null, 'hold');
            fx_byob_eq('tenant', $a->readAudit('tenant')[0]['disk'] ?? null, 'audit');
        },
        'BYOB: an operator disk keeps its name; copyIndexEntry converts both sides' => function () use ($a, $storedDisks) {
            $a->save('local', 'x.txt', ['title' => 'op']);
            fx_byob_check(in_array('local', $storedDisks(), true), 'operator rows are keyed by name');
            $a->copyIndexEntry('tenant', 'docs/photo.jpg', 'local', 'copied.jpg');
            fx_byob_eq('secret A', $a->get('local', 'copied.jpg')['title'] ?? null, 'BYOB → operator');
            $a->copyIndexEntry('local', 'x.txt', 'tenant', 'from-local.txt');
            fx_byob_eq('op', $a->get('tenant', 'from-local.txt')['title'] ?? null, 'operator → BYOB');
            fx_byob_check(!in_array('tenant', $storedDisks(), true), 'a bare-name row after the copies');
        },
    ];
}
