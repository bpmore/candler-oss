<?php

namespace Tests\Feature;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ScanAsset;
use App\Jobs\SweepRepositories;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CloudRepositoryFanoutTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'queue.default' => 'database',
            'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    public function test_saved_sweep_preserves_all_teams_repository_filter_and_replay_identity(): void
    {
        Queue::fake();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $one = $this->asset($a);
        $two = $this->asset($b);
        $site = $this->asset($a, 'wordpress_site');
        $producer = new SweepRepositories;
        $this->assertSame(25, $producer->timeout);
        $producer->handle(app(TenantContext::class));
        (unserialize(serialize($producer)))->handle(app(TenantContext::class));
        $this->assertSame(1, CloudWorkItem::where('kind', 'repository-fanout')->count());
        $work = CloudWorkItem::firstOrFail();
        $later = $this->asset($a);
        foreach (range(1, 4) as $_) {
            $this->turn($work);
        }
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(1, $one->fresh()->inventory_revision);
        $this->assertSame(1, $two->fresh()->inventory_revision);
        $this->assertSame(0, $site->fresh()->inventory_revision);
        $this->assertSame(0, $later->fresh()->inventory_revision);
        Queue::assertPushed(ScanAsset::class, 2);
        Http::assertNothingSent();
    }

    public function test_interrupted_cursor_rolls_back_revision_and_actual_child_queue_insert(): void
    {
        $user = User::factory()->create();
        $asset = $this->asset($user);
        (new SweepRepositories)->handle(app(TenantContext::class));
        $work = CloudWorkItem::firstOrFail();
        CloudWorkItem::updating(function (CloudWorkItem $work): void {
            if (($work->progress['cursor'] ?? 0) > 0) {
                throw new \RuntimeException('Disposable cursor failure');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->progress['cursor']);
        $this->assertSame(0, $asset->fresh()->inventory_revision);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->count());
        Http::assertNothingSent();
    }

    public function test_durable_producer_survives_flag_rollback_and_removed_asset_without_repeated_effects(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $removed = $this->asset($user);
        $remaining = $this->asset($user);
        $producer = new SweepRepositories;
        config(['cloud-trial.durable_work' => false]);
        $producer->handle(app(TenantContext::class));
        app(TenantContext::class)->run($user->currentTeam->id, fn () => $removed->delete());
        $work = CloudWorkItem::firstOrFail();
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(1, $remaining->fresh()->inventory_revision);
        Queue::assertPushed(ScanAsset::class, 1);
        Http::assertNothingSent();
    }

    public function test_default_source_sweep_keeps_legacy_behavior_and_has_no_progress_records(): void
    {
        Queue::fake();
        config(['cloud-trial.durable_work' => false]);
        $user = User::factory()->create();
        $asset = $this->asset($user);
        $producer = new SweepRepositories;
        $this->assertNull($producer->timeout);
        $producer->handle(app(TenantContext::class));
        $this->assertSame(1, $asset->fresh()->inventory_revision);
        $this->assertSame(0, CloudWorkItem::count());
        Queue::assertPushed(ScanAsset::class, 1);
        Http::assertNothingSent();
    }

    private function asset(User $user, string $type = 'github_repo'): Asset
    {
        return app(TenantContext::class)->run($user->currentTeam->id,
            fn () => Asset::create(['type' => $type, 'name' => 'Disposable', 'url' => 'https://example.test']));
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }
}
