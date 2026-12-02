<?php

namespace App\Inventory;

use App\Jobs\ContinueCloudWork;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\Finding;
use App\Models\KevEntry;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** A saved asset cursor replaces an unbounded all-tenant loop. */
class CloudInventoryProgress
{
    public function start(string $kind, ?int $syncId, ?string $operationId): CloudWorkItem
    {
        if (! in_array($kind, ['wordpress-fanout', 'kev-fanout', 'repository-fanout'], true)) {
            throw new RuntimeException('Unknown inventory fanout.');
        }
        CloudWorkItem::requireDatabaseQueue();

        return DB::transaction(function () use ($kind, $syncId, $operationId): CloudWorkItem {
            $work = CloudWorkItem::firstOrCreate(['identity' => hash('sha256', $kind.':'.($syncId ?? $operationId ?? Str::uuid()))],
                ['kind' => $kind, 'payload' => ['stop_at' => (int) Asset::withoutGlobalScope('tenant')->max('id')],
                    'progress' => ['cursor' => 0]]);
            if ($work->wasRecentlyCreated) {
                ContinueCloudWork::dispatch($work->id)->beforeCommit();
            }

            return $work;
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        if ($work->kind === 'kev-fanout') {
            CloudWorkItem::requireDatabaseQueue('alerts');
        }
        $asset = Asset::withoutGlobalScope('tenant')->whereIn('team_id', Team::select('id'))
            ->where('id', '>', $work->progress['cursor'])->where('id', '<=', $work->payload['stop_at'])
            ->when($work->kind === 'wordpress-fanout', fn ($query) => $query->where('type', 'wordpress_site'))
            ->when($work->kind === 'repository-fanout', fn ($query) => $query->where('type', 'github_repo'))
            ->orderBy('id')->first(['id', 'team_id']);
        if (! $asset) {
            $work->finish($token);

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $asset->id;
        $work->advance($token, 'start', $progress, function () use ($work, $asset): void {
            app(TenantContext::class)->run((int) $asset->team_id, function () use ($work, $asset): void {
                if (! Asset::find($asset->id)) {
                    return;
                }
                app(Inventory::class)->locked($asset->id, function (Asset $current) use ($work): void {
                    if (in_array($work->kind, ['wordpress-fanout', 'repository-fanout'], true)) {
                        app(Inventory::class)->pending($current, true);

                        return;
                    }
                    Finding::whereIn('component_id', $current->components()->select('id'))->with('advisory')
                        ->chunkById(100, function ($findings): void {
                            foreach ($findings as $finding) {
                                $kev = KevEntry::whereIn('cve_id', $finding->advisory->cve_ids)->exists();
                                if ($kev === $finding->kev) {
                                    continue;
                                }
                                $finding->update(['kev' => $kev, 'kev_alert_pending' => $kev && $finding->affects_current_version === null]);
                                if ($kev && $finding->affects_current_version === true) {
                                    app(FindingReconciler::class)->event($finding, 'became_kev', true);
                                }
                            }
                        });
                });
            });
        });
    }
}
