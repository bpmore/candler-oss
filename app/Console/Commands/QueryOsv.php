<?php

namespace App\Console\Commands;

use App\Jobs\QueryOsvPackages;
use Illuminate\Console\Command;

class QueryOsv extends Command
{
    protected $signature = 'candler:query-osv {ecosystem : Packagist or npm} {package} {version} {--refresh : Bypass the 24-hour query cache}';
    protected $description = 'Queue one exact package/version query; full results are cached locally';

    public function handle(): int
    {
        if (!in_array($this->argument('ecosystem'), ['Packagist', 'npm'], true)) {
            $this->error('OSV is used only for Packagist and npm.');

            return self::FAILURE;
        }
        QueryOsvPackages::dispatch([[
            'ecosystem' => $this->argument('ecosystem'), 'name' => $this->argument('package'), 'version' => $this->argument('version'),
        ]], (bool) $this->option('refresh'));
        $this->info('OSV query queued on feeds. Results will be in osv_queries and advisories.');

        return self::SUCCESS;
    }
}
