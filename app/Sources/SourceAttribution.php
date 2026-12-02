<?php

namespace App\Sources;

use App\Models\Advisory;

/** Source text stays text. Links are for display only and are never fetched. */
final class SourceAttribution
{
    public function forAdvisory(Advisory $advisory): array
    {
        $raw = is_array($advisory->raw) ? $advisory->raw : [];
        $name = match ($advisory->source) {
            'wordfence' => 'Wordfence Intelligence',
            'osv' => 'OSV',
            default => (string) $advisory->source,
        };
        $url = null;
        if ($advisory->source === 'wordfence') {
            $references = is_array($raw['references'] ?? null) ? $raw['references'] : [];
            foreach ([$raw['link'] ?? null, ...$references] as $reference) {
                $candidate = $this->safeUrl(is_array($reference) ? ($reference['url'] ?? null) : $reference);
                if ($candidate && in_array(strtolower(parse_url($candidate, PHP_URL_HOST)), ['wordfence.com', 'www.wordfence.com'], true)
                    && str_starts_with(parse_url($candidate, PHP_URL_PATH) ?? '', '/threat-intel/vulnerabilities/')) {
                    $url = $candidate;
                    break;
                }
            }
            if (!$url && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', (string) $advisory->source_id)) {
                $url = 'https://www.wordfence.com/threat-intel/vulnerabilities/id/'.rawurlencode($advisory->source_id);
            }
        } elseif ($advisory->source === 'osv' && is_string($advisory->source_id) && $advisory->source_id !== '') {
            $url = 'https://osv.dev/vulnerability/'.rawurlencode($advisory->source_id);
        }

        $copyrights = is_array($raw['copyrights'] ?? null) ? $raw['copyrights'] : [];
        $notices = [];
        foreach ($copyrights as $entry) {
            if (!is_array($entry)) continue;
            $notice = $this->textValue($entry['notice'] ?? null);
            $license = $this->textValue($entry['license'] ?? null);
            if ($notice === null && $license === null) continue;
            $notices[] = ['notice' => $notice, 'license' => $license, 'license_url' => $this->safeUrl($entry['license_url'] ?? null)];
        }

        return ['name' => $name, 'url' => $url, 'message' => $this->textValue($copyrights['message'] ?? null), 'notices' => $notices];
    }

    public function text(array $source): string
    {
        $lines = ['Source: '.$source['name']];
        if ($source['url']) $lines[] = 'Source record: '.$source['url'];
        if ($source['message']) $lines[] = $source['message'];
        foreach ($source['notices'] as $entry) {
            if ($entry['notice'] !== null) $lines[] = $entry['notice'];
            if ($entry['license'] !== null) $lines[] = $entry['license'];
            if ($entry['license_url'] !== null) $lines[] = 'License: '.$entry['license_url'];
        }
        if ($source['notices'] === []) $lines[] = 'No license notice supplied in this record. Review the source terms.';

        return implode("\n", $lines);
    }

    private function textValue(mixed $value): ?string
    {
        // Do not shorten or rewrite source-supplied copyright/license wording.
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function safeUrl(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f<>"\\\\]/', $value)) return null;
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? null, ['https', 'http'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;

        return $value;
    }
}
