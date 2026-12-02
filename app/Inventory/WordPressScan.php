<?php

namespace App\Inventory;

use App\Feeds\CatalogReadContext;
use App\Matching\WordPressMatcher;
use App\Models\Asset;
use App\Models\CatalogAdvisory;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;

final class WordPressScan
{
    public function run(Asset $asset, bool $durable = false): void
    {
        if ($durable) {
            CloudWorkItem::requireDatabaseQueue('alerts');
        }
        $components = $asset->activeComponents()->get();
        $ready = collect(['wordfence', 'kev'])->every(fn ($source) => FeedSync::where('source', $source)->where('status', 'success')->whereIn('mode', ['cache', 'download'])->exists());
        foreach ($components as $component) {
            if (! $ready) {
                app(FindingReconciler::class)->error($component, 'Wordfence and KEV must both sync successfully before matching.');

                continue;
            }
            $catalog = app(CatalogReadContext::class)->advisoryModel();
            $records = $catalog === CatalogAdvisory::class
                ? $catalog::forPackage($component->ecosystem, $component->name)->get()
                : $catalog::where('source', 'wordfence')->whereNull('withdrawn_at')->whereHas('ranges', fn ($q) => $q->where('ecosystem', $component->ecosystem)->where('package_name', $component->name))->get();
            $result = app(WordPressMatcher::class)->match($component->ecosystem, $component->name, $component->version, $records->pluck('raw'));
            if ($result->status === 'error') {
                app(FindingReconciler::class)->error($component, implode(' ', $result->errors));

                continue;
            }
            $component->update(['check_status' => $result->status, 'checked_version' => $component->version, 'last_checked_at' => now(), 'check_error' => $result->status === 'not_checked' ? 'not covered by the Wordfence catalog' : null]);
            $matches = [];
            foreach ($result->matches as $match) {
                $matches[] = ['advisory' => $records->firstWhere('source_id', $match['record_id']), 'ranges' => $match['ranges']];
            }
            app(FindingReconciler::class)->apply($component, $matches, $durable);
        }
        $states = $components->fresh()->pluck('check_status');
        $status = $states->contains('error') ? 'error' : ($states->contains('not_checked') ? 'partial' : ($components->isEmpty() ? 'not_checked' : 'success'));
        $asset->update(['last_scanned_at' => now(), 'last_scan_status' => $status, 'last_scan_error' => $status === 'error' ? 'Some components could not be checked. See their reasons below.' : null, 'last_scan_reason' => $components->isEmpty() ? 'no components' : ($status === 'partial' ? 'some components are not covered' : null)]);
    }
}
