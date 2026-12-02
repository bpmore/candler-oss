<?php

namespace Tests\Feature\Feeds;

use App\Feeds\DurableFeedCache;
use App\Feeds\FeedCache;
use App\Feeds\FeedScheduler;
use App\Jobs\SyncCisaKev;
use App\Jobs\SyncWordfenceFeed;
use App\Models\FeedSync;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\CloudBootstrapper;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FeedDiskBudgetTest extends TestCase
{
    use LazilyRefreshDatabase;

    private ?string $directory = null;

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            File::deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_hourly_checks_use_metadata_without_fetching_or_restoring_feed_blobs(): void
    {
        $this->freezeTime();
        $this->configureCache();
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
        $modified = now()->subHours(2)->getTimestamp();
        foreach (['wordfence' => 'wordfence-production.json', 'kev' => 'cisa-kev.json'] as $source => $file) {
            Storage::disk()->put('feeds/manifests/'.$file.'.json', json_encode([
                'sha256' => str_repeat('a', 64), 'bytes' => 170994115, 'modified' => $modified,
            ]));
            FeedSync::create(['source' => $source, 'mode' => 'cache', 'status' => 'success',
                'started_at' => now(), 'finished_at' => now(), 'data_as_of' => gmdate('Y-m-d H:i:s', $modified)]);
        }

        (new FeedScheduler)->dispatchDue();

        Queue::assertNothingPushed();
        self::assertSame([], File::files($this->directory.'/cache'));
        Http::assertNothingSent();
        $this->travel(22)->hours();

        (new FeedScheduler)->dispatchDue();

        Queue::assertPushed(SyncWordfenceFeed::class, fn ($job) => $job->refresh && !$job->force);
        Queue::assertPushed(SyncCisaKev::class, fn ($job) => $job->refresh && !$job->force);
        self::assertSame([], File::files($this->directory.'/cache'));
    }

    public function test_cloud_refresh_does_not_restore_the_previous_blob_before_download(): void
    {
        $this->freezeTime();
        $this->configureCache();
        Storage::fake('local');
        Http::preventStrayRequests();
        Storage::disk()->put('feeds/manifests/cisa-kev.json.json', json_encode([
            'sha256' => str_repeat('a', 64), 'bytes' => 170994115, 'modified' => now()->subDays(2)->getTimestamp(),
        ]));
        $sync = FeedSync::create(['source' => 'kev', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        Http::fake(['https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json' =>
            function ($request, $options) {
                self::assertFileDoesNotExist((new FeedCache)->path('kev'));
                return Http::response('new feed', 200);
            }]);

        $result = (new FeedCache)->obtain('kev', $sync, true, false, received: static fn ($temp) => file_get_contents($temp));

        self::assertSame('new feed', $result);
        self::assertSame([], File::files($this->directory.'/cache'));
        Http::assertSentCount(1);
    }

    public function test_oversized_manifest_is_rejected_before_creating_a_local_copy(): void
    {
        $this->configureCache();
        Storage::fake('local');
        Storage::disk()->put('feeds/manifests/cisa-kev.json.json', json_encode([
            'sha256' => str_repeat('a', 64), 'bytes' => 201326593, 'modified' => 1700000000,
        ]));

        try {
            DurableFeedCache::restore((new FeedCache)->path('kev'));
            self::fail('Oversized feed was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Feed exceeds the temporary disk budget.', $error->getMessage());
        }

        self::assertSame([], File::files($this->directory.'/cache'));
    }

    public function test_oversized_download_is_stopped_and_its_temporary_file_is_removed(): void
    {
        $this->configureCache();
        Storage::fake('local');
        Http::preventStrayRequests();
        $sync = FeedSync::create(['source' => 'kev', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        Http::fake(['https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json' =>
            function ($request, $options) {
                fwrite($options['sink'], 'partial');
                $options['progress'](201326593, 7);

                return Http::response('', 200);
            }]);

        try {
            (new FeedCache)->obtain('kev', $sync, true, false);
            self::fail('Oversized download was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Feed exceeds the temporary disk budget.', $error->getMessage());
        }

        self::assertSame([], File::files($this->directory.'/cache'));
        self::assertNotNull($sync->fresh()->request_started_at);
    }

    public function test_expanded_download_bytes_are_bounded_even_when_network_totals_are_small(): void
    {
        $this->configureCache();
        config(['candler.max_feed_bytes' => 8]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $sync = FeedSync::create(['source' => 'kev', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        Http::fake(['https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json' =>
            function ($request, $options) {
                fwrite($options['sink'], 'expanded body');
                $options['progress'](5, 5);

                return Http::response('', 200);
            }]);

        try {
            (new FeedCache)->obtain('kev', $sync, true, false);
            self::fail('Expanded download was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Feed exceeds the temporary disk budget.', $error->getMessage());
        }

        self::assertSame([], File::files($this->directory.'/cache'));
        self::assertNotNull($sync->fresh()->request_started_at);
    }

    public function test_injected_cloud_s3_streams_a_production_size_feed_without_a_second_full_buffer(): void
    {
        $this->configureCache();
        $bytes = 170994115;
        $blob = $this->directory.'/remote-blob';
        $output = fopen($blob, 'wb');
        $chunk = str_repeat('x', 1024 * 1024);
        for ($remaining = $bytes; $remaining > 0; $remaining -= $written) {
            $written = fwrite($output, substr($chunk, 0, min($remaining, strlen($chunk))));
        }
        fclose($output);
        unset($chunk);
        $hash = hash_file('sha256', $blob);
        file_put_contents($this->directory.'/manifest', json_encode(['sha256' => $hash, 'bytes' => $bytes, 'modified' => 1700000000]));
        file_put_contents($this->directory.'/router.php', <<<'ROUTER'
<?php
$file = str_contains($_SERVER['REQUEST_URI'], '/manifests/') ? __DIR__.'/manifest' : __DIR__.'/remote-blob';
header('Content-Type: application/octet-stream');
header('Content-Length: '.filesize($file));
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    $input = fopen($file, 'rb');
    fpassthru($input);
    fclose($input);
}
ROUTER);
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $server = new Process([PHP_BINARY, '-S', $address, $this->directory.'/router.php']);
        $server->start();
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'Development Server'));
        $previous = $_SERVER['LARAVEL_CLOUD_DISK_CONFIG'] ?? null;
        try {
            $_SERVER['LARAVEL_CLOUD_DISK_CONFIG'] = json_encode([[
                'disk' => 'cloud-feed-test', 'access_key_id' => 'test', 'access_key_secret' => 'test',
                'bucket' => 'test-bucket', 'url' => null, 'endpoint' => 'http://'.$address, 'region' => 'us-east-1',
            ]]);
            config(['filesystems.default' => 'cloud-feed-test']);
            CloudBootstrapper::configureDisks($this->app);
            self::assertNull(config('filesystems.disks.cloud-feed-test.stream_reads'));
            (new AppServiceProvider($this->app))->register();
            config(['filesystems.disks.cloud-feed-test.use_path_style_endpoint' => true]);
            $disk = Storage::disk();
            $stream = $disk->readStream('feeds/blobs/'.$hash);
            self::assertIsResource($stream);
            $metadata = stream_get_meta_data($stream);
            self::assertStringNotContainsString('php://temp', $metadata['uri'] ?? '');
            self::assertSame('x', fread($stream, 1));
            fclose($stream);

            DurableFeedCache::restore((new FeedCache)->path('wordfence'));

            $path = (new FeedCache)->path('wordfence');
            self::assertSame($bytes, filesize($path));
            self::assertSame($hash, hash_file('sha256', $path));
            self::assertSame(1700000000, filemtime($path));
            self::assertSame([$path], array_map(fn ($file) => $file->getPathname(), File::files($this->directory.'/cache')));
            self::assertSame([], glob($this->directory.'/cache/.durable-feed-*'));
            self::assertSame([], glob($this->directory.'/cache/.temporary/.part-*'));
        } finally {
            $server->stop();
            Storage::forgetDisk('cloud-feed-test');
            if ($previous === null) {
                unset($_SERVER['LARAVEL_CLOUD_DISK_CONFIG']);
            } else {
                $_SERVER['LARAVEL_CLOUD_DISK_CONFIG'] = $previous;
            }
        }
    }

    public function test_finished_download_releases_its_disk_space_without_waiting_for_garbage_collection(): void
    {
        $this->configureCache();
        $this->freezeTime();
        $bytes = 170994115;
        $blob = $this->directory.'/download';
        $file = fopen($blob, 'wb');
        ftruncate($file, $bytes);
        fclose($file);
        file_put_contents($this->directory.'/download-router.php', <<<'ROUTER'
<?php
header('Content-Type: application/json');
header('Content-Length: '.filesize(__DIR__.'/download'));
readfile(__DIR__.'/download');
ROUTER);
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $server = new Process([PHP_BINARY, '-S', $address, $this->directory.'/download-router.php']);
        $server->start();
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'Development Server'));
        $endpoint = 'http://'.$address.'/feed';
        Http::preventStrayRequests();
        Http::allowStrayRequests([$endpoint]);
        Http::globalRequestMiddleware(function ($request) use ($endpoint) {
            self::assertSame('https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json', (string) $request->getUri());

            return $request->withUri(new \GuzzleHttp\Psr7\Uri($endpoint));
        });
        $sync = FeedSync::create(['source' => 'kev', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        $collecting = gc_enabled();
        gc_disable();
        try {
            $result = (new FeedCache)->obtain('kev', $sync, true, true,
                received: static fn ($temporary): string => (string) filesize($temporary));

            self::assertSame('170994115', $result);
            self::assertSame([], File::files($this->directory.'/cache'));
            $retained = [];
            foreach (get_resources('stream') as $stream) {
                $uri = stream_get_meta_data($stream)['uri'] ?? '';
                if (str_starts_with($uri, $this->directory.'/cache/')) {
                    $retained[] = $uri;
                }
            }
            self::assertSame([], $retained, 'Finished downloads must close even unlinked sink files before the next job.');
        } finally {
            $server->stop();
            if ($collecting) {
                gc_enable();
            }
            gc_collect_cycles();
        }
    }

    public function test_durable_upload_releases_multipart_source_handles_without_garbage_collection(): void
    {
        $this->configureCache();
        $blob = $this->directory.'/upload-source';
        $file = fopen($blob, 'wb');
        ftruncate($file, 170994115);
        fclose($file);
        file_put_contents($this->directory.'/upload-router.php', <<<'ROUTER'
<?php
header('Content-Type: application/xml');
$query = [];
parse_str(parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '', $query);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('uploads', $query)) {
    echo '<InitiateMultipartUploadResult><Bucket>test</Bucket><Key>feed</Key><UploadId>test-upload</UploadId></InitiateMultipartUploadResult>';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    echo '<CompleteMultipartUploadResult><Location>http://localhost/test</Location><Bucket>test</Bucket><Key>feed</Key><ETag>"complete"</ETag></CompleteMultipartUploadResult>';
} else {
    $input = fopen('php://input', 'rb');
    $hash = hash_init('md5');
    hash_update_stream($hash, $input);
    fclose($input);
    header('ETag: "'.hash_final($hash).'"');
}
ROUTER);
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $server = new Process([PHP_BINARY, '-S', $address, $this->directory.'/upload-router.php']);
        $server->start();
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'Development Server'));
        config(['filesystems.default' => 'cloud-put-test', 'filesystems.disks.cloud-put-test' => [
            'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'bucket' => 'test',
            'region' => 'us-east-1', 'endpoint' => 'http://'.$address,
            'use_path_style_endpoint' => true, 'throw' => true, 'stream_reads' => true,
        ]]);
        $collecting = gc_enabled();
        gc_disable();
        try {
            DurableFeedCache::publish($blob, (new FeedCache)->path('wordfence'));

            unlink($blob);
            $retained = [];
            foreach (get_resources('stream') as $stream) {
                if ((stream_get_meta_data($stream)['uri'] ?? '') === $blob) {
                    $retained[] = fstat($stream)['size'];
                }
            }
            self::assertSame([], $retained, 'Multipart uploads must release every handle to the completed feed file.');
        } finally {
            $server->stop();
            Storage::forgetDisk('cloud-put-test');
            if ($collecting) {
                gc_enable();
            }
            gc_collect_cycles();
        }
    }

    public function test_download_and_nested_multipart_snapshot_release_large_open_files_before_the_next_job(): void
    {
        $this->configureCache();
        $this->freezeTime();
        $source = fopen($this->directory.'/source', 'wb');
        ftruncate($source, 171858966);
        fclose($source);
        file_put_contents($this->directory.'/combined-router.php', <<<'ROUTER'
<?php
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    http_response_code(404);
    return;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/feed') {
    header('Content-Length: '.filesize(__DIR__.'/source'));
    readfile(__DIR__.'/source');
    return;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/xml');
    echo '<ListBucketResult><Name>test</Name><KeyCount>0</KeyCount><MaxKeys>1</MaxKeys><IsTruncated>false</IsTruncated></ListBucketResult>';
    return;
}
header('Content-Type: application/xml');
parse_str(parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '', $query);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('uploads', $query)) {
    echo '<InitiateMultipartUploadResult><Bucket>test</Bucket><Key>feed</Key><UploadId>test-upload</UploadId></InitiateMultipartUploadResult>';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    echo '<CompleteMultipartUploadResult><Location>http://localhost/test</Location><Bucket>test</Bucket><Key>feed</Key><ETag>"complete"</ETag></CompleteMultipartUploadResult>';
} else {
    $input = fopen('php://input', 'rb');
    $hash = hash_init('md5');
    hash_update_stream($hash, $input);
    fclose($input);
    header('ETag: "'.hash_final($hash).'"');
}
ROUTER);
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $server = new Process([PHP_BINARY, '-S', $address, $this->directory.'/combined-router.php']);
        $server->start();
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'Development Server'));
        $endpoint = 'http://'.$address.'/feed';
        Http::preventStrayRequests();
        Http::allowStrayRequests([$endpoint]);
        Http::globalRequestMiddleware(fn ($request) => $request->withUri(new \GuzzleHttp\Psr7\Uri($endpoint)));
        config(['filesystems.default' => 'combined-test', 'filesystems.disks.combined-test' => [
            'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'bucket' => 'test',
            'region' => 'us-east-1', 'endpoint' => 'http://'.$address,
            'use_path_style_endpoint' => true, 'throw' => true, 'stream_reads' => true,
        ]]);
        $sync = FeedSync::create(['source' => 'kev', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        $collecting = gc_enabled();
        gc_disable();
        try {
            $result = (new FeedCache)->obtain('kev', $sync, true, true, received: function ($temporary): string {
                DurableFeedCache::publish($temporary, (new FeedCache)->path('kev'));

                return 'snapshot-saved';
            });

            self::assertSame('snapshot-saved', $result);
            self::assertSame([], glob($this->directory.'/cache/.temporary/.part-*'));
            $large = [];
            foreach (get_resources('stream') as $stream) {
                $stat = fstat($stream);
                if (is_array($stat) && ($stat['mode'] & 0170000) === 0100000 && $stat['size'] > 32 * 1024 * 1024) {
                    $large[] = $stat['size'];
                }
            }
            self::assertSame([], $large);
        } finally {
            $server->stop();
            Storage::forgetDisk('combined-test');
            if ($collecting) {
                gc_enable();
            }
            gc_collect_cycles();
        }
    }

    private function configureCache(): void
    {
        $this->directory = sys_get_temp_dir().'/candler-disk-test-'.bin2hex(random_bytes(5));
        mkdir($this->directory.'/cache', 0700, true);
        config(['candler.persist_feeds' => true, 'candler.feeds_path' => $this->directory.'/cache', 'filesystems.default' => 'local']);
    }
}
