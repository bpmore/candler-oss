<?php

namespace App\Feeds;

use App\Events\WordPressAdvisoriesChanged;
use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use App\Models\WordfenceWebhook;
use Generator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\JsonDecoder\PassThruDecoder;
use RuntimeException;
use Throwable;

/** Stream encrypted receipt contents, stage every range, publish the entire delta atomically. */
class CloudWordfenceDelta
{
    public static function batchSize(): int
    {
        $value = config('cloud-trial.durable_delta_batch_events', 10000);
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1 || $value > 10000) {
            throw new RuntimeException('Invalid webhook staging batch.');
        }

        return $value;
    }

    public function start(int $receiptId, ?string $operation): ?CloudWorkItem
    {
        self::batchSize();
        CloudWorkItem::requireDatabaseQueue();

        return DB::transaction(function () use ($receiptId, $operation): ?CloudWorkItem {
            $receipt = WordfenceWebhook::lockForUpdate()->findOrFail($receiptId);
            if ($receipt->status === 'processed') {
                return null;
            }
            $head = DB::table('cloud_wordfence_receipt_heads')->where('receipt_id', $receiptId)->first();
            $prior = $head ? CloudWorkItem::findOrFail($head->cloud_work_item_id) : null;
            if ($prior && ! in_array($prior->state, ['failed', 'superseded'], true)) {
                return $prior;
            }
            $identity = hash('sha256', 'wordfence-delta:'.$receiptId.':'.($operation ?? Str::uuid()));
            if ($existing = CloudWorkItem::where('identity', $identity)->first()) {
                return $existing;
            }
            $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'webhook', 'status' => 'running', 'started_at' => now()]);
            $work = CloudWorkItem::create(['identity' => $identity, 'kind' => 'wordfence-delta', 'phase' => 'staging',
                'payload' => ['receipt_id' => $receiptId, 'sync_id' => (int) $sync->id, 'received_at' => $receipt->received_at->format('Y-m-d H:i:s.u')],
                'progress' => ['cursor' => 0, 'records' => 0, 'ranges' => 0]]);
            DB::table('cloud_wordfence_receipt_heads')->upsert([['receipt_id' => $receiptId, 'cloud_work_item_id' => $work->id]], ['receipt_id'], ['cloud_work_item_id']);
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $work;
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        try {
            match ($work->phase) {
                'staging' => $this->stage($work, $token),
                'publish' => $this->publish($work, $token),
                default => throw new RuntimeException('Unknown webhook checkpoint.'),
            };
        } catch (Throwable $error) {
            $work->refresh();
            if ($work->claim_token !== $token || ! $work->lease_until?->isFuture()) {
                return;
            }
            $message = (new SyncFeeds)->safeError($error);
            $work->finish($token, 'failed', function () use ($work, $message): void {
                $head = DB::table('cloud_wordfence_receipt_heads')->where('receipt_id', $work->payload['receipt_id'])->first();
                if ($head && (int) $head->cloud_work_item_id === $work->id) {
                    WordfenceWebhook::whereKey($work->payload['receipt_id'])->where('status', '!=', 'processed')->update(['status' => 'failed', 'error' => $message]);
                }
                FeedSync::whereKey($work->payload['sync_id'])->where('status', 'running')->update(['status' => 'failed', 'finished_at' => now(), 'error' => $message]);
            });
        }
    }

    /** Every event is bounded to one metadata row, one range or a record completion. */
    public function events(string $json): Generator
    {
        $vulnerabilities = null;
        foreach ($this->rawItems($json) as $name => $value) {
            if ($name === 'vulnerabilities') {
                $vulnerabilities = $value;
            }
        }
        if (! is_string($vulnerabilities) || ! in_array(substr(ltrim($vulnerabilities), 0, 1), ['{', '['], true)) {
            throw new RuntimeException('Missing webhook vulnerabilities object.');
        }
        foreach ($this->rawItems($vulnerabilities) as $operation => $list) {
            if (! in_array($operation, ['created', 'replaced', 'deleted'], true) || ! in_array(substr(ltrim($list), 0, 1), ['[', '{'], true)) {
                throw new RuntimeException('Unknown Wordfence change type or invalid change list.');
            }
            $index = 0;
            foreach ($this->rawItems($list) as $key => $raw) {
                if ((string) $key !== (string) $index++) {
                    throw new RuntimeException('Wordfence changes must be lists.');
                }
                if ($operation === 'deleted') {
                    $id = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9:_.-]+$/D', $id)) {
                        throw new RuntimeException('Invalid Wordfence deletion ID.');
                    }
                    yield ['type' => 'advisory', 'id' => $id, 'operation' => 'delete', 'data' => ['title' => 'Withdrawn Wordfence advisory', 'summary' => null,
                        'cve_ids' => '[]', 'cvss_score' => null, 'cvss_vector' => null, 'severity' => 'Unknown', 'published_at' => null,
                        'source_updated_at' => null, 'source_updated_key' => null, 'raw' => json_encode(['id' => $id, 'deleted' => true], JSON_THROW_ON_ERROR)]];

                    continue;
                }
                yield from $this->record($raw);
            }
        }
    }

    /** PassThruDecoder keeps object keys encoded as well as values. Decode keys only. */
    private function rawItems(string $json): Generator
    {
        foreach (Items::fromString($json, ['decoder' => new PassThruDecoder]) as $key => $value) {
            yield is_string($key) ? json_decode($key, true, 512, JSON_THROW_ON_ERROR) : $key => $value;
        }
    }

    public function record(string $raw, ?string $expectedId = null): Generator
    {
        if (substr(ltrim($raw), 0, 1) !== '{') {
            throw new RuntimeException('Invalid Wordfence record.');
        }
        $record = [];
        $software = null;
        foreach ($this->rawItems($raw) as $name => $value) {
            if ($name === 'software') {
                $software = $value;
            } elseif (in_array($name, ['id', 'title', 'description', 'cve', 'published', 'updated'], true)) {
                // Scalar metadata only: malformed nested data must not trigger a whole-record decode.
                if (in_array(substr(ltrim($value), 0, 1), ['[', '{'], true)) {
                    if ($name === 'cve') {
                        $record[$name] = null;

                        continue;
                    }
                    throw new RuntimeException('Invalid Wordfence scalar metadata.');
                }
                $record[$name] = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } elseif ($name === 'cvss') {
                $cvss = [];
                if (in_array(substr(ltrim($value), 0, 1), ['{', '['], true)) {
                    foreach ($this->rawItems($value) as $field => $item) {
                        if (in_array($field, ['score', 'vector', 'rating'], true)) {
                            $cvss[$field] = json_decode($item, true, 512, JSON_THROW_ON_ERROR);
                        }
                    }
                }
                $record['cvss'] = $cvss;
            }
        }
        if (! is_string($software) || ! in_array(substr(ltrim($software), 0, 1), ['[', '{'], true)) {
            throw new RuntimeException('Invalid Wordfence software.');
        }
        $record['software'] = [];
        $data = (new WordfenceImporter)->normalize($record)['advisory'];
        $data['raw'] = $raw;
        unset($data['source'],$data['source_id']);
        $id = $record['id'];
        if ($expectedId !== null && $id !== $expectedId) {
            throw new RuntimeException('Wordfence object key and record ID differ.');
        }
        yield ['type' => 'advisory', 'id' => $id, 'operation' => 'upsert', 'data' => $data];
        foreach ($this->rawItems($software) as $entry) {
            if (! in_array(substr(ltrim($entry), 0, 1), ['{', '['], true)) {
                throw new RuntimeException('Invalid Wordfence software.');
            }
            $values = [];
            $versions = null;
            foreach ($this->rawItems($entry) as $field => $value) {
                if ($field === 'affected_versions') {
                    $versions = $value;
                } elseif (in_array($field, ['type', 'slug'], true)) {
                    $values[$field] = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                }
            }
            if (! in_array($values['type'] ?? null, ['plugin', 'theme', 'core'], true) || ! is_string($values['slug'] ?? null)
                || $values['slug'] === '' || ! is_string($versions) || ! in_array(substr(ltrim($versions), 0, 1), ['{', '['], true)) {
                throw new RuntimeException('Invalid Wordfence software.');
            }
            foreach (Items::fromString($versions, ['decoder' => new ExtJsonDecoder(true)]) as $label => $range) {
                $one = ['id' => $id, 'title' => 'Range validation', 'software' => [$values + ['affected_versions' => [$label => $range]]]];
                $normalized = (new WordfenceImporter)->normalize($one)['ranges'][0];
                yield ['type' => 'range', 'id' => $id, 'data' => $normalized];
            }
        }
        yield ['type' => 'end', 'id' => $id];
    }

    private function stage(CloudWorkItem $work, string $token): void
    {
        $receipt = WordfenceWebhook::findOrFail($work->payload['receipt_id']);
        $json = Crypt::decryptString($receipt->getRawOriginal('payload'));
        $this->stageEvents($work, $token, $this->events($json), false);
    }

    public function stageFeed(CloudWorkItem $work, string $token, string $path): void
    {
        $input = fopen($path, 'rb');
        try {
            $first = '';
            while (! feof($input) && trim($first) === '') {
                $first = fread($input, 1);
            }
            if ($first !== '{') {
                throw new RuntimeException('Wordfence feed must be an object.');
            }
        } finally {
            fclose($input);
        }
        $events = function () use ($path): Generator {
            foreach (Items::fromFile($path, ['decoder' => new PassThruDecoder]) as $key => $raw) {
                $key = is_string($key) ? json_decode($key, true, 512, JSON_THROW_ON_ERROR) : $key;
                if (! is_string($key)) {
                    throw new RuntimeException('Wordfence object key must be a string.');
                }
                yield from $this->record($raw, $key);
            }
        };
        $this->stageEvents($work, $token, $events(), true);
    }

    private function stageEvents(CloudWorkItem $work, string $token, Generator $input, bool $full): void
    {
        $progress = $work->progress;
        if ($full && ! ($progress['wordfence_typed'] ?? false)) {
            $progress['wordfence_typed'] = true;
            $progress['cursor'] = 0;
            $progress['event_cursor'] = 0;
            $progress['ranges'] = 0;
        }
        $cursor = $full ? $progress['event_cursor'] : $progress['cursor'];
        $position = 0;
        $finished = true;
        $events = [];
        $input->rewind();
        while ($input->valid()) {
            if ($position++ < $cursor) {
                $input->next();

                continue;
            }
            $events[] = $input->current();
            // Do not parse the next potentially large/invalid record after this turn's limit.
            if (count($events) >= self::batchSize()) {
                $finished = false;
                break;
            }
            $input->next();
        }
        if ($full) {
            $progress['event_cursor'] += count($events);
        } else {
            $progress['cursor'] += count($events);
        }
        foreach ($events as $event) {
            if ($event['type'] === 'end' || ($event['type'] === 'advisory' && $event['operation'] === 'delete')) {
                $key = $full ? 'cursor' : 'records';
                $progress[$key]++;
            } elseif ($event['type'] === 'range') {
                $progress['ranges']++;
            }
        }
        if ($finished && $full && $progress['cursor'] === 0) {
            throw new RuntimeException('Empty feed cannot replace the published catalog.');
        }
        $work->advance($token, $finished ? 'publish' : 'staging', $progress, function () use ($work, $events): void {
            $advisories = [];
            $ranges = [];
            $ready = [];
            foreach ($events as $event) {
                if ($event['type'] === 'advisory') {
                    $advisories[] = ['cloud_work_item_id' => $work->id, 'source_id' => $event['id'], 'operation' => $event['operation'], 'ready' => $event['operation'] === 'delete', 'eligible' => false] + $event['data'];
                } elseif ($event['type'] === 'range') {
                    $ranges[] = ['cloud_work_item_id' => $work->id, 'source_id' => $event['id']] + $event['data'];
                } else {
                    $ready[] = $event['id'];
                }
            }
            foreach (array_chunk($advisories, 500) as $batch) {
                DB::table('cloud_wordfence_advisories')->insert($batch);
            }
            foreach (array_chunk($ranges, 500) as $batch) {
                DB::table('cloud_wordfence_ranges')->insert($batch);
            }
            foreach (array_chunk($ready, 500) as $ids) {
                DB::table('cloud_wordfence_advisories')->where('cloud_work_item_id', $work->id)->whereIn('source_id', $ids)->update(['ready' => true]);
            }
        });
    }

    private function publish(CloudWorkItem $work, string $token): void
    {
        if (WordfenceWebhook::where('id', '<', $work->payload['receipt_id'])->where('status', 'pending')->exists()) {
            $work->advance($token, 'publish', $work->progress);

            return;
        }
        app(CloudWordfenceCatalog::class)->turn($work, $token, 'delta', $work->payload['received_at'], function () use ($work): void {
            $receipt = WordfenceWebhook::lockForUpdate()->findOrFail($work->payload['receipt_id']);
            $head = DB::table('cloud_wordfence_receipt_heads')->where('receipt_id', $receipt->id)->first();
            if (! $head || (int) $head->cloud_work_item_id !== $work->id || $receipt->status === 'processed') {
                throw new RuntimeException('Webhook publication ownership changed.');
            }
            $receipt->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
            FeedSync::whereKey($work->payload['sync_id'])->update(['status' => 'success', 'records' => $work->progress['records'],
                'finished_at' => now(), 'data_as_of' => $receipt->received_at]);
            event(new WordPressAdvisoriesChanged($work->payload['sync_id'], true));
        });
    }
}
