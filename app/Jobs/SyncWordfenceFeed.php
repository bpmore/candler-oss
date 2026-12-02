<?php

namespace App\Jobs;

use App\Feeds\CatalogReadContext;
use App\Feeds\CloudFeedProgress;
use App\Feeds\SyncFeeds;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncWordfenceFeed implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 2100;

    public bool $cloudDurable = false;

    public function __construct(public bool $refresh = false, public bool $force = false)
    {
        if (config('cloud-trial.durable_work') || CatalogReadContext::writerFenced()) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('feeds');
    }

    public function handle(SyncFeeds $feeds): void
    {
        if (($this->cloudDurable ?? false) || CatalogReadContext::writerFenced()) {
            (new CloudFeedProgress)->start('wordfence', $this->refresh, $this->force);

            return;
        }
        $feeds->run('wordfence', $this->refresh, $this->force);
    }
}
