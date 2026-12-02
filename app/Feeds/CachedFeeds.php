<?php

declare(strict_types=1);

namespace App\Feeds;

use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use RuntimeException;
use Generator;

/** Phase 1 deliberately reads local files only. Download jobs belong to Phase 3. */
final class CachedFeeds
{
    public function wordfence(string $path, array $slugs): array
    {
        $records = [];
        $count = 0;
        foreach ($this->wordfenceRecords($path) as $record) {
            $count++;
            foreach ($record['software'] as $software) {
                if (in_array(strtolower($software['slug']), $slugs, true)) {
                    $records[$record['id']] = $record;
                }
            }
        }

        return ['records' => array_values($records), 'count' => $count, 'age_seconds' => $this->age($path)];
    }

    public function wordfenceRecords(string $path): Generator
    {
        $this->assertObjectFile($path);
        $seen = [];
        foreach (Items::fromFile($path, ['decoder' => new ExtJsonDecoder(true)]) as $key => $record) {
            if (!is_array($record) || !is_string($record['id'] ?? null)
                || $record['id'] !== $key || !is_array($record['software'] ?? null)) {
                throw new RuntimeException('Invalid Wordfence record at key '.(string) $key);
            }
            if (isset($seen[$key])) {
                throw new RuntimeException('Duplicate Wordfence record ID.');
            }
            $seen[$key] = true;
            foreach ($record['software'] as $software) {
                if (!is_array($software) || !is_string($software['slug'] ?? null)
                    || !in_array($software['type'] ?? null, ['core', 'plugin', 'theme'], true)) {
                    throw new RuntimeException('Invalid Wordfence software in '.$record['id']);
                }
            }
            yield $record;
        }
        if ($seen === []) {
            throw new RuntimeException('Wordfence feed contains no records.');
        }

    }

    public function kev(string $path): array
    {
        $this->assertObjectFile($path);
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data['vulnerabilities'] ?? null) || $data['vulnerabilities'] === []) {
            throw new RuntimeException('KEV feed has no vulnerabilities list.');
        }
        $ids = [];
        foreach ($data['vulnerabilities'] as $entry) {
            $id = $entry['cveID'] ?? null;
            if (!is_string($id) || !preg_match('/^CVE-\d{4}-\d{4,}$/D', $id)) {
                throw new RuntimeException('KEV entry has an invalid cveID.');
            }
            $ids[$id] = true;
        }
        if (isset($data['count']) && $data['count'] !== count($data['vulnerabilities'])) {
            throw new RuntimeException('KEV count does not match its entries.');
        }

        if (count($ids) !== count($data['vulnerabilities'])) {
            throw new RuntimeException('Duplicate KEV cveID.');
        }

        return ['ids' => $ids, 'entries' => $data['vulnerabilities'], 'count' => count($ids), 'age_seconds' => $this->age($path)];
    }

    private function assertObjectFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Missing or unreadable cache: '.basename($path));
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open feed cache.');
        }
        try {
            do {
                $char = fgetc($stream);
            } while ($char !== false && ctype_space($char));
            if ($char !== '{') {
                throw new RuntimeException('Feed root must be a JSON object: '.basename($path));
            }
        } finally {
            fclose($stream);
        }
    }

    private function age(string $path): int
    {
        return max(0, time() - filemtime($path));
    }
}
