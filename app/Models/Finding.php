<?php

namespace App\Models;

use App\Feeds\CatalogReadContext;
use App\Models\Concerns\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class Finding extends Model
{
    use BelongsToTenant;

    protected static function booted(): void
    {
        static::saving(function (self $finding) {
            if ($finding->isDirty('status') && $finding->status === 'ignored') {
                $user = User::find($finding->ignored_by);
                $team = Team::find($finding->team_id ?? app(TenantContext::class)->id());
                if (! is_string($finding->ignored_reason) || trim($finding->ignored_reason) === ''
                    || ! $user || ! $team || ! $user->belongsToTeam($team)) {
                    throw ValidationException::withMessages(['ignored_reason' => 'Ignoring a finding requires a reason and a team member.']);
                }
            }
        });
    }

    protected $guarded = ['id', 'team_id'];

    protected function casts(): array
    {
        return ['kev_alert_pending' => 'boolean', 'kev' => 'boolean', 'affects_current_version' => 'boolean', 'matched_ranges' => 'array', 'first_seen_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }

    public function component()
    {
        return $this->belongsTo(Component::class);
    }

    public function advisory()
    {
        return $this->belongsTo(app(CatalogReadContext::class)->advisoryModel(), 'advisory_id');
    }

    public function events()
    {
        return $this->hasMany(FindingEvent::class);
    }
}
