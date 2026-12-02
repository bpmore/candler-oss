<?php

namespace Tests\Feature\Feeds;

use App\Events\KevCatalogChanged;
use App\Events\WordPressAdvisoriesChanged;
use App\Feeds\FeedCache;
use App\Feeds\FeedScheduler;
use App\Feeds\SyncFeeds;
use App\Jobs\SyncCisaKev;
use App\Jobs\SyncWordfenceFeed;
use App\Mail\FeedRateLimited;
use App\Models\Advisory;
use App\Models\AdvisoryRange;
use App\Models\FeedSync;
use App\Models\KevEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Unit\WordPressMatcherTest;

class FeedSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/candler-sync-'.bin2hex(random_bytes(5));
        mkdir($this->dir);
        config(['candler.feeds_path' => $this->dir, 'candler.wordfence_api_key' => 'fake-test-key', 'candler.operator_email' => 'operator@example.com']);
        Http::preventStrayRequests();
        Mail::fake();
        Event::fake([WordPressAdvisoriesChanged::class, KevCatalogChanged::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_cached_job_imports_all_records_idempotently_without_network(): void
    {
        $this->wordfence([self::record('one'), self::record('two')]);
        (new SyncWordfenceFeed)->handle(app(SyncFeeds::class));
        $first = Advisory::where('source_id', 'one')->firstOrFail();
        (new SyncWordfenceFeed)->handle(app(SyncFeeds::class));
        self::assertSame(2, Advisory::count());
        self::assertSame(2, AdvisoryRange::count());
        self::assertSame($first->id, Advisory::where('source_id', 'one')->value('id'));
        self::assertTrue(AdvisoryRange::first()->to_inclusive);
        self::assertSame(['CVE-2020-12345'], $first->cve_ids);
        self::assertSame(2, FeedSync::where('status', 'success')->where('mode', 'cache')->count());
        Event::assertDispatched(WordPressAdvisoriesChanged::class, 2);
        Http::assertNothingSent();
    }

    public function test_refresh_refuses_young_cache_and_records_the_attempt_without_a_request(): void
    {
        $this->wordfence([self::record()]);
        $sync = app(SyncFeeds::class)->run('wordfence', true);
        self::assertSame('refused', $sync->status);
        self::assertNull($sync->request_started_at);
        self::assertNotNull($sync->retry_after);
        Http::assertNothingSent();
    }

    public function test_24_hour_boundary_allows_download_and_streams_to_a_temporary_file(): void
    {
        $this->wordfence([self::record()], 25);
        $new = self::record('new');
        $this->fakeDownload(json_encode(['new' => $new]));
        $sync = app(SyncFeeds::class)->run('wordfence', true);
        self::assertSame('success', $sync->status);
        self::assertSame('download', $sync->mode);
        self::assertNotNull($sync->request_started_at);
        self::assertSame('new', Advisory::first()->source_id);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fake-test-key'));
        Http::assertSentCount(1);
    }

    public function test_force_overrides_success_limit_but_429_is_never_retried(): void
    {
        $this->wordfence([self::record()]);
        app(SyncFeeds::class)->run('wordfence');
        $hash = hash_file('sha256', $this->dir.'/wordfence-production.json');
        Http::fake(['*' => Http::response([], 429)]);
        $limited = app(SyncFeeds::class)->run('wordfence', true, true);
        self::assertSame('rate_limited', $limited->status);
        self::assertNotNull($limited->retry_after);
        Mail::assertQueued(FeedRateLimited::class);
        self::assertSame('refused', app(SyncFeeds::class)->run('wordfence', true, true)->status);
        self::assertSame('success', app(SyncFeeds::class)->run('wordfence')->status);
        self::assertSame($hash, hash_file('sha256', $this->dir.'/wordfence-production.json'));
        self::assertSame(1, Advisory::count());
        Http::assertSentCount(1);
    }

    public function test_successful_force_download_is_allowed_for_a_young_cache(): void
    {
        $this->wordfence([self::record()]);
        $this->fakeDownload(json_encode(['new' => self::record('new')]));
        self::assertSame('success', app(SyncFeeds::class)->run('wordfence', true, true)->status);
        Http::assertSentCount(1);
    }

    public function test_broken_download_does_not_replace_good_cache_or_database(): void
    {
        $this->wordfence([self::record()]);
        app(SyncFeeds::class)->run('wordfence');
        $hash = hash_file('sha256', $this->dir.'/wordfence-production.json');
        $this->fakeDownload('{"bad":');
        try {
            app(SyncFeeds::class)->run('wordfence', true, true);
            self::fail('Invalid download must fail.');
        } catch (\RuntimeException) {
            self::assertSame($hash, hash_file('sha256', $this->dir.'/wordfence-production.json'));
            self::assertSame(1, Advisory::count());
            self::assertSame('failed', FeedSync::latest('id')->first()->status);
        }
        self::assertSame([], glob($this->dir.'/.feed-*'));
        self::assertSame([], glob($this->dir.'/.temporary/.part-*'));
    }

    public function test_bad_record_after_first_batch_rolls_back_the_entire_import(): void
    {
        $this->wordfence([self::record('original')]);
        app(SyncFeeds::class)->run('wordfence');
        $records = [];
        for ($i = 0; $i < 100; $i++) {
            $records[] = self::record('new-'.$i);
        }
        $bad = self::record('bad');
        $bad['software'][0]['affected_versions']['* - 2.0']['from_inclusive'] = 'true';
        $records[] = $bad;
        $this->wordfence($records);
        try {
            app(SyncFeeds::class)->run('wordfence');
            self::fail('Invalid second batch must fail.');
        } catch (\RuntimeException) {
            self::assertSame(['original'], Advisory::pluck('source_id')->all());
            self::assertSame(1, AdvisoryRange::count());
        }
    }

    public function test_source_lock_prevents_a_parallel_sync(): void
    {
        $lock = Cache::lock('candler:feed:wordfence', 60);
        $lock->get();
        try {
            self::assertSame('refused', app(SyncFeeds::class)->run('wordfence')->status);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_old_file_time_cannot_bypass_recent_successful_download(): void
    {
        $this->wordfence([self::record()], 72);
        FeedSync::create(['source' => 'wordfence', 'mode' => 'download', 'status' => 'success', 'started_at' => now()->subHours(2), 'finished_at' => now()->subHour()]);
        self::assertSame('refused', app(SyncFeeds::class)->run('wordfence', true)->status);
        Http::assertNothingSent();
    }

    public function test_kev_replaces_only_after_complete_validation_and_emits_changes(): void
    {
        $this->kev(['CVE-2020-12345', 'CVE-2021-12345']);
        (new SyncCisaKev)->handle(app(SyncFeeds::class));
        self::assertSame(2, KevEntry::count());
        $this->kev(['CVE-2021-12345', 'CVE-2022-12345']);
        (new SyncCisaKev)->handle(app(SyncFeeds::class));
        self::assertSame(['CVE-2021-12345', 'CVE-2022-12345'], KevEntry::orderBy('cve_id')->pluck('cve_id')->all());
        Event::assertDispatched(KevCatalogChanged::class, fn ($event) => $event->added === ['CVE-2022-12345'] && $event->removed === ['CVE-2020-12345']);
        Http::assertNothingSent();
    }

    public function test_cli_queues_work_instead_of_making_network_calls(): void
    {
        Queue::fake();
        $this->artisan('candler:sync-feeds')->assertExitCode(0);
        Queue::assertPushed(SyncWordfenceFeed::class);
        Queue::assertPushed(SyncCisaKev::class);
        $this->artisan('candler:sync-feeds', ['--force' => true])->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_refused_checks_do_not_extend_the_scheduler_download_window(): void
    {
        Queue::fake();
        $this->wordfence([self::record()], 2);
        app(SyncFeeds::class)->run('wordfence');
        app(SyncFeeds::class)->run('wordfence', true);
        (new FeedScheduler)->dispatchDue();
        Queue::assertNotPushed(SyncWordfenceFeed::class);
        $this->travel(23)->hours();
        (new FeedScheduler)->dispatchDue();
        Queue::assertPushed(SyncWordfenceFeed::class, fn ($job) => $job->refresh && !$job->force);
        Http::assertNothingSent();
    }

    public function test_failed_network_attempt_defers_scheduled_downloads_for_24_hours(): void
    {
        Queue::fake();
        FeedSync::create([
            'source' => 'wordfence', 'mode' => 'download', 'status' => 'failed',
            'started_at' => now()->subHour(), 'request_started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
        ]);
        (new FeedScheduler)->dispatchDue();
        Queue::assertNotPushed(SyncWordfenceFeed::class);
        Http::assertNothingSent();
    }

    public function test_scheduler_imports_a_restored_feed_without_downloading_it_again(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['candler.persist_feeds' => true, 'filesystems.default' => 'local']);
        $this->wordfence([self::record()]);
        $path = $this->dir.'/wordfence-production.json';
        \App\Feeds\DurableFeedCache::publish($path, $path);
        unlink($path);

        (new FeedScheduler)->dispatchDue();

        Queue::assertPushed(SyncWordfenceFeed::class, fn ($job) => !$job->refresh && !$job->force);
        Http::assertNothingSent();
    }

    public static function record(string $id = 'one'): array
    {
        return WordPressMatcherTest::record($id) + ['updated' => '2026-10-01 12:00:00', 'published' => '2020-01-01 00:00:00'];
    }

    private function wordfence(array $records, int $hoursOld = 2): void
    {
        $path = $this->dir.'/wordfence-production.json';
        file_put_contents($path, json_encode(array_column($records, null, 'id')));
        touch($path, now()->subHours($hoursOld)->getTimestamp());
        clearstatcache(true, $path);
    }

    private function kev(array $ids): void
    {
        file_put_contents($this->dir.'/cisa-kev.json', json_encode(['count' => count($ids), 'vulnerabilities' => array_map(fn ($id) => [
            'cveID' => $id, 'dateAdded' => '2025-01-01', 'dueDate' => '2025-01-22', 'knownRansomwareCampaignUse' => 'Unknown',
        ], $ids)]));
    }

    private function fakeDownload(string $body): void
    {
        Http::fake(function ($request, $options) use ($body) {
            return Http::response($body, 200);
        });
    }
}
