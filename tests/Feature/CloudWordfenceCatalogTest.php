<?php

namespace Tests\Feature;

use App\Feeds\CatalogReadContext;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\CloudWordfenceCatalog;
use App\Feeds\CloudWordfenceDelta;
use App\Feeds\WordfenceImporter;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ProcessWordfenceWebhook;
use App\Jobs\SyncWordfenceFeed;
use App\Models\Advisory;
use App\Models\Asset;
use App\Models\CatalogAdvisory;
use App\Models\CloudWorkItem;
use App\Models\Component;
use App\Models\FeedSync;
use App\Models\Finding;
use App\Models\User;
use App\Models\WordfenceWebhook;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CloudWordfenceCatalogTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'cloud-trial.durable_delta_batch_events' => 2, 'cloud-trial.catalog_batch_rows' => 2,
            'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    private function record(string $id, string $title = 'Old title', string $updated = '2026-10-01T00:00:00.123456789Z', int $ranges = 2): array
    {
        $versions = [];
        for ($i = 0; $i < $ranges; $i++) {
            $versions['range-'.$i] = ['from_version' => '0', 'from_inclusive' => true, 'to_version' => (string) ($i + 1), 'to_inclusive' => false];
        }

        return ['id' => $id, 'title' => $title, 'updated' => $updated, 'description' => 'Original \"notice\" and / detail',
            'copyrights' => ['owner' => ['notice' => 'Exact notice preserved']],
            'software' => [['type' => 'plugin', 'slug' => 'test', 'affected_versions' => $versions]]];
    }

    private function legacyRecord(string $id = 'one'): Advisory
    {
        $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
        (new WordfenceImporter)->batch([$this->record($id)], $sync->id, now()->format('Y-m-d H:i:s.u'));

        return Advisory::where('source_id', $id)->firstOrFail();
    }

    private function start(array $changes): CloudWorkItem
    {
        $payload = ['vulnerabilities' => $changes];
        $receipt = WordfenceWebhook::create(['payload_hash' => hash('sha256', json_encode($payload)), 'payload' => $payload, 'status' => 'pending', 'received_at' => now()]);

        return (new CloudWordfenceDelta)->start($receipt->id, 'test-'.$receipt->id);
    }

    private function turn(CloudWorkItem $work, bool $freshReader = true): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
        if ($freshReader) {
            $this->app->forgetInstance(CatalogReadContext::class);
        }
    }

    private function drain(CloudWorkItem $work): void
    {
        for ($i = 0; $i < 300; $i++) {
            if ($work->fresh()->state !== 'pending') {
                return;
            }
            $this->turn($work);
        }
        $this->fail('Disposable generation did not finish.');
    }

    private function until(CloudWorkItem $work, string $phase, string $mode = 'delta'): object
    {
        for ($i = 0; $i < 300; $i++) {
            $generation = DB::table('cloud_catalog_generations')->where('cloud_work_item_id', $work->id)->where('mode', $mode)->where('phase', $phase)->first();
            if ($generation) {
                return $generation;
            }
            $this->assertSame('pending', $work->fresh()->state);
            $this->turn($work);
        }
        $this->fail('Disposable checkpoint was not reached.');
    }

    public function test_final_pointer_commit_uses_saved_coverage_without_catalog_aggregates(): void
    {
        $this->legacyRecord();
        $work = $this->start(['replaced' => [$this->record('one', 'New title', '2026-10-02T00:00:00Z')]]);
        $this->until($work, 'ready');
        DB::enableQueryLog();
        $this->turn($work);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame('done', $work->fresh()->state);
        foreach ($queries as $query) {
            $sql = strtolower($query['query']);
            $this->assertFalse(str_contains($sql, 'count('), $sql);
            $this->assertFalse(str_contains($sql, 'cloud_advisory_revision_ranges'), $sql);
        }
        Http::assertNothingSent();
    }

    public function test_missing_validated_input_is_rejected_by_independent_coverage(): void
    {
        $this->legacyRecord();
        $work = $this->start(['replaced' => [$this->record('one', 'New title', '2026-10-02T00:00:00Z')]]);
        $this->until($work, 'coverage_metadata');
        DB::table('cloud_wordfence_advisories')->where('cloud_work_item_id', $work->id)->update(['ready' => false]);
        $sequence = DB::table('cloud_catalog_heads')->value('published_sequence');
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame($sequence, DB::table('cloud_catalog_heads')->value('published_sequence'));
        Http::assertNothingSent();
    }

    public function test_bootstrap_and_new_revisions_keep_ids_history_raw_and_ranges_until_one_pointer_commit(): void
    {
        $old = $this->legacyRecord();
        $oldRaw = $old->raw;
        $user = User::factory()->create();
        $findingId = app(TenantContext::class)->run($user->current_team_id, function () use ($old): int {
            $asset = Asset::create(['name' => 'Disposable', 'type' => 'wordpress_site', 'url' => 'https://example.test']);
            $component = Component::create(['asset_id' => $asset->id, 'ecosystem' => 'wp-plugin', 'name' => 'test', 'version' => '0.5']);

            return Finding::create(['component_id' => $component->id, 'advisory_id' => $old->id, 'status' => 'open', 'detected_version' => '0.5', 'matched_ranges' => [], 'first_seen_at' => now(), 'last_seen_at' => now()])->id;
        });
        $work = $this->start(['replaced' => [$this->record('one', 'New title', '2026-10-02T00:00:00Z', 5)], 'created' => [$this->record('new')]]);
        $this->until($work, 'ready');
        $this->assertSame('Old title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->assertSame($oldRaw, CatalogAdvisory::findOrFail($old->id)->raw);
        $this->assertSame(2, CatalogAdvisory::findOrFail($old->id)->ranges()->count());
        $this->assertFalse(CatalogAdvisory::where('source_id', 'new')->exists());
        $this->assertTrue(Advisory::where('source_id', 'new')->value('catalog_identity_only'));
        $this->assertSame('Old title', Advisory::findOrFail($old->id)->title);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $current = CatalogAdvisory::findOrFail($old->id);
        $this->assertSame('New title', $current->title);
        $this->assertSame(5, $current->ranges()->count());
        $this->assertSame($this->record('one', 'New title', '2026-10-02T00:00:00Z', 5), $current->raw);
        app(TenantContext::class)->run($user->current_team_id, function () use ($findingId, $old): void {
            $finding = Finding::with('advisory:id,source,source_id,title')->findOrFail($findingId);
            $this->assertSame($old->id, $finding->advisory_id);
            $this->assertSame('New title', $finding->advisory->title);
            $this->assertInstanceOf(CatalogAdvisory::class, $finding->advisory);
        });
        $this->assertSame(['new', 'one'], CatalogAdvisory::whereHas('ranges', fn ($q) => $q->where('package_name', 'test'))->orderBy('source_id')->pluck('source_id')->all());
        $this->assertSame(['new', 'one'], CatalogAdvisory::forPackage('wp-plugin', 'test')->orderBy('source_id')->pluck('source_id')->all());
        $this->assertCount(0, CatalogAdvisory::forPackage('wp-plugin', 'other')->get());
        $jobs = DB::table('jobs')->count();
        $this->turn($work);
        $this->assertSame($jobs, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_read_sequence_pins_lazy_ranges_and_eager_metadata_across_concurrent_publication(): void
    {
        $old = $this->legacyRecord();
        $work = $this->start(['replaced' => [$this->record('one', 'New title', '2026-10-02T00:00:00Z', 5)]]);
        $this->until($work, 'ready');
        $context = app(CatalogReadContext::class);
        $sequence = $context->sequence();
        $reader = CatalogAdvisory::findOrFail($old->id);
        $this->turn($work, false);
        $this->assertSame($sequence, $context->sequence());
        $this->assertSame('Old title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->assertCount(2, $reader->ranges);
        $context->at($sequence + 1, function () use ($old): void {
            $this->assertSame('New title', CatalogAdvisory::findOrFail($old->id)->title);
            $this->assertSame(5, CatalogAdvisory::findOrFail($old->id)->ranges()->count());
        });
        $this->assertSame('Old title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->app->forgetInstance(CatalogReadContext::class);
        $this->assertSame('New title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->assertSame(2, $reader->ranges()->count());
    }

    public function test_legacy_pinned_reader_never_sees_private_new_identity_after_activation(): void
    {
        $this->legacyRecord();
        $legacy = app(CatalogReadContext::class);
        $this->assertSame(0, $legacy->sequence());
        $work = $this->start(['created' => [$this->record('new')]]);
        for ($i = 0; $i < 300 && $work->fresh()->state === 'pending'; $i++) {
            $this->turn($work, false);
        }
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(['one'], CatalogAdvisory::orderBy('source_id')->pluck('source_id')->all());
        $this->app->forgetInstance(CatalogReadContext::class);
        $this->assertTrue(CatalogAdvisory::where('source_id', 'new')->exists());
    }

    public function test_hidden_checksum_failure_stays_invisible_and_cancelled_generation_never_leaks_into_later_sequence(): void
    {
        $old = $this->legacyRecord();
        $work = $this->start(['replaced' => [$this->record('one', 'Rejected hidden title', '2026-10-02T00:00:00Z')], 'created' => [$this->record('never-visible')]]);
        $generation = $this->until($work, 'verify_metadata');
        DB::table('cloud_advisory_revisions')->where('generation_id', $generation->id)->where('advisory_id', $old->id)->update(['title' => 'Corrupted private title']);
        $this->drain($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame('Old title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->assertFalse(CatalogAdvisory::where('source_id', 'never-visible')->exists());
        (new CloudWordfenceCatalog)->cancelFailed($work->id);
        $next = $this->start(['replaced' => [$this->record('one', 'Reviewed new title', '2026-10-03T00:00:00Z')]]);
        $this->drain($next);
        $this->assertSame('done', $next->fresh()->state);
        $this->assertSame('Reviewed new title', CatalogAdvisory::findOrFail($old->id)->title);
        $this->assertNull(DB::table('cloud_catalog_generations')->find($generation->id)->published_sequence);
        $this->assertFalse(CatalogAdvisory::where('source_id', 'never-visible')->exists());
    }

    public function test_skipping_a_range_checkpoint_is_detected_before_pointer_release(): void
    {
        $this->legacyRecord();
        $work = $this->start(['replaced' => [$this->record('one', 'New title', '2026-10-02T00:00:00Z', 7)]]);
        $generation = $this->until($work, 'stage_ranges');
        $progress = json_decode($generation->progress, true);
        $progress['range_cursor'] = PHP_INT_MAX;
        DB::table('cloud_catalog_generations')->where('id', $generation->id)->update(['progress' => json_encode($progress)]);
        $this->drain($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame('Old title', CatalogAdvisory::where('source_id', 'one')->value('title'));
        $this->assertSame(2, CatalogAdvisory::where('source_id', 'one')->firstOrFail()->ranges()->count());
    }

    public function test_both_legacy_writers_are_fenced_after_bootstrap_even_when_flags_roll_back(): void
    {
        $old = $this->legacyRecord();
        $work = $this->start(['created' => [$this->record('new')]]);
        $this->until($work, 'ready');
        config(['cloud-trial.durable_work' => false]);
        $this->assertSame(25, (new SyncWordfenceFeed)->timeout);
        $this->assertSame(25, (new ProcessWordfenceWebhook($work->payload['receipt_id']))->timeout);
        foreach ([fn () => (new WordfenceImporter)->batch([$this->record('other')], $work->payload['sync_id'], now()->format('Y-m-d H:i:s.u')),
            fn () => $old->update(['title' => 'Unfenced mutation'])] as $write) {
            try {
                $write();
                $this->fail('Legacy writer bypassed catalog fence.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('Wordfence', $error->getMessage());
            }
        }
        $this->drain($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame('Old title', CatalogAdvisory::findOrFail($old->id)->title);
    }

    public function test_osv_writer_and_row_lock_remain_physical_and_readable_after_catalog_activation(): void
    {
        $work = $this->start(['created' => [$this->record('one')]]);
        $this->drain($work);
        $osv = Advisory::create(['source' => 'osv', 'source_id' => 'OSV-test', 'title' => 'OSV before', 'cve_ids' => [], 'raw' => ['id' => 'OSV-test'], 'last_ingested_at' => now()]);
        $locked = Advisory::where('source', 'osv')->whereKey($osv->id)->lockForUpdate()->firstOrFail();
        $locked->update(['title' => 'OSV after']);
        $this->assertSame('OSV after', CatalogAdvisory::findOrFail($osv->id)->title);
        $this->assertSame('Old title', CatalogAdvisory::where('source_id', 'one')->value('title'));
    }

    public function test_published_read_models_refuse_mutation_and_active_or_requested_work_cannot_be_cancelled(): void
    {
        $work = $this->start(['created' => [$this->record('one')]]);
        $this->until($work, 'ready');
        try {
            (new CloudWordfenceCatalog)->cancelFailed($work->id);
            $this->fail('Active generation was cancelled.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('inactive terminal', $error->getMessage());
        }
        $this->drain($work);
        $model = CatalogAdvisory::firstOrFail();
        try {
            $model->update(['title' => 'Attempted overwrite']);
            $this->fail('Read model wrote live metadata.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('read models', $error->getMessage());
        }
        $this->assertSame('Old title', CatalogAdvisory::firstOrFail()->title);
    }

    public function test_full_feed_uses_same_generation_layer_and_preserves_later_webhook_records(): void
    {
        Storage::fake('local');
        $old = $this->legacyRecord();
        $this->legacyRecord('unseen');
        $directory = sys_get_temp_dir().'/candler-catalog-'.bin2hex(random_bytes(5));
        mkdir($directory, 0700);
        config(['candler.persist_feeds' => true, 'candler.feeds_path' => $directory]);
        $path = $directory.'/wordfence-production.json';
        $this->travel(10)->seconds();
        file_put_contents($path, json_encode(['one' => $this->record('one', 'Full snapshot title', '2026-10-02T00:00:00Z', 4)]));
        touch($path, now()->timestamp);
        try {
            $sync = (new CloudFeedProgress)->start('wordfence', false, false);
            $full = CloudWorkItem::where('kind', 'feed')->latest('id')->firstOrFail();
            $this->turn($full);
            $this->travel(10)->seconds();
            $delta = $this->start(['created' => [$this->record('later', 'Later webhook title', '2026-10-03T00:00:00Z')]]);
            $this->drain($delta);
            $this->drain($full);
            $this->assertSame('done', $full->fresh()->state, $sync->fresh()->error ?? '');
            $this->assertSame('success', $sync->fresh()->status);
            $this->assertSame($old->id, CatalogAdvisory::where('source_id', 'one')->value('id'));
            $this->assertSame('Full snapshot title', CatalogAdvisory::findOrFail($old->id)->title);
            $this->assertSame(4, CatalogAdvisory::findOrFail($old->id)->ranges()->count());
            $this->assertNotNull(CatalogAdvisory::where('source_id', 'unseen')->firstOrFail()->withdrawn_at);
            $this->assertNull(CatalogAdvisory::where('source_id', 'later')->firstOrFail()->withdrawn_at);
            $this->assertSame(1, $sync->fresh()->records);
            $this->assertSame(0, DB::table('cloud_feed_records')->where('cloud_work_item_id', $full->id)->count());
            $this->assertSame(1, DB::table('cloud_wordfence_advisories')->where('cloud_work_item_id', $full->id)->count());
        } finally {
            @unlink($path);
            @rmdir($directory);
        }
        Http::assertNothingSent();
    }
}
