<?php

namespace App\Findings;

use App\Feeds\CatalogReadContext;
use App\Inventory\FindingRows;
use App\Models\Finding;
use App\Models\KevEntry;
use Illuminate\Support\Collection;

final class FindingCatalog
{
    /** Group slim metadata first; load notices only for the rows actually displayed. */
    public function rows(?int $assetId = null, bool $activeAssetsOnly = false): Collection
    {
        $query = Finding::with([
            'advisory:id,source,source_id,title,cve_ids,severity,cvss_score',
            'component', 'component.asset' => fn ($q) => $q->withTrashed(),
        ])->orderBy('id');
        if ($assetId) {
            $query->whereHas('component', fn ($q) => $q->where('asset_id', $assetId));
        }
        if ($activeAssetsOnly) {
            $query->whereHas('component', fn ($q) => $q->whereNull('removed_at')->whereHas('asset'));
        }

        return collect(app(FindingRows::class)->for($query->get(), array_fill_keys(KevEntry::pluck('cve_id')->all(), true)));
    }

    public function loadSourceNotices(Collection $rows): void
    {
        $records = $rows->flatMap(fn ($row) => $row['records'])->unique('id');
        if ($records->isEmpty()) {
            return;
        }
        $catalog = app(CatalogReadContext::class)->advisoryModel();
        $advisories = $catalog::whereIn('id', $records->pluck('advisory_id')->unique())->get(['id', 'raw'])->keyBy('id');
        foreach ($records as $record) {
            if ($advisory = $advisories->get($record->advisory_id)) {
                $record->advisory->setAttribute('raw', $advisory->raw);
            }
        }
    }

    public function group(int $findingId, ?string $identifier = null): array
    {
        $finding = Finding::with('advisory')->findOrFail($findingId);
        $identifiers = $finding->advisory->cve_ids ?: [$finding->advisory->source.':'.$finding->advisory->source_id];
        $identifier ??= $identifiers[0];
        abort_unless(in_array($identifier, $identifiers, true), 422, 'This identifier does not belong to this finding.');
        $records = Finding::where('component_id', $finding->component_id)->with(['advisory', 'component', 'component.asset' => fn ($q) => $q->withTrashed()])->get();
        $rows = app(FindingRows::class)->for($records, array_fill_keys(KevEntry::pluck('cve_id')->all(), true));
        $row = collect($rows)->first(fn ($row) => $row['id'] === $identifier);
        abort_unless($row, 404);

        return $row;
    }
}
