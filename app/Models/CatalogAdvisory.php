<?php

namespace App\Models;

use App\Feeds\CatalogReadContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/** Published read model. Advisory remains the physical identity and OSV writer model. */
class CatalogAdvisory extends Advisory
{
    protected $table = 'advisories';

    private ?int $catalogSequence = null;

    protected static function booted(): void
    {
        static::addGlobalScope('published_catalog', function (Builder $builder): void {
            $builder->fromSub(app(CatalogReadContext::class)->advisories(), 'advisories');
        });
        static::saving(fn () => throw new RuntimeException('Published catalog read models cannot be saved.'));
        static::deleting(fn () => throw new RuntimeException('Published catalog read models cannot be deleted.'));
    }

    public function scopeForPackage(Builder $builder, string $ecosystem, string $package): void
    {
        $builder->withoutGlobalScope('published_catalog')->fromSub(app(CatalogReadContext::class)->wordfenceForPackage($ecosystem, $package), 'advisories');
    }

    public function newFromBuilder($attributes = [], $connection = null): static
    {
        $model = parent::newFromBuilder($attributes, $connection);
        $model->catalogSequence = app(CatalogReadContext::class)->sequence();

        return $model;
    }

    public function ranges(): HasMany
    {
        $relationship = $this->hasMany(CatalogAdvisoryRange::class, 'advisory_id');
        $context = new CatalogReadContext;
        $sequence = $this->catalogSequence ?? app(CatalogReadContext::class)->sequence();
        $query = $context->at($sequence, fn () => $context->ranges());
        $relationship->getQuery()->withGlobalScope('published_catalog', fn (Builder $builder) => $builder->fromSub($query, 'advisory_ranges'));

        return $relationship;
    }
}
