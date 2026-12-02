<?php

namespace Tests\Feature\Dependabot;

use App\Dependabot\CloudDependabotSweep;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Jobs\ContinueCloudWork;
use App\Models\Asset;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Actual queue insertion must fail inside the business transaction, without a test parent transaction. */
class CloudDependabotSweepAtomicTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'github-sweep-atomic-test',
            'database.connections.github-sweep-atomic-test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'queue.default' => 'database', 'queue.connections.database.connection' => 'github-sweep-atomic-test', 'queue.connections.database.retry_after' => 600,
            'cloud-trial.durable_work' => true, 'candler.dependabot.enabled' => true]);
        Artisan::call('migrate', ['--database' => 'github-sweep-atomic-test', '--force' => true]);
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        DB::purge('github-sweep-atomic-test');
        parent::tearDown();
    }

    public function test_child_insert_failure_leaves_revision_and_cursor_uncommitted(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $preview = app(TenantContext::class)->run($user->current_team_id, function (): DependabotRepository {
            $connection = GitHubConnection::create(['installation_id' => 101, 'account_login' => 'acme', 'app_slug' => 'candler', 'verified_at' => now()]);
            GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 501, 'full_name' => 'acme/repo', 'default_branch' => 'main']);
            $asset = Asset::create(['type' => 'github_repo', 'name' => 'acme/repo', 'url' => 'https://github.com/acme/repo', 'github_connection_id' => $connection->id, 'github_repo_id' => 501]);

            return DependabotRepository::create(['asset_id' => $asset->id, 'enabled' => true, 'automatic_refresh' => true, 'status' => 'success', 'revision' => 1, 'last_success_at' => now()->subHours(7), 'last_attempt_at' => now()->subHours(7)]);
        });
        $work = app(CloudDependabotSweep::class)->start('actual-insert-failure');
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected): void {
            if (! $injected && str_starts_with($sql, 'insert into "jobs"') && str_contains(json_encode($bindings), 'ImportDependabotPreview')) {
                $injected = true;
                throw new \RuntimeException('Disposable actual queue insert failure');
            }
        });
        $this->assertSame(0, DB::connection()->transactionLevel());
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
        $this->assertTrue($injected);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->progress['cursor']);
        $saved = DependabotRepository::withoutGlobalScope('tenant')->findOrFail($preview->id);
        $this->assertSame(1, $saved->revision);
        $this->assertSame('success', $saved->status);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ImportDependabotPreview%')->count());
        Http::assertNothingSent();
    }
}
