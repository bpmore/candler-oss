<?php

namespace App\Feeds;

use App\Events\KevCatalogChanged;
use App\Events\WordPressAdvisoriesChanged;
use App\Jobs\ContinueCloudWork;
use App\Mail\FeedRateLimited;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use App\Models\KevEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Input staging never changes the currently published complete catalog. */
class CloudFeedProgress
{
    public static function handles(string $source): bool
    {
        return ($source === 'wordfence' && CatalogReadContext::writerFenced()) || (bool) config('cloud-trial.durable_work') || (Schema::hasTable('cloud_feed_heads')
            && DB::table('cloud_feed_heads')->join('cloud_work_items', 'cloud_work_items.id', '=', 'cloud_feed_heads.cloud_work_item_id')
                ->where('source', $source)->whereNotIn('state', ['done', 'failed', 'superseded'])->exists());
    }

    public static function publishedSnapshot(string $path): ?array
    {
        $root = rtrim(config('candler.feeds_path'), '/').'/';
        $source = match ($path) {
            $root.'wordfence-production.json' => 'wordfence',
            $root.'cisa-kev.json' => 'kev',
            default => null,
        };
        if ($source === null || ! Schema::hasTable('cloud_feed_heads')) {
            return null;
        }
        $id = DB::table('cloud_feed_heads')->where('source', $source)->value('published_work_item_id');
        $work = $id ? CloudWorkItem::findOrFail($id) : null;

        return $work?->progress;
    }

