<?php

namespace App\Feeds;

use App\Models\Advisory;
use App\Models\OsvQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/** Network-capable service. Application callers must invoke it from queued jobs. */
class OsvClient
{
    public function queryBatch(array $inputs, bool $refresh = false): array
    {
        $queries = $keys = [];
        foreach (array_values($inputs) as $input) {
            $query = $this->queryInput($input);
            $key = $this->key($query);
            $keys[] = $key;
            $queries[$key] = $query;
        }
        $complete = $pending = [];
        foreach ($queries as $key => $query) {
            $cached = !$refresh ? OsvQuery::find($key) : null;
            if ($cached && $this->fresh($cached->checked_at)) {
                $complete[$key] = ['advisories' => $cached->advisories, 'checked_at' => $cached->checked_at->format('Y-m-d H:i:s')];
                continue;
            }
            $file = $this->queryPath($key);
            if (!$refresh) {
                DurableFeedCache::restore($file);
            }
            if (!$refresh && is_file($file)) {
                $data = $this->readJson($file);
                if (($data['query']['package']['ecosystem'] ?? null) !== $query['package']['ecosystem']
                    || ($data['query']['package']['name'] ?? null) !== $query['package']['name']
                    || ($data['query']['version'] ?? null) !== $query['version']
                    || !is_string($data['checked_at'] ?? null) || !is_array($data['advisories'] ?? null)) {
                    throw new RuntimeException('OSV query cache has invalid identity or fields.');
                }
                $checked = CarbonImmutable::parse(FeedData::date($data['checked_at']), 'UTC');
                if ($this->fresh($checked)) {
                    $complete[$key] = ['advisories' => $data['advisories'], 'checked_at' => $checked->format('Y-m-d H:i:s')];
                    continue;
                }
            }
            $pending[$key] = $query;
        }
        $networkStarted = now()->format('Y-m-d H:i:s');
        foreach (array_chunk($pending, 1000, true) as $chunk) {
            $found = array_fill_keys(array_keys($chunk), []);
            $pages = $chunk;
            $seenTokens = [];
            $pageCount = 0;
            while ($pages !== []) {
                if (++$pageCount > 1000) {
                    throw new RuntimeException('OSV pagination did not finish; no complete result was accepted.');
                }
                $response = $this->request('POST', '/v1/querybatch', ['queries' => array_values($pages)]);
                if (!is_array($response['results'] ?? null) || !array_is_list($response['results']) || count($response['results']) !== count($pages)) {
                    throw new RuntimeException('OSV batch response does not match the number of queries.');
                }
                $next = [];
                foreach (array_keys($pages) as $position => $key) {
                    $result = $response['results'][$position];
                    if (!is_array($result) || !is_array($result['vulns'] ?? [])) {
                        throw new RuntimeException('Malformed OSV query result.');
                    }
                    foreach ($result['vulns'] ?? [] as $vulnerability) {
                        $descriptor = $this->descriptor($vulnerability);
                        $old = $found[$key][$descriptor['id']] ?? null;
                        if ($old === null || $descriptor['modified'] > $old['modified']) {
                            $found[$key][$descriptor['id']] = $descriptor;
                        }
                    }
                    $token = $result['next_page_token'] ?? '';
                    if (!is_string($token)) {
                        throw new RuntimeException('Invalid OSV page token.');
                    }
                    if ($token !== '') {
                        if (isset($seenTokens[$key][$token])) {
                            throw new RuntimeException('OSV repeated a page token; incomplete results were rejected.');
                        }
                        $seenTokens[$key][$token] = true;
                        $next[$key] = $chunk[$key] + ['page_token' => $token];
                    }
                }
                $pages = $next;
            }
            foreach ($found as $key => $descriptors) {
                ksort($descriptors);
                $complete[$key] = ['advisories' => array_values($descriptors), 'checked_at' => $networkStarted];
            }
        }

        // Fetch every full record before accepting any new package/version lookup.
        $needed = [];
        foreach ($complete as $key => $data) {
            if (!is_array($data['advisories']) || !array_is_list($data['advisories'])) {
                throw new RuntimeException('Malformed cached OSV advisory list.');
            }
            foreach ($data['advisories'] as $value) {
                $descriptor = $this->descriptor($value);
                $id = $descriptor['id'];
                if (!isset($needed[$id]) || $descriptor['modified'] > $needed[$id]) {
                    $needed[$id] = $descriptor['modified'];
                }
            }
        }
        $recordCache = $resolved = [];
        foreach ($needed as $id => $modified) {
            $recordCache[$id] = $this->record($id, $modified, $refresh);
        }
        foreach ($complete as $key => $data) {
            $resolved[$key] = [];
            foreach ($data['advisories'] as $value) {
                $advisory = $recordCache[$value['id']];
                if ($advisory->withdrawn_at === null) {
                    $resolved[$key][] = $advisory;
                }
            }
        }
        DB::transaction(function () use ($complete, $queries) {
            foreach ($complete as $key => $data) {
                $query = $queries[$key];
                $current = OsvQuery::whereKey($key)->lockForUpdate()->first();
                if ($current && $current->checked_at->format('Y-m-d H:i:s') > $data['checked_at']) {
                    continue;
                }
                OsvQuery::updateOrCreate(['key' => $key], [
                    'ecosystem' => $query['package']['ecosystem'], 'package_name' => $query['package']['name'],
                    'version' => $query['version'], 'advisories' => $data['advisories'], 'checked_at' => $data['checked_at'],
                ]);
                FeedData::writeJson($this->queryPath($key), ['query' => $query] + $data);
            }
        });

        return array_map(fn ($key) => ['query' => $queries[$key], 'checked_at' => $complete[$key]['checked_at'], 'advisories' => $resolved[$key]], $keys);
    }

