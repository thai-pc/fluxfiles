<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// A lock needs a real file handle held across the request; WP_Filesystem has no flock().
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

use FluxFiles\TempDir;

/**
 * Held while an upload looks for a free name and then writes it. Without it two
 * same-named uploads in flight both saw the name free, both wrote it, and one file
 * was lost while both senders were told it had arrived.
 *
 * One lock per folder and base name (`a.txt` and `a (2).txt` share it), so uploads
 * of different files stay parallel. The lock lives on the application server: it
 * covers any disk driver on one server, not several servers writing one bucket.
 * Released by release(), or when the object goes out of scope.
 */
final class NameLock
{
    /** @var array<string,int> lock file => holders in this process, so a nested write cannot deadlock on itself */
    private static array $held = [];

    /** @var resource|null */
    private $handle = null;

    private ?string $file = null;

    /** @param array<string,mixed> $disk the disk's config; only what locates the storage is read */
    public static function acquire(array $disk, string $scopedKey): self
    {
        $lock = new self();
        $dir = TempDir::lockDir('name-locks');
        if ($dir === null) {
            return $lock; // no place for locks: behave as before
        }
        $slash = strrpos($scopedKey, '/');
        $folder = $slash === false ? '' : substr($scopedKey, 0, $slash);
        $name = $slash === false ? $scopedKey : substr($scopedKey, $slash + 1);
        $stem = preg_replace('/(?: \([0-9a-f]+\))+(?=(\.[^.]*)?$)/', '', $name) ?? $name;
        $identity = implode("\0", array_map(
            static fn (string $k): string => (string) ($disk[$k] ?? ''),
            ['driver', 'root', 'endpoint', 'bucket', 'host', 'port']
        ));
        // 256 files at most: two unrelated names sharing one only wait for each other.
        $file = $dir . '/' . substr(sha1($identity . "\0" . $folder . "\0" . mb_strtolower($stem)), 0, 2) . '.lock';
        if (isset(self::$held[$file])) {
            self::$held[$file]++;
            $lock->file = $file;
            return $lock;
        }
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return $lock;
        }
        flock($handle, LOCK_EX);
        self::$held[$file] = 1;
        $lock->handle = $handle;
        $lock->file = $file;
        return $lock;
    }

    public function release(): void
    {
        if ($this->file === null) {
            return;
        }
        if (--self::$held[$this->file] <= 0) {
            unset(self::$held[$this->file]);
        }
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
        $this->file = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
