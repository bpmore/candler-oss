<?php

namespace App\Feeds;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class DurableFeedCache
{
    public static function publish(string $source, string $destination): void
    {
        if (!config('candler.persist_feeds', false)) {
            return;
        }
        $manifest = self::manifestPath($destination);
        $hash = hash_file('sha256', $source);
        $size = filesize($source);
        $modified = filemtime($source);
        if (!is_string($hash) || $size === false || $modified === false) {
            throw new RuntimeException('Cannot inspect feed cache for durable storage.');
        }
        self::checkSize($size);
        $blob = 'feeds/blobs/'.$hash;
        $stream = fopen($source, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open feed cache for durable storage.');
        }
        $disk = Storage::disk();
        try {
            if (!$disk->put($blob, $stream)) {
                throw new RuntimeException('Cannot persist feed cache.');
            }
        } finally {
            fclose($stream);
        }
        // The pointer changes only after its complete immutable blob is saved.
        // Original file dates preserve provider cooldown and freshness decisions.
        if (!$disk->put($manifest, json_encode(['sha256' => $hash, 'bytes' => $size, 'modified' => $modified], JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Cannot publish durable feed cache metadata.');
        }
    }

    /** @return array{sha256: string, bytes: int, modified: int, blob?: string}|null */
    public static function metadata(string $path): ?array
    {
        if (!config('candler.persist_feeds', false)) {
            return null;
        }
        $manifest = self::manifestPath($path);
        $disk = Storage::disk();
        $data = CloudFeedProgress::publishedSnapshot($path);
        if ($data === null) {
            if (!$disk->exists($manifest)) {
                return null;
            }
            $data = json_decode($disk->get($manifest), true, 512, JSON_THROW_ON_ERROR);
        }
        if (!is_array($data) || !is_string($data['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['sha256'])
            || !is_int($data['bytes'] ?? null) || $data['bytes'] < 0 || $data['bytes'] >= PHP_INT_MAX
            || !is_int($data['modified'] ?? null) || $data['modified'] < 0) {
            throw new RuntimeException('Invalid durable feed cache metadata.');
        }
        self::checkSize($data['bytes']);

        return $data;
    }

    public static function checkSize(int $bytes): void
    {
        if (config('candler.persist_feeds', false) && $bytes > config('candler.max_feed_bytes', 201326592)) {
            throw new RuntimeException('Feed exceeds the temporary disk budget.');
        }
    }

    public static function restore(string $path): void
    {
        $data = self::metadata($path);
        if ($data === null) {
            return;
        }
        $disk = Storage::disk();
        clearstatcache(true, $path);
        if (is_file($path) && filesize($path) === $data['bytes'] && hash_file('sha256', $path) === $data['sha256']) {
            if (!touch($path, $data['modified'])) {
                throw new RuntimeException('Cannot restore feed cache timestamp.');
            }
            return;
        }
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create feed cache directory.');
        }
        $temporary = FeedTemporaryFile::create(dirname($path).'/.temporary');
        $temp = $temporary->path;
        $input = $output = null;
        try {
            $input = $disk->readStream($data['blob'] ?? 'feeds/blobs/'.$data['sha256']);
            $output = fopen($temp, 'wb');
            if (!is_resource($input) || !is_resource($output)
                || !ftruncate($output, $data['bytes']) || fseek($output, 0) !== 0
                || stream_copy_to_stream($input, $output, $data['bytes'] + 1) !== $data['bytes']) {
                throw new RuntimeException('Incomplete durable feed cache.');
            }
            fclose($output);
            $output = null;
            if (hash_file('sha256', $temp) !== $data['sha256']) {
                throw new RuntimeException('Durable feed cache content does not match its metadata.');
            }
            if (!touch($temp, $data['modified']) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot restore durable feed cache.');
            }
            clearstatcache(true, $path);
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            $temporary->close();
        }
    }

    private static function manifestPath(string $path): string
    {
        $root = rtrim(config('candler.feeds_path'), '/').'/';
        if (!str_starts_with($path, $root)) {
            throw new RuntimeException('Feed cache path is outside the configured directory.');
        }
        $relative = substr($path, strlen($root));
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
            || array_intersect(explode('/', $relative), ['', '.', '..']) !== []) {
            throw new RuntimeException('Invalid feed cache path.');
        }

        return 'feeds/manifests/'.$relative.'.json';
    }
}
