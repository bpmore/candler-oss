<?php

namespace App\Feeds;

use App\Models\FeedSync;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FeedCache
{
    public function path(string $source): string
    {
        $name = match ($source) {
            'wordfence' => 'wordfence-production.json',
            'kev' => 'cisa-kev.json',
            default => throw new RuntimeException('Unknown feed source.'),
        };

        return config('candler.feeds_path').'/'.$name;
    }

    public function modifiedAt(string $source): ?int
    {
        $path = $this->path($source);
        $metadata = DurableFeedCache::metadata($path);
        if ($metadata !== null) {
            return $metadata['modified'];
        }
        clearstatcache(true, $path);

        return is_file($path) ? filemtime($path) : null;
    }

    public function nextDownloadAt(string $source): CarbonImmutable
    {
        $modified = $this->modifiedAt($source);
        $next = $modified !== null ? CarbonImmutable::createFromTimestamp($modified, 'UTC')->addDay() : CarbonImmutable::createFromTimestamp(0, 'UTC');
        $success = FeedSync::where('source', $source)->where('mode', 'download')->where('status', 'success')->max('finished_at');
        if ($success) {
            $next = $next->max(CarbonImmutable::parse($success, 'UTC')->addDay());
        }
        $blocked = FeedSync::where('source', $source)->where('mode', 'download')->where('status', 'rate_limited')->max('retry_after');
        if ($blocked) {
            $next = $next->max(CarbonImmutable::parse($blocked, 'UTC'));
        }

        return $next;
    }

    public function obtain(string $source, FeedSync $sync, bool $refresh, bool $force, ?\Closure $beforeRequest = null, ?\Closure $received = null): string
    {
        $path = $this->path($source);
        if (!$refresh) {
            DurableFeedCache::restore($path);
        }
        clearstatcache(true, $path);
        if (!$refresh && is_file($path)) {
            $sync->update(['mode' => 'cache']);

            return $path;
        }
        $sync->update(['mode' => 'download']);
        $blocked = FeedSync::where('source', $source)->where('mode', 'download')->where('status', 'rate_limited')
            ->where('retry_after', '>', now())->orderByDesc('retry_after')->first();
        if ($blocked) {
            throw new FeedRefused('HTTP 429 cooldown is active; no request was sent.', $blocked->retry_after);
        }
        $next = $this->nextDownloadAt($source);
        if (!$force && $next->isFuture()) {
            throw new FeedRefused('Full download refused: the last successful download or cache is less than 24 hours old.', $next);
        }
        $key = config('candler.wordfence_api_key');
        if ($source === 'wordfence' && (!is_string($key) || trim($key) === '' || strpbrk($key, "\r\n") !== false)) {
            throw new RuntimeException('WORDFENCE_API_KEY is missing or invalid.');
        }
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create feed cache directory.');
        }
        $temporary = FeedTemporaryFile::create(dirname($path).'/.temporary');
        $temp = $temporary->path;
        $output = null;
        try {
            $output = fopen($temp, 'r+b');
            // Keep the pre-sized resource open; a filename sink would truncate it again.
            $maximum = config('candler.persist_feeds') ? config('candler.max_feed_bytes', 201326592) : null;
            if (!is_resource($output) || ($maximum !== null && !ftruncate($output, $maximum))) {
                throw new RuntimeException('Cannot prepare the bounded feed download.');
            }
            $counter = FeedWriteFilter::attach($output, $maximum);
            $request = Http::acceptJson()->connectTimeout(15)->timeout(300)->withOptions(['sink' => $output, 'allow_redirects' => false,
                'progress' => static function (float $total, float $downloaded) use ($temp): void {
                    clearstatcache(true, $temp);
                    DurableFeedCache::checkSize((int) max($total, $downloaded, filesize($temp)));
                }]);
            if ($source === 'wordfence') {
                $request = $request->withToken($key);
            }
            try {
                if ($beforeRequest !== null) {
                    $beforeRequest();
                } else {
                    $sync->update(['request_started_at' => now()]);
                }
                $response = $request->get($source === 'wordfence'
                    ? 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production'
                    : 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json');
            } catch (\Illuminate\Http\Client\ConnectionException) {
                throw new RuntimeException('Feed server could not be reached. No retry was made; a local cache may be supplied.');
            }
            if ($response->status() === 429) {
                throw new FeedRefused('HTTP 429: download stopped immediately; no retry for 24 hours.', CarbonImmutable::now('UTC')->addDay(), true);
            }
            if ($response->status() !== 200) {
                throw new RuntimeException('Feed download failed with HTTP '.$response->status().'; no retry was made.');
            }
            if (!fflush($output) || !ftruncate($output, $counter->bytes)) {
                throw new RuntimeException('Cannot finish the bounded feed download.');
            }
            $response->toPsrResponse()->getBody()->close();
            if (is_resource($output)) {
                fclose($output);
            }
            $output = null;
            clearstatcache(true, $temp);
            if (!hash_equals(hash_final($counter->hash), hash_file('sha256', $temp))) {
                throw new RuntimeException('Feed download does not match the received body.');
            }
            DurableFeedCache::checkSize(filesize($temp));
            if ($received !== null) {
                return $received($temp, $path);
            }
            if ($source === 'wordfence') {
                $importer = new WordfenceImporter;
                foreach ((new CachedFeeds)->wordfenceRecords($temp) as $record) {
                    $importer->normalize($record);
                }
            } else {
                (new KevImporter)->rows($temp, $sync->id);
            }
            DurableFeedCache::publish($temp, $path);
            if (!rename($temp, $path)) {
                throw new RuntimeException('Cannot publish validated feed cache.');
            }
            clearstatcache(true, $path);

            return $path;
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            $temporary->close();
        }
    }
}
