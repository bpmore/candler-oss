<?php

namespace App\Feeds;

use App\Inventory\FindingReconciler;
use App\Inventory\Inventory;
use App\Jobs\ContinueCloudWork;
use App\Models\Advisory;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use App\Models\OsvQuery;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** One saved query page or one saved full record per bounded external step. */
class CloudOsvProgress
{
    public function start(array $inputs, bool $refresh, ?array $match = null, ?string $operationId = null): CloudWorkItem
    {
        CloudWorkItem::requireDatabaseQueue();
        $client = new OsvClient;
        $queries = $keys = [];
        foreach ($inputs as $input) {
            $query = $client->queryInput($input);
            $key = $client->key($query);
            $queries[$key] = $query;
            $keys[] = $key;
        }

        return DB::transaction(function () use ($queries, $keys, $refresh, $match, $operationId): CloudWorkItem {
            $kind = $match === null ? 'osv-query' : 'osv-match';
            $identity = $match === null ? hash('sha256', 'osv-query:'.($operationId ?? Str::uuid()))
                : hash('sha256', 'osv-match:'.json_encode($match, JSON_THROW_ON_ERROR));
            $work = CloudWorkItem::firstOrCreate(['identity' => $identity], ['kind' => $kind,
                'payload' => ['refresh' => $refresh, 'keys' => $keys, 'sync_id' => null, 'match' => $match],
                'progress' => ['network_started' => now()->format('Y-m-d H:i:s')]]);
            if (! $work->wasRecentlyCreated) {
                return $work;
            }
            $sync = FeedSync::create(['source' => 'osv', 'mode' => 'query', 'status' => 'running', 'started_at' => now()]);
            $payload = $work->payload;
            $payload['sync_id'] = $sync->id;
            $work->update(['payload' => $payload]);
            $position = 0;
            foreach ($queries as $key => $query) {
                DB::table('cloud_osv_queries')->insert(['cloud_work_item_id' => $work->id, 'query_key' => $key,
                    'position' => $position++, 'query' => json_encode($query, JSON_THROW_ON_ERROR),
                    'descriptors' => '{}', 'page_tokens' => '[]']);
            }
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $work;
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        $client = new OsvClient;
        match ($work->phase) {
            'start' => $this->query($work, $token, $client),
            'page' => $this->acceptPage($work, $token, $client),
            'records' => $this->record($work, $token, $client),
            'record' => $this->acceptRecord($work, $token, $client),
            'publish' => $this->publish($work, $token),
            'cache' => $this->cache($work, $token, $client),
            'record-cache' => $this->cacheRecord($work, $token, $client),
            default => throw new RuntimeException('Unknown durable OSV phase.'),
        };
    }

    private function query(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $row = DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->where('complete', false)
            ->orderBy('position')->first();
        if (! $row) {
            $work->advance($token, 'records', $work->progress);

            return;
        }
        $query = json_decode($row->query, true, 512, JSON_THROW_ON_ERROR);
        $cached = $row->pages === 0 ? $client->cachedQuery($query, $work->payload['refresh']) : null;
        if ($cached !== null) {
            $this->saveDescriptors($work, $token, $client, $row, $cached['advisories'], '', $cached['checked_at']);

            return;
        }
        if ($row->pages >= 1000) {
            throw new RuntimeException('OSV pagination did not finish; no complete result was accepted.');
        }
        if ($row->next_page_token) {
            $query['page_token'] = $row->next_page_token;
        }
        $work->requested($token);
        $response = $client->queryPage([$query]);
        $progress = $work->progress + ['response' => $response, 'query_id' => $row->id];
        $work->advance($token, 'page', $progress);
    }

    private function acceptPage(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $response = $work->progress['response'];
        if (! is_array($response['results'] ?? null) || ! array_is_list($response['results']) || count($response['results']) !== 1) {
            throw new RuntimeException('OSV batch response does not match the number of queries.');
        }
        $result = $response['results'][0];
        if (! is_array($result) || ! is_array($result['vulns'] ?? [])) {
            throw new RuntimeException('Malformed OSV query result.');
        }
        $next = $result['next_page_token'] ?? '';
        if (! is_string($next)) {
            throw new RuntimeException('Invalid OSV page token.');
        }
        $row = DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->find($work->progress['query_id']);
        $this->saveDescriptors($work, $token, $client, $row, $result['vulns'] ?? [], $next, $work->progress['network_started']);
    }

    private function saveDescriptors(CloudWorkItem $work, string $token, OsvClient $client, object $row, array $descriptors, string $next, string $checked): void
    {
        $found = json_decode($row->descriptors, true, 512, JSON_THROW_ON_ERROR);
        $seen = json_decode($row->page_tokens, true, 512, JSON_THROW_ON_ERROR);
        if ($next !== '' && in_array($next, $seen, true)) {
            throw new RuntimeException('OSV repeated a page token; incomplete results were rejected.');
        }
        foreach ($descriptors as $value) {
            $descriptor = $client->descriptor($value);
            $old = $found[$descriptor['id']] ?? null;
            if ($old === null || $descriptor['modified'] > $old['modified']) {
                $found[$descriptor['id']] = $descriptor;
            }
        }
        if ($next !== '') {
            $seen[] = $next;
        }
        ksort($found);
        $progress = $work->progress;
        unset($progress['response'], $progress['query_id']);
        $work->advance($token, 'start', $progress, function () use ($row, $found, $seen, $next, $checked, $work): void {
            DB::table('cloud_osv_queries')->where('id', $row->id)->update(['descriptors' => json_encode($found, JSON_THROW_ON_ERROR),
                'page_tokens' => json_encode($seen, JSON_THROW_ON_ERROR), 'pages' => $row->pages + 1,
                'next_page_token' => $next, 'complete' => $next === '', 'checked_at' => $checked]);
            foreach ($found as $descriptor) {
                $record = DB::table('cloud_osv_records')->where('cloud_work_item_id', $work->id)->where('source_id', $descriptor['id'])->first();
                if (! $record) {
                    DB::table('cloud_osv_records')->insert(['cloud_work_item_id' => $work->id, 'source_id' => $descriptor['id'],
                        'modified' => $descriptor['modified']]);
                } elseif ($record->modified < $descriptor['modified']) {
                    DB::table('cloud_osv_records')->where('id', $record->id)->update(['modified' => $descriptor['modified']]);
                }
            }
        });
    }

    private function record(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $row = DB::table('cloud_osv_records')->where('cloud_work_item_id', $work->id)->where('state', '!=', 'done')->orderBy('id')->first();
        if (! $row) {
            $work->advance($token, 'publish', $work->progress);

            return;
        }
        $existing = Advisory::where('source', 'osv')->where('source_id', $row->source_id)->first();
        $key = $existing ? ($existing->source_updated_key ?? FeedData::timeKey($existing->raw['modified'] ?? null)) : null;
        if (! $work->payload['refresh'] && $existing && $key >= $row->modified && $client->fresh($existing->last_ingested_at)) {
            $work->advance($token, 'records', $work->progress, fn () => DB::table('cloud_osv_records')->where('id', $row->id)
                ->update(['state' => 'done', 'advisory_id' => $existing->id]));

            return;
        }
        $cached = $client->cachedRecord($row->source_id, $row->modified, $work->payload['refresh']);
        if ($cached === null) {
            $work->requested($token);
            $cached = ['data' => $client->downloadRecord($row->source_id), 'fetched_at' => now()->format('Y-m-d H:i:s')];
        }
        $progress = $work->progress;
        $progress['record_id'] = $row->id;
        $work->advance($token, 'record', $progress, fn () => DB::table('cloud_osv_records')->where('id', $row->id)
            ->update(['state' => 'received', 'response' => json_encode($cached['data'], JSON_THROW_ON_ERROR), 'fetched_at' => $cached['fetched_at']]));
    }

    private function acceptRecord(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $row = DB::table('cloud_osv_records')->where('cloud_work_item_id', $work->id)->find($work->progress['record_id']);
        $data = json_decode($row->response, true, 512, JSON_THROW_ON_ERROR);
        $attributes = $client->recordAttributes($row->source_id, $row->modified, $data, CarbonImmutable::parse($row->fetched_at, 'UTC'));
        $progress = $work->progress;
        unset($progress['record_id']);
        $work->advance($token, 'records', $progress, function () use ($row, $attributes): void {
            $current = Advisory::where('source', 'osv')->where('source_id', $row->source_id)->lockForUpdate()->first();
            $oldKey = $current ? ($current->source_updated_key ?? FeedData::timeKey($current->raw['modified'] ?? null)) : null;
            $advisory = $current && $oldKey > $attributes['source_updated_key'] ? $current
                : Advisory::updateOrCreate(['source' => 'osv', 'source_id' => $row->source_id], $attributes);
            DB::table('cloud_osv_records')->where('id', $row->id)->update(['state' => 'done', 'advisory_id' => $advisory->id]);
        });
    }

    private function publish(CloudWorkItem $work, string $token): void
    {
        $progress = $work->progress;
        $progress['cache_cursor'] = 0;
        $effect = function () use ($work): void {
            if (DB::table('cloud_osv_records')->where('cloud_work_item_id', $work->id)->where('state', '!=', 'done')->exists()
                || DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->where('complete', false)->exists()) {
                throw new RuntimeException('Incomplete OSV lookup cannot be published.');
            }
            $queries = DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->orderBy('position')->get();
            foreach ($queries as $row) {
                $query = json_decode($row->query, true, 512, JSON_THROW_ON_ERROR);
                $data = json_decode($row->descriptors, true, 512, JSON_THROW_ON_ERROR);
                $current = OsvQuery::whereKey($row->query_key)->lockForUpdate()->first();
                if (! $current || $current->checked_at->format('Y-m-d H:i:s') <= $row->checked_at) {
                    OsvQuery::updateOrCreate(['key' => $row->query_key], ['ecosystem' => $query['package']['ecosystem'],
                        'package_name' => $query['package']['name'], 'version' => $query['version'],
                        'advisories' => array_values($data), 'checked_at' => $row->checked_at]);
                }
            }
            if ($work->kind === 'osv-match') {
                $this->match($work, $queries);
            }
            FeedSync::whereKey($work->payload['sync_id'])->update(['status' => 'success', 'finished_at' => now(),
                'records' => count($work->payload['keys']), 'data_as_of' => $queries->min('checked_at') ?? now()]);
        };
        $work->advance($token, 'cache', $progress, $effect);
    }

    private function match(CloudWorkItem $work, $queries): void
    {
        $match = $work->payload['match'];
        app(TenantContext::class)->run($match['team_id'], function () use ($match, $work): void {
            $asset = Asset::find($match['asset_id']);
            if (! $asset || (int) $asset->inventory_revision !== $match['revision']) {
                return;
            }
            app(Inventory::class)->locked($asset->id, function (Asset $current) use ($match, $work): void {
                if ((int) $current->inventory_revision !== $match['revision']) {
                    return;
                }
                foreach ($match['components'] as $index => $snapshot) {
                    $component = $current->activeComponents()->findOrFail($snapshot['id']);
                    if ($component->version !== $snapshot['version']) {
                        throw new RuntimeException('Inventory changed during the OSV check. Scan again.');
                    }
                    // A newer completed lookup may have won publication. Match its authoritative snapshot.
                    $query = OsvQuery::findOrFail($work->payload['keys'][$index]);
                    $ids = array_values(array_unique(array_column($query->advisories, 'id')));
                    $records = Advisory::where('source', 'osv')->whereIn('source_id', $ids)->get();
                    if ($records->count() !== count($ids)) {
                        throw new RuntimeException('A published OSV lookup is missing complete records.');
                    }
                    $advisories = $records->whereNull('withdrawn_at');
                    $matches = $advisories->map(fn ($advisory) => ['advisory' => $advisory, 'ranges' => []])->all();
                    app(FindingReconciler::class)->apply($component, $matches, true);
                    $component->update(['check_status' => $matches ? 'matched' : 'clean', 'checked_version' => $component->version,
                        'last_checked_at' => $query->checked_at, 'check_error' => null]);
                }
                $unchecked = $current->activeComponents()->whereNotIn('check_status', ['matched', 'clean'])->count();
                $current->update(['last_scan_status' => $unchecked ? (empty($match['components']) ? 'not_checked' : 'partial') : 'success',
                    'last_scanned_at' => now(), 'last_scan_error' => null,
                    'last_scan_reason' => $unchecked ? 'some dependencies have no comparable exact version' : null]);
            });
        });
    }

    public function markMatchError(CloudWorkItem $work, string $message): void
    {
        if ($work->kind !== 'osv-match') {
            return;
        }
        $match = $work->payload['match'];
        app(TenantContext::class)->run($match['team_id'], function () use ($match, $message): void {
            $asset = Asset::find($match['asset_id']);
            if (! $asset || (int) $asset->inventory_revision !== $match['revision']) {
                return;
            }
            app(Inventory::class)->locked($asset->id, function (Asset $current) use ($match, $message): void {
                if ((int) $current->inventory_revision !== $match['revision']) {
                    return;
                }
                foreach ($current->activeComponents()->where('status', 'matchable')->get() as $component) {
                    app(FindingReconciler::class)->error($component, $message);
                }
                $current->update(['last_scan_status' => 'error', 'last_scan_error' => $message]);
            });
        });
    }

    private function cache(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $cursor = $work->progress['cache_cursor'];
        $rows = DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->where('id', '>', $cursor)->orderBy('id')->limit(1)->get();
        if ($rows->isEmpty()) {
            $progress = $work->progress;
            $progress['cache_cursor'] = 0;
            $work->advance($token, 'record-cache', $progress);

            return;
        }
        $row = $rows->first();
        $current = OsvQuery::findOrFail($row->query_key);
        $query = ['package' => ['ecosystem' => $current->ecosystem, 'name' => $current->package_name], 'version' => $current->version];
        FeedData::writeJson($client->queryPath($row->query_key), ['query' => $query, 'advisories' => $current->advisories,
            'checked_at' => $current->checked_at->format('Y-m-d H:i:s')]);
        $progress = $work->progress;
        $progress['cache_cursor'] = $row->id;
        $work->advance($token, 'cache', $progress);
    }

    private function cacheRecord(CloudWorkItem $work, string $token, OsvClient $client): void
    {
        $row = DB::table('cloud_osv_records')->where('cloud_work_item_id', $work->id)
            ->where('id', '>', $work->progress['cache_cursor'])->orderBy('id')->first();
        if (! $row) {
            $work->finish($token);

            return;
        }
        $advisory = Advisory::findOrFail($row->advisory_id);
        FeedData::writeJson($client->recordPath($row->source_id), $advisory->raw);
        $progress = $work->progress;
        $progress['cache_cursor'] = $row->id;
        $work->advance($token, 'record-cache', $progress);
    }
}
