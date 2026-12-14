<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Cache of local directory listings for the legal-hold stored-spelling check
 * (Files\AccessPolicy): reading a large folder once per item made bulk
 * operations quadratic. One instance per DiskManager, never static.
 *
 * A cached name is not trusted on its own. Every lookup stats the folder and the
 * entry again and accepts the cached answer only when the folder is the same one
 * and either
 *  - the entry's ctime is older than a filesystem time seen before the folder was
 *    read (where a rename or a new entry sets ctime, it still has that name), or
 *  - the folder's ctime has not moved since it was read, and was already older
 *    than such a time then.
 * Anything else reads the folder again, so changes by other requests, processes
 * or raw module writes are seen too. Filesystem times are only compared with each
 * other, never with the PHP clock. Removals made through this process's disk
 * adapter drop the name as well (forget()), for mounts that keep ctime on rename.
 * Windows reports the creation time as ctime, so nothing is cached there.
 *
 * HFS+, exFAT and FAT32 keep a file's ctime on rename, and PHP cannot cheaply
 * tell which filesystem a folder is on. There, a rename that does not go through
 * the disk adapter (another process, a raw rename()) can leave a cached spelling
 * in use until this instance goes away. The same holds for a filesystem clock
 * stepped backwards or skewed between network servers. Only the stored-spelling
 * answer is affected: holds are matched by path and dev:ino without this cache.
 *
 * @internal
 */
final class DirListings
{
    private const MAX_DIRS = 64;
    /** About 120 bytes a name. A single larger folder is still kept, alone. */
    private const MAX_NAMES = 100000;

    /** @var array<string,array{id:string,ctime:int,clock:int,names:array<string|int,true>}> */
    private array $dirs = [];

    /** @var array<int,int> device => latest ctime seen on it */
    private array $clock = [];

    public function __construct(private int $maxNames = self::MAX_NAMES)
    {
    }

    /**
     * Is $name stored in $dir under exactly this spelling? Null when the folder
     * cannot be read.
     *
     * @param array<string|int,int> $entry lstat() of "$dir/$name"
     */
    public function contains(string $dir, string $name, array $entry): ?bool
    {
        clearstatcache(true, $dir);
        $stat = @stat($dir);
        if ($stat === false) {
            return null;
        }
        $dev = $stat['dev'];
        $id = $dev . ':' . $stat['ino'];
        $sameDevice = $entry['dev'] === $dev;
        // Seen before any listing read below: whatever changes later is not older.
        $clock = max($this->clock[$dev] ?? 0, $stat['ctime'], $sameDevice ? $entry['ctime'] : 0);
        $this->clock[$dev] = $clock;

        $hit = $this->dirs[$dir] ?? null;
        if ($hit !== null && $hit['id'] === $id && isset($hit['names'][$name])
            && (($sameDevice && $entry['ctime'] < $hit['clock'])
                || ($stat['ctime'] === $hit['ctime'] && $hit['ctime'] < $hit['clock']))) {
            return true;
        }

        unset($this->dirs[$dir]);
        $entries = @scandir($dir);
        if ($entries === false) {
            return null;
        }
        // inode 0: the folder's identity cannot be checked later.
        if (PHP_OS_FAMILY !== 'Windows' && $stat['ino'] > 0) {
            $cached = 0;
            foreach ($this->dirs as $listing) {
                $cached += count($listing['names']);
            }
            if (count($this->dirs) >= self::MAX_DIRS || $cached + count($entries) > $this->maxNames) {
                $this->dirs = [];
            }
            $this->dirs[$dir] = ['id' => $id, 'ctime' => $stat['ctime'], 'clock' => $clock, 'names' => array_fill_keys($entries, true)];
            return isset($this->dirs[$dir]['names'][$name]);
        }
        return in_array($name, $entries, true);
    }

    /** $path was removed or moved away. */
    public function forget(string $path): void
    {
        $slash = (int) strrpos($path, '/');
        $dir = substr($path, 0, $slash);
        $name = substr($path, $slash + 1);
        if (isset($this->dirs[$dir]['names'][$name])) {
            unset($this->dirs[$dir]['names'][$name]);
        } else {
            unset($this->dirs[$dir]); // removed under a spelling that is not the listed one
        }
        foreach (array_keys($this->dirs) as $cached) {
            if ($cached === $path || strpos((string) $cached, $path . '/') === 0) {
                unset($this->dirs[$cached]);
            }
        }
    }
}
