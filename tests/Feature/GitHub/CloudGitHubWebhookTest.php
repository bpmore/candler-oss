<?php

namespace Tests\Feature\GitHub;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\GitHub\CloudGitHubWebhook;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ProcessGitHubWebhook;
use App\Jobs\ScanAsset;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\Component;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\GitHubWebhook;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudGitHubWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
    }

    private function fixture(): array
    {
        $user = User::factory()->create();

        return app(TenantContext::class)->run($user->currentTeam->id, function (): array {
            $connection = GitHubConnection::create(['installation_id' => 101, 'account_login' => 'acme', 'app_slug' => 'candler', 'verified_at' => now()->subDay()]);
            $repo = GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 501, 'full_name' => 'acme/repo', 'default_branch' => 'main']);
            $asset = Asset::create(['type' => 'github_repo', 'name' => 'acme/repo', 'url' => 'https://github.com/acme/repo', 'github_connection_id' => $connection->id, 'github_repo_id' => 501]);
            $component = Component::create(['asset_id' => $asset->id, 'ecosystem' => 'npm', 'name' => 'test', 'version' => '1', 'check_status' => 'success']);

            return [$connection, $repo, $asset, $component];
        });
    }

    private function receipt(string $event, array $payload): GitHubWebhook
    {
        $payload += ['installation' => ['id' => 101]];

        return GitHubWebhook::create(['delivery_id' => 'fixture-'.bin2hex(random_bytes(6)), 'event' => $event, 'payload_hash' => hash('sha256', json_encode($payload)), 'payload' => $payload, 'status' => 'pending', 'received_at' => now()]);
    }

    private function push(): GitHubWebhook
    {
        return $this->receipt('push', ['repository' => ['id' => 501, 'default_branch' => 'main'], 'ref' => 'refs/heads/main', 'commits' => [['added' => [], 'removed' => [], 'modified' => ['composer.lock']]]]);
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    private function drain(CloudWorkItem $work): void
    {
        for ($i = 0; $i < 100 && $work->fresh()->state === 'pending'; $i++) {
            $this->turn($work);
        }
        $this->assertNotSame('pending', $work->fresh()->state);
    }

    private function revision(Asset $asset): int
    {
        return (int) DB::table('assets')->where('id', $asset->id)->value('inventory_revision');
    }

    public function test_push_covers_every_team_once_with_durable_child_queue_after_flag_rollback(): void
    {
        Http::preventStrayRequests();
        $one = $this->fixture();
        $two = $this->fixture();
        $receipt = $this->push();
        config(['cloud-trial.durable_work' => false]);
        $legacy = new ProcessGitHubWebhook($receipt->id);
        config(['cloud-trial.durable_work' => true]);
        $producer = new ProcessGitHubWebhook($receipt->id);
        $this->assertSame(25, $producer->timeout);
        config(['cloud-trial.durable_work' => false]);
        app()->call([$producer, 'handle']);
        app()->call([unserialize(serialize($producer)), 'handle']);
        $this->assertSame(1, CloudWorkItem::where('kind', 'github-webhook')->count());
        $work = CloudWorkItem::where('kind', 'github-webhook')->firstOrFail();
        app()->call([$legacy, 'handle']);
        $this->drain($work);
        $this->turn($work);
        $this->assertSame('processed', $receipt->fresh()->status);
        $this->assertSame(1, $this->revision($one[2]));
        $this->assertSame(1, $this->revision($two[2]));
        $jobs = DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->pluck('payload');
        $this->assertCount(2, $jobs);
        foreach ($jobs as $payload) {
            $job = unserialize(json_decode($payload, true)['data']['command']);
            $this->assertInstanceOf(ScanAsset::class, $job);
            $this->assertTrue($job->cloudDurable);
        }
        Http::assertNothingSent();
    }

    public function test_late_invalid_removal_leaves_all_earlier_validated_actions_invisible(): void
    {
        Http::preventStrayRequests();
        [$connection,$repo,$asset] = $this->fixture();
        $removed = array_fill(0, 2000, ['id' => 501]);
        $removed[] = ['id' => 'invalid'];
        $receipt = $this->receipt('installation_repositories', ['repositories_removed' => $removed]);
        $work = app(CloudGitHubWebhook::class)->start($receipt->id);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame(2000, DB::table('cloud_github_webhook_removals')->count());
        $this->assertSame(0, $this->revision($asset));
        $this->drain($work);
        $this->assertSame('failed', $receipt->fresh()->status);
        $this->assertSame(0, $this->revision($asset));
        $this->assertSame(1, (int) DB::table('github_repositories')->where('id', $repo->id)->value('available'));
        Http::assertNothingSent();
    }

    public function test_actual_child_queue_and_revision_roll_back_if_asset_cursor_commit_fails(): void
    {
        Http::preventStrayRequests();
        [$connection,$repo,$asset] = $this->fixture();
        $receipt = $this->push();
        $work = app(CloudGitHubWebhook::class)->start($receipt->id);
        CloudWorkItem::updating(function (CloudWorkItem $current): void {
            if ($current->kind === 'github-webhook' && $current->state === 'pending' && ($current->progress['asset_cursor'] ?? 0) > 0) {
                throw new \RuntimeException('Disposable cursor failure');
            }
        });
        $this->drain($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $this->revision($asset));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->count());
        $this->assertNull(DB::table('cloud_github_event_fences')->where('scope', 'asset:'.$asset->id)->value('receipt_id'));
        Http::assertNothingSent();
    }

    public function test_newer_suspension_prevents_older_push_from_requeueing_or_overwriting_asset_status(): void
    {
        Http::preventStrayRequests();
        [$connection,$repo,$asset] = $this->fixture();
        $old = app(CloudGitHubWebhook::class)->start($this->push()->id);
        $this->turn($old);
        $this->turn($old);
        $this->turn($old);
        $this->assertSame('assets', $old->fresh()->phase);
        $newReceipt = $this->receipt('installation', ['action' => 'suspend']);
        $new = app(CloudGitHubWebhook::class)->start($newReceipt->id);
        $this->drain($new);
        $this->drain($old);
        $this->assertSame(1, $this->revision($asset));
        $this->assertSame('unavailable', DB::table('github_connections')->where('id', $connection->id)->value('status'));
        $this->assertSame('error', DB::table('assets')->where('id', $asset->id)->value('last_scan_status'));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->count());
        Http::assertNothingSent();
    }

    public function test_added_repository_fanout_preserves_all_teams_and_legacy_timeout(): void
    {
        Http::preventStrayRequests();
        $one = $this->fixture();
        $two = $this->fixture();
        $receipt = $this->receipt('installation_repositories', ['repositories_removed' => [], 'repositories_added' => [['id' => 999]]]);
        $work = app(CloudGitHubWebhook::class)->start($receipt->id);
        $this->drain($work);
        $this->assertSame(1, $this->revision($one[2]));
        $this->assertSame(1, $this->revision($two[2]));
        $this->assertSame(2, DB::table('jobs')->where('payload', 'like', '%ScanAsset%')->count());
        config(['cloud-trial.durable_work' => false]);
        $this->assertSame(240, (new ProcessGitHubWebhook($receipt->id))->timeout);
        Http::assertNothingSent();
    }
}
