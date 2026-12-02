<?php

namespace App\Feeds;

use App\Models\FeedSync;
use App\Models\KevEntry;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class KevImporter
{
    public function rows(string $path, int $syncId): array
    {
        $data = (new CachedFeeds)->kev($path);
        $rows = [];
        foreach ($data['entries'] as $entry) {
            foreach (['dateAdded', 'dueDate'] as $field) {
                if (!is_string($entry[$field] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $entry[$field]) || FeedData::date($entry[$field]) === null) {
                    throw new RuntimeException('Invalid KEV '.$field);
                }
            }
            if (!is_string($entry['knownRansomwareCampaignUse'] ?? null)) {
                throw new RuntimeException('Missing KEV ransomware-use field.');
            }
            $rows[] = [
                'cve_id' => $entry['cveID'], 'date_added' => $entry['dateAdded'], 'due_date' => $entry['dueDate'],
                'known_ransomware_use' => $entry['knownRansomwareCampaignUse'], 'last_seen_sync_id' => $syncId,
            ];
        }

        return $rows;
    }

    public function import(string $path, FeedSync $sync): array
    {
        $rows = $this->rows($path, $sync->id);

        return DB::transaction(function () use ($rows, $sync) {
            $before = KevEntry::pluck('cve_id')->all();
            foreach (array_chunk($rows, 100) as $batch) {
                DB::table('kev_entries')->upsert($batch, ['cve_id'], ['date_added', 'due_date', 'known_ransomware_use', 'last_seen_sync_id']);
            }
            KevEntry::where('last_seen_sync_id', '!=', $sync->id)->delete();

            return [
                'count' => count($rows), 'added' => array_values(array_diff(array_column($rows, 'cve_id'), $before)),
                'removed' => array_values(array_diff($before, array_column($rows, 'cve_id'))),
            ];
        });
    }
}
