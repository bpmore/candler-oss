<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Matching\WordPressMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WordPressMatcherTest extends TestCase
{
    public static function boundaries(): array
    {
        return [
            'inclusive upper equality' => ['2.0', '1.0', true, '2.0', true, true],
            'exclusive upper equality' => ['2.0', '1.0', true, '2.0', false, false],
            'inclusive lower equality' => ['1.0', '1.0', true, '2.0', true, true],
            'exclusive lower equality' => ['1.0', '1.0', false, '2.0', true, false],
            'wildcard lower' => ['0.0.1', '*', false, '2.0', true, true],
            'wildcard upper' => ['9999.0', '1.0', true, '*', false, true],
            'both wildcard' => ['0.0.1', '*', false, '*', false, true],
            'too old' => ['0.9', '1.0', true, '2.0', true, false],
            'too new' => ['2.1', '1.0', true, '2.0', true, false],
            'normalizes version and bounds' => [' v2.0 ', ' v1.0 ', true, ' v2.0 ', true, true],
            'compares numeric not lexical' => ['1.10', '1.9', true, '1.11', true, true],
            'prerelease comparison' => ['2.0-RC1', '1.0', true, '2.0', false, true],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_bounds(string $version, string $from, bool $fromInclusive, string $to, bool $toInclusive, bool $matches): void
    {
        $record = self::record();
        $record['software'][0]['affected_versions'] = ['raw label' => [
            'from_version' => $from, 'from_inclusive' => $fromInclusive,
            'to_version' => $to, 'to_inclusive' => $toInclusive,
        ]];
        $result = (new WordPressMatcher)->match('wp-plugin', 'example', $version, [$record]);
        self::assertSame($matches ? 'matched' : 'clean', $result->status);
        self::assertCount($matches ? 1 : 0, $result->matches);
        self::assertSame($record['software'][0]['affected_versions']['raw label'], $result->decisions[0]['range']);
    }

    public function test_multiple_advisories_and_ranges_without_duplicate_findings(): void
    {
        $one = self::record('one');
        $one['software'][0]['affected_versions']['second range'] = $one['software'][0]['affected_versions']['* - 2.0'];
        $two = self::record('two');
        $two['cve'] = null;
        $result = (new WordPressMatcher)->match('wp-plugin', 'example', '1.0', [$one, $two]);
        self::assertCount(2, $result->matches);
        self::assertCount(2, $result->matches[0]['ranges']);
        self::assertSame('two', $result->matches[1]['record_id']);
        self::assertSame([], $result->matches[1]['cve_ids']);
    }

    public function test_case_insensitive_slug_but_never_display_name_or_other_type(): void
    {
        $matcher = new WordPressMatcher;
        self::assertSame('matched', $matcher->match('wp-plugin', 'EXAMPLE', '1.0', [self::record()])->status);
        $record = self::record();
        $record['software'][0]['name'] = 'different';
        self::assertSame('not_checked', $matcher->match('wp-plugin', 'different', '1.0', [$record])->status);
        self::assertSame('not_checked', $matcher->match('wp-theme', 'example', '1.0', [$record])->status);
        foreach (['wp-theme' => 'theme', 'wp-core' => 'core'] as $ecosystem => $type) {
            $record['software'][0]['type'] = $type;
            self::assertSame('matched', $matcher->match($ecosystem, 'example', '1.0', [$record])->status);
        }
    }

    public static function invalidVersions(): array
    {
        return array_map(fn ($v) => [$v], [null, '', ' ', 'latest', 'dev-main', 'abc123', '1.*', '*', '1.0 junk', '1.0+build.hash', 1.0, 'REPLACE_WITH_LAST_5.3.x']);
    }

    #[DataProvider('invalidVersions')]
    public function test_invalid_versions_are_errors_even_with_no_feed_records(mixed $version): void
    {
        $result = (new WordPressMatcher)->match('wp-plugin', 'example', $version, []);
        self::assertSame('error', $result->status);
        self::assertNotEmpty($result->errors);
        self::assertSame([], $result->matches);
    }

    public function test_invalid_range_does_not_become_clean_even_if_another_matches(): void
    {
        $bad = self::record('bad');
        $bad['software'][0]['affected_versions']['bad bound'] = [
            'from_version' => '1.*', 'from_inclusive' => true, 'to_version' => '2.0', 'to_inclusive' => true,
        ];
        $result = (new WordPressMatcher)->match('wp-plugin', 'example', '1.0', [self::record(), $bad]);
        self::assertSame('error', $result->status);
        self::assertNotEmpty($result->errors);
    }

    public function test_gap_between_ranges_is_not_affected(): void
    {
        $record = self::record();
        $record['software'][0]['affected_versions'] = [
            'old' => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => '1.0', 'to_inclusive' => true],
            'new' => ['from_version' => '3.0', 'from_inclusive' => true, 'to_version' => '*', 'to_inclusive' => true],
        ];
        self::assertSame('clean', (new WordPressMatcher)->match('wp-plugin', 'example', '2.0', [$record])->status);
    }

    public function test_all_cve_ids_are_collected(): void
    {
        $record = self::record();
        $record['cve'] = 'CVE-2020-12345, CVE-2021-12346, CVE-2020-12345';
        self::assertSame(['CVE-2020-12345', 'CVE-2021-12346'], (new WordPressMatcher)->match('wp-plugin', 'example', '1.0', [$record])->matches[0]['cve_ids']);
    }

    public static function record(string $id = 'one'): array
    {
        return [
            'id' => $id, 'title' => 'Example', 'cve' => 'CVE-2020-12345',
            'cvss' => ['rating' => 'High', 'score' => 8.0],
            'software' => [[
                'type' => 'plugin', 'slug' => 'example', 'name' => 'Example Plugin',
                'affected_versions' => ['* - 2.0' => [
                    'from_version' => '*', 'from_inclusive' => true, 'to_version' => '2.0', 'to_inclusive' => true,
                ]],
            ]],
        ];
    }
}
