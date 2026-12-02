<?php

namespace App\Feeds;

use App\Events\KevCatalogChanged;
use App\Events\WordPressAdvisoriesChanged;
use App\Mail\FeedRateLimited;
use App\Models\FeedSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class SyncFeeds
{
    public function run(string $source, bool $refresh = false, bool $force = false): FeedSync
    {
        if (CloudFeedProgress::handles($source)) {
            return (new CloudFeedProgress)->start($source, $refresh, $force);
        }
        $cache = new FeedCache;
        $cache->path($source);
        $sync = FeedSync::create(['source' => $source, 'mode' => $refresh ? 'download' : 'cache', 'status' => 'running', 'started_at' => now()]);
        $lock = Cache::lock('candler:feed:'.$source, 1800);
        $locked = false;
        try {
            $locked = $lock->get();
            if (!$locked) {
                throw new FeedRefused('Another sync for this source is already running.');
            }
            $path = $cache->obtain($source, $sync, $refresh, $force);
            if ($source === 'wordfence') {
                $count = (new WordfenceImporter)->import($path, $sync);
            } else {
                $change = (new KevImporter)->import($path, $sync);
                $count = $change['count'];
            }
            $sync->update([
                'status' => 'success', 'records' => $count, 'finished_at' => now(),
                'data_as_of' => gmdate('Y-m-d H:i:s', filemtime($path)),
            ]);
            if ($source === 'wordfence') {
                event(new WordPressAdvisoriesChanged($sync->id));
            } else {
                event(new KevCatalogChanged($sync->id, $change['added'], $change['removed']));
            }
        } catch (FeedRefused $error) {
            $sync->update([
                'status' => $error->rateLimited ? 'rate_limited' : 'refused', 'finished_at' => now(),
                'error' => $error->getMessage(), 'retry_after' => $error->retryAt,
            ]);
            if ($error->rateLimited && config('candler.operator_email')) {
                Mail::to(config('candler.operator_email'))->queue(new FeedRateLimited($source, $error->retryAt->format('Y-m-d H:i:s')));
            }
        } catch (\Throwable $error) {
            $message = $this->safeError($error);
            $sync->update(['status' => 'failed', 'finished_at' => now(), 'error' => $message]);
            throw new \RuntimeException($message);
        } finally {
            if ($locked) {
                $lock->release();
            }
        }

        return $sync->refresh();
    }

    public function safeError(\Throwable $error): string
    {
        if ($error instanceof \Illuminate\Database\QueryException) {
            return 'Database import failed; the previous complete data was retained.';
        }
        $record = new \Monolog\LogRecord(new \DateTimeImmutable, 'feed', \Monolog\Level::Error, $error->getMessage());

        return (new \App\Logging\RedactSecrets([
            config('candler.wordfence_api_key'), config('candler.wordfence_webhook_secret'), config('app.key'),
        ]))($record)->message;
    }
}
