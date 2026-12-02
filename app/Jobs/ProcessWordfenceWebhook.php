<?php

namespace App\Jobs;

use App\Events\WordPressAdvisoriesChanged;
use App\Feeds\CatalogReadContext;
use App\Feeds\CloudWordfenceDelta;
use App\Feeds\SyncFeeds;
use App\Feeds\WordfenceImporter;
use App\Models\Advisory;
use App\Models\FeedSync;
use App\Models\WordfenceWebhook;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ProcessWordfenceWebhook implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public bool $cloudDurable = false;

    public ?string $cloudOperationId = null;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 2100;

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public function __construct(public int $receiptId)
    {
        if (config('cloud-trial.durable_work') || CatalogReadContext::writerFenced()) {
            $this->cloudDurable = true;
            $this->cloudOperationId = (string) Str::uuid();
            $this->timeout = 25;
        }
        $this->onQueue('feeds');
    }

    public function handle(WordfenceImporter $importer): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work') || CatalogReadContext::writerFenced()) {
            app(CloudWordfenceDelta::class)->start($this->receiptId, $this->cloudOperationId ?? $this->job?->uuid());

            return;
        }
        $receipt = WordfenceWebhook::findOrFail($this->receiptId);
        if ($receipt->status === 'processed') {
            return;
        }
        $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'webhook', 'status' => 'running', 'started_at' => now()]);
        $lock = Cache::lock('candler:feed:wordfence', 1800);
        if (! $lock->get()) {
            $sync->update(['status' => 'refused', 'finished_at' => now(), 'error' => 'Another Wordfence sync is running; receipt remains pending.']);

            return;
        }
        try {
            if (CatalogReadContext::writerFenced()) {
                throw new RuntimeException('Wordfence writer changed; use durable receipt recovery.');
            }
            $receipt->refresh();
            if ($receipt->status === 'processed') {
                $sync->update(['status' => 'success', 'finished_at' => now(), 'records' => 0, 'data_as_of' => $receipt->received_at]);

                return;
            }
            $changes = $receipt->payload['vulnerabilities'];
            if (array_diff(array_keys($changes), ['created', 'replaced', 'deleted']) !== []) {
                throw new RuntimeException('Unknown Wordfence webhook change type.');
            }
            foreach (['created', 'replaced', 'deleted'] as $field) {
                if (! is_array($changes[$field] ?? []) || ! array_is_list($changes[$field] ?? [])) {
                    throw new RuntimeException('Wordfence webhook changes must be lists.');
                }
            }
            $records = array_merge($changes['created'] ?? [], $changes['replaced'] ?? []);
            $seen = [];
            foreach ($records as $record) {
                if (! is_array($record)) {
                    throw new RuntimeException('Invalid Wordfence webhook record.');
                }
                $importer->normalize($record);
                if (isset($seen[$record['id']])) {
                    throw new RuntimeException('Duplicate or contradictory Wordfence webhook ID.');
                }
                $seen[$record['id']] = true;
            }
            foreach ($changes['deleted'] ?? [] as $id) {
                if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9:_.-]+$/D', $id) || isset($seen[$id])) {
                    throw new RuntimeException('Invalid or contradictory Wordfence deletion ID.');
                }
                $seen[$id] = true;
            }
            DB::transaction(function () use ($records, $changes, $importer, $receipt, $sync) {
                foreach (array_chunk($records, 100) as $batch) {
                    $importer->batch($batch, $sync->id, $receipt->received_at->format('Y-m-d H:i:s.u'), true);
                }
                foreach ($changes['deleted'] ?? [] as $id) {
                    $advisory = Advisory::firstOrNew(['source' => 'wordfence', 'source_id' => $id]);
                    if (! $advisory->exists) {
                        $advisory->fill(['title' => 'Withdrawn Wordfence advisory', 'cve_ids' => [], 'raw' => ['id' => $id, 'deleted' => true]]);
                    }
                    $advisory->fill(['withdrawn_at' => $receipt->received_at, 'last_ingested_at' => now(), 'last_seen_sync_id' => $sync->id])->save();
                }
                $receipt->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
                $sync->update(['status' => 'success', 'records' => count($records) + count($changes['deleted'] ?? []), 'finished_at' => now(), 'data_as_of' => $receipt->received_at]);
            });
            event(new WordPressAdvisoriesChanged($sync->id));
        } catch (\Throwable $error) {
            $message = (new SyncFeeds)->safeError($error);
            $receipt->update(['status' => 'failed', 'error' => $message]);
            $sync->update(['status' => 'failed', 'finished_at' => now(), 'error' => $message]);
            throw new RuntimeException($message);
        } finally {
            $lock->release();
        }
    }
}
