<?php

namespace Tests\Feature;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Inventory\CloudInventoryProgress;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ScanAsset;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CloudInventoryProgressTest extends TestCase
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

    public function test_one_asset_per_turn_across_tenants_and_fixed_upper_cursor(): void
    {
        Queue::fake();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $one = $this->site($a);
        $two = $this->site($b);
        $work = (new CloudInventoryProgress)->start('wordpress-fanout', 42, null);
        $duplicate = (new CloudInventoryProgress)->start('wordpress-fanout', 42, null);
        $this->assertSame($work->id, $duplicate->id);
        Queue::assertPushed(ContinueCloudWork::class, 1);
        $later = $this->site($a);
        $this->turn($work);
        $this->assertSame(1, $one->fresh()->inventory_revision);
        $this->assertSame(0, $two->fresh()->inventory_revision);
        $this->turn($work);
        $this->assertSame(1, $two->fresh()->inventory_revision);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->turn($work);
        $this->assertSame(0, $later->fresh()->inventory_revision);
        Queue::assertPushed(ScanAsset::class, 2);
        Queue::assertPushed(ScanAsset::class, fn ($job) => $job->teamId === $one->team_id && $job->assetId === $one->id);
        Queue::assertPushed(ScanAsset::class, fn ($job) => $job->teamId === $two->team_id && $job->assetId === $two->id);
        Http::assertNothingSent();
    }

    public function test_fanout_checkpoint_failure_rolls_back_asset_revision_and_real_database_job(): void
    {
        $user = User::factory()->create();
        $asset = $this->site($user);
        $work = (new CloudInventoryProgress)->start('wordpress-fanout', 1, null);
        CloudWorkItem::updating(function (CloudWorkItem $current): void {
            if (($current->progress['cursor'] ?? 0) > 0) {
                throw new \RuntimeException('Disposable cursor checkpoint failure.');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->progress['cursor']);
        $this->assertSame(0, $asset->fresh()->inventory_revision);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->count());
        Http::assertNothingSent();
    }

    public function test_active_and_unknown_work_cannot_be_resumed_or_disclosed_by_review_command(): void
    {
        Queue::fake();
        $work = CloudWorkItem::factory()->create(['payload' => ['private' => 'PRIVATE_MUST_NOT_DISPLAY']]);
        $token = $work->claim();
        $this->artisan('app:review-cloud-work', ['--resume' => (string) $work->id])->assertFailed();
        $work->requested($token);
        $this->travel(400)->seconds();
        $this->artisan('app:review-cloud-work', ['--resume' => (string) $work->id])->assertFailed();
        $work->claim();
        $this->assertSame('unknown', $work->fresh()->state);
        $this->artisan('app:review-cloud-work')->doesntExpectOutputToContain('PRIVATE_MUST_NOT_DISPLAY')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_expired_safe_checkpoint_can_be_resumed_with_same_payload_without_external_replay(): void
    {
        Queue::fake();
        $work = CloudWorkItem::factory()->create(['kind' => 'osv-query', 'state' => 'held', 'phase' => 'cache',
            'attempts' => 3, 'progress' => ['saved' => 'private-snapshot']]);
        $this->artisan('app:review-cloud-work', ['--resume' => (string) $work->id])->assertSuccessful();
        $this->assertSame('pending', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->attempts);
        $this->assertSame(['saved' => 'private-snapshot'], $work->fresh()->progress);
        Queue::assertPushed(ContinueCloudWork::class, 1);
        Http::assertNothingSent();
    }

    public function test_completed_checkpoint_queues_a_delayed_continuation_after_two_hundred_turns(): void
    {
        Queue::fake();
        $work = CloudWorkItem::factory()->create();
        for ($i = 1; $i <= 200; $i++) {
            $token = $work->claim();
            $work->advance($token, 'start', ['cursor' => $i]);
        }
        $this->assertSame(200, $work->fresh()->progress['_turns']);
        Queue::assertPushed(ContinueCloudWork::class, 200);
        Queue::assertPushed(ContinueCloudWork::class, fn ($job) => $job->delay !== null && $job->delay->equalTo(now()->addSeconds(660)));
        Http::assertNothingSent();
    }

    private function site(User $user): Asset
    {
        return app(TenantContext::class)->run($user->currentTeam->id,
            fn () => Asset::create(['type' => 'wordpress_site', 'name' => 'Disposable', 'url' => 'https://example.test']));
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }
}
