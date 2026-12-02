<?php

namespace App\Feeds;

use App\Jobs\ProcessWordfenceWebhook;
use App\Jobs\SyncCisaKev;
use App\Jobs\SyncWordfenceFeed;
use App\Models\FeedSync;
use App\Models\WordfenceWebhook;
use Carbon\CarbonImmutable;

class FeedScheduler
{
    public function dispatchDue(): void
    {
        FeedSync::where('status', 'running')->where('started_at', '<', now()->subMinutes(35))
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'Worker did not finish within the feed job window.']);
        $cache = new FeedCache;
        foreach (['wordfence', 'kev'] as $source) {
            $last = FeedSync::where('source', $source)->whereIn('mode', ['cache', 'download'])
                ->where('status', 'success')->orderByDesc('id')->first();
            $modified = $cache->modifiedAt($source);
            $next = $cache->nextDownloadAt($source);
            $needsImport = $modified !== null && (!$last || $modified > ($last->data_as_of?->getTimestamp() ?? 0));
            $lastAttempt = FeedSync::where('source', $source)->where('mode', 'download')->max('request_started_at');
            if ($lastAttempt) {
                $next = $next->max(CarbonImmutable::parse($lastAttempt, 'UTC')->addDay());
            }
            if ($needsImport || !$next->isFuture()) {
                $refresh = !$needsImport;
                if ($source === 'wordfence') {
                    SyncWordfenceFeed::dispatch($refresh);
                } else {
                    SyncCisaKev::dispatch($refresh);
                }
            }
        }
        // Recover a receipt if queue dispatch failed or a busy source lock deferred it.
        WordfenceWebhook::where('status', 'pending')->where('received_at', '<', now()->subMinute())
            ->select('id')->orderBy('id')->chunkById(100, function ($receipts) {
                foreach ($receipts as $receipt) {
                    ProcessWordfenceWebhook::dispatch($receipt->id);
                }
            });
    }
}
