<?php

namespace App\Feeds;

use App\Models\Advisory;
use App\Models\CatalogAdvisory;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A request or worker turn reads one published Wordfence sequence, including lazy relations. */
final class CatalogReadContext
{
    public const METADATA = ['title', 'summary', 'cve_ids', 'cvss_score', 'cvss_vector', 'severity',
        'published_at', 'source_updated_at', 'source_updated_key', 'withdrawn_at', 'last_ingested_at',
        'last_seen_sync_id', 'raw', 'created_at', 'updated_at'];

    public const RANGE_COLUMNS = ['ecosystem', 'package_name', 'range_label', 'from_version', 'from_inclusive', 'to_version', 'to_inclusive'];

    private ?bool $installed = null;

    private bool $pinned = false;

    private int $sequence = 0;

    public function installed(): bool
    {
        return $this->installed ??= Schema::hasTable('cloud_catalog_heads');
    }

    public static function active(): bool
    {
        return Schema::hasTable('cloud_catalog_heads') && DB::table('cloud_catalog_heads')->where('source', 'wordfence')->where('published_sequence', '>', 0)->exists();
    }

    /** @return class-string<Advisory> */
    public function advisoryModel(): string
    {
        $this->sequence();

        return self::writerFenced() ? CatalogAdvisory::class : Advisory::class;
    }

    public function sequence(): int
    {
        if (! $this->pinned) {
            $this->sequence = $this->installed() ? (int) DB::table('cloud_catalog_heads')->where('source', 'wordfence')->value('published_sequence') : 0;
            $this->pinned = true;
        }

        return $this->sequence;
    }

    public function at(int $sequence, Closure $operation): mixed
    {
        if ($sequence < 0) {
            throw new \InvalidArgumentException('Invalid published sequence.');
        }
        $previous = [$this->pinned, $this->sequence];
        $this->pinned = true;
        $this->sequence = $sequence;
        try {
            return $operation();
        } finally {
            [$this->pinned, $this->sequence] = $previous;
        }
    }

    public function revisions(?int $sequence = null): Builder
    {
        $sequence ??= $this->sequence();

        return DB::table('cloud_advisory_revisions as r')->join('cloud_catalog_generations as g', 'g.id', '=', 'r.generation_id')
            ->where('g.source', 'wordfence')->whereNotNull('g.published_sequence')->where('g.published_sequence', '<=', $sequence)
            ->whereNotExists(function (Builder $later) use ($sequence): void {
                $later->selectRaw('1')->from('cloud_advisory_revisions as nr')->join('cloud_catalog_generations as ng', 'ng.id', '=', 'nr.generation_id')
                    ->whereColumn('nr.advisory_id', 'r.advisory_id')->where('ng.source', 'wordfence')
                    ->whereNotNull('ng.published_sequence')->where('ng.published_sequence', '<=', $sequence)
                    ->whereColumn('ng.published_sequence', '>', 'g.published_sequence');
            })->select('r.*');
    }

    public static function writerFenced(): bool
    {
        return Schema::hasTable('cloud_catalog_heads') && DB::table('cloud_catalog_heads')->where('source', 'wordfence')->exists();
    }

    public function advisoriesFor(int $sequence): Builder
    {
        return $this->at($sequence, fn (): Builder => $this->advisories());
    }

    public function advisories(): Builder
    {
        $columns = ['id', 'source', 'source_id', ...self::METADATA];
        $base = DB::table('advisories as a');
        if (! $this->installed() || $this->sequence() === 0) {
            if ($this->installed()) {
                $base->where('a.catalog_identity_only', false);
            }

            return $base->select(array_map(fn (string $column): string => 'a.'.$column, $columns));
        }
        $base->where('a.source', '!=', 'wordfence')->select(array_map(fn (string $column): string => 'a.'.$column, $columns));
        $published = DB::table('advisories as a')->joinSub($this->revisions(), 'v', 'v.advisory_id', '=', 'a.id')
            ->where('a.source', 'wordfence')->select(['a.id', 'a.source', 'a.source_id', ...array_map(fn (string $column): string => 'v.'.$column, self::METADATA)]);

        return $base->unionAll($published);
    }

    /** Push package filtering inside the published read query instead of materializing an entire raw catalog union. */
    public function wordfenceForPackage(string $ecosystem, string $package): Builder
    {
        $query = DB::table('advisories as a')->where('a.source', 'wordfence');
        if (! $this->installed() || $this->sequence() === 0) {
            if ($this->installed()) {
                $query->where('a.catalog_identity_only', false);
            }

            return $query->whereNull('a.withdrawn_at')->whereExists(fn (Builder $ranges) => $ranges->selectRaw('1')->from('advisory_ranges as ar')
                ->whereColumn('ar.advisory_id', 'a.id')->where('ar.ecosystem', $ecosystem)->where('ar.package_name', $package))
                ->select(['a.id', 'a.source', 'a.source_id', ...array_map(fn (string $c): string => 'a.'.$c, self::METADATA)]);
        }

        return $query->joinSub($this->revisions(), 'v', 'v.advisory_id', '=', 'a.id')->whereNull('v.withdrawn_at')
            ->whereExists(fn (Builder $ranges) => $ranges->selectRaw('1')->from('cloud_advisory_revision_ranges as vr')
                ->whereColumn('vr.revision_id', 'v.id')->where('vr.ecosystem', $ecosystem)->where('vr.package_name', $package))
            ->select(['a.id', 'a.source', 'a.source_id', ...array_map(fn (string $c): string => 'v.'.$c, self::METADATA)]);
    }

    public function ranges(): Builder
    {
        $columns = ['id', 'advisory_id', ...self::RANGE_COLUMNS];
        $base = DB::table('advisory_ranges as ar');
        if (! $this->installed() || $this->sequence() === 0) {
            return $base->select(array_map(fn (string $column): string => 'ar.'.$column, $columns));
        }
        $base->join('advisories as a', 'a.id', '=', 'ar.advisory_id')->where('a.source', '!=', 'wordfence')
            ->select(array_map(fn (string $column): string => 'ar.'.$column, $columns));
        $published = DB::table('cloud_advisory_revision_ranges as vr')->joinSub($this->revisions(), 'v', 'v.id', '=', 'vr.revision_id')
            ->select(['vr.id', 'v.advisory_id', ...array_map(fn (string $column): string => 'vr.'.$column, self::RANGE_COLUMNS)]);

        return $base->unionAll($published);
    }
}
