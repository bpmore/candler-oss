<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WordfenceWebhook extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'received_at' => 'immutable_datetime', 'processed_at' => 'immutable_datetime'];
    }
}
