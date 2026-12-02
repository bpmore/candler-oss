<?php

namespace App\Jobs;

use App\Alerts\AlertPlanner;
use App\Alerts\CloudAlertProgress;
use App\Models\AlertChannel;
use App\Models\AlertRule;
use App\Models\DigestRun;
use App\Models\NotificationLog;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SendDigests implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public ?int $timeout = null;

    public bool $cloudDurable = false;

    public ?string $cloudOperationId = null;

    public function __construct()
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
            $this->cloudOperationId = (string) Str::uuid();
        }
        $this->onQueue('alerts');
    }

    public function handle(TenantContext $context): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            app(CloudAlertProgress::class)->start('digest-fanout', $this->cloudOperationId ?? $this->job?->uuid());

            return;
        }
        foreach (Team::select('id')->cursor() as $team) {
            $context->run($team->id, function () {
                $rule = AlertRule::first();
                if (! $rule) {
                    return;
                }
                $local = now()->timezone($rule->timezone);
                if ($rule->mode === 'daily_digest' && $local->hour < $rule->digest_hour) {
                    return;
                }
                foreach (AlertChannel::all() as $channel) {
                    DB::transaction(function () use ($rule, $local, $channel) {
                        // If rules changed to immediate, release waiting work without a daily reservation.
                        $run = null;
                        if ($rule->mode === 'daily_digest') {
                            $run = DigestRun::firstOrCreate(['alert_channel_id' => $channel->id, 'local_date' => $local->toDateString()], ['created_at' => now()]);
                            if (! $run->wasRecentlyCreated) {
                                return;
                            }
                        }
                        $logs = NotificationLog::where('alert_channel_id', $channel->id)->where('result', 'waiting')->lockForUpdate()->get();
                        foreach ($logs as $log) {
                            $log->update(['result' => 'pending', 'digest_run_id' => $run?->id]);
                        }
                        foreach ($logs->chunk($channel->type === 'email' ? 200 : 10) as $chunk) {
                            app(AlertPlanner::class)->queue($chunk->pluck('id')->all(), $channel);
                        }
                    });
                }
            });
        }
    }
}
