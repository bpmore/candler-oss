<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Feeds\CachedFeeds;
use App\Feeds\DurableFeedCache;
use App\Matching\FixtureVerifier;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class VerifyFixtures extends Command
{
    protected $signature = 'candler:verify-fixtures';

    protected $description = 'Verify the matcher using local Wordfence and KEV caches; never downloads feeds';

    public function handle(CachedFeeds $feeds, FixtureVerifier $verifier): int
    {
        $report = ['verified_at' => gmdate(DATE_ATOM), 'feeds' => [], 'cases' => [], 'errors' => []];
        try {
            [$fixtures, $expected] = $this->inputs();
        } catch (Throwable $error) {
            $report['errors'][] = $error->getMessage();
            $this->error($error->getMessage());

            return $this->save($report, self::FAILURE);
        }
        $wordfence = $kev = null;
        foreach (['wordfence' => 'wordfence-production.json', 'kev' => 'cisa-kev.json'] as $source => $file) {
            try {
                DurableFeedCache::restore(config('candler.feeds_path').'/'.$file);
                if ($source === 'wordfence') {
                    $wordfence = $feeds->wordfence(config('candler.feeds_path').'/'.$file, array_map('strtolower', array_column($fixtures, 'slug')));
                    $data = $wordfence;
                } else {
                    $kev = $feeds->kev(config('candler.feeds_path').'/'.$file);
                    $data = $kev;
                }
                $report['feeds'][$source] = ['age_seconds' => $data['age_seconds'], 'record_count' => $data['count']];
            } catch (Throwable $error) {
                // Parser errors can include feed fragments. No credentials are ever read here.
                $report['errors'][] = $source.': '.$error->getMessage();
            }
        }
        $wfMeta = $report['feeds']['wordfence'] ?? null;
        $kevMeta = $report['feeds']['kev'] ?? null;
        $this->line('Wordfence: '.($wfMeta ? $this->age($wfMeta['age_seconds']).', '.$wfMeta['record_count'].' records' : 'unavailable')
            .' | KEV: '.($kevMeta ? $this->age($kevMeta['age_seconds']) : 'unavailable'));

        foreach ($fixtures as $fixture) {
            $row = $verifier->verify($fixture, $expected[$fixture['case_id']], $wordfence['records'] ?? [], $kev['ids'] ?? [], config('candler.a11y_gate_path'));
            if ($fixture['ecosystem'] !== 'composer' && $row['status'] !== 'SKIPPED' && ($wordfence === null || $kev === null)) {
                $row = array_replace($row, [
                    'status' => 'ERROR', 'component_status' => 'error', 'reason' => implode('; ', $report['errors']),
                    'failures' => [], 'findings' => [], 'decisions' => [],
                ]);
            }
            $report['cases'][] = $row;
        }
        $this->table(['Case', 'Slug', 'Version', 'Result', 'Reason'], array_map(
            fn ($r) => [$r['case_id'], $r['slug'], $r['version'], $r['status'], $r['reason']], $report['cases'],
        ));
        foreach ($report['cases'] as $row) {
            foreach ($row['failures'] as $failure) {
                $this->line('Case '.$row['case_id'].': '.$failure['reason'].' '.($failure['cve_id'] ?? ''));
                $this->line($failure['decisions'] === [] ? '  No corresponding same-slug range in the cache.'
                    : '  Exact feed decisions: '.json_encode($failure['decisions'], JSON_UNESCAPED_SLASHES));
            }
        }

        $case5 = array_values(array_filter($report['cases'], fn ($r) => (string) $r['case_id'] === '5'))[0] ?? null;
        $disagreement = array_values(array_filter($case5['decisions'] ?? [], fn ($d) => in_array('CVE-2023-32243', $d['cve_ids'], true)));
        $report['source_disagreement'] = [
            'case_id' => 5, 'cve_id' => 'CVE-2023-32243', 'version' => $case5['version'] ?? null,
            'decisions' => $disagreement,
            'affected' => $disagreement === [] || in_array(null, array_column($disagreement, 'affected'), true)
                ? null : in_array(true, array_column($disagreement, 'affected'), true),
        ];
        $this->newLine();
        $this->line('Source disagreement: case 5 / CVE-2023-32243');
        $this->line($disagreement === [] ? 'Actual Wordfence range unavailable; no conclusion.'
            : json_encode($report['source_disagreement'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();
        $this->line('All findings');
        foreach ($report['cases'] as $row) {
            $this->line('Case '.$row['case_id'].': '.($row['findings'] === [] ? 'no findings listed ('.$row['status'].')' : ''));
            foreach ($row['findings'] as $finding) {
                $this->line('  '.$finding['record_id'].' | '.implode(', ', $finding['cve_ids']).' | '.$finding['severity']
                    .' | KEV: '.($finding['kev'] ? 'YES' : 'no').' | '.$finding['title']);
                $this->line('    Ranges: '.json_encode($finding['ranges'], JSON_UNESCAPED_SLASHES));
                foreach ($finding['references'] as $reference) {
                    $this->line('    Source: '.$reference);
                }
                if ($finding['copyrights']) {
                    $this->line('    Attribution: '.json_encode($finding['copyrights'], JSON_UNESCAPED_SLASHES));
                }
            }
        }
        $report['summary'] = array_count_values(array_column($report['cases'], 'status'));
        $this->newLine();
        $this->line('Summary: '.implode(', ', array_map(fn ($s) => ($report['summary'][$s] ?? 0).' '.$s, ['PASS', 'FAIL', 'SKIPPED', 'ERROR'])));

        return $this->save($report, $report['errors'] !== [] || ($report['summary']['FAIL'] ?? 0) || ($report['summary']['ERROR'] ?? 0) ? self::FAILURE : self::SUCCESS);
    }

    private function inputs(): array
    {
        $dir = config('candler.fixtures_path');
        $key = json_decode(file_get_contents($dir.'/candler-expected.json'), true, 512, JSON_THROW_ON_ERROR);
        $expected = [];
        foreach ($key['cases'] ?? [] as $case) {
            $id = (string) ($case['case_id'] ?? '');
            if ($id === '' || isset($expected[$id])) {
                throw new RuntimeException('Missing or duplicate answer-key case_id.');
            }
            foreach (['must_match', 'must_not_match', ...($id === '8' ? [] : ['kev_expected'])] as $field) {
                if (!is_array($case[$field] ?? null)) {
                    throw new RuntimeException('Invalid answer key '.$field.' for case '.$id);
                }
                foreach ($case[$field] as $cve) {
                    if (!is_string($cve) || !preg_match('/^CVE-\d{4}-\d{4,}$/D', $cve)) {
                        throw new RuntimeException('Invalid CVE in '.$field.' for case '.$id);
                    }
                }
            }
            if (!is_bool($case['clean_allowed'] ?? null)) {
                throw new RuntimeException('Invalid clean_allowed for case '.$id);
            }
            $expected[$id] = $case;
        }
        $stream = fopen($dir.'/candler-fixtures.csv', 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read fixtures CSV.');
        }
        $fixtures = [];
        try {
            $header = fgetcsv($stream, escape: '');
            if ($header !== ['case_id', 'asset', 'ecosystem', 'slug', 'version', 'notes']) {
                throw new RuntimeException('Unexpected fixtures CSV columns.');
            }
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                if (count($values) !== count($header)) {
                    throw new RuntimeException('Malformed fixture row.');
                }
                $fixture = array_combine($header, $values);
                $id = $fixture['case_id'];
                if (isset($fixtures[$id]) || !isset($expected[$id])) {
                    throw new RuntimeException('Duplicate fixture or missing answer key: '.$id);
                }
                foreach (['slug', 'version'] as $field) {
                    if (isset($expected[$id][$field]) && $expected[$id][$field] !== $fixture[$field]) {
                        throw new RuntimeException('Fixture and answer key disagree on '.$field.' for case '.$id);
                    }
                }
                $fixtures[$id] = $fixture;
            }
        } finally {
            fclose($stream);
        }
        if (count($fixtures) !== 8 || array_diff(range(1, 8), array_keys($fixtures))
            || array_diff(array_keys($expected), array_keys($fixtures))) {
            throw new RuntimeException('Expected exactly eight fixtures with matching answer-key cases.');
        }

        return [array_values($fixtures), $expected];
    }

    private function save(array $report, int $exitCode): int
    {
        $path = config('candler.verification_path');
        $temporary = null;
        try {
            $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
            $temporary = is_dir(dirname($path)) ? tempnam(dirname($path), '.verify-') : false;
            if ($temporary === false || file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
                throw new RuntimeException('Cannot save verification report.');
            }
            $this->line('Results: '.$path);
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $exitCode;
    }

    private function age(int $seconds): string
    {
        return intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m old';
    }
}
