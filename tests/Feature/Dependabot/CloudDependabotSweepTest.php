<?php

namespace Tests\Feature\Dependabot;

use App\Dependabot\CloudDependabotSweep;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ImportDependabotPreview;
use App\Jobs\SweepDependabotPreviews;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudDependabotSweepTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'candler.dependabot.enabled' => true,
            'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
    }

    private function candidate(): DependabotRepository
    {
        $user = User::factory()->create();

        return app(TenantContext::class)->run($user->currentTeam->id, function (): DependabotRepository {
            $connection = GitHubConnection::create(['installation_id' => 101, 'account_login' => 'acme', 'app_slug' => 'candler', 'verified_at' => now()]);
            GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 501, 'full_name' => 'acme/repo', 'default_branch' => 'main']);
            $asset = Asset::create(['type' => 'github_repo', 'name' => 'acme/repo', 'url' => 'https://github.com/acme/repo', 'github_connection_id' => $connection->id, 'github_repo_id' => 501]);

            return DependabotRepository::create(['asset_id' => $asset->id, 'enabled' => true, 'automatic_refresh' => true, 'status' => 'success', 'last_success_at' => now()->subHours(7), 'last_attempt_at' => now()->subHours(7), 'revision' => 1]);
        });
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    public function test_selected_candidates_and_child_durable_lineage_survive_rollback_without_replay(): void
    {
        Http::preventStrayRequests();
        $one = $this->candidate();
        $two = $this->candidate();
        $producer = new SweepDependabotPreviews;
        $this->assertSame(25, $producer->timeout);
        config(['cloud-trial.durable_work' => false]);
        app()->call([$producer, 'handle']);
        app()->call([unserialize(serialize($producer)), 'handle']);
        $this->assertSame(1, CloudWorkItem::where('kind', 'dependabot-sweep')->count());
        $work = CloudWorkItem::where('kind', 'dependabot-sweep')->firstOrFail();
        $later = $this->candidate();
        $this->turn($work);
        $this->assertSame(1, $work->fresh()->progress['cursor']);
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        foreach ([$one, $two] as $repo) {
            $repo = DependabotRepository::withoutGlobalScope('tenant')->findOrFail($repo->id);
            $this->assertSame(2, $repo->revision);
            $this->assertSame('queued', $repo->status);
        }
        $this->assertSame(1, DependabotRepository::withoutGlobalScope('tenant')->findOrFail($later->id)->revision);
        $payloads = DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->pluck('payload');
        $this->assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            $job = unserialize(json_decode($payload, true)['data']['command']);
            $this->assertInstanceOf(ImportDependabotPreview::class, $job);
            $this->assertTrue($job->cloudDurable);
            $this->assertSame(25, $job->timeout);
        }
        Http::assertNothingSent();
    }

    public function test_cursor_failure_rolls_back_actual_import_insert_and_candidate_revision(): void
    {
        Http::preventStrayRequests();
        $repo = $this->candidate();
        $work = app(CloudDependabotSweep::class)->start('fault');
        CloudWorkItem::updating(function (CloudWorkItem $item): void {
            if ($item->kind === 'dependabot-sweep' && ($item->progress['cursor'] ?? 0) === 1) {
                throw new \RuntimeException('Disposable cursor fault');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->progress['cursor']);
        $this->assertSame(1, DependabotRepository::withoutGlobalScope('tenant')->findOrFail($repo->id)->revision);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->count());
        Http::assertNothingSent();
    }

    public function test_rechecks_disabled_candidates_and_keeps_legacy_default(): void
    {
        Http::preventStrayRequests();
        $repo = $this->candidate();
        $work = app(CloudDependabotSweep::class)->start('disabled');
        DependabotRepository::withoutGlobalScope('tenant')->whereKey($repo->id)->update(['enabled' => false]);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->count());
        config(['cloud-trial.durable_work' => false]);
        $this->assertSame(120, (new SweepDependabotPreviews)->timeout);
        Http::assertNothingSent();
    }

    public function test_preserves_exact200_candidate_limit_and_completes_every_selected_repository(): void
    {
        Http::preventStrayRequests();
        $first = $this->candidate();
        app(TenantContext::class)->run($first->team_id, function (): void {
            $connection = GitHubConnection::firstOrFail();
            for ($i = 0; $i < 200; $i++) {
                $id = 1000 + $i;
                GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => $id, 'full_name' => 'acme/repo'.$id, 'default_branch' => 'main']);
                $asset = Asset::create(['type' => 'github_repo', 'name' => 'acme/repo'.$id, 'url' => 'https://github.com/acme/repo'.$id, 'github_connection_id' => $connection->id, 'github_repo_id' => $id]);
                DependabotRepository::create(['asset_id' => $asset->id, 'enabled' => true, 'automatic_refresh' => true, 'status' => 'success', 'last_success_at' => now()->subHours(7), 'last_attempt_at' => now()->subHours(7), 'revision' => 1]);
            }
        });
        $work = app(CloudDependabotSweep::class)->start('exact200');
        $selected = array_column($work->payload['candidates'], 'id');
        $this->assertCount(200, $selected);
        for ($i = 0; $i < 201; $i++) {
            $this->turn($work);
        }
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(200, DependabotRepository::withoutGlobalScope('tenant')->whereIn('id', $selected)->where('revision', 2)->count());
        $this->assertSame(1, DependabotRepository::withoutGlobalScope('tenant')->whereNotIn('id', $selected)->where('revision', 1)->count());
        $this->assertSame(200, DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->count());
        Http::assertNothingSent();
    }

    public function test_disabled_feature_finishes_empty_sweep_without_imports(): void
    {
        Http::preventStrayRequests();
        $this->candidate();
        config(['candler.dependabot.enabled' => false]);
        $work = app(CloudDependabotSweep::class)->start('empty-disabled');
        $this->assertSame([], $work->payload['candidates']);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->count());
        Http::assertNothingSent();
    }
}
