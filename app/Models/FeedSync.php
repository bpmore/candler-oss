<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedSync extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'request_started_at' => 'immutable_datetime',
            'data_as_of' => 'immutable_datetime', 'retry_after' => 'immutable_datetime',
        ];
    }
}
