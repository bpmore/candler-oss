<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OsvQuery extends Model
{
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected function casts(): array
    {
        return ['advisories' => 'array', 'checked_at' => 'immutable_datetime'];
    }
}
