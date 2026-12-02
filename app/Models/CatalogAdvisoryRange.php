<?php

namespace App\Models;

use App\Feeds\CatalogReadContext;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

class CatalogAdvisoryRange extends AdvisoryRange
{
    protected $table = 'advisory_ranges';

    protected static function booted(): void
    {
        static::addGlobalScope('published_catalog', function (Builder $builder): void {
            $builder->fromSub(app(CatalogReadContext::class)->ranges(), 'advisory_ranges');
        });
        static::saving(fn () => throw new RuntimeException('Published range read models cannot be saved.'));
        static::deleting(fn () => throw new RuntimeException('Published range read models cannot be deleted.'));
    }
}
