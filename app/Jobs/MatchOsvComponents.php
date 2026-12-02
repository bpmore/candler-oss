<?php
namespace App\Jobs;

use App\Feeds\OsvClient;
use App\Inventory\{Inventory,FindingReconciler};
use App\Models\{Asset,FeedSync,Team};
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class MatchOsvComponents implements ShouldQueue
{
    use Queueable;
    public int $tries=1;
    public int $timeout=1800;
    public bool $cloudDurable = false;
    public function __construct(public int $teamId, public int $assetId, public int $revision) { if (config('cloud-trial.durable_work')) { $this->cloudDurable = true; $this->timeout = 25; } $this->onQueue('inventory'); }
    public function handle(TenantContext $context): void
    {
        if (!Team::find($this->teamId)) return;
        $context->run($this->teamId,function () {
            $asset=Asset::find($this->assetId);
            if (!$asset || $asset->type!=='github_repo' || (int)$asset->inventory_revision!==$this->revision) return;
            $components=$asset->activeComponents()->where('status','matchable')->get();
            try {
                if ($components->isNotEmpty() && !FeedSync::where('source','kev')->where('status','success')->whereIn('mode',['cache','download'])->exists()) throw new RuntimeException('CISA KEV must sync successfully before matching.');
                if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
                    (new \App\Feeds\CloudOsvProgress)->start($components->map(fn ($component) => ['ecosystem' => $component->ecosystem, 'name' => $component->name, 'version' => $component->version])->all(), false,
                        ['team_id' => $this->teamId, 'asset_id' => $this->assetId, 'revision' => $this->revision,
                            'components' => $components->map(fn ($component) => ['id' => $component->id, 'version' => $component->version])->all()]);
                    return;
                }
                $results=app(OsvClient::class)->queryBatch($components->map(fn ($c)=>['ecosystem'=>$c->ecosystem,'name'=>$c->name,'version'=>$c->version])->all());
                app(Inventory::class)->locked($asset->id,function (Asset $current) use ($components,$results) {
                    if ((int)$current->inventory_revision!==$this->revision) return;
                    foreach ($components as $index=>$snapshot) {
                        $component=$current->activeComponents()->findOrFail($snapshot->id);
                        if ($component->version!==$snapshot->version) throw new RuntimeException('Inventory changed during the OSV check. Scan again.');
                        $matches=array_map(fn ($a)=>['advisory'=>$a,'ranges'=>[]],$results[$index]['advisories']);
                        app(FindingReconciler::class)->apply($component,$matches);
                        $component->update(['check_status'=>$matches?'matched':'clean','checked_version'=>$component->version,'last_checked_at'=>$results[$index]['checked_at'],'check_error'=>null]);
                    }
                    $unchecked=$current->activeComponents()->whereNotIn('check_status',['matched','clean'])->count();
                    $current->update(['last_scan_status'=>$unchecked ? ($components->isEmpty()?'not_checked':'partial') : 'success','last_scanned_at'=>now(),'last_scan_error'=>null,'last_scan_reason'=>$unchecked?'some dependencies have no comparable exact version':null]);
                });
            } catch (RuntimeException $error) {
                $this->error(get_class($error)===RuntimeException::class ? $error->getMessage() : 'OSV check failed. Existing findings were kept.');
            }
        });
    }
    private function error(string $message): void
    {
        $asset=Asset::find($this->assetId);
        if (!$asset) return;
        app(Inventory::class)->locked($asset->id,function (Asset $current) use ($message) {
            if ((int)$current->inventory_revision!==$this->revision) return;
            foreach ($current->activeComponents()->where('status','matchable')->get() as $component) app(FindingReconciler::class)->error($component,$message);
            $current->update(['last_scan_status'=>'error','last_scan_error'=>$message]);
        });
    }
    public function failed(?\Throwable $error): void
    {
        app(TenantContext::class)->run($this->teamId,fn ()=>$this->error('OSV check failed. Existing findings were kept. Try Scan now.'));
    }
}
