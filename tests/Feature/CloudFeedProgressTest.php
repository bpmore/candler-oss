<?php

namespace Tests\Feature;

use App\Events\KevCatalogChanged;
use App\Events\WordPressAdvisoriesChanged;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\DurableFeedCache;
use App\Feeds\SyncFeeds;
use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CloudFeedProgressTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'cloud-trial.durable_batch_records' => 1,
            'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600,
            'candler.persist_feeds' => true, 'candler.feeds_path' => sys_get_temp_dir().'/candler-durable-'.bin2hex(random_bytes(6))]);
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('candler.feeds_path'));
        parent::tearDown();
    }

    public function test_resumed_feed_work_reclaims_the_file_left_by_a_killed_worker(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('A real killed-worker check requires POSIX process support.');
        }
        Storage::fake('local');
        Queue::fake();
        $bytes = str_repeat('saved feed ', 4096);
        Storage::disk()->put('killed-worker-feed', $bytes);
        $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'cache', 'status' => 'running', 'started_at' => now()]);
        $work = CloudWorkItem::factory()->create(['kind' => 'feed', 'phase' => 'cache',
            'payload' => ['source' => 'wordfence', 'sync_id' => $sync->id],
            'progress' => ['blob' => 'killed-worker-feed', 'bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes), 'modified' => 1700000000]]);
        $token = $work->claim();
        $pipes = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pipes);
        stream_set_timeout($pipes[0], 10);
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            fclose($pipes[0]);
            $temporary = (new \ReflectionMethod(CloudFeedProgress::class, 'restore'))->invoke(new CloudFeedProgress, $work);
            $path = $temporary->path;
            fwrite($pipes[1], $path."\n");
            fflush($pipes[1]);
            posix_kill(getmypid(), SIGKILL);
            exit(99);
        }
        fclose($pipes[1]);
        $orphan = trim((string) fgets($pipes[0]));
        pcntl_waitpid($pid, $status);
        try {
            self::assertTrue(pcntl_wifsignaled($status));
            self::assertSame(SIGKILL, pcntl_wtermsig($status));
            self::assertFileExists($orphan);
            $this->travel(400)->seconds();
            $token = $work->claim();

            (new CloudFeedProgress)->step($work, $token);

            self::assertFileDoesNotExist($orphan, 'A retry must reclaim the old feed before allocating another full copy.');
            self::assertSame('done', $work->fresh()->state);
        } finally {
            fclose($pipes[0]);
            if (is_file($orphan)) {
                unlink($orphan);
            }
        }
    }

    public function test_staging_resumes_without_exposing_partial_catalog_and_publishes_once(): void
    {
        Storage::fake('local');
        Queue::fake();
        Event::fake([KevCatalogChanged::class]);
        Http::preventStrayRequests();
        $this->cacheKev(['CVE-2026-1001', 'CVE-2026-1002']);
        $oldSync = FeedSync::create(['source' => 'kev', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
        DB::table('kev_entries')->insert($this->kev('CVE-2025-1000') + ['last_seen_sync_id' => $oldSync->id]);
        $sync = (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->assertSame('staging', $work->fresh()->phase);
        $this->assertFileDoesNotExist(config('candler.feeds_path').'/cisa-kev.json');
        $this->turn($work);
        $this->assertSame(1, $work->fresh()->progress['cursor']);
        $this->assertSame(['CVE-2025-1000'], DB::table('kev_entries')->pluck('cve_id')->all());
        $this->turn($work);
        $this->assertSame('publish', $work->fresh()->phase);
        $this->assertSame(['CVE-2025-1000'], DB::table('kev_entries')->pluck('cve_id')->all());
        $this->turn($work);
        $this->assertSame(['CVE-2026-1001', 'CVE-2026-1002'], DB::table('kev_entries')->orderBy('cve_id')->pluck('cve_id')->all());
        $this->assertSame('success', $sync->fresh()->status);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->turn($work);
        Event::assertDispatchedTimes(KevCatalogChanged::class, 1);
        Http::assertNothingSent();
        Queue::assertPushed(ContinueCloudWork::class, 5);
    }

    public function test_reserved_padding_does_not_hide_a_short_saved_work_response(): void
    {
        Storage::fake('local');
        Queue::fake();
        Storage::disk()->put('short-zero-response', str_repeat("\0", 50));
        $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'download', 'status' => 'running', 'started_at' => now()]);
        $work = CloudWorkItem::factory()->create(['kind' => 'feed', 'phase' => 'cache',
            'payload' => ['source' => 'wordfence', 'sync_id' => $sync->id],
            'progress' => ['blob' => 'short-zero-response', 'bytes' => 100,
                'sha256' => hash('sha256', str_repeat("\0", 100)), 'modified' => 1700000000]]);
        $token = $work->claim();

        try {
            (new CloudFeedProgress)->step($work, $token);
            self::fail('Short response must not be completed with reserved zero bytes.');
        } catch (\RuntimeException $error) {
            self::assertSame('Incomplete durable feed snapshot.', $error->getMessage());
        }

        self::assertSame('claimed', $work->fresh()->state);
        self::assertSame([], glob(config('candler.feeds_path').'/.temporary/.part-*'));
        Queue::assertNothingPushed();
    }

    public function test_invalid_late_record_keeps_old_complete_catalog(): void
    {
        Storage::fake('local');
        Queue::fake();
        Event::fake([KevCatalogChanged::class]);
        Http::preventStrayRequests();
        $this->cacheKev(['CVE-2026-1001', 'CVE-2026-1002'], true);
        $oldSync = FeedSync::create(['source' => 'kev', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
        DB::table('kev_entries')->insert($this->kev('CVE-2025-1000') + ['last_seen_sync_id' => $oldSync->id]);
        $sync = (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame('failed', $sync->fresh()->status);
        $this->assertSame(['CVE-2025-1000'], DB::table('kev_entries')->pluck('cve_id')->all());
        Event::assertNotDispatched(KevCatalogChanged::class);
        Http::assertNothingSent();
    }

    public function test_unanswered_request_cannot_be_claimed_or_reissued_and_blocks_new_sync(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $sync = (new SyncFeeds)->run('kev', true);
        $work = CloudWorkItem::firstOrFail();
        $token = $work->claim();
        $work->requested($token);
        $this->travel(400)->seconds();
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $refused = (new SyncFeeds)->run('kev', true, true);
        $this->assertSame('refused', $refused->status);
        $this->assertSame(1, CloudWorkItem::count());
        Http::assertNothingSent();
    }

    public function test_old_claim_cannot_publish_a_checkpoint_after_reclaim(): void
    {
        Queue::fake();
        $work = CloudWorkItem::factory()->create();
        $old = $work->claim();
        $this->travel(400)->seconds();
        $new = $work->claim();
        $this->assertNotSame($old, $new);
        try {
            $work->advance($old, 'publish', ['cursor' => 99]);
            $this->fail('Expired token checkpoint was accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Cloud stage ownership expired.', $error->getMessage());
        }
        $this->assertSame('start', $work->fresh()->phase);
        Queue::assertNothingPushed();
    }

    public function test_publication_failure_rolls_back_catalog_sync_and_outbox_together(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->cacheKev(['CVE-2026-1001']);
        $old = FeedSync::create(['source' => 'kev', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
        DB::table('kev_entries')->insert($this->kev('CVE-2025-1000') + ['last_seen_sync_id' => $old->id]);
        $sync = (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('publish', $work->fresh()->phase);
        Event::listen(KevCatalogChanged::class, fn () => throw new \RuntimeException('Disposable publication failure.'));
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(['CVE-2025-1000'], DB::table('kev_entries')->pluck('cve_id')->all());
        $this->assertNull(DB::table('cloud_feed_heads')->value('published_work_item_id'));
        $this->assertSame('failed', $sync->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%UpdateFindingKev%')->count());
        Http::assertNothingSent();
    }

    public function test_sql_published_generation_wins_over_a_late_old_storage_manifest(): void
    {
        Storage::fake('local');
        Queue::fake();
        Event::fake([KevCatalogChanged::class]);
        Http::preventStrayRequests();
        $this->cacheKev(['CVE-2026-1001']);
        $path = config('candler.feeds_path').'/cisa-kev.json';
        $expected = file_get_contents($path);
        (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        file_put_contents($path, 'stale bytes');
        DurableFeedCache::publish($path, $path);
        unlink($path);
        DurableFeedCache::restore($path);
        $this->assertSame($expected, file_get_contents($path));
        Http::assertNothingSent();
    }

    public function test_feed_empty_snapshot_fails_and_does_not_delete_the_last_complete_catalog(): void
    {
        Storage::fake('local');
        Queue::fake();
        Event::fake([KevCatalogChanged::class]);
        Http::preventStrayRequests();
        $this->cacheKev([]);
        $old = FeedSync::create(['source' => 'kev', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
        DB::table('kev_entries')->insert($this->kev('CVE-2025-1000') + ['last_seen_sync_id' => $old->id]);
        (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(1, DB::table('kev_entries')->count());
        Event::assertNotDispatched(KevCatalogChanged::class);
    }

    public function test_response_saved_but_checkpoint_failed_is_unknown_and_never_refetched(): void
    {
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
        $bytes = json_encode(['count' => 1, 'vulnerabilities' => [['cveID' => 'CVE-2026-1001',
            'dateAdded' => '2026-01-01', 'dueDate' => '2026-01-20', 'knownRansomwareCampaignUse' => 'Unknown']]]);
        Http::fake(['*' => Http::response($bytes)]);
        (new SyncFeeds)->run('kev', true);
        $work = CloudWorkItem::firstOrFail();
        CloudWorkItem::updating(function (CloudWorkItem $current): void {
            if ($current->phase === 'staging') {
                throw new \RuntimeException('Disposable checkpoint failure.');
            }
        });
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->turn($work);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('kev_entries', 0);
    }

    public function test_one_thousand_record_batches_preserve_every_record_and_atomic_publication(): void
    {
        config(['cloud-trial.durable_batch_records' => '1000']);
        Storage::fake('local');
        Queue::fake();
        Event::fake([KevCatalogChanged::class]);
        Http::preventStrayRequests();
        $ids = array_map(fn ($id) => 'CVE-2026-'.$id, range(1000, 2000));
        $this->cacheKev($ids);
        (new SyncFeeds)->run('kev');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame(1000, $work->fresh()->progress['cursor']);
        $this->assertSame('staging', $work->fresh()->phase);
        $this->assertDatabaseCount('cloud_feed_records', 1000);
        $this->assertDatabaseCount('kev_entries', 0);
        $this->turn($work);
        $this->assertSame(1001, $work->fresh()->progress['cursor']);
        $this->assertSame('publish', $work->fresh()->phase);
        $this->turn($work);
        $this->assertSame($ids, DB::table('kev_entries')->orderBy('cve_id')->pluck('cve_id')->all());
        Event::assertDispatchedTimes(KevCatalogChanged::class, 1);
        Http::assertNothingSent();
    }

    public function test_streaming_wordfence_invalid_tail_never_publishes_the_valid_first_batch(): void
    {
        config(['cloud-trial.durable_batch_records' => 1000, 'cloud-trial.durable_delta_batch_events' => 2000]);
        Storage::fake('local');
        Queue::fake();
        Event::fake([WordPressAdvisoriesChanged::class]);
        Http::preventStrayRequests();
        $path = config('candler.feeds_path');
        mkdir($path, 0700, true);
        $stream = fopen($path.'/wordfence-production.json', 'wb');
        fwrite($stream, '{');
        for ($i = 0; $i < 1001; $i++) {
            $id = 'record-'.$i;
            fwrite($stream, ($i ? ',' : '').json_encode($id).':'.json_encode([
                'id' => $id, 'title' => $i === 1000 ? null : 'Disposable', 'software' => [],
            ], JSON_THROW_ON_ERROR));
        }
        fwrite($stream, '}');
        fclose($stream);
        (new SyncFeeds)->run('wordfence');
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame(1000, $work->fresh()->progress['cursor']);
        $this->assertDatabaseCount('cloud_wordfence_advisories', 1000);
        $this->assertDatabaseCount('cloud_feed_records', 0);
        $this->assertDatabaseCount('advisories', 0);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertDatabaseCount('advisories', 0);
        Event::assertNotDispatched(WordPressAdvisoriesChanged::class);
        Http::assertNothingSent();
    }

    public function test_invalid_batch_configuration_fails_before_any_sync_or_request(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        foreach ([0, 1001, '10000', '01', '1.5', 1.5, false, null, 'invalid'] as $value) {
            config(['cloud-trial.durable_batch_records' => $value]);
            try {
                (new SyncFeeds)->run('kev', true);
                $this->fail('Invalid batch configuration was accepted.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Durable feed batch must be an integer from one to one thousand.', $error->getMessage());
            }
        }
        $this->assertDatabaseCount('cloud_work_items', 0);
        $this->assertDatabaseCount('feed_syncs', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    private function cacheKev(array $ids, bool $invalid = false): void
    {
        $path = config('candler.feeds_path');
        mkdir($path, 0700, true);
        $entries = array_map(fn ($id) => ['cveID' => $id, 'dateAdded' => '2026-01-01',
            'dueDate' => '2026-01-20', 'knownRansomwareCampaignUse' => 'Unknown'], $ids);
        if ($invalid) {
            $entries[1]['dueDate'] = 'not-a-date';
        }
        file_put_contents($path.'/cisa-kev.json', json_encode(['count' => count($entries), 'vulnerabilities' => $entries]));
    }

    private function kev(string $id): array
    {
        return ['cve_id' => $id, 'date_added' => '2025-01-01', 'due_date' => '2025-01-20', 'known_ransomware_use' => 'Unknown'];
    }
}
