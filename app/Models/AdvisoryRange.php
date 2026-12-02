<?php

namespace App\Models;

use App\Feeds\CatalogReadContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class AdvisoryRange extends Model
{
    protected static function booted(): void
    {
        $guard = function (self $range): void {
            if (CatalogReadContext::writerFenced() && DB::table('advisories')
                ->whereIn('id', array_filter([$range->advisory_id, $range->getRawOriginal('advisory_id')]))->where('source', 'wordfence')->exists()) {
                throw new \RuntimeException('Versioned Wordfence ranges require the fenced catalog builder.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['from_inclusive' => 'boolean', 'to_inclusive' => 'boolean'];
    }
}