    public function key(array $query): string
    {
        return hash('sha256', json_encode($query, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function queryPath(string $key): string
    {
        return config('candler.feeds_path').'/osv/queries/'.$key.'.json';
    }

    public function recordPath(string $id): string
    {
        return config('candler.feeds_path').'/osv/records/'.hash('sha256', $id).'.json';
    }

    public function queryInput(mixed $input): array
    {
        if (!is_array($input) || !in_array($input['ecosystem'] ?? null, ['Packagist', 'npm'], true)
            || !is_string($input['name'] ?? null) || $input['name'] === '' || preg_match('/\s/', $input['name'])
            || !\App\Matching\ResolvedVersion::valid($input['version'] ?? null)) {
            throw new InvalidArgumentException('OSV requires a Packagist or npm package and an explicit resolved version.');
        }

        return ['package' => ['ecosystem' => $input['ecosystem'], 'name' => $input['name']], 'version' => $input['version']];
    }

    public function descriptor(mixed $value): array
    {
        if (!is_array($value) || !is_string($value['id'] ?? null) || !preg_match('/^[a-zA-Z0-9:_.-]+$/D', $value['id'])
            || !is_string($value['modified'] ?? null) || !preg_match('/[ T]\d{2}:\d{2}:\d{2}/', $value['modified'])
            || FeedData::timeKey($value['modified']) === null) {
            throw new RuntimeException('OSV returned an invalid advisory ID or modification time.');
        }

        return ['id' => $value['id'], 'modified' => FeedData::timeKey($value['modified'])];
    }

    public function fresh(CarbonImmutable $checked): bool
    {
        if ($checked->isFuture()) {
            throw new RuntimeException('OSV cache claims a check time in the future.');
        }

        return $checked->gt(now()->subDay());
    }

    private function record(string $id, string $modified, bool $refreshFull): Advisory
    {
        $existing = Advisory::where('source', 'osv')->where('source_id', $id)->first();
        $existingKey = $existing ? ($existing->source_updated_key ?? FeedData::timeKey($existing->raw['modified'] ?? null)) : null;
        if (!$refreshFull && $existing && $existingKey >= $modified && $this->fresh($existing->last_ingested_at)) {
            if ($existing->source_updated_key === null) {
                $existing->forceFill(['source_updated_key' => $existingKey])->save();
            }
            return $existing;
        }
        $path = $this->recordPath($id);
        if (!$refreshFull) {
            DurableFeedCache::restore($path);
        }
        clearstatcache(true, $path);
        $data = !$refreshFull && is_file($path) ? $this->readJson($path) : null;
        $fetchedAt = $data !== null ? CarbonImmutable::createFromTimestamp(filemtime($path), 'UTC') : null;
        if ($data !== null && (($data['id'] ?? null) !== $id || !is_string($data['modified'] ?? null))) {
            throw new RuntimeException('OSV record cache identity is invalid.');
        }
        if ($data === null || FeedData::timeKey($data['modified']) < $modified || !$this->fresh($fetchedAt)) {
            $data = $this->request('GET', '/v1/vulns/'.rawurlencode($id));
            $fetchedAt = CarbonImmutable::now('UTC');
        }
        $attributes = $this->recordAttributes($id, $modified, $data, $fetchedAt);
        $advisory = DB::transaction(function () use ($id, $attributes) {
            $current = Advisory::where('source', 'osv')->where('source_id', $id)->lockForUpdate()->first();
            $currentKey = $current ? ($current->source_updated_key ?? FeedData::timeKey($current->raw['modified'] ?? null)) : null;
            if ($current && $currentKey > $attributes['source_updated_key']) {
                return $current;
            }

            return Advisory::updateOrCreate(['source' => 'osv', 'source_id' => $id], $attributes);
        });
        FeedData::writeJson($path, $advisory->raw);

        return $advisory;
    }

    public function queryPage(array $queries): array
    {
        return $this->request('POST', '/v1/querybatch', ['queries' => $queries]);
    }

    public function downloadRecord(string $id): array
    {
        if (!preg_match('/^[a-zA-Z0-9:_.-]+$/D', $id)) {
            throw new RuntimeException('Invalid OSV record ID.');
        }

        return $this->request('GET', '/v1/vulns/'.rawurlencode($id));
    }

    public function recordAttributes(string $id, string $modified, array $data, CarbonImmutable $fetchedAt): array
    {
        if (($data['id'] ?? null) !== $id || !is_string($data['modified'] ?? null) || FeedData::timeKey($data['modified']) < $modified) {
            throw new RuntimeException('OSV full record identity or freshness is inconsistent with the batch.');
        }
        foreach (['aliases', 'affected', 'severity'] as $field) {
            if (isset($data[$field]) && (!is_array($data[$field]) || !array_is_list($data[$field]))) {
                throw new RuntimeException('OSV full record has an invalid '.$field.' list.');
            }
        }
        $labels = [$data['database_specific']['severity'] ?? null];
        foreach ($data['affected'] ?? [] as $affected) {
            $labels[] = $affected['ecosystem_specific']['severity'] ?? null;
        }
        $severity = 'Unknown';
        $rank = ['Unknown' => -1, 'None' => 0, 'Low' => 1, 'Medium' => 2, 'High' => 3, 'Critical' => 4];
        foreach ($labels as $label) {
            $label = is_string($label) ? ucfirst(strtolower($label)) : 'Unknown';
            if ($label === 'Moderate') {
                $label = 'Medium';
            }
            if (($rank[$label] ?? -1) > $rank[$severity]) {
                $severity = $label;
            }
        }
        $vector = null;
        foreach ($data['severity'] ?? [] as $entry) {
            if (is_string($entry['score'] ?? null) && str_starts_with($entry['score'], 'CVSS:')) {
                $vector = $entry['score'];
                break;
            }
        }
        return [
            'title' => $data['summary'] ?? $id, 'summary' => $data['details'] ?? null,
            'cve_ids' => FeedData::cves([$id, ...($data['aliases'] ?? [])]),
            'severity' => $severity, 'cvss_score' => null, 'cvss_vector' => $vector,
            'published_at' => FeedData::date($data['published'] ?? null),
            'source_updated_at' => FeedData::date($data['modified']),
            'source_updated_key' => FeedData::timeKey($data['modified']),
            'withdrawn_at' => FeedData::date($data['withdrawn'] ?? null), 'raw' => $data, 'last_ingested_at' => $fetchedAt,
        ];
    }

    public function cachedQuery(array $query, bool $refresh): ?array
    {
        if ($refresh) {
            return null;
        }
        $key = $this->key($query);
        $cached = OsvQuery::find($key);
        if ($cached && $this->fresh($cached->checked_at)) {
            return ['advisories' => $cached->advisories, 'checked_at' => $cached->checked_at->format('Y-m-d H:i:s')];
        }
        $file = $this->queryPath($key);
        DurableFeedCache::restore($file);
        if (!is_file($file)) {
            return null;
        }
        $data = $this->readJson($file);
        if (($data['query']['package']['ecosystem'] ?? null) !== $query['package']['ecosystem']
            || ($data['query']['package']['name'] ?? null) !== $query['package']['name']
            || ($data['query']['version'] ?? null) !== $query['version'] || !is_string($data['checked_at'] ?? null)
            || !is_array($data['advisories'] ?? null)) {
            throw new RuntimeException('OSV query cache has invalid identity or fields.');
        }
        $checked = CarbonImmutable::parse(FeedData::date($data['checked_at']), 'UTC');

        return $this->fresh($checked) ? ['advisories' => $data['advisories'], 'checked_at' => $checked->format('Y-m-d H:i:s')] : null;
    }

    public function cachedRecord(string $id, string $modified, bool $refresh): ?array
    {
        if ($refresh) {
            return null;
        }
        $path = $this->recordPath($id);
        DurableFeedCache::restore($path);
        if (!is_file($path)) {
            return null;
        }
        $data = $this->readJson($path);
        if (($data['id'] ?? null) !== $id || !is_string($data['modified'] ?? null)) {
            throw new RuntimeException('OSV record cache identity is invalid.');
        }
        $at = CarbonImmutable::createFromTimestamp(filemtime($path), 'UTC');

        return FeedData::timeKey($data['modified']) >= $modified && $this->fresh($at)
            ? ['data' => $data, 'fetched_at' => $at->format('Y-m-d H:i:s')] : null;
    }

    private function request(string $method, string $path, array $data = []): array
    {
        $request = Http::acceptJson()->asJson()->connectTimeout(10)->timeout(45)->withOptions(['allow_redirects' => false]);
        try {
            $response = $method === 'POST' ? $request->post('https://api.osv.dev'.$path, $data) : $request->get('https://api.osv.dev'.$path);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new RuntimeException('OSV could not be reached; no empty or partial result was accepted.');
        }
        if (!$response->successful()) {
            throw new RuntimeException('OSV returned HTTP '.$response->status().'; no empty or partial result was accepted.');
        }
        $result = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new RuntimeException('OSV response must be a JSON object.');
        }

        return $result;
    }

    private function readJson(string $path): array
    {
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('OSV cache must be a JSON object.');
        }

        return $data;
    }
}
