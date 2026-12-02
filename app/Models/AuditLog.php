<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AuditLog extends Model
{
    protected $table = 'audit_log';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public static function record(int $teamId, string $action, Model $subject, array $details = []): void
    {
        static::create([
            'team_id' => $teamId, 'user_id' => Auth::id(), 'action' => $action,
            'subject_type' => $subject::class, 'subject_id' => $subject->getKey(), 'details' => $details,
        ]);
    }
    public function user() { return $this->belongsTo(\App\Models\User::class); }

}
