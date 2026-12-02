<?php

namespace Tests\Feature\Feeds;

use App\Feeds\OsvClient;
use App\Jobs\QueryOsvPackages;
use App\Models\Advisory;
use App\Models\AdvisoryRange;
use App\Models\FeedSync;
use App\Models\OsvQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OsvClientTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private array $input = ['ecosystem' => 'npm', 'name' => 'example', 'version' => '1.0.0'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/candler-osv-'.bin2hex(random_bytes(5));
        mkdir($this->dir);
        config(['candler.feeds_path' => $this->dir]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_full_records_and_queries_are_cached_and_alias_cves_are_collected(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('GHSA-example')]]]]),
            'api.osv.dev/v1/vulns/GHSA-example' => Http::response(self::record('GHSA-example')),
        ]);
        $client = new OsvClient;
        $result = $client->queryBatch([$this->input]);
        self::assertCount(1, $result[0]['advisories']);
        self::assertSame(['CVE-2020-12345', 'CVE-2021-12345'], $result[0]['advisories'][0]->cve_ids);
        self::assertSame('High', $result[0]['advisories'][0]->severity);
        self::assertSame(0, AdvisoryRange::count());
        self::assertCount(1, $client->queryBatch([$this->input])[0]['advisories']);
        Http::assertSentCount(2);
    }

    public function test_only_paginated_queries_continue_and_order_is_preserved(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::sequence()
                ->push(['results' => [['vulns' => [self::descriptor('A')], 'next_page_token' => 'page-A'], []]])
                ->push(['results' => [['vulns' => [self::descriptor('B')]]]]),
            'api.osv.dev/v1/vulns/*' => fn ($request) => Http::response(self::record(basename($request->url()))),
        ]);
        $other = array_replace($this->input, ['ecosystem' => 'Packagist', 'name' => 'vendor/package']);
        $results = (new OsvClient)->queryBatch([$this->input, $other]);
        self::assertCount(2, $results[0]['advisories']);
        self::assertSame([], $results[1]['advisories']);
        $batch = Http::recorded(fn ($request) => str_ends_with($request->url(), '/querybatch'));
        self::assertCount(2, $batch);
        self::assertCount(1, $batch[1][0]['queries']);
        self::assertSame('page-A', $batch[1][0]['queries'][0]['page_token']);
        self::assertSame('example', $batch[1][0]['queries'][0]['package']['name']);
    }

    public function test_page_token_without_vulnerabilities_is_not_treated_as_final_clean(): void
    {
        Http::fake(['api.osv.dev/v1/querybatch' => Http::sequence()
            ->push(['results' => [['next_page_token' => 'continue']]])
            ->push(['results' => [['vulns' => []]]])]);
        self::assertSame([], (new OsvClient)->queryBatch([$this->input])[0]['advisories']);
        Http::assertSentCount(2);
    }

    public function test_a_repeated_page_token_fails_without_overwriting_last_good_query(): void
    {
        Http::fake(['api.osv.dev/v1/querybatch' => Http::sequence()
            ->push(['results' => [[]]])
            ->push(['results' => [['next_page_token' => 'repeat']]])
            ->push(['results' => [['next_page_token' => 'repeat']]])]);
        (new OsvClient)->queryBatch([$this->input]);
        $checked = OsvQuery::first()->checked_at->toISOString();
        $this->travel(1)->hours();
        try {
            (new OsvClient)->queryBatch([$this->input], true);
            self::fail('Repeated pagination must fail.');
        } catch (\RuntimeException) {
            self::assertSame($checked, OsvQuery::first()->checked_at->toISOString());
        }
    }

    public function test_1001_queries_are_split_at_the_documented_1000_limit(): void
    {
        Http::fake(['api.osv.dev/v1/querybatch' => fn ($request) => Http::response(['results' => array_fill(0, count($request['queries']), [])])]);
        $inputs = [];
        for ($i = 0; $i < 1001; $i++) {
            $inputs[] = array_replace($this->input, ['name' => 'package-'.$i]);
        }
        $result = (new OsvClient)->queryBatch($inputs);
        self::assertCount(1001, $result);
        self::assertSame('package-1000', $result[1000]['query']['package']['name']);
        $requests = Http::recorded();
        self::assertCount(1000, $requests[0][0]['queries']);
        self::assertCount(1, $requests[1][0]['queries']);
    }

    public function test_incomplete_batch_shape_is_an_error_not_a_clean_result(): void
    {
        Http::fake(['*' => Http::response(['results' => []])]);
        $this->expectException(\RuntimeException::class);
        try {
            (new OsvClient)->queryBatch([$this->input]);
        } finally {
            self::assertSame(0, OsvQuery::count());
        }
    }

    public function test_a_failed_full_record_prevents_accepting_any_query_in_the_batch(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('missing')]], []]]),
            'api.osv.dev/v1/vulns/missing' => Http::response([], 503),
        ]);
        try {
            (new OsvClient)->queryBatch([$this->input, array_replace($this->input, ['name' => 'other'])]);
            self::fail('A missing full record must fail the batch.');
        } catch (\RuntimeException) {
            self::assertSame(0, OsvQuery::count());
        }
    }

    public function test_modification_precision_is_preserved_within_one_second(): void
    {
        $old = self::record('precise');
        $old['modified'] = '2026-10-01T12:00:00.000001Z';
        $new = $old;
        $new['modified'] = '2026-10-01T12:00:00.000002Z';
        $new['summary'] = 'New title';
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::sequence()
                ->push(['results' => [['vulns' => [['id' => 'precise', 'modified' => $old['modified']]]]]])
                ->push(['results' => [['vulns' => [['id' => 'precise', 'modified' => $new['modified']]]]]]),
            'api.osv.dev/v1/vulns/precise' => Http::sequence()->push($old)->push($new),
        ]);
        $client = new OsvClient;
        $client->queryBatch([$this->input]);
        $result = $client->queryBatch([$this->input], true);
        self::assertSame('New title', $result[0]['advisories'][0]->title);
        self::assertSame('000002', $result[0]['advisories'][0]->source_updated_at->format('u'));
        Http::assertSentCount(4);
    }

    public function test_fresh_disk_caches_restore_results_after_database_cache_is_empty(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('local')]]]]),
            'api.osv.dev/v1/vulns/local' => Http::response(self::record('local')),
        ]);
        (new OsvClient)->queryBatch([$this->input]);
        OsvQuery::query()->delete();
        Advisory::query()->delete();
        Http::fake(fn () => throw new \RuntimeException('Network must not be called.'));
        self::assertCount(1, (new OsvClient)->queryBatch([$this->input])[0]['advisories']);
        Http::assertNothingSent();
    }

    public function test_all_inputs_are_validated_before_any_network_call(): void
    {
        foreach (['dev-main', '^1.2', '1.*', 'latest', 'abcdef1234567', ''] as $version) {
            try {
                (new OsvClient)->queryBatch([$this->input, array_replace($this->input, ['version' => $version])]);
                self::fail('An unresolved version must fail.');
            } catch (\InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        (new OsvClient)->queryBatch([array_replace($this->input, ['ecosystem' => 'wp-plugin'])]);
    }

    public function test_duplicate_inputs_share_one_lookup_and_keep_both_output_positions(): void
    {
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [[]]])]);
        self::assertCount(2, (new OsvClient)->queryBatch([$this->input, $this->input]));
        Http::assertSent(fn ($request) => count($request['queries']) === 1);
        Http::assertSentCount(1);
    }

    public function test_429_is_one_failed_job_attempt_without_publishing_an_empty_result(): void
    {
        Http::fake(['*' => Http::response([], 429)]);
        try {
            (new QueryOsvPackages([$this->input]))->handle(app(OsvClient::class));
            self::fail('Rate-limited query must fail.');
        } catch (\RuntimeException) {
            self::assertSame('failed', FeedSync::first()->status);
            self::assertSame(0, OsvQuery::count());
        }
        Http::assertSentCount(1);
    }

    public function test_prerelease_and_build_versions_are_forwarded_without_guessing(): void
    {
        Http::fake(['api.osv.dev/v1/querybatch' => fn ($request) => Http::response(['results' => array_fill(0, count($request['queries']), [])])]);
        $versions = ['1.2.3-rc.1', '1.2.3+123', 'v1.2.3', '1.2.3-beta.2+build.123'];
        $result = (new OsvClient)->queryBatch(array_map(fn ($version) => array_replace($this->input, ['version' => $version]), $versions));
        self::assertSame($versions, array_map(fn ($row) => $row['query']['version'], $result));
    }

    public function test_a_slow_older_record_response_cannot_overwrite_a_newer_record(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('concurrent')]]]]),
            'api.osv.dev/v1/vulns/concurrent' => function () {
                $new = self::record('concurrent');
                $new['modified'] = '2026-10-02T12:00:00Z';
                Advisory::create([
                    'source' => 'osv', 'source_id' => 'concurrent', 'title' => 'Newer data',
                    'cve_ids' => [], 'raw' => $new, 'last_ingested_at' => now(),
                    'source_updated_at' => '2026-10-02 12:00:00.000000',
                ]);

                return Http::response(self::record('concurrent'));
            },
        ]);
        $result = (new OsvClient)->queryBatch([$this->input]);
        self::assertSame('Newer data', $result[0]['advisories'][0]->title);
        self::assertSame('2026-10-02T12:00:00Z', Advisory::first()->raw['modified']);
    }

    public function test_refresh_reads_full_precision_when_batch_timestamps_are_truncated(): void
    {
        $old = self::record('nanoseconds');
        $old['modified'] = '2026-10-01T12:00:00.123456001Z';
        $new = $old;
        $new['modified'] = '2026-10-01T12:00:00.123456002Z';
        $new['summary'] = 'One nanosecond newer';
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('nanoseconds')]]]]),
            'api.osv.dev/v1/vulns/nanoseconds' => Http::sequence()->push($old)->push($new),
        ]);
        $client = new OsvClient;
        $client->queryBatch([$this->input]);
        $result = $client->queryBatch([$this->input], true);
        self::assertSame('One nanosecond newer', $result[0]['advisories'][0]->title);
        self::assertSame('2026-10-01 12:00:00.123456002', $result[0]['advisories'][0]->source_updated_key);
        Http::assertSentCount(4);
    }

    public function test_daily_expiry_refreshes_full_records_even_if_batch_timestamp_is_unchanged(): void
    {
        $old = self::record('daily');
        $new = $old;
        $new['summary'] = 'Updated metadata';
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [self::descriptor('daily')]]]]),
            'api.osv.dev/v1/vulns/daily' => Http::sequence()->push($old)->push($new),
        ]);
        $client = new OsvClient;
        $client->queryBatch([$this->input]);
        $this->travel(25)->hours();
        $result = $client->queryBatch([$this->input]);
        self::assertSame('Updated metadata', $result[0]['advisories'][0]->title);
        Http::assertSentCount(4);
    }

    private static function descriptor(string $id): array
    {
        return ['id' => $id, 'modified' => '2026-10-01T12:00:00.123456Z'];
    }

    private static function record(string $id): array
    {
        return [
            'id' => $id, 'modified' => '2026-10-01T12:00:00.123456Z', 'published' => '2020-01-01T00:00:00Z',
            'summary' => 'Example advisory', 'aliases' => ['CVE-2020-12345', 'CVE-2021-12345'],
            'database_specific' => ['severity' => 'HIGH'], 'affected' => [],
        ];
    }
}
