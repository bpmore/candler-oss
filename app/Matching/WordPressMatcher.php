<?php

declare(strict_types=1);

namespace App\Matching;

use InvalidArgumentException;

/** Pure matching only. Input records use the Wordfence V3 production schema. */
final class WordPressMatcher
{
    public function match(string $ecosystem, string $slug, mixed $version, iterable $advisories): MatchResult
    {
        $types = ['wp-plugin' => 'plugin', 'wp-theme' => 'theme', 'wp-core' => 'core'];
        if (!isset($types[$ecosystem]) || trim($slug) === '') {
            return new MatchResult('error', errors: ['Unsupported ecosystem or empty slug.']);
        }

        try {
            $version = $this->normalizeVersion($version);
        } catch (InvalidArgumentException $error) {
            return new MatchResult('error', errors: [$error->getMessage()]);
        }

        $matches = $decisions = $errors = [];
        $covered = false;
        foreach ($advisories as $record) {
            if (!is_array($record) || !isset($record['id']) || !is_string($record['id'])
                || !isset($record['software']) || !is_array($record['software'])) {
                $errors[] = 'Malformed Wordfence record: expected id and software.';
                continue;
            }
            foreach ($record['software'] as $software) {
                if (!is_array($software)) {
                    $errors[] = 'Malformed software entry in '.$record['id'];
                    continue;
                }
                if (($software['type'] ?? null) !== $types[$ecosystem]
                    || !is_string($software['slug'] ?? null)
                    || strcasecmp($software['slug'], $slug) !== 0) {
                    continue;
                }
                $covered = true;
                $ranges = $software['affected_versions'] ?? null;
                if (!is_array($ranges) || $ranges === []) {
                    $errors[] = 'Missing affected_versions in '.$record['id'];
                    continue;
                }
                foreach ($ranges as $label => $range) {
                    $decision = [
                        'record_id' => $record['id'],
                        'cve_ids' => $this->cveIds($record['cve'] ?? null),
                        'range_label' => (string) $label,
                        'range' => $range,
                    ];
                    try {
                        $affected = $this->inRange($version, $range);
                        $decisions[] = $decision + ['affected' => $affected];
                        if ($affected) {
                            $id = $record['id'];
                            if (!isset($matches[$id])) {
                                $matches[$id] = [
                                    'record_id' => $id,
                                    'title' => $record['title'] ?? '(untitled)',
                                    'cve_ids' => $decision['cve_ids'],
                                    'severity' => $record['cvss']['rating'] ?? 'Unknown',
                                    'cvss_score' => $record['cvss']['score'] ?? null,
                                    'ranges' => [],
                                    'references' => $record['references'] ?? [],
                                    'copyrights' => $record['copyrights'] ?? null,
                                ];
                            }
                            $matches[$id]['ranges'][] = ['label' => (string) $label, 'range' => $range];
                        }
                    } catch (InvalidArgumentException $error) {
                        $message = $record['id'].' range '.(string) $label.': '.$error->getMessage();
                        $errors[] = $message;
                        $decisions[] = $decision + ['affected' => null, 'error' => $message];
                    }
                }
            }
        }

        return new MatchResult(
            $errors !== [] ? 'error' : ($matches !== [] ? 'matched' : ($covered ? 'clean' : 'not_checked')),
            array_values($matches),
            $decisions,
            $errors,
        );
    }

    /** PHP accepts arbitrary text in version_compare; reject that text first. */
    public function normalizeVersion(mixed $version): string
    {
        if (!is_string($version)) {
            throw new InvalidArgumentException('Version must be a string.');
        }
        $version = preg_replace('/^v/i', '', trim($version));
        if (!preg_match('/^\d+(?:[._-]\d+)*(?:[._+-]?(?:dev|alpha|a|beta|b|rc|pl|p)\d*)?$/iD', $version)) {
            throw new InvalidArgumentException('Version cannot be compared sensibly.');
        }

        return $version;
    }

    private function inRange(string $version, mixed $range): bool
    {
        if (!is_array($range)) {
            throw new InvalidArgumentException('Range must be an object.');
        }
        foreach (['from_version', 'to_version'] as $field) {
            if (!isset($range[$field]) || !is_string($range[$field])) {
                throw new InvalidArgumentException('Missing or invalid '.$field);
            }
        }
        foreach (['from_inclusive', 'to_inclusive'] as $field) {
            if (!array_key_exists($field, $range) || !is_bool($range[$field])) {
                throw new InvalidArgumentException('Missing or invalid '.$field);
            }
        }
        $from = $range['from_version'] === '*' ? null : $this->normalizeVersion($range['from_version']);
        $to = $range['to_version'] === '*' ? null : $this->normalizeVersion($range['to_version']);
        if ($from !== null && $to !== null && version_compare($from, $to, '>')) {
            throw new InvalidArgumentException('Lower bound exceeds upper bound.');
        }

        return ($from === null || version_compare($version, $from, $range['from_inclusive'] ? '>=' : '>'))
            && ($to === null || version_compare($version, $to, $range['to_inclusive'] ? '<=' : '<'));
    }

    private function cveIds(mixed $value): array
    {
        // The documented field is cve (string|null), never a guessed cves field.
        if (!is_string($value)) {
            return [];
        }
        preg_match_all('/\bCVE-\d{4}-\d{4,}\b/i', $value, $ids);

        return array_values(array_unique(array_map('strtoupper', $ids[0])));
    }
}
