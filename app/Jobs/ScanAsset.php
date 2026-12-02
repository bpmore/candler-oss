<?php

namespace App\Jobs;

use App\Feeds\CatalogReadContext;
use App\GitHub\GitHubApiException;
use App\Inventory\FindingReconciler;
use App\Inventory\Inventory;
use App\Inventory\RepositoryScan;
use App\Inventory\WordPressScan;
use App\Models\Asset;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ScanAsset implements ShouldQueue
{
    use Queueable;

    public bool $cloudDurable = false;

    public int $tries = 3;

    public int $timeout = 240;

    public function __construct(public int $teamId, public int $assetId, public ?int $revision = null, bool $durable = false)
    {
        $this->cloudDurable = $durable || (bool) config('cloud-trial.durable_work') || CatalogReadContext::writerFenced();
        $this->onQueue('inventory');
    }

    public function handle(TenantContext $context, Inventory $inventory): void
    {
        if (! Team::find($this->teamId)) {
            return;
        }
        $context->run($this->teamId, function () use ($inventory) {
            if (! Asset::find($this->assetId)) {
                return;
            }
            $asset = Asset::findOrFail($this->assetId);
            if ($asset->type === 'github_repo') {
                try {
                    app(RepositoryScan::class)->run($asset);
                } catch (\RuntimeException $error) {
                    $message = (get_class($error) === \RuntimeException::class || $error instanceof GitHubApiException) ? $error->getMessage() : 'Repository import failed. Existing inventory was kept.';
                    $inventory->locked($this->assetId, function (Asset $current) use ($asset, $message) {
                        if ((int) $current->inventory_revision !== (int) $asset->inventory_revision) {
                            return;
                        }
                        foreach ($current->activeComponents()->get() as $component) {
                            app(FindingReconciler::class)->error($component, $message);
                        }
                        $current->update(['last_scan_status' => 'error', 'last_scan_error' => $message]);
                    });
                }
            } else {
                $inventory->locked($this->assetId, fn (Asset $asset) => app(WordPressScan::class)->run($asset, ($this->cloudDurable ?? false) || (bool) config('cloud-trial.durable_work') || CatalogReadContext::writerFenced()));
            }
        });
    }

    public function failed(?Throwable $error): void
    {
        app(TenantContext::class)->run($this->teamId, function () {
            $asset = Asset::find($this->assetId);
            if (! $asset) {
                return;
            }
            app(Inventory::class)->locked($asset->id, function (Asset $asset) {
                if ($this->revision !== null && (int) $asset->inventory_revision !== $this->revision) {
                    return;
                }
                if ($asset->last_scan_status !== 'pending') {
                    return;
                }
                foreach ($asset->activeComponents()->get() as $component) {
                    app(FindingReconciler::class)->error($component, 'Scan failed. Try Scan now or ask your team admin.');
                }
                $asset->update(['last_scan_status' => 'error', 'last_scan_error' => 'Scan failed. Try again or ask your team admin.']);
            });
        });
    }
}
