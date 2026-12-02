<?php

namespace App\Jobs;

use App\Feeds\SyncFeeds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncCisaKev implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1800;
    public int $uniqueFor = 2100;

    public bool $cloudDurable = false;

    public function __construct(public bool $refresh = false, public bool $force = false)
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('feeds');
    }

    public function handle(SyncFeeds $feeds): void
    {
        if ($this->cloudDurable ?? false) {
            (new \App\Feeds\CloudFeedProgress)->start('kev', $this->refresh, $this->force);

            return;
        }
        $feeds->run('kev', $this->refresh, $this->force);
    }
}
