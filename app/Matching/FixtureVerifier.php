<?php

declare(strict_types=1);

namespace App\Matching;

final class FixtureVerifier
{
    public function __construct(private readonly WordPressMatcher $matcher = new WordPressMatcher) {}

    public function verify(array $fixture, array $expected, array $records, array $kevIds, ?string $clonePath): array
    {
        $row = [
            'case_id' => $fixture['case_id'], 'slug' => $fixture['slug'], 'version' => $fixture['version'],
            'status' => 'ERROR', 'reason' => '', 'component_status' => null,
            'findings' => [], 'decisions' => [], 'failures' => [],
        ];
        if ((string) $fixture['case_id'] === '7' && $fixture['version'] === 'REPLACE_WITH_LAST_5.3.x') {
            return array_replace($row, ['status' => 'SKIPPED', 'reason' => 'placeholder version']);
        }
        if ($fixture['ecosystem'] === 'composer') {
            if (!$clonePath) {
                return array_replace($row, ['status' => 'SKIPPED', 'reason' => 'path not configured']);
            }
            if (!is_dir($clonePath) || !is_readable($clonePath)) {
                return array_replace($row, ['reason' => 'configured clone path is not a readable directory']);
            }
            if (file_exists(rtrim($clonePath, '/').'/composer.lock')) {
                return array_replace($row, ['reason' => 'composer.lock exists; no-lockfile fixture assumption is false']);
            }
            $passes = ($expected['expected_status'] ?? null) === 'not_checked'
                && ($expected['expected_reason'] ?? null) === 'no lockfile';

            return array_replace($row, [
                'status' => $passes ? 'PASS' : 'FAIL', 'component_status' => 'not_checked',
                'reason' => $passes ? 'not_checked: no lockfile' : 'answer key does not expect no lockfile',
            ]);
        }
        $result = $this->matcher->match($fixture['ecosystem'], $fixture['slug'], $fixture['version'], $records);
        $row['component_status'] = $result->status;
        $row['decisions'] = $result->decisions;
        $found = $foundKev = [];
        foreach ($result->matches as $match) {
            $match['kev_cve_ids'] = array_values(array_filter($match['cve_ids'], fn ($id) => isset($kevIds[$id])));
            $match['kev'] = $match['kev_cve_ids'] !== [];
            $row['findings'][] = $match;
            $found = array_merge($found, $match['cve_ids']);
            $foundKev = array_merge($foundKev, $match['kev_cve_ids']);
        }
        if ($result->status === 'error') {
            $row['reason'] = implode('; ', $result->errors);

            return $row;
        }
        foreach ($expected['must_match'] as $id) {
            if (!in_array($id, $found, true)) {
                $row['failures'][] = $this->failure('missing must_match', $id, $result->decisions);
            }
        }
        foreach ($expected['must_not_match'] as $id) {
            if (in_array($id, $found, true)) {
                $row['failures'][] = $this->failure('wrongly found must_not_match', $id, $result->decisions);
            }
        }
        if (!$expected['clean_allowed'] && $row['findings'] === []) {
            $row['failures'][] = ['reason' => 'clean_allowed is false but nothing matched', 'cve_id' => null, 'decisions' => $result->decisions];
        }
        // Earlier explicit agreement: incorrect KEV flags must fail verification.
        foreach (array_diff($expected['kev_expected'] ?? [], $foundKev) as $id) {
            $row['failures'][] = $this->failure('missing expected KEV flag', $id, $result->decisions);
        }
        foreach (array_diff($foundKev, $expected['kev_expected'] ?? []) as $id) {
            $row['failures'][] = $this->failure('unexpected KEV flag', $id, $result->decisions);
        }
        $row['status'] = $row['failures'] === [] ? 'PASS' : 'FAIL';
        $row['reason'] = $row['failures'] === [] ? count($row['findings']).' advisory match(es); checks passed'
            : implode('; ', array_map(fn ($f) => trim($f['reason'].' '.($f['cve_id'] ?? '')), $row['failures']));
        if ($result->status === 'not_checked' && $row['failures'] === []) {
            $row['status'] = 'ERROR';
            $row['reason'] = 'not_checked: no feed coverage for this slug and type';
        }

        return $row;
    }

    private function failure(string $reason, string $id, array $decisions): array
    {
        return [
            'reason' => $reason, 'cve_id' => $id,
            'decisions' => array_values(array_filter($decisions, fn ($d) => in_array($id, $d['cve_ids'], true))),
        ];
    }
}
