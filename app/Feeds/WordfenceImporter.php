<?php

namespace App\Feeds;

use App\Models\FeedSync;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WordfenceImporter
{
    public function import(string $path, FeedSync $sync): int
    {
        $this->requireLegacyWriter();
        $snapshot = gmdate('Y-m-d H:i:s', filemtime($path));

        return DB::transaction(function () use ($path, $sync, $snapshot) {
            $batch = [];
            $count = 0;
            foreach ((new CachedFeeds)->wordfenceRecords($path) as $record) {
                $batch[] = $record;
                $count++;
                if (count($batch) >= 100) {
                    $this->batch($batch, $sync->id, $snapshot);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $this->batch($batch, $sync->id, $snapshot);
            }
            // An older disk snapshot must not remove records received later by webhook.
            DB::table('advisories')->where('source', 'wordfence')->whereNull('withdrawn_at')
                ->where('created_at', '<=', $snapshot)
                ->where(fn ($q) => $q->whereNull('last_seen_sync_id')->orWhere('last_seen_sync_id', '!=', $sync->id))
                ->where('last_ingested_at', '<=', $snapshot)
                ->update(['withdrawn_at' => now(), 'updated_at' => now()]);

            return $count;
        });
    }

    public function normalize(array $record): array
    {
        if (! is_string($record['id'] ?? null) || $record['id'] === '' || ! is_string($record['title'] ?? null)
            || ! is_array($record['software'] ?? null)) {
            throw new RuntimeException('Wordfence record is missing id, title, or software.');
        }
        $ranges = [];
        foreach ($record['software'] as $software) {
            $type = $software['type'] ?? null;
            if (! in_array($type, ['plugin', 'theme', 'core'], true) || ! is_string($software['slug'] ?? null)
                || $software['slug'] === '' || ! is_array($software['affected_versions'] ?? null)) {
                throw new RuntimeException('Invalid Wordfence software in '.$record['id']);
            }
            foreach ($software['affected_versions'] as $label => $range) {
                if (! is_array($range) || ! is_string($range['from_version'] ?? null) || ! is_string($range['to_version'] ?? null)
                    || ! is_bool($range['from_inclusive'] ?? null) || ! is_bool($range['to_inclusive'] ?? null)) {
                    throw new RuntimeException('Invalid Wordfence affected range in '.$record['id']);
                }
                $ranges[] = [
                    'ecosystem' => 'wp-'.$type, 'package_name' => strtolower($software['slug']),
                    'range_label' => (string) $label, 'from_version' => $range['from_version'],
                    'from_inclusive' => $range['from_inclusive'], 'to_version' => $range['to_version'],
                    'to_inclusive' => $range['to_inclusive'],
                ];
            }
        }
        $score = $record['cvss']['score'] ?? null;
        if ($score !== null && (! is_numeric($score) || $score < 0 || $score > 10)) {
            throw new RuntimeException('Invalid Wordfence CVSS score.');
        }

        return [
            'advisory' => [
                'source' => 'wordfence', 'source_id' => $record['id'], 'title' => $record['title'],
                'summary' => $record['description'] ?? null,
                'cve_ids' => json_encode(FeedData::cves([$record['cve'] ?? null]), JSON_THROW_ON_ERROR),
                'cvss_score' => $score, 'cvss_vector' => $record['cvss']['vector'] ?? null,
                'severity' => $record['cvss']['rating'] ?? 'Unknown',
                'published_at' => FeedData::date($record['published'] ?? null),
                'source_updated_at' => FeedData::date($record['updated'] ?? null),
                'source_updated_key' => FeedData::timeKey($record['updated'] ?? null),
                'raw' => json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ],
            'ranges' => $ranges,
        ];
    }

    public function batch(array $records, int $syncId, string $snapshot, bool $webhook = false): void
    {
        $this->requireLegacyWriter();
        $ids = array_column($records, 'id');
        $existing = DB::table('advisories')->where('source', 'wordfence')->whereIn('source_id', $ids)
            ->get(['source_id', 'source_updated_at', 'source_updated_key', 'withdrawn_at', 'last_ingested_at'])->keyBy('source_id');
        $normalized = [];
        foreach ($records as $record) {
            $data = $this->normalize($record);
            $old = $existing[$record['id']] ?? null;
            $newKey = $data['advisory']['source_updated_key'];
            $oldKey = $old ? ($old->source_updated_key ?? FeedData::timeKey($old->source_updated_at)) : null;
            if ($old && (($oldKey !== null && ($newKey === null || $oldKey > $newKey))
                || ($old->withdrawn_at !== null && $old->withdrawn_at > $snapshot)
                || ($webhook && $old->withdrawn_at !== null && ($newKey === null || $newKey <= FeedData::timeKey($old->withdrawn_at))))) {
                continue;
            }
            $normalized[$record['id']] = $data;
        }
        DB::table('advisories')->where('source', 'wordfence')->whereIn('source_id', $ids)->update(['last_seen_sync_id' => $syncId]);
        if ($normalized === []) {
            return;
        }
        $now = now()->format('Y-m-d H:i:s');
        $rows = array_map(fn ($data) => $data['advisory'] + [
            'withdrawn_at' => null, 'last_ingested_at' => $now, 'last_seen_sync_id' => $syncId,
            'created_at' => $now, 'updated_at' => $now,
        ], array_values($normalized));
        DB::table('advisories')->upsert($rows, ['source', 'source_id'], array_values(array_diff(array_keys($rows[0]), ['source', 'source_id', 'created_at'])));
        $dbIds = DB::table('advisories')->where('source', 'wordfence')->whereIn('source_id', array_keys($normalized))->pluck('id', 'source_id');
        DB::table('advisory_ranges')->whereIn('advisory_id', $dbIds->values())->delete();
        $ranges = [];
        foreach ($normalized as $id => $data) {
            foreach ($data['ranges'] as $range) {
                $ranges[] = ['advisory_id' => $dbIds[$id]] + $range;
                if (count($ranges) >= 500) {
                    DB::table('advisory_ranges')->insert($ranges);
                    $ranges = [];
                }
            }
        }
        if ($ranges !== []) {
            DB::table('advisory_ranges')->insert($ranges);
        }
    }

    private function requireLegacyWriter(): void
    {
        if (CatalogReadContext::writerFenced()) {
            throw new RuntimeException('Versioned Wordfence catalogs require the resumable writer.');
        }
    }
}
