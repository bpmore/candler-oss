<?php

namespace App\Models;

use App\Jobs\DispatchAlerts;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class FindingEvent extends Model
{
    use BelongsToTenant;

    public bool $cloudDurable = false;

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if (in_array($event->event, ['detected', 'reopened', 'became_kev'], true) && ($event->cloudDurable || config('cloud-trial.durable_work'))) {
                CloudWorkItem::requireDatabaseQueue('alerts');
                $event->cloudDurable = true;
            }
        });
        static::created(function (self $event) {
            if (in_array($event->event, ['detected', 'reopened', 'became_kev'], true)) {
                $job = DispatchAlerts::dispatch((int) $event->team_id, (int) $event->id, $event->cloudDurable);
                if ($event->cloudDurable) {
                    $job->beforeCommit();
                } else {
                    $job->afterCommit();
                }
            }
        });
    }

    public $timestamps = false;

    protected $guarded = ['id', 'team_id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'immutable_datetime', 'alerts_dispatched_at' => 'immutable_datetime'];
    }

    public function finding()
    {
        return $this->belongsTo(Finding::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
