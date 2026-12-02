<?php
namespace App\Jobs;
use App\Inventory\{Inventory,WordPressScan};
use App\Models\{Asset,Finding,KevEntry,Team};
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
class UpdateFindingKev implements ShouldQueue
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
    public function handle(TenantContext $context): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            (new \App\Inventory\CloudInventoryProgress)->start('kev-fanout', $this->cloudSyncId ?? null, $this->cloudOperationId ?? null);
            return;
        }
        foreach (Team::select('id')->cursor() as $team) $context->run($team->id, function () {
            Asset::select('id')->chunkById(100,function ($assets) {
                foreach ($assets as $asset) app(Inventory::class)->locked($asset->id, function (Asset $asset) {
                    Finding::whereIn('component_id',$asset->components()->select('id'))->with('advisory')->chunkById(100,function ($findings) {
                        foreach ($findings as $finding) {
                            $kev = KevEntry::whereIn('cve_id',$finding->advisory->cve_ids)->exists();
                            if ($kev === $finding->kev) continue;
                            $finding->update(['kev'=>$kev,'kev_alert_pending'=>$kev && $finding->affects_current_version === null]);
                            if ($kev && $finding->affects_current_version === true) app(\App\Inventory\FindingReconciler::class)->event($finding,'became_kev');
                        }
                    });
                });
            });
        });
    }
}
