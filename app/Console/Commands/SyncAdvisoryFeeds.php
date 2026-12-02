<?php

namespace App\Console\Commands;

use App\Jobs\SyncCisaKev;
use App\Jobs\SyncWordfenceFeed;
use Illuminate\Console\Command;

class SyncAdvisoryFeeds extends Command
{
    protected $signature = 'candler:sync-feeds {source=all : all, wordfence, or kev} {--refresh : Request a new full download} {--force : Bypass the 24-hour success limit, but never a 429 cooldown}';
    protected $description = 'Queue advisory imports; existing disk caches are reused unless --refresh is supplied';

    public function handle(): int
    {
        $source = $this->argument('source');
        if (!in_array($source, ['all', 'wordfence', 'kev'], true) || ($this->option('force') && !$this->option('refresh'))) {
            $this->error('Choose all, wordfence, or kev. --force requires --refresh.');

            return self::FAILURE;
        }
        if ($source !== 'kev') {
            SyncWordfenceFeed::dispatch((bool) $this->option('refresh'), (bool) $this->option('force'));
        }
        if ($source !== 'wordfence') {
            SyncCisaKev::dispatch((bool) $this->option('refresh'), (bool) $this->option('force'));
        }
        $this->info('Feed jobs queued on feeds. Run a worker with --queue=feeds,default.');

        return self::SUCCESS;
    }
}