    public static function batchSize(): int
    {
        $value = config('cloud-trial.durable_batch_records', 1000);
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,3}\z/D', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1 || $value > 1000) {
            throw new RuntimeException('Durable feed batch must be an integer from one to one thousand.');
        }

        return $value;
    }

    public function start(string $source, bool $refresh, bool $force): FeedSync
    {
        (new FeedCache)->path($source);
        self::batchSize();
        CloudWorkItem::requireDatabaseQueue();
        if (! app()->runningUnitTests() && (! config('candler.persist_feeds')
            || config('filesystems.disks.'.config('filesystems.default').'.driver') !== 's3')) {
            throw new RuntimeException('Durable feed staging requires persistent private object storage.');
        }

        return DB::transaction(function () use ($source, $refresh, $force): FeedSync {
            DB::table('cloud_feed_heads')->upsert([['source' => $source]], ['source'], ['source']);
            $head = DB::table('cloud_feed_heads')->where('source', $source)->lockForUpdate()->first();
            $active = $head->cloud_work_item_id ? CloudWorkItem::find($head->cloud_work_item_id) : null;
            $sync = FeedSync::create(['source' => $source, 'mode' => $refresh ? 'download' : 'cache',
                'status' => 'running', 'started_at' => now()]);
            if ($active && ! in_array($active->state, ['done', 'failed', 'superseded'], true)) {
                $sync->update(['status' => 'refused', 'finished_at' => now(),
                    'error' => 'Another durable sync for this source is active or needs review.']);

                return $sync;
            }
            $work = CloudWorkItem::create(['kind' => 'feed', 'identity' => hash('sha256', 'feed:'.$source.':'.$sync->id),
                'payload' => compact('source', 'refresh', 'force') + ['sync_id' => $sync->id], 'progress' => []]);
            DB::table('cloud_feed_heads')->where('source', $source)->update(['cloud_work_item_id' => $work->id]);
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $sync;
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        FeedDiskUsage::record('step-'.$work->phase, $work->id);
        $payload = $work->payload;
        $sync = FeedSync::findOrFail($payload['sync_id']);
        if ($work->phase === 'start') {
            $cache = new FeedCache;
            try {
                $path = $cache->obtain($payload['source'], $sync, $payload['refresh'], $payload['force'],
                    function () use ($work, $token, $sync): void {
                        $work->owned($token, function (CloudWorkItem $current) use ($sync): void {
                            $current->update(['state' => 'requested']);
                            $sync->update(['request_started_at' => now()]);
                        });
                    }, function (string $path) use ($work, $token): string {
                        $this->snapshot($work, $token, $path);

                        return 'durable-snapshot-received';
                    });
                if ($work->phase === 'start') {
                    $this->snapshot($work, $token, $path);
                }
                if (config('candler.persist_feeds') && is_file($path)) {
                    unlink($path);
                }
            } catch (FeedRefused $error) {
                $work->finish($token, 'failed', function () use ($sync, $error): void {
                    $sync->update(['status' => $error->rateLimited ? 'rate_limited' : 'refused', 'finished_at' => now(),
                        'retry_after' => $error->retryAt, 'error' => $error->getMessage()]);
                    if ($error->rateLimited && config('candler.operator_email')) {
                        Mail::to(config('candler.operator_email'))->queue(new FeedRateLimited(
                            $sync->source, $error->retryAt->format('Y-m-d H:i:s')));
                    }
                });
            } catch (Throwable $error) {
                $work->refresh();
                if ($work->state === 'requested') {
                    $work->finish($token, 'unknown', function () use ($sync): void {
                        $sync->update(['status' => 'failed', 'finished_at' => now(),
                            'error' => 'Feed request outcome needs review. No automatic repeat request was made.']);
                    });
                } else {
                    throw $error;
                }
            }

            return;
        }
        if ($work->phase === 'publish' && $work->payload['source'] === 'wordfence') {
            $this->publish($work, $token, $sync);

            return;
        }
        $temporary = $this->restore($work);
        FeedDiskUsage::record('restored-'.$work->phase, $work->id);
        $path = $temporary->path;
        try {
            match ($work->phase) {
                'staging' => $this->stage($work, $token, $path),
                'publish' => $this->publish($work, $token, $sync),
                'cache' => $this->publishCache($work, $token, $path),
                default => throw new RuntimeException('Unknown durable feed phase.'),
            };
        } finally {
            $temporary->close();
            FeedDiskUsage::record('closed-'.$work->phase, $work->id);
        }
    }

    private function snapshot(CloudWorkItem $work, string $token, string $path): void
    {
        FeedDiskUsage::record('downloaded', $work->id);
        $hash = hash_file('sha256', $path);
        $size = filesize($path);
        $modified = filemtime($path);
        if (! is_string($hash) || $size === false || $modified === false) {
            throw new RuntimeException('Cannot inspect the durable feed response.');
        }
        DurableFeedCache::checkSize($size);
        $key = 'cloud-work/feeds/'.$work->id.'/'.$hash;
        $stream = fopen($path, 'rb');
        try {
            if (! is_resource($stream) || ! Storage::disk()->put($key, $stream)) {
                throw new RuntimeException('Cannot persist the durable feed response.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $work->advance($token, 'staging', ['blob' => $key, 'sha256' => $hash, 'bytes' => $size,
            'modified' => $modified, 'cursor' => 0]);
        FeedDiskUsage::record('snapshot-saved', $work->id);
    }

    private function restore(CloudWorkItem $work): FeedTemporaryFile
    {
        $progress = $work->progress;
        DurableFeedCache::checkSize($progress['bytes']);
        $temporary = FeedTemporaryFile::create(rtrim(config('candler.feeds_path'), '/').'/.temporary');
        $path = $temporary->path;
        $input = $output = null;
        try {
            $input = Storage::disk()->readStream($progress['blob']);
            FeedDiskUsage::record('restore-input-open', $work->id);
            $output = fopen($path, 'wb');
            // Pre-sizing prevents speculative filesystem allocation beyond the Cloud disk budget.
            if (! is_resource($input) || ! is_resource($output)
                || ! ftruncate($output, $progress['bytes']) || fseek($output, 0) !== 0
                || $this->copySnapshot($input, $output, $progress['bytes'] + 1, $work->id) !== $progress['bytes']) {
                throw new RuntimeException('Incomplete durable feed snapshot.');
            }
            fclose($output);
            $output = null;
            if (hash_file('sha256', $path) !== $progress['sha256'] || ! touch($path, $progress['modified'])) {
                throw new RuntimeException('Durable feed snapshot failed its checksum.');
            }

            return $temporary;
        } catch (Throwable $error) {
            $temporary->close();
            throw $error;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    /** @param resource $input
     *  @param resource $output
     */
    private function copySnapshot(mixed $input, mixed $output, int $limit, int $workId): int|false
    {
        if (! config('candler.feed_disk_diagnostics', false)) {
            return stream_copy_to_stream($input, $output, $limit);
        }
        $copied = 0;
        do {
            $length = min(64 * 1024 * 1024, $limit - $copied);
            $chunk = stream_copy_to_stream($input, $output, $length);
            if ($chunk === false) {
                return false;
            }
            $copied += $chunk;
            fflush($output);
            FeedDiskUsage::record('restore-copied-'.$copied, $workId);
        } while ($chunk === $length && $copied < $limit);

        return $copied;
    }

    private function stage(CloudWorkItem $work, string $token, string $path): void
    {
        $source = $work->payload['source'];
        if ($source === 'wordfence') {
            (new CloudWordfenceDelta)->stageFeed($work, $token, $path);

            return;
        }
        $records = (new KevImporter)->rows($path, $work->payload['sync_id']);
        $cursor = $work->progress['cursor'];
        $limit = self::batchSize();
        $batch = [];
        $position = 0;
        $finished = true;
        foreach ($records as $record) {
            if ($position++ < $cursor) {
                continue;
            }
            if (count($batch) >= $limit) {
                $finished = false;
                break;
            }
            $batch[] = ['cloud_work_item_id' => $work->id, 'position' => $position - 1,
                'record_key' => $record['cve_id'],
                'record' => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
        }
        if ($finished && $cursor + count($batch) === 0) {
            throw new RuntimeException('Empty feed snapshot cannot replace the complete catalog.');
        }
        $progress = $work->progress;
        $progress['cursor'] = $cursor + count($batch);
        $work->advance($token, $finished ? 'publish' : 'staging', $progress, function () use ($batch): void {
            if ($batch !== []) {
                DB::table('cloud_feed_records')->insert($batch);
            }
        });
    }

    private function publish(CloudWorkItem $work, string $token, FeedSync $sync): void
    {
        $source = $work->payload['source'];
        $progress = $work->progress;
        if ($source === 'wordfence') {
            if (! ($progress['wordfence_typed'] ?? false)) {
                $work->advance($token, 'staging', $progress);

                return;
            }
            app(CloudWordfenceCatalog::class)->turn($work, $token, 'full', gmdate('Y-m-d H:i:s', $progress['modified']), function () use ($work, $sync, $progress): void {
                $head = DB::table('cloud_feed_heads')->where('source', 'wordfence')->lockForUpdate()->first();
                if ((int) $head->cloud_work_item_id !== $work->id) {
                    throw new RuntimeException('A newer feed owns publication.');
                }
                DB::table('cloud_feed_heads')->where('source', 'wordfence')->update(['published_work_item_id' => $work->id]);
                $sync->update(['status' => 'success', 'records' => $progress['cursor'], 'finished_at' => now(), 'data_as_of' => gmdate('Y-m-d H:i:s', $progress['modified'])]);
                event(new WordPressAdvisoriesChanged($sync->id, true));
            }, 'cache');

            return;
        }
        $work->advance($token, 'cache', $progress, function () use ($work, $sync, $source, $progress): void {
            $head = DB::table('cloud_feed_heads')->where('source', $source)->lockForUpdate()->first();
            if ((int) $head->cloud_work_item_id !== $work->id) {
                throw new RuntimeException('A newer feed generation owns publication.');
            }
            $query = DB::table('cloud_feed_records')->where('cloud_work_item_id', $work->id);
            if ($query->count() !== $progress['cursor'] || $progress['cursor'] < 1) {
                throw new RuntimeException('Feed staging is incomplete.');
            }
            $before = KevEntry::pluck('cve_id')->all();
            $query->orderBy('id')->chunkById(100, function ($rows): void {
                $records = $rows->map(fn ($row) => json_decode($row->record, true, 512, JSON_THROW_ON_ERROR))->all();
                DB::table('kev_entries')->upsert($records, ['cve_id'], ['date_added', 'due_date', 'known_ransomware_use', 'last_seen_sync_id']);
            });
            KevEntry::where('last_seen_sync_id', '!=', $sync->id)->delete();
            $after = DB::table('cloud_feed_records')->where('cloud_work_item_id', $work->id)->pluck('record_key')->all();
            event(new KevCatalogChanged($sync->id, array_values(array_diff($after, $before)), array_values(array_diff($before, $after)), true));
            DB::table('cloud_feed_heads')->where('source', $source)->update(['published_work_item_id' => $work->id]);
            $sync->update(['status' => 'success', 'records' => $progress['cursor'], 'finished_at' => now(),
                'data_as_of' => gmdate('Y-m-d H:i:s', $progress['modified'])]);
        });
    }

    private function publishCache(CloudWorkItem $work, string $token, string $path): void
    {
        DurableFeedCache::publish($path, (new FeedCache)->path($work->payload['source']));
        $work->finish($token);
    }
}
