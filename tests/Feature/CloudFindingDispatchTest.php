<?php

namespace Tests\Feature;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\WordfenceImporter;
use App\Inventory\CloudInventoryProgress;
use App\Inventory\Inventory;
use App\Jobs\ContinueCloudWork;
use App\Jobs\DispatchAlerts;
use App\Jobs\ScanAsset;
use App\Models\Advisory;
use App\Models\Asset;
use App\Models\Component;
use App\Models\FeedSync;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\KevEntry;
use App\Models\OsvQuery;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** An independent connection proves actual immediate database inserts, outside RefreshDatabase's parent transaction. */
class CloudFindingDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'finding-outbox-test', 'database.connections.finding-outbox-test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'queue.default' => 'database', 'queue.connections.database.connection' => 'finding-outbox-test', 'queue.connections.database.retry_after' => 600,
            'cloud-trial.durable_work' => false, 'cloud-trial.queues' => ['feeds', 'inventory', 'alerts']]);
        Artisan::call('migrate', ['--database' => 'finding-outbox-test', '--force' => true]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::purge('finding-outbox-test');
        parent::tearDown();
    }

    private function fixture(bool $osv = false): array
    {
        $user = User::factory()->create();

        return app(TenantContext::class)->run($user->current_team_id, function () use ($osv): array {
            $asset = Asset::create(['name' => 'Disposable', 'type' => $osv ? 'github_repo' : 'wordpress_site', 'url' => 'https://example.test', 'last_scan_status' => 'pending']);
            $component = Component::create(['asset_id' => $asset->id, 'ecosystem' => $osv ? 'npm' : 'wp-plugin', 'name' => $osv ? 'example' : 'test', 'version' => '1.0.0', 'check_status' => 'pending']);
            if ($osv) {
                $advisory = Advisory::create(['source' => 'osv', 'source_id' => 'OSV-test', 'title' => 'Disposable', 'cve_ids' => ['CVE-2020-10000'], 'raw' => ['id' => 'OSV-test'], 'last_ingested_at' => now()]);
            } else {
                $sync = FeedSync::create(['source' => 'wordfence', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
                FeedSync::create(['source' => 'kev', 'mode' => 'cache', 'status' => 'success', 'started_at' => now()]);
                (new WordfenceImporter)->batch([['id' => 'wordfence-test', 'title' => 'Disposable', 'cve' => 'CVE-2020-10000', 'software' => [['type' => 'plugin', 'slug' => 'test', 'affected_versions' => ['r' => ['from_version' => '0', 'from_inclusive' => true, 'to_version' => '2', 'to_inclusive' => false]]]]]], $sync->id, now()->format('Y-m-d H:i:s.u'));
                $advisory = Advisory::firstOrFail();
            }

            return [$asset, $component, $advisory];
        });
    }

    private function faultAlertInsert(): void
    {
        DB::listen(function ($query): void {
            if (str_starts_with(strtolower($query->sql), 'insert into "jobs"') && collect($query->bindings)->contains(fn ($value) => is_string($value) && str_contains($value, 'DispatchAlerts'))) {
                throw new \RuntimeException('Disposable actual alert-queue insert fault.');
            }
        });
    }

    private function assertCapturedAlert(): void
    {
        $row = DB::table('jobs')->where('queue', 'alerts')->sole();
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(25, $payload['timeout']);
        $this->assertSame(DispatchAlerts::class, $payload['data']['commandName']);
        $job = unserialize($payload['data']['command'], ['allowed_classes' => [DispatchAlerts::class]]);
        $this->assertTrue($job->cloudDurable);
        Http::assertNothingSent();
    }

    public function test_actual_wordpress_scan_retains_lineage_after_flag_rollback_and_inserts_event_and_queue_together(): void
    {
        [$asset] = $this->fixture();
        $job = new ScanAsset($asset->team_id, $asset->id, 0, true);
        $this->assertFalse((bool) config('cloud-trial.durable_work'));
        $this->assertTrue($job->cloudDurable);
        $job->handle(app(TenantContext::class), new Inventory);
        $this->assertSame(1, Finding::withoutGlobalScope('tenant')->count());
        $this->assertSame(1, FindingEvent::withoutGlobalScope('tenant')->count());
        $this->assertCapturedAlert();
    }

    public function test_actual_alert_queue_insert_fault_rolls_back_wordpress_findings_events_and_component_updates(): void
    {
        [$asset, $component] = $this->fixture();
        $this->faultAlertInsert();
        try {
            (new ScanAsset($asset->team_id, $asset->id, 0, true))->handle(app(TenantContext::class), new Inventory);
            $this->fail('Queue insert fault did not abort scan.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Disposable actual alert-queue insert fault.', $error->getMessage());
        }
        $this->assertSame(0, Finding::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, FindingEvent::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame('pending', $component->fresh()->check_status);
        $this->assertSame('pending', $asset->fresh()->last_scan_status);
    }

    public function test_kev_fanout_keeps_captured_lineage_without_catalog_head_or_source_flag(): void
    {
        [$asset, $component, $advisory] = $this->fixture();
        app(TenantContext::class)->run($asset->team_id, fn () => Finding::create(['component_id' => $component->id, 'advisory_id' => $advisory->id, 'status' => 'open', 'kev' => false, 'affects_current_version' => true, 'detected_version' => '1.0.0', 'matched_ranges' => [], 'first_seen_at' => now(), 'last_seen_at' => now()]));
        KevEntry::create(['cve_id' => 'CVE-2020-10000', 'date_added' => '2026-01-01', 'due_date' => '2026-02-01', 'known_ransomware_use' => 'Unknown', 'last_seen_sync_id' => FeedSync::firstOrFail()->id]);
        $work = (new CloudInventoryProgress)->start('kev-fanout', null, 'disposable-kev');
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
        $this->assertTrue(Finding::withoutGlobalScope('tenant')->firstOrFail()->kev);
        $this->assertSame('became_kev', FindingEvent::withoutGlobalScope('tenant')->sole()->event);
        $this->assertCapturedAlert();
    }

    public function test_actual_osv_publication_queue_fault_rolls_back_query_finding_and_event_without_provider_calls(): void
    {
        [$asset, $component] = $this->fixture(true);
        $work = (new CloudOsvProgress)->start([['ecosystem' => 'npm', 'name' => 'example', 'version' => '1.0.0']], false,
            ['team_id' => $asset->team_id, 'asset_id' => $asset->id, 'revision' => 0, 'components' => [['id' => $component->id, 'version' => '1.0.0']]]);
        DB::table('cloud_osv_queries')->where('cloud_work_item_id', $work->id)->update(['complete' => true, 'descriptors' => json_encode(['OSV-test' => ['id' => 'OSV-test', 'modified' => '2026-01-01T00:00:00Z']]), 'checked_at' => now()->format('Y-m-d H:i:s')]);
        $work->update(['phase' => 'publish']);
        $this->faultAlertInsert();
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, OsvQuery::count());
        $this->assertSame(0, Finding::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, FindingEvent::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'alerts')->count());
        $this->assertSame(0, $work->fresh()->progress['_turns'] ?? 0);
        Http::assertNothingSent();
    }

    public function test_bad_destination_and_database_are_rejected_before_any_scan_writes(): void
    {
        [$asset, $component] = $this->fixture();
        foreach ([['cloud-trial.queues' => ['inventory']], ['cloud-trial.queues' => ['alerts'], 'queue.connections.database.connection' => 'other-database']] as $bad) {
            config($bad);
            try {
                (new ScanAsset($asset->team_id, $asset->id, 0, true))->handle(app(TenantContext::class), new Inventory);
                $this->fail('Unsafe destination accepted.');
            } catch (\RuntimeException) {
                $this->assertSame(0, Finding::withoutGlobalScope('tenant')->count());
            }
            $this->assertSame(0, FindingEvent::withoutGlobalScope('tenant')->count());
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame('pending', $component->fresh()->check_status);
        }
    }

    public function test_default_legacy_scan_still_defers_its_null_timeout_alert_until_commit(): void
    {
        [$asset] = $this->fixture();
        FindingEvent::created(function (): void {
            $this->assertSame(0, DB::table('jobs')->where('queue', 'alerts')->count());
        });
        (new ScanAsset($asset->team_id, $asset->id))->handle(app(TenantContext::class), new Inventory);
        $this->assertSame(1, Finding::withoutGlobalScope('tenant')->count());
        $row = DB::table('jobs')->where('queue', 'alerts')->sole();
        $payload = json_decode($row->payload, true);
        $this->assertNull($payload['timeout']);
        $this->assertSame(0, DB::connection()->transactionLevel());
    }
}
