<?php

namespace App\Jobs;

use App\Dependabot\CloudDependabotSweep;
use App\Dependabot\PreviewRefresh;
use App\Models\DependabotRepository;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/** Eligibility only. Actual network reads remain inside repository-scoped import jobs. */
class SweepDependabotPreviews implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public bool $cloudDurable = false;

    public ?string $cloudOperationId = null;

    public function __construct()
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
            $this->cloudOperationId = (string) Str::uuid();
        }
        $this->onQueue('inventory');
    }

    public function handle(TenantContext $context, PreviewRefresh $refresh): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            app(CloudDependabotSweep::class)->start($this->cloudOperationId ?? $this->job?->uuid());

            return;
        }
        if (! config('candler.dependabot.enabled')) {
            return;
        }
        $due = DependabotRepository::withoutGlobalScope('tenant')->where('enabled', true)->where('automatic_refresh', true)->where('status', 'success')
            ->whereNotNull('last_success_at')->where('last_attempt_at', '<=', now()->utc()->subHours(6))->whereIn('team_id', Team::select('id'))
            ->orderBy('last_attempt_at')->orderBy('id')->limit(200)->get(['id', 'team_id', 'asset_id']);
        foreach ($due as $candidate) {
            $context->run((int) $candidate->team_id, function () use ($candidate, $refresh) {
                if ($preview = DependabotRepository::find($candidate->id)) {
                    $refresh->request($preview, automatic: true);
                }
            });
        }
    }
}
