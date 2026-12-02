<?php

namespace App\Feeds;

use Illuminate\Support\Facades\Log;
use Throwable;

final class FeedDiskUsage
{
    public static function record(string $phase, ?int $workId = null): void
    {
        if (! config('candler.feed_disk_diagnostics', false)) {
            return;
        }
        try {
            $channel = config('logging.channels.stderr');
            $channel['level'] = 'info';
            Log::build($channel)->info('Candler feed disk usage', [
                'phase' => $phase, 'work_id' => $workId, 'pid' => getmypid(),
                'hostname' => gethostname(), 'usage' => self::snapshot(),
            ]);
        } catch (Throwable) {
            // Diagnostics must never change feed processing or hide its original error.
        }
    }

    public static function snapshot(): array
    {
        $deadline = hrtime(true) + 250_000_000;
        $entries = 0;
        $directories = [];
        foreach (array_unique([config('candler.feeds_path').'/.temporary', storage_path(), sys_get_temp_dir(), '/var/log', '/var/cache']) as $path) {
            $row = ['exists' => is_dir($path), 'files' => 0, 'bytes' => 0, 'allocated' => 0, 'complete' => true];
            if ($row['exists']) {
                try {
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
                    $iterator->setMaxDepth(4);
                    foreach ($iterator as $file) {
                        if (++$entries > 3000 || hrtime(true) > $deadline) {
                            $row['complete'] = false;
                            break;
                        }
                        $stat = @lstat($file->getPathname());
                        if ($stat === false) {
                            $row['complete'] = false;
                        } elseif (($stat['mode'] & 0170000) === 0100000) {
                            $row['files']++;
                            $row['bytes'] += $stat['size'];
                            $row['allocated'] += ($stat['blocks'] ?? 0) * 512;
                        } elseif (($stat['mode'] & 0170000) === 0040000 && $iterator->getDepth() >= 4) {
                            $row['complete'] = false;
                        }
                    }
                } catch (Throwable) {
                    $row['complete'] = false;
                }
            }
            $directories[$path] = $row;
        }
        $handles = [];
        $seen = [];
        foreach (get_resources('stream') as $stream) {
            $stat = @fstat($stream);
            if (! is_array($stat) || ($stat['mode'] & 0170000) !== 0100000) {
                continue;
            }
            $identity = $stat['dev'].':'.$stat['ino'];
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $handles[] = ['bytes' => $stat['size'], 'allocated' => ($stat['blocks'] ?? 0) * 512, 'links' => $stat['nlink']];
        }
        usort($handles, fn ($a, $b) => $b['bytes'] <=> $a['bytes']);

        return ['directories' => $directories, 'regular_open_files' => count($handles),
            'largest_open_files' => array_slice($handles, 0, 12), 'open_files_truncated' => count($handles) > 12,
            'memory_bytes' => memory_get_usage(true), 'peak_memory_bytes' => memory_get_peak_usage(true)];
    }
}
