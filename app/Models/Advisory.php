<?php

namespace App\Models;

use App\Feeds\CatalogReadContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Advisory extends Model
{
    protected static function booted(): void
    {
        $guard = function (self $advisory): void {
            if (($advisory->source === 'wordfence' || $advisory->getRawOriginal('source') === 'wordfence') && CatalogReadContext::writerFenced()) {
                throw new \RuntimeException('Versioned Wordfence identities are written only by the fenced catalog builder.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected $hidden = ['catalog_identity_only'];

    protected function casts(): array
    {
        return [
            'catalog_identity_only' => 'boolean', 'raw' => 'array', 'cve_ids' => 'array', 'cvss_score' => 'float',
            'published_at' => 'immutable_datetime', 'source_updated_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime', 'last_ingested_at' => 'immutable_datetime',
        ];
    }

    public function ranges(): HasMany
    {
        return $this->hasMany(AdvisoryRange::class);
    }
}
