<?php
namespace App\Jobs;
use App\Models\{Asset,Team};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
class RematchWordPress implements ShouldQueue
{
    use Queueable;
    public ?int $timeout = null;
    public ?string $cloudOperationId = null;
    public function __construct(public bool $cloudDurable = false, public ?int $cloudSyncId = null)
    {
        if ($cloudDurable || config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
            $this->cloudOperationId = (string) \Illuminate\Support\Str::uuid();
        }
        $this->onQueue('inventory');
    }
    public function handle(): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            (new \App\Inventory\CloudInventoryProgress)->start('wordpress-fanout', $this->cloudSyncId ?? null, $this->cloudOperationId ?? null);
            return;
        }
        Asset::withoutGlobalScope('tenant')->where('type','wordpress_site')->whereIn('team_id',Team::select('id'))->select(['id','team_id'])->chunkById(100,function ($assets) {
            foreach ($assets as $asset) app(\App\Tenancy\TenantContext::class)->run((int)$asset->team_id, function () use ($asset) {
                app(\App\Inventory\Inventory::class)->locked($asset->id, fn ($scopedAsset) => app(\App\Inventory\Inventory::class)->pending($scopedAsset));
            });
        });
    }
}
