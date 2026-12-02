<?php

namespace Tests\Feature;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\OsvClient;
use App\Jobs\ContinueCloudWork;
use App\Models\Advisory;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\Component;
use App\Models\FeedSync;
use App\Models\Finding;
use App\Models\OsvQuery;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CloudOsvProgressTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'queue.default' => 'database',
            'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600, 'candler.persist_feeds' => true,
            'candler.feeds_path' => sys_get_temp_dir().'/candler-osv-durable-'.bin2hex(random_bytes(5))]);
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('candler.feeds_path'));
        parent::tearDown();
    }

    public function test_saved_pages_and_records_resume_without_repeat_requests_or_partial_query_publication(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::sequence()
            ->push(['results' => [['vulns' => [$this->descriptor('A')], 'next_page_token' => 'next']]])
            ->push(['results' => [['vulns' => [$this->descriptor('B')]]]]),
            'api.osv.dev/v1/vulns/A' => Http::response($this->record('A')),
            'api.osv.dev/v1/vulns/B' => Http::response($this->record('B'))]);
        $work = (new CloudOsvProgress)->start([$this->input(), $this->input()], false);
        $this->turn($work);
        $this->assertSame('page', $work->fresh()->phase);
        Http::assertSentCount(1);
        $this->turn($work);
        $this->assertSame('next', DB::table('cloud_osv_queries')->value('next_page_token'));
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('records', $work->fresh()->phase);
        $this->turn($work);
        $this->assertSame('record', $work->fresh()->phase);
        $this->assertSame('received', DB::table('cloud_osv_records')->orderBy('id')->value('state'));
        $this->assertSame(0, Advisory::count());
        $this->turn($work);
        $this->assertSame(1, Advisory::count());
        $this->assertSame(0, OsvQuery::count());
        $this->finish($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(2, Advisory::count());
        $this->assertSame(1, OsvQuery::count());
        $this->assertSame(['A', 'B'], array_column(OsvQuery::first()->advisories, 'id'));
        $this->assertSame(2, FeedSync::first()->records);
        $this->turn($work);
        Http::assertSentCount(4);
        Queue::assertPushed(ContinueCloudWork::class);
    }

    public function test_repeated_page_token_fails_without_replacing_last_good_lookup(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::sequence()
            ->push(['results' => [['next_page_token' => 'repeat']]])
            ->push(['results' => [['next_page_token' => 'repeat']]])]);
        $key = (new OsvClient)->key((new OsvClient)->queryInput($this->input()));
        OsvQuery::create(['key' => $key, 'ecosystem' => 'npm', 'package_name' => 'example', 'version' => '1.0.0',
            'advisories' => [], 'checked_at' => now()->subDay()]);
        $old = OsvQuery::first()->checked_at->toISOString();
        $work = (new CloudOsvProgress)->start([$this->input()], true);
        $this->finish($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame($old, OsvQuery::first()->checked_at->toISOString());
        Http::assertSentCount(2);
    }

    public function test_unanswered_provider_attempt_stays_unknown_without_replay(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::failedConnection()]);
        $work = (new CloudOsvProgress)->start([$this->input()], true);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->assertSame(0, OsvQuery::count());
        Http::assertSentCount(1);
    }

    public function test_a_saved_invalid_full_record_never_publishes_a_clean_lookup(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [$this->descriptor('A')]]]]),
            'api.osv.dev/v1/vulns/A' => Http::response($this->record('WRONG-ID'))]);
        $work = (new CloudOsvProgress)->start([$this->input()], true);
        $this->finish($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, Advisory::count());
        $this->assertSame(0, OsvQuery::count());
        Http::assertSentCount(2);
    }

    public function test_the_same_operation_id_is_not_enqueued_or_fetched_again_after_flag_rollback(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $first = (new CloudOsvProgress)->start([$this->input()], false, null, 'operation-one');
        config(['cloud-trial.durable_work' => false]);
        $second = (new CloudOsvProgress)->start([$this->input()], false, null, 'operation-one');
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CloudWorkItem::count());
        Queue::assertPushed(ContinueCloudWork::class, 1);
        Http::assertNothingSent();
    }

    public function test_atomic_match_failure_keeps_old_query_and_no_partial_finding(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [$this->descriptor('A')]]]]),
            'api.osv.dev/v1/vulns/A' => Http::response($this->record('A'))]);
        [$asset, $component, $match] = $this->inventory();
        $work = (new CloudOsvProgress)->start([$this->input()], true, $match);
        Component::updating(function ($current): void {
            if ($current->check_status === 'matched') {
                throw new \RuntimeException('Disposable component failure.');
            }
        });
        $this->finish($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, OsvQuery::count());
        $this->assertSame(0, Finding::withoutGlobalScope('tenant')->count());
        $this->assertSame('error', $component->fresh()->check_status);
        $this->assertSame('error', $asset->fresh()->last_scan_status);
        Http::assertSentCount(2);
    }

    public function test_newer_completed_lookup_wins_over_an_older_match_turn(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [$this->descriptor('A')]]]]),
            'api.osv.dev/v1/vulns/A' => Http::response($this->record('A'))]);
        [$asset, $component, $match] = $this->inventory();
        $work = (new CloudOsvProgress)->start([$this->input()], true, $match);
        for ($i = 0; $i < 15 && $work->fresh()->phase !== 'publish'; $i++) {
            $this->turn($work);
        }
        $this->assertSame('publish', $work->fresh()->phase);
        $client = new OsvClient;
        $newer = Advisory::create(['source' => 'osv', 'source_id' => 'B'] + $client->recordAttributes('B', $client->descriptor($this->descriptor('B'))['modified'], $this->record('B'), CarbonImmutable::now()));
        $key = $client->key($client->queryInput($this->input()));
        OsvQuery::create(['key' => $key, 'ecosystem' => 'npm', 'package_name' => 'example', 'version' => '1.0.0',
            'advisories' => [$this->descriptor('B')], 'checked_at' => now()->addMinute()]);
        $this->finish($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(['B'], array_column(OsvQuery::first()->advisories, 'id'));
        $this->assertSame([$newer->id], Finding::withoutGlobalScope('tenant')->pluck('advisory_id')->all());
        $this->assertSame('matched', $component->fresh()->check_status);
        Http::assertSentCount(2);
    }

    public function test_changed_revision_and_foreign_team_snapshot_cannot_publish_into_asset(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [[]]])]);
        [$asset, $component, $match] = $this->inventory();
        $match['team_id'] = User::factory()->create()->currentTeam->id;
        $work = (new CloudOsvProgress)->start([$this->input()], true, $match);
        $this->finish($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame('pending', $component->fresh()->check_status);
        $this->assertSame('not_checked', $asset->fresh()->last_scan_status);
        $match['team_id'] = $asset->team_id;
        $match['revision']++;
        $second = (new CloudOsvProgress)->start([$this->input()], true, $match);
        $this->finish($second);
        $this->assertSame('done', $second->fresh()->state);
        $this->assertSame('pending', $component->fresh()->check_status);
        $this->assertSame(0, Finding::withoutGlobalScope('tenant')->count());
    }

    public function test_empty_complete_query_is_clean_without_fetching_a_record(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.osv.dev/v1/querybatch' => Http::response(['results' => [[]]])]);
        [$asset, $component, $match] = $this->inventory();
        $work = (new CloudOsvProgress)->start([$this->input()], true, $match);
        $this->finish($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame([], OsvQuery::first()->advisories);
        $this->assertSame('clean', $component->fresh()->check_status);
        $this->assertSame('success', $asset->fresh()->last_scan_status);
        Http::assertSentCount(1);
    }

    private function inventory(): array
    {
        $user = User::factory()->create();

        return app(TenantContext::class)->run($user->currentTeam->id, function (): array {
            $asset = Asset::create(['type' => 'github_repo', 'name' => 'Disposable', 'url' => 'https://example.test']);
            $component = $asset->components()->create(['ecosystem' => 'npm', 'name' => 'example', 'version' => '1.0.0']);

            return [$asset, $component, ['team_id' => $asset->team_id, 'asset_id' => $asset->id, 'revision' => 0,
                'components' => [['id' => $component->id, 'version' => $component->version]]]];
        });
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    private function finish(CloudWorkItem $work): void
    {
        for ($i = 0; $i < 50 && ! in_array($work->fresh()->state, ['done', 'failed', 'unknown', 'held'], true); $i++) {
            $this->turn($work);
        }
    }

    private function input(): array
    {
        return ['ecosystem' => 'npm', 'name' => 'example', 'version' => '1.0.0'];
    }

    private function descriptor(string $id): array
    {
        return ['id' => $id, 'modified' => '2026-10-01T12:00:00.123456Z'];
    }

    private function record(string $id): array
    {
        return ['id' => $id, 'modified' => '2026-10-01T12:00:00.123456Z', 'published' => '2020-01-01T00:00:00Z',
            'summary' => 'Example advisory', 'aliases' => ['CVE-2020-12345'],
            'database_specific' => ['severity' => 'HIGH'], 'affected' => []];
    }
}
