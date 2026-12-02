<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Feeds\CachedFeeds;
use PHPUnit\Framework\TestCase;

final class CachedFeedsTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'candler-feed-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function test_stream_reads_to_end_counts_all_and_retains_only_requested_slugs(): void
    {
        $one = WordPressMatcherTest::record('one');
        $two = WordPressMatcherTest::record('two');
        $one['software'][0]['slug'] = 'unrelated';
        file_put_contents($this->path, json_encode(['one' => $one, 'two' => $two]));
        $result = (new CachedFeeds)->wordfence($this->path, ['example']);
        self::assertSame(2, $result['count']);
        self::assertSame(['two'], array_column($result['records'], 'id'));
    }

    public function test_truncated_feed_after_relevant_record_is_rejected(): void
    {
        file_put_contents($this->path, '{"one":'.json_encode(WordPressMatcherTest::record()).',"broken":');
        $this->expectException(\Throwable::class);
        (new CachedFeeds)->wordfence($this->path, ['example']);
    }

    public function test_array_root_cannot_be_mistaken_for_empty_coverage(): void
    {
        file_put_contents($this->path, '[]');
        $this->expectException(\RuntimeException::class);
        (new CachedFeeds)->wordfence($this->path, ['example']);
    }

    public function test_kev_count_mismatch_is_rejected(): void
    {
        file_put_contents($this->path, json_encode(['count' => 2, 'vulnerabilities' => [['cveID' => 'CVE-2020-12345']]]));
        $this->expectException(\RuntimeException::class);
        (new CachedFeeds)->kev($this->path);
    }
}
