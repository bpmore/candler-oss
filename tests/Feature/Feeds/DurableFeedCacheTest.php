<?php

namespace Tests\Feature\Feeds;

use App\Feeds\DurableFeedCache;
use App\Feeds\FeedData;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DurableFeedCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/candler-durable-'.bin2hex(random_bytes(5));
        mkdir($this->dir, 0700);
        config(['candler.feeds_path' => $this->dir, 'candler.persist_feeds' => true, 'filesystems.default' => 'local']);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_restore_recovers_bytes_and_original_date_after_local_files_are_lost(): void
    {
        $path = $this->dir.'/nested/feed.json';
        mkdir(dirname($path));
        file_put_contents($path, '{"feed":"original"}');
        touch($path, 1700000000);
        DurableFeedCache::publish($path, $path);
        unlink($path);

        DurableFeedCache::restore($path);

        self::assertSame('{"feed":"original"}', file_get_contents($path));
        self::assertSame(1700000000, filemtime($path));
    }

    public function test_remote_content_replaces_stale_local_content_even_when_dates_match(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, 'remote');
        touch($path, 1700000000);
        DurableFeedCache::publish($path, $path);
        file_put_contents($path, 'staler');
        touch($path, 1700000000);

        DurableFeedCache::restore($path);

        self::assertSame('remote', file_get_contents($path));
        self::assertSame(1700000000, filemtime($path));
    }

    public function test_corrupt_blob_cannot_replace_existing_local_file(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, 'remote');
        DurableFeedCache::publish($path, $path);
        Storage::disk()->put('feeds/blobs/'.hash('sha256', 'remote'), 'broken');
        file_put_contents($path, 'old local');

        try {
            DurableFeedCache::restore($path);
            self::fail('Corrupt content must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('does not match', $exception->getMessage());
        }

        self::assertSame('old local', file_get_contents($path));
        self::assertSame([], glob($this->dir.'/.durable-feed-*'));
        self::assertSame([], glob($this->dir.'/.temporary/.part-*'));
    }

    public function test_short_zero_filled_blob_cannot_be_hidden_by_reserved_file_padding(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, str_repeat("\0", 100));
        DurableFeedCache::publish($path, $path);
        Storage::disk()->put('feeds/blobs/'.hash('sha256', str_repeat("\0", 100)), str_repeat("\0", 50));
        file_put_contents($path, 'previous cache');

        try {
            DurableFeedCache::restore($path);
            self::fail('Short content must not be completed with reserved zero bytes.');
        } catch (RuntimeException $error) {
            self::assertSame('Incomplete durable feed cache.', $error->getMessage());
        }

        self::assertSame('previous cache', file_get_contents($path));
        self::assertSame([], glob($this->dir.'/.temporary/.part-*'));
    }

    public function test_traversal_cannot_publish_outside_the_feed_directory(): void
    {
        $source = $this->dir.'/source';
        file_put_contents($source, 'content');
        try {
            DurableFeedCache::publish($source, $this->dir.'/../outside');
            self::fail('Traversal must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid feed cache path.', $exception->getMessage());
        }
        self::assertSame([], Storage::disk()->allFiles());
    }

    public function test_disabled_storage_keeps_the_existing_local_only_behavior(): void
    {
        config(['candler.persist_feeds' => false]);
        $path = $this->dir.'/feed.json';
        FeedData::writeJson($path, ['feed' => 'local']);
        DurableFeedCache::restore($path);

        self::assertSame(['feed' => 'local'], json_decode(file_get_contents($path), true));
        self::assertSame([], Storage::disk()->allFiles());
    }

    public function test_failed_remote_write_preserves_the_previous_local_cache(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, 'old local');
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->once()->withNoArgs()->andReturn($disk);

        try {
            FeedData::writeJson($path, ['new' => 'content']);
            self::fail('Failed durable writes must be reported.');
        } catch (RuntimeException $exception) {
            self::assertSame('Cannot persist feed cache.', $exception->getMessage());
        }

        self::assertSame('old local', file_get_contents($path));
        self::assertSame([], glob($this->dir.'/.feed-*'));
        self::assertSame([], glob($this->dir.'/.temporary/.part-*'));
    }

    public function test_empty_files_can_be_restored(): void
    {
        $path = $this->dir.'/empty.json';
        file_put_contents($path, '');
        DurableFeedCache::publish($path, $path);
        unlink($path);

        DurableFeedCache::restore($path);

        self::assertSame('', file_get_contents($path));
    }

    public function test_invalid_metadata_preserves_the_local_cache(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, 'old local');
        Storage::disk()->put('feeds/manifests/feed.json.json', json_encode([
            'sha256' => str_repeat('a', 64), 'bytes' => -1, 'modified' => 1700000000,
        ]));

        try {
            DurableFeedCache::restore($path);
            self::fail('Invalid metadata must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid durable feed cache metadata.', $exception->getMessage());
        }

        self::assertSame('old local', file_get_contents($path));
    }

    public function test_short_blob_cannot_replace_existing_local_file(): void
    {
        $path = $this->dir.'/feed.json';
        file_put_contents($path, 'remote');
        DurableFeedCache::publish($path, $path);
        Storage::disk()->put('feeds/blobs/'.hash('sha256', 'remote'), 'short');
        file_put_contents($path, 'old local');

        try {
            DurableFeedCache::restore($path);
            self::fail('Incomplete content must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Incomplete durable feed cache.', $exception->getMessage());
        }

        self::assertSame('old local', file_get_contents($path));
    }
}
