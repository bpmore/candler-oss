<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Matching\FixtureVerifier;
use PHPUnit\Framework\TestCase;

final class FixtureVerifierTest extends TestCase
{
    private array $fixture = ['case_id' => '1', 'ecosystem' => 'wp-plugin', 'slug' => 'example', 'version' => '1.0'];

    private array $expected = ['must_match' => ['CVE-2020-12345'], 'must_not_match' => [], 'clean_allowed' => false, 'kev_expected' => []];

    public function test_missing_required_and_wrongly_found_forbidden_cves_include_actual_ranges(): void
    {
        $key = array_replace($this->expected, ['must_match' => ['CVE-2022-99999'], 'must_not_match' => ['CVE-2020-12345']]);
        $row = (new FixtureVerifier)->verify($this->fixture, $key, [WordPressMatcherTest::record()], [], null);
        self::assertSame('FAIL', $row['status']);
        self::assertSame([], $row['failures'][0]['decisions']);
        self::assertSame('*', $row['failures'][1]['decisions'][0]['range']['from_version']);
    }

    public function test_rejected_range_explains_missing_match(): void
    {
        $fixture = array_replace($this->fixture, ['version' => '3.0']);
        $row = (new FixtureVerifier)->verify($fixture, $this->expected, [WordPressMatcherTest::record()], [], null);
        self::assertSame('FAIL', $row['status']);
        self::assertFalse($row['failures'][0]['decisions'][0]['affected']);
    }

    public function test_kev_errors_fail_in_both_directions_and_correct_flags_pass(): void
    {
        $verifier = new FixtureVerifier;
        $record = WordPressMatcherTest::record();
        $key = array_replace($this->expected, ['kev_expected' => ['CVE-2020-12345']]);
        self::assertSame('FAIL', $verifier->verify($this->fixture, $key, [$record], [], null)['status']);
        self::assertSame('PASS', $verifier->verify($this->fixture, $key, [$record], ['CVE-2020-12345' => true], null)['status']);
        self::assertSame('FAIL', $verifier->verify($this->fixture, $this->expected, [$record], ['CVE-2020-12345' => true], null)['status']);
    }

    public function test_other_findings_allowed_and_empty_false_clean_rejected(): void
    {
        $verifier = new FixtureVerifier;
        $other = WordPressMatcherTest::record('other');
        $other['cve'] = null;
        self::assertSame('PASS', $verifier->verify($this->fixture, $this->expected, [WordPressMatcherTest::record(), $other], [], null)['status']);
        $key = array_replace($this->expected, ['must_match' => []]);
        self::assertSame('FAIL', $verifier->verify($this->fixture, $key, [], [], null)['status']);
    }

    public function test_placeholder_and_missing_clone_are_skipped(): void
    {
        $verifier = new FixtureVerifier;
        self::assertSame('SKIPPED', $verifier->verify(array_replace($this->fixture, ['case_id' => '7', 'version' => 'REPLACE_WITH_LAST_5.3.x']), $this->expected, [], [], null)['status']);
        self::assertSame('SKIPPED', $verifier->verify(array_replace($this->fixture, ['ecosystem' => 'composer']), $this->expected, [], [], null)['status']);
    }

    public function test_existing_lockfile_does_not_pass_no_lockfile_case(): void
    {
        $dir = sys_get_temp_dir().'/candler-clone-'.bin2hex(random_bytes(5));
        mkdir($dir);
        try {
            $fixture = array_replace($this->fixture, ['ecosystem' => 'composer']);
            $key = ['expected_status' => 'not_checked', 'expected_reason' => 'no lockfile'];
            $verifier = new FixtureVerifier;
            $row = $verifier->verify($fixture, $key, [], [], $dir);
            self::assertSame('PASS', $row['status']);
            self::assertSame('not_checked', $row['component_status']);
            file_put_contents($dir.'/composer.lock', '{}');
            self::assertSame('ERROR', $verifier->verify($fixture, $key, [], [], $dir)['status']);
        } finally {
            @unlink($dir.'/composer.lock');
            rmdir($dir);
        }
    }
}
