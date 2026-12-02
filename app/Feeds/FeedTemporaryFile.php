<?php

namespace App\Feeds;

use RuntimeException;

/** Process locks distinguish active feed copies from files abandoned by a stopped worker. */
final class FeedTemporaryFile
{
    /** @param resource $handle */
    private function __construct(public readonly string $path, private mixed $handle) {}

    public static function create(string $directory): self
    {
        if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))
            || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) || is_link($directory)) {
            throw new RuntimeException('Cannot create the private feed scratch directory.');
        }
        $directory = realpath($directory);
        if ($directory === false || is_link($directory.'/.allocation.lock')) {
            throw new RuntimeException('Invalid private feed scratch directory.');
        }
        $lockStat = @lstat($directory.'/.allocation.lock');
        if ($lockStat !== false && (($lockStat['mode'] & 0170000) !== 0100000 || $lockStat['nlink'] !== 1)) {
            throw new RuntimeException('Invalid private feed scratch directory.');
        }
        $allocation = fopen($directory.'/.allocation.lock', 'c+b');
        if (! is_resource($allocation)) {
            throw new RuntimeException('Cannot open the feed allocation lock.');
        }
        if (! self::ownsPath($directory.'/.allocation.lock', $allocation)) {
            fclose($allocation);
            throw new RuntimeException('Invalid private feed scratch directory.');
        }
        $path = null;
        $handle = null;
        try {
            $deadline = hrtime(true) + 2_000_000_000;
            while (! flock($allocation, LOCK_EX | LOCK_NB, $blocked)) {
                if (! $blocked || hrtime(true) >= $deadline) {
                    throw new RuntimeException('Cannot lock feed scratch allocation within its time budget.');
                }
                usleep(10000);
            }
            $scanned = 0;
            foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
                if (++$scanned > 1000 || hrtime(true) > $deadline) {
                    throw new RuntimeException('Feed scratch cleanup needs review before another copy is created.');
                }
                $candidate = $entry->getPathname();
                if (! preg_match('/\A\.part-[A-Za-z0-9]+\z/D', basename($candidate)) || is_link($candidate) || ! is_file($candidate)) {
                    continue;
                }
                $old = @fopen($candidate, 'r+b');
                if (! is_resource($old)) {
                    clearstatcache(true, $candidate);
                    if (! file_exists($candidate)) {
                        continue;
                    }
                    throw new RuntimeException('Cannot inspect an abandoned feed copy.');
                }
                try {
                    if (! self::ownsPath($candidate, $old)) {
                        continue;
                    }
                    if (! flock($old, LOCK_EX | LOCK_NB, $blocked)) {
                        if ($blocked) {
                            continue;
                        }
                        throw new RuntimeException('Cannot check feed scratch ownership.');
                    }
                    if (self::ownsPath($candidate, $old) && ! unlink($candidate)) {
                        throw new RuntimeException('Cannot reclaim an abandoned feed copy.');
                    }
                } finally {
                    fclose($old);
                }
            }
            $path = $directory.'/.part-'.bin2hex(random_bytes(16));
            $handle = fopen($path, 'x+b');
            if (! is_resource($handle) || ! self::ownsPath($path, $handle)
                || ! chmod($path, 0600) || ! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Cannot own the temporary feed copy.');
            }

            return new self($path, $handle);
        } catch (\Throwable $error) {
            if (is_resource($handle)) {
                try {
                    if (is_string($path) && self::ownsPath($path, $handle)) {
                        unlink($path);
                    }
                } finally {
                    fclose($handle);
                }
            }
            throw $error;
        } finally {
            flock($allocation, LOCK_UN);
            fclose($allocation);
        }
    }

    public function close(): void
    {
        if (! is_resource($this->handle)) {
            return;
        }
        try {
            if (self::ownsPath($this->path, $this->handle) && ! unlink($this->path)) {
                throw new RuntimeException('Cannot remove the finished feed copy.');
            }
        } finally {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /** @param resource $handle */
    private static function ownsPath(string $path, mixed $handle): bool
    {
        clearstatcache(true, $path);
        $named = @lstat($path);
        $opened = fstat($handle);

        return $named !== false && $opened !== false && ($named['mode'] & 0170000) === 0100000
            && $named['ino'] === $opened['ino'] && $named['dev'] === $opened['dev'] && $named['nlink'] === 1;
    }
}
