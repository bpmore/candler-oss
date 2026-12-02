<?php

namespace App\Jobs;

use App\Inventory\CloudInventoryProgress;
use App\Inventory\Inventory;
use App\Models\Asset;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class SweepRepositories implements ShouldQueue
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
        $this->onQueue('inventory');
    }

    public function handle(TenantContext $context): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            (new CloudInventoryProgress)->start('repository-fanout', null,
                $this->cloudOperationId ?? $this->job?->uuid());

            return;
        }
        Asset::withoutGlobalScope('tenant')->where('type', 'github_repo')->whereIn('team_id', Team::select('id'))->select(['id', 'team_id'])->chunkById(100, function ($assets) use ($context) {
            foreach ($assets as $asset) {
                $context->run((int) $asset->team_id, fn () => app(Inventory::class)->locked($asset->id, fn ($current) => app(Inventory::class)->pending($current)));
            }
        });
    }
}
