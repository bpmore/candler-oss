<?php

namespace App\Jobs;

use App\Feeds\OsvClient;
use App\Feeds\SyncFeeds;
use App\Models\FeedSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QueryOsvPackages implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1800;

    public ?string $cloudOperationId = null;

    public function __construct(public array $queries, public bool $refresh = false)
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudOperationId = (string) \Illuminate\Support\Str::uuid();
            $this->timeout = 25;
        }
        $this->onQueue('feeds');
    }

    public function handle(OsvClient $client): void
    {
        if (($this->cloudOperationId ?? null) !== null || config('cloud-trial.durable_work')) {
            (new \App\Feeds\CloudOsvProgress)->start($this->queries, $this->refresh, null, $this->cloudOperationId);

            return;
        }
        $sync = FeedSync::create(['source' => 'osv', 'mode' => 'query', 'status' => 'running', 'started_at' => now()]);
        try {
            $results = $client->queryBatch($this->queries, $this->refresh);
            $sync->update([
                'status' => 'success', 'finished_at' => now(), 'records' => count($results),
                'data_as_of' => $results === [] ? now() : min(array_column($results, 'checked_at')),
            ]);
        } catch (\Throwable $error) {
            $message = (new SyncFeeds)->safeError($error);
            $sync->update(['status' => 'failed', 'finished_at' => now(), 'error' => $message]);
            throw new \RuntimeException($message);
        }
    }
}
