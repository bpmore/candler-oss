<?php

declare(strict_types=1);

namespace App\Inventory;

use Illuminate\Support\Collection;

/** Group metadata by CVE without hiding a current match behind a resolved source record. */
final class FindingRows
{
    public function for(Collection $findings, ?array $kevIds = null): array
    {
        $rows = [];
        foreach ($findings as $finding) {
            $ids = $finding->advisory->cve_ids ?: [$finding->advisory->source.':'.$finding->advisory->source_id];
            foreach ($ids as $id) {
                $key = $finding->component_id.'|'.$id;
                $rows[$key] ??= ['id' => $id, 'finding' => $finding, 'records' => [], 'kev' => false];
                $rows[$key]['records'][] = $finding;
                $rows[$key]['kev'] = $rows[$key]['kev'] || $finding->kev;
                if (count($finding->matched_ranges) > count($rows[$key]['finding']->matched_ranges)) {
                    $rows[$key]['finding'] = $finding;
                }
            }
        }
        foreach ($rows as &$row) {
            if ($kevIds !== null) $row['kev'] = isset($kevIds[$row['id']]);
            $row['severity'] = \App\Alerts\Severity::display(collect($row['records'])->sortByDesc(fn ($record) => \App\Alerts\Severity::rank($record->advisory->severity))->first()->advisory->severity);
            $row['first_seen_at'] = collect($row['records'])->min('first_seen_at');
            $records = collect($row['records']);
            $states = $records->pluck('affects_current_version');
            $row['affects_current_version'] = $states->containsStrict(true) ? true
                : ($states->containsStrict(null) ? null : false);
            $relevant = $records->filter(fn ($record) => $record->affects_current_version === $row['affects_current_version']);
            $row['status'] = $relevant->sortBy(fn ($record) => array_search($record->status, ['open', 'acknowledged', 'ignored', 'resolved'], true))->first()->status;
        }
        unset($row);

        return array_values($rows);
    }
}
