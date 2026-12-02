<?php

namespace App\Jobs;

use App\Alerts\AlertPlanner;
use App\Alerts\CloudAlertProgress;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchAlerts implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public ?int $timeout = null;

    public bool $cloudDurable = false;

    public function __construct(public int $teamId, public int $eventId, bool $durable = false)
    {
        if ($durable || config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('alerts');
    }

    public function handle(TenantContext $context, AlertPlanner $planner): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            app(CloudAlertProgress::class)->startEvent($this->teamId, $this->eventId);

            return;
        }
        if (! Team::find($this->teamId)) {
            return;
        }
        $context->run($this->teamId, fn () => $planner->plan($this->eventId));
    }
}
