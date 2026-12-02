<?php

namespace App\Jobs;

use App\Alerts\AlertDelivery;
use App\Alerts\AlertPlanner;
use App\Alerts\CloudAlertProgress;
use App\Models\AlertChannel;
use App\Models\FindingEvent;
use App\Models\NotificationLog;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class RecoverAlerts implements ShouldQueue
{
    use Queueable;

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
            app(CloudAlertProgress::class)->start('recover-fanout', $this->cloudOperationId ?? $this->job?->uuid());

            return;
        }
        foreach (Team::select('id')->cursor() as $team) {
            $context->run($team->id, function () use ($team) {
                FindingEvent::whereIn('event', ['detected', 'reopened', 'became_kev'])->whereNull('alerts_dispatched_at')->select('id')->chunkById(100, function ($events) use ($team) {
                    foreach ($events as $event) {
                        DispatchAlerts::dispatch($team->id, $event->id);
                    }
                });
                NotificationLog::where('result', 'sending')->where('attempted_at', '<', now()->subHour())->select('id')->chunkById(100, function ($logs) use ($team) {
                    app(AlertDelivery::class)->failed($team->id, $logs->pluck('id')->all());
                });
                NotificationLog::where('result', 'pending')->orderBy('id')->chunkById(200, function ($logs) {
                    foreach ($logs->groupBy(fn ($log) => $log->alert_channel_id.'|'.($log->digest_run_id ?? 'immediate').'|'.$log->kind) as $group) {
                        $channel = AlertChannel::find($group->first()->alert_channel_id);
                        if (! $channel) {
                            foreach ($group as $log) {
                                $log->update(['result' => 'skipped', 'error' => 'Channel was removed.']);
                            }

                            continue;
                        }
                        foreach ($group->chunk($channel->type === 'email' ? 200 : 10) as $chunk) {
                            app(AlertPlanner::class)->queue($chunk->pluck('id')->all(), $channel);
                        }
                    }
                });
            });
        }
    }
}
