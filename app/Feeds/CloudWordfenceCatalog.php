<?php

namespace App\Feeds;

use App\Models\CloudWorkItem;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Build hidden revisions in bounded commits. The final source pointer is the only visibility change. */
final class CloudWordfenceCatalog
{
    private const BYTES = 4 * 1024 * 1024;

    public static function batchSize(): int
    {
        $value = config('cloud-trial.catalog_batch_rows', 10000);
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1 || $value > 10000) {
            throw new RuntimeException('Invalid catalog revision batch.');
        }

        return $value;
    }

    public function turn(CloudWorkItem $work, string $token, string $mode, string $snapshot, Closure $published, ?string $nextPhase = null): void
    {
        if (! in_array($mode, ['delta', 'full'], true)) {
            throw new RuntimeException('Unknown catalog publication mode.');
        }
        CloudWorkItem::requireDatabaseQueue();
        self::batchSize();
        $lock = Cache::lock('candler:feed:wordfence', 390);
        if (! $lock->get()) {
            $work->advance($token, $work->phase, $work->progress);

            return;
        }
        try {
            $work->owned($token, function () use ($work, $token, $mode, $snapshot, $published, $nextPhase): void {
                DB::table('cloud_catalog_heads')->insertOrIgnore(['source' => 'wordfence', 'published_sequence' => 0]);
                $head = DB::table('cloud_catalog_heads')->where('source', 'wordfence')->lockForUpdate()->first();
                $generation = $head->active_generation_id ? DB::table('cloud_catalog_generations')->find($head->active_generation_id) : null;
                if ($generation && (int) $generation->cloud_work_item_id !== $work->id) {
                    $work->advance($token, $work->phase, $work->progress);

                    return;
                }
                if (! $generation) {
                    $buildMode = (int) $head->published_sequence === 0 ? 'bootstrap' : $mode;
                    $prior = DB::table('cloud_catalog_generations')->where('cloud_work_item_id', $work->id)->where('mode', $buildMode)->first();
                    if ($prior) {
                        throw new RuntimeException('Catalog generation requires explicit recovery.');
                    }
                    if ($buildMode !== 'bootstrap') {
                        $this->validateStaging($work, $mode);
                    }
                    $progress = ['cursor' => 0, 'range_cursor' => 0, 'records' => 0, 'ranges' => 0,
                        'metadata_hash' => hash('sha256', ''), 'ranges_hash' => hash('sha256', ''), 'stage_records' => 0, 'withdrawals' => 0];
                    if ($buildMode === 'bootstrap') {
                        $progress['upper_id'] = (int) DB::table('advisories')->max('id');
                    }
                    $id = DB::table('cloud_catalog_generations')->insertGetId(['source' => 'wordfence', 'cloud_work_item_id' => $work->id,
                        'mode' => $buildMode, 'base_sequence' => $head->published_sequence, 'phase' => 'metadata',
                        'progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('cloud_catalog_heads')->where('source', 'wordfence')->update(['active_generation_id' => $id]);
                    $generation = DB::table('cloud_catalog_generations')->find($id);
                }
                if ($generation->published_sequence !== null || (int) $generation->base_sequence !== (int) $head->published_sequence) {
                    throw new RuntimeException('Catalog source revision changed.');
                }
                if ($generation->phase === 'ready') {
                    $commit = function () use ($generation, $head, $published): void {
                        $this->validateGeneration($generation);
                        $sequence = (int) $head->published_sequence + 1;
                        $changed = DB::table('cloud_catalog_generations')->where('id', $generation->id)->whereNull('published_sequence')
                            ->update(['published_sequence' => $sequence, 'phase' => 'published', 'updated_at' => now()]);
                        if ($changed !== 1) {
                            throw new RuntimeException('Catalog publication ownership changed.');
                        }
                        $changed = DB::table('cloud_catalog_heads')->where('source', 'wordfence')->where('active_generation_id', $generation->id)
                            ->where('published_sequence', $head->published_sequence)->update(['published_sequence' => $sequence,
                                'published_generation_id' => $generation->id, 'active_generation_id' => null]);
                        if ($changed !== 1) {
                            throw new RuntimeException('Catalog head ownership changed.');
                        }
                        if ($generation->mode !== 'bootstrap') {
                            $published();
                        }
                    };
                    if ($generation->mode === 'bootstrap' || $nextPhase !== null) {
                        $work->advance($token, $generation->mode === 'bootstrap' ? $work->phase : $nextPhase, $work->progress, $commit);
                    } else {
                        $work->finish($token, 'done', $commit);
                    }

                    return;
                }
                $work->advance($token, $work->phase, $work->progress, fn () => $this->build($generation, $work, $snapshot));
            });
        } finally {
            $lock->release();
        }
    }

    private function validateStaging(CloudWorkItem $work, string $mode): void
    {
        $expected = $mode === 'full' ? ($work->progress['cursor'] ?? null) : ($work->progress['records'] ?? null);
        if (! is_int($expected) || $expected < ($mode === 'full' ? 1 : 0)
            || ! is_int($work->progress['ranges'] ?? null) || $work->progress['ranges'] < 0) {
            throw new RuntimeException('Incomplete validated catalog input.');
        }
    }

    /** Select row identities and byte sizes first, so a batch never broadly loads many large raw records. */
    private function ids(Builder $query, string $alias, array $columns): array
    {
        $size = implode('+', array_map(fn (string $c): string => 'COALESCE(LENGTH('.$alias.'.'.$c.'),0)', $columns));
        $rows = $query->select($alias.'.id')->selectRaw('('.$size.') as wire_bytes')->orderBy($alias.'.id')->limit(self::batchSize())->get();
        $ids = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if ($ids !== [] && $bytes + (int) $row->wire_bytes > self::BYTES) {
                break;
            }
            $ids[] = (int) $row->id;
            $bytes += (int) $row->wire_bytes;
        }

        return $ids;
    }

    private function build(object $generation, CloudWorkItem $work, string $snapshot): void
    {
        $progress = json_decode($generation->progress, true, 512, JSON_THROW_ON_ERROR);
        $phase = $generation->phase;
        if ($phase === 'metadata' || $phase === 'withdrawals') {
            $this->metadata($generation, $work, $snapshot, $progress, $phase);
        } elseif (str_starts_with($phase, 'coverage_')) {
            $this->coverageBatch($generation, $work, $snapshot, $progress, $phase);
        } elseif (str_starts_with($phase, 'verify_')) {
            $this->verifyBatch($generation, $progress, $phase);
        } else {
            $this->rangeBatch($generation, $work, $progress, $phase);
        }
        DB::table('cloud_catalog_generations')->where('id', $generation->id)->update(['phase' => $phase,
            'progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    private function metadata(object $generation, CloudWorkItem $work, string $snapshot, array &$progress, string &$phase): void
    {
        $bootstrap = $generation->mode === 'bootstrap';
        $withdrawals = $phase === 'withdrawals';
        if ($bootstrap) {
            $query = DB::table('advisories as d')->where('d.source', 'wordfence')->where('d.catalog_identity_only', false)->where('d.id', '<=', $progress['upper_id']);
        } elseif ($withdrawals) {
            $query = $this->withdrawalSource($generation, $work, $snapshot);
        } else {
            $query = DB::table('cloud_wordfence_advisories as d')->where('d.cloud_work_item_id', $work->id);
        }
        $ids = $this->ids((clone $query)->where('d.id', '>', $progress['cursor']), 'd', ['raw', 'summary', 'title', 'cvss_vector', 'cve_ids']);
        if ($ids === []) {
            $progress['cursor'] = 0;
            $phase = ! $bootstrap && ! $withdrawals && $generation->mode === 'full' ? 'withdrawals' : 'stage_ranges';

            return;
        }
        $rows = (clone $query)->whereIn('d.id', $ids)->select('d.*')->orderBy('d.id')->get();
        $expected = [];
        foreach ($rows as $row) {
            if ($bootstrap || $withdrawals) {
                $attributes = array_intersect_key((array) $row, array_flip(CatalogReadContext::METADATA));
                if ($withdrawals) {
                    $attributes['withdrawn_at'] = now()->format('Y-m-d H:i:s.u');
                    $attributes['updated_at'] = now()->format('Y-m-d H:i:s.u');
                }
                $identity = (int) $row->id;
                $oldRevision = $withdrawals ? $this->oldRevision($identity, (int) $generation->base_sequence) : null;
                $kind = $bootstrap ? 'legacy' : 'revision';
                $stageId = null;
            } else {
                $identityRow = DB::table('advisories')->where('source', 'wordfence')->where('source_id', $row->source_id)->first(['id', 'created_at']);
                if (! $identityRow) {
                    $identity = DB::table('advisories')->insertGetId(['source' => 'wordfence', 'source_id' => $row->source_id,
                        'title' => 'Unpublished catalog identity', 'cve_ids' => '[]', 'raw' => '{}', 'catalog_identity_only' => true,
                        'last_ingested_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                    $createdAt = now()->format('Y-m-d H:i:s.u');
                } else {
                    $identity = (int) $identityRow->id;
                    $createdAt = $identityRow->created_at;
                }
                $oldRevision = $this->oldRevision($identity, (int) $generation->base_sequence);
                $old = $oldRevision ? (array) $oldRevision : null;
                $oldKey = $old['source_updated_key'] ?? FeedData::timeKey($old['source_updated_at'] ?? null);
                $rejected = $old && (($oldKey !== null && ($row->source_updated_key === null || $oldKey > $row->source_updated_key))
                    || ($old['withdrawn_at'] !== null && $old['withdrawn_at'] > $snapshot)
                    || ($generation->mode === 'delta' && $old['withdrawn_at'] !== null && ($row->source_updated_key === null || $row->source_updated_key <= FeedData::timeKey($old['withdrawn_at']))));
                if ($row->operation === 'delete' || $rejected) {
                    $attributes = $old ? array_intersect_key($old, array_flip(CatalogReadContext::METADATA))
                        : array_intersect_key((array) $row, array_flip(CatalogReadContext::METADATA));
                    $kind = $oldRevision ? 'revision' : 'none';
                    if ($row->operation === 'delete') {
                        $attributes['withdrawn_at'] = $snapshot;
                        $attributes['last_ingested_at'] = now()->format('Y-m-d H:i:s.u');
                        $attributes['updated_at'] = now()->format('Y-m-d H:i:s.u');
                    }
                } else {
                    $attributes = array_intersect_key((array) $row, array_flip(CatalogReadContext::METADATA));
                    $attributes['withdrawn_at'] = null;
                    $attributes['last_ingested_at'] = now()->format('Y-m-d H:i:s.u');
                    $attributes['updated_at'] = now()->format('Y-m-d H:i:s.u');
                    $kind = 'stage';
                }
                $attributes['created_at'] ??= $createdAt;
                $attributes['updated_at'] ??= now()->format('Y-m-d H:i:s.u');
                $attributes['last_seen_sync_id'] = $work->payload['sync_id'];
                $stageId = (int) $row->id;
            }
            $attributes += ['withdrawn_at' => null, 'last_seen_sync_id' => null];
            $revision = ['generation_id' => (int) $generation->id, 'advisory_id' => $identity, 'stage_row_id' => $stageId,
                'range_kind' => $kind, 'range_source_revision_id' => $kind === 'revision' ? (int) $oldRevision->id : null] + $attributes;
            DB::table('cloud_advisory_revisions')->insert($revision);
            $actual = DB::table('cloud_advisory_revisions')->where('generation_id', $generation->id)->where('advisory_id', $identity)->first();
            if ($this->metadataWire($revision) !== $this->metadataWire((array) $actual)) {
                throw new RuntimeException('Revision metadata wire mismatch.');
            }
            $progress['metadata_hash'] = hash('sha256', $progress['metadata_hash'].$this->metadataWire($revision));
            $progress['records']++;
            if (! $bootstrap) {
                $progress[$withdrawals ? 'withdrawals' : 'stage_records']++;
            }
            $progress['cursor'] = (int) $row->id;
        }
    }

    private function withdrawalSource(object $generation, CloudWorkItem $work, string $snapshot): Builder
    {
        $published = DB::table('advisories as a')->joinSub((new CatalogReadContext)->revisions((int) $generation->base_sequence), 'v', 'v.advisory_id', '=', 'a.id')
            ->where('a.source', 'wordfence')->select(['a.id', 'a.source', 'a.source_id', ...array_map(fn (string $c): string => 'v.'.$c, CatalogReadContext::METADATA)]);

        return DB::query()->fromSub($published, 'd')->whereNull('d.withdrawn_at')->where('d.created_at', '<=', $snapshot)->where('d.last_ingested_at', '<=', $snapshot)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('cloud_wordfence_advisories as s')->where('s.cloud_work_item_id', $work->id)->whereColumn('s.source_id', 'd.source_id'));
    }

    private function oldRevision(int $identity, int $sequence): ?object
    {
        return (new CatalogReadContext)->revisions($sequence)->where('r.advisory_id', $identity)->first();
    }

    private function rangeBatch(object $generation, CloudWorkItem $work, array &$progress, string &$phase): void
    {
        $kind = match ($phase) {
            'stage_ranges' => 'stage', 'revision_ranges' => 'revision', 'legacy_ranges' => 'legacy', default => throw new RuntimeException('Unknown revision construction phase.')
        };
        $query = $this->rangeSource($generation, $work->id, $kind)->where('x.id', '>', $progress['range_cursor']);
        $ids = $this->ids(clone $query, 'x', CatalogReadContext::RANGE_COLUMNS);
        if ($ids === []) {
            $progress['range_cursor'] = 0;
            $phase = match ($phase) {
                'stage_ranges' => 'revision_ranges', 'revision_ranges' => 'legacy_ranges', default => 'verify_metadata'
            };

            return;
        }
        $rows = (clone $query)->whereIn('x.id', $ids)->select(['x.id as stage_range_id', 'r.id as revision_id', ...array_map(fn (string $c): string => 'x.'.$c, CatalogReadContext::RANGE_COLUMNS)])->orderBy('x.id')->get();
        foreach ($rows->chunk(500) as $batch) {
            DB::table('cloud_advisory_revision_ranges')->insert($batch->map(fn ($r): array => (array) $r)->all());
        }
        foreach ($rows as $row) {
            $actual = DB::table('cloud_advisory_revision_ranges')->where('revision_id', $row->revision_id)->where('stage_range_id', $row->stage_range_id)->first();
            if ($this->rangeWire((array) $row) !== $this->rangeWire((array) $actual)) {
                throw new RuntimeException('Revision range wire mismatch.');
            }
            $progress['ranges_hash'] = hash('sha256', $progress['ranges_hash'].$this->rangeWire((array) $row));
            $progress['ranges']++;
            $progress['range_cursor'] = (int) $row->stage_range_id;
        }
    }

    private function verifyBatch(object $generation, array &$progress, string &$phase): void
    {
        $metadata = $phase === 'verify_metadata';
        $query = $metadata ? DB::table('cloud_advisory_revisions as x')->where('x.generation_id', $generation->id)
            : DB::table('cloud_advisory_revision_ranges as x')->join('cloud_advisory_revisions as r', 'r.id', '=', 'x.revision_id')->where('r.generation_id', $generation->id);
        $progress['verify_cursor'] ??= 0;
        $progress['verify_count'] ??= 0;
        $progress['verify_hash'] ??= hash('sha256', '');
        $ids = $this->ids((clone $query)->where('x.id', '>', $progress['verify_cursor']), 'x', $metadata ? ['raw', 'title', 'summary', 'cve_ids', 'cvss_vector'] : CatalogReadContext::RANGE_COLUMNS);
        if ($ids === []) {
            if ($progress['verify_hash'] !== $progress[$metadata ? 'metadata_hash' : 'ranges_hash'] || $progress['verify_count'] !== $progress[$metadata ? 'records' : 'ranges']) {
                throw new RuntimeException('Hidden catalog checksum mismatch.');
            }
            unset($progress['verify_cursor'], $progress['verify_count'], $progress['verify_hash']);
            $progress[$phase.'_done'] = true;
            $phase = $metadata ? 'verify_ranges' : 'coverage_metadata';

            return;
        }
        foreach ((clone $query)->whereIn('x.id', $ids)->select('x.*')->orderBy('x.id')->get() as $row) {
            $wire = $metadata ? $this->metadataWire((array) $row) : $this->rangeWire((array) $row);
            $progress['verify_hash'] = hash('sha256', $progress['verify_hash'].$wire);
            $progress['verify_count']++;
            $progress['verify_cursor'] = (int) $row->id;
        }
    }

    private function rangeSource(object $generation, int $workId, string $kind): Builder
    {
        if ($kind === 'stage') {
            $query = DB::table('cloud_wordfence_ranges as x')->join('cloud_wordfence_advisories as s', fn ($join) => $join->on('s.cloud_work_item_id', '=', 'x.cloud_work_item_id')->on('s.source_id', '=', 'x.source_id'))
                ->join('cloud_advisory_revisions as r', 'r.stage_row_id', '=', 's.id')->where('x.cloud_work_item_id', $workId);
        } elseif ($kind === 'revision') {
            $query = DB::table('cloud_advisory_revision_ranges as x')->join('cloud_advisory_revisions as r', 'r.range_source_revision_id', '=', 'x.revision_id');
        } else {
            $query = DB::table('advisory_ranges as x')->join('cloud_advisory_revisions as r', 'r.advisory_id', '=', 'x.advisory_id');
        }

        return $query->where('r.generation_id', $generation->id)->where('r.range_kind', $kind);
    }

    /** Failed private revisions remain invisible; recovery never republishes a partially built generation. */
    public function cancelFailed(int $workId): void
    {
        DB::transaction(function () use ($workId): void {
            $work = CloudWorkItem::lockForUpdate()->findOrFail($workId);
            if (! in_array($work->state, ['failed', 'held', 'superseded'], true) || $work->lease_until?->isFuture()) {
                throw new RuntimeException('Only inactive terminal catalog work may be cancelled.');
            }
            $head = DB::table('cloud_catalog_heads')->where('source', 'wordfence')->lockForUpdate()->first();
            $generation = $head?->active_generation_id ? DB::table('cloud_catalog_generations')->find($head->active_generation_id) : null;
            if (! $generation || (int) $generation->cloud_work_item_id !== $workId || $generation->published_sequence !== null) {
                throw new RuntimeException('No owned unpublished catalog generation to cancel.');
            }
            DB::table('cloud_catalog_generations')->where('id', $generation->id)->update(['phase' => 'cancelled', 'updated_at' => now()]);
            DB::table('cloud_catalog_heads')->where('source', 'wordfence')->update(['active_generation_id' => null]);
        });
    }

    private function metadataWire(array $row): string
    {
        $wire = [];
        foreach (['generation_id', 'advisory_id', 'stage_row_id', 'range_kind', 'range_source_revision_id', ...CatalogReadContext::METADATA] as $key) {
            $value = $row[$key] ?? null;
            if ($value !== null && in_array($key, ['generation_id', 'advisory_id', 'stage_row_id', 'range_source_revision_id', 'last_seen_sync_id'], true)) {
                $value = (int) $value;
            } elseif ($value !== null && $key === 'cvss_score') {
                $value = (float) $value;
            } elseif ($value !== null && str_ends_with($key, '_at')) {
                $value = str_contains($value, '.') ? substr($value.'000000', 0, 26) : $value.'.000000';
            } elseif ($value !== null && $key === 'cve_ids') {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            }
            $wire[$key] = $value;
        }

        return json_encode($wire, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function rangeWire(array $row): string
    {
        $wire = [];
        foreach (['revision_id', 'stage_range_id', ...CatalogReadContext::RANGE_COLUMNS] as $key) {
            $value = $row[$key];
            $wire[$key] = in_array($key, ['revision_id', 'stage_range_id', 'from_inclusive', 'to_inclusive'], true) ? (int) $value : $value;
        }

        return json_encode($wire, JSON_THROW_ON_ERROR);
    }

    /** Independently enumerate input identities and ranges in bounded turns before pointer publication. */
    private function coverageBatch(object $g, CloudWorkItem $work, string $snapshot, array &$p, string &$phase): void
    {
        $p['coverage_cursor'] ??= 0;
        $p['coverage_count'] ??= 0;
        $kind = substr($phase, 9);
        if ($kind === 'withdrawals') {
            $rows = $this->withdrawalSource($g, $work, $snapshot)->where('d.id', '>', $p['coverage_cursor'])->orderBy('d.id')->limit(self::batchSize())->get(['d.id']);
            foreach ($rows as $row) {
                if (! DB::table('cloud_advisory_revisions')->where('generation_id', $g->id)->where('advisory_id', $row->id)->whereNull('stage_row_id')->whereNotNull('withdrawn_at')->exists()) {
                    throw new RuntimeException('Catalog withdrawal coverage mismatch.');
                }
                $p['coverage_count']++;
                $p['coverage_cursor'] = (int) $row->id;
            }
        } elseif (in_array($kind, ['stage', 'revision', 'legacy'], true)) {
            $query = $this->rangeSource($g, $work->id, $kind)->where('x.id', '>', $p['coverage_cursor']);
            $ids = $this->ids(clone $query, 'x', CatalogReadContext::RANGE_COLUMNS);
            $rows = $ids === [] ? collect() : (clone $query)->whereIn('x.id', $ids)->select(['x.id as stage_range_id', 'r.id as revision_id', ...array_map(fn (string $c): string => 'x.'.$c, CatalogReadContext::RANGE_COLUMNS)])->orderBy('x.id')->get();
            foreach ($rows as $row) {
                $actual = DB::table('cloud_advisory_revision_ranges')->where('revision_id', $row->revision_id)->where('stage_range_id', $row->stage_range_id)->first();
                if (! $actual || $this->rangeWire((array) $actual) !== $this->rangeWire((array) $row)) {
                    throw new RuntimeException('Catalog source range coverage mismatch.');
                }
                $p['source_ranges'] = ($p['source_ranges'] ?? 0) + 1;
                $p['coverage_cursor'] = (int) $row->stage_range_id;
            }
        } else {
            if ($kind === 'metadata') {
                $query = $g->mode === 'bootstrap'
                    ? DB::table('advisories as x')->where('x.source', 'wordfence')->where('x.catalog_identity_only', false)->where('x.id', '<=', $p['upper_id'])
                    : DB::table('cloud_wordfence_advisories as x')->where('x.cloud_work_item_id', $work->id);
            } else {
                $query = DB::table('cloud_wordfence_ranges as x')->where('x.cloud_work_item_id', $work->id);
            }
            $rows = $query->where('x.id', '>', $p['coverage_cursor'])->orderBy('x.id')->limit(self::batchSize())->get($kind === 'metadata' ? ['x.id', 'x.source_id', ...($g->mode === 'bootstrap' ? [] : ['x.ready'])] : ['x.id']);
            foreach ($rows as $row) {
                if ($kind === 'metadata') {
                    $revision = DB::table('cloud_advisory_revisions as r')->join('advisories as a', 'a.id', '=', 'r.advisory_id')->where('r.generation_id', $g->id)
                        ->where($g->mode === 'bootstrap' ? 'r.advisory_id' : 'r.stage_row_id', $row->id)->first(['a.source', 'a.source_id']);
                    if (! $revision || $revision->source !== 'wordfence' || $revision->source_id !== $row->source_id || (isset($row->ready) && ! $row->ready)) {
                        throw new RuntimeException('Catalog staged identity coverage mismatch.');
                    }
                }
                $p['coverage_count']++;
                $p['coverage_cursor'] = (int) $row->id;
            }
        }
        if ($rows->isNotEmpty()) {
            return;
        }
        if ($kind === 'metadata') {
            $expected = $g->mode === 'bootstrap' ? $p['records'] : ($g->mode === 'full' ? $work->progress['cursor'] : $work->progress['records']);
            if ($p['coverage_count'] !== $expected || ($g->mode !== 'bootstrap' && $p['stage_records'] !== $expected)) {
                throw new RuntimeException('Catalog input coverage mismatch.');
            }
        } elseif ($kind === 'withdrawals' && $p['coverage_count'] !== $p['withdrawals']) {
            throw new RuntimeException('Catalog withdrawal count mismatch.');
        } elseif ($kind === 'input_ranges' && $p['coverage_count'] !== $work->progress['ranges']) {
            throw new RuntimeException('Catalog input range coverage mismatch.');
        }
        $p[$phase.'_done'] = true;
        unset($p['coverage_cursor'], $p['coverage_count']);
        $phase = match ($kind) {
            'metadata' => $g->mode === 'bootstrap' ? 'coverage_stage' : 'coverage_input_ranges',
            'input_ranges' => $g->mode === 'full' ? 'coverage_withdrawals' : 'coverage_stage', 'withdrawals' => 'coverage_stage', 'stage' => 'coverage_revision', 'revision' => 'coverage_legacy',
            'legacy' => 'ready', default => throw new RuntimeException('Unknown coverage phase.')
        };
    }

    private function validateGeneration(object $generation): void
    {
        $p = json_decode($generation->progress, true, 512, JSON_THROW_ON_ERROR);
        foreach (['verify_metadata_done', 'verify_ranges_done', 'coverage_metadata_done', 'coverage_stage_done', 'coverage_revision_done', 'coverage_legacy_done'] as $flag) {
            if (($p[$flag] ?? false) !== true) {
                throw new RuntimeException('Catalog checks incomplete.');
            }
        }
        if ($generation->mode === 'full' && ($p['coverage_withdrawals_done'] ?? false) !== true) {
            throw new RuntimeException('Catalog withdrawal checks incomplete.');
        }
        if (($p['source_ranges'] ?? 0) !== $p['ranges'] || ($generation->mode !== 'bootstrap' && ($p['coverage_input_ranges_done'] ?? false) !== true)) {
            throw new RuntimeException('Catalog revision coverage mismatch.');
        }
    }
}
