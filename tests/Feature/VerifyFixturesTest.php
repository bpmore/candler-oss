<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Unit\WordPressMatcherTest;

final class VerifyFixturesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/candler-verification-'.bin2hex(random_bytes(5));
        mkdir($this->dir);
        config([
            'candler.feeds_path' => $this->dir,
            'candler.verification_path' => $this->dir.'/results.json',
            'candler.a11y_gate_path' => null,
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_offline_command_reports_real_fixture_checks_using_hand_built_records(): void
    {
        $this->writeSyntheticFeeds();
        $this->artisan('candler:verify-fixtures')->expectsOutputToContain('6 PASS, 0 FAIL, 2 SKIPPED, 0 ERROR')->assertExitCode(0);
        $json = json_decode(file_get_contents($this->dir.'/results.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['PASS' => 6, 'SKIPPED' => 2], $json['summary']);
        self::assertTrue($json['source_disagreement']['affected']);
        self::assertSame('5.7.1', $json['source_disagreement']['decisions'][0]['range']['to_version']);
        self::assertTrue($json['cases'][0]['findings'][0]['kev']);
        self::assertSame('placeholder version', $json['cases'][6]['reason']);
        $hash = hash_file('sha256', $this->dir.'/wordfence-production.json');
        $this->artisan('candler:verify-fixtures')->assertExitCode(0);
        self::assertSame($hash, hash_file('sha256', $this->dir.'/wordfence-production.json'));
        Http::assertNothingSent();
    }

    public function test_missing_feeds_write_errors_without_labeling_assets_clean(): void
    {
        $this->artisan('candler:verify-fixtures')->expectsOutputToContain('0 PASS, 0 FAIL, 2 SKIPPED, 6 ERROR')->assertExitCode(1);
        $json = json_decode(file_get_contents($this->dir.'/results.json'), true);
        self::assertNull($json['source_disagreement']['affected']);
        self::assertSame('error', $json['cases'][0]['component_status']);
        Http::assertNothingSent();
    }

    public function test_kev_mismatch_fails_the_whole_command(): void
    {
        $this->writeSyntheticFeeds();
        file_put_contents($this->dir.'/cisa-kev.json', json_encode(['count' => 1, 'vulnerabilities' => [['cveID' => 'CVE-2099-99999']]]));
        $this->artisan('candler:verify-fixtures')->assertExitCode(1);
        $json = json_decode(file_get_contents($this->dir.'/results.json'), true);
        self::assertSame('FAIL', $json['cases'][0]['status']);
        self::assertStringContainsString('missing expected KEV', $json['cases'][0]['reason']);
    }

    private function writeSyntheticFeeds(): void
    {
        // Deliberately synthetic. These records test orchestration, not live-feed accuracy.
        $definitions = [
            ['CVE-2020-25213', 'wp-file-manager', '*', '6.8'],
            ['CVE-2020-35489', 'contact-form-7', '*', '5.3.1'],
            ['CVE-2023-6449', 'contact-form-7', '*', '5.8.3'],
            ['CVE-2024-2242', 'contact-form-7', '*', '5.9'],
            ['CVE-2023-32243', 'essential-addons-for-elementor-lite', '5.4.0', '5.7.1'],
        ];
        $records = [];
        foreach ($definitions as [$id, $slug, $from, $to]) {
            $record = WordPressMatcherTest::record($id);
            $record['cve'] = $id;
            $record['software'][0]['slug'] = $slug;
            $record['software'][0]['affected_versions'] = [
                $from.' - '.$to => ['from_version' => $from, 'from_inclusive' => true, 'to_version' => $to, 'to_inclusive' => true],
            ];
            $records[$id] = $record;
        }
        file_put_contents($this->dir.'/wordfence-production.json', json_encode($records));
        file_put_contents($this->dir.'/cisa-kev.json', json_encode(['count' => 1, 'vulnerabilities' => [['cveID' => 'CVE-2020-25213']]]));
    }
}
