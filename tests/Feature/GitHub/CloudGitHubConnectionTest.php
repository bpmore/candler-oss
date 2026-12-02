<?php

namespace Tests\Feature\GitHub;

use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\GitHub\CloudGitHubConnection;
use App\GitHub\GitHubClient;
use App\Jobs\CompleteGitHubConnection;
use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\GitHubConnection;
use App\Models\GitHubConnectionAttempt;
use App\Models\GitHubRepository;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class CloudGitHubConnectionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'candler.github.app_id' => 123, 'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
    }

    private function attempt(): GitHubConnectionAttempt
    {
        $user = User::factory()->withTwoFactor()->create();

        return app(TenantContext::class)->run($user->currentTeam->id, fn () => GitHubConnectionAttempt::create(['user_id' => $user->id, 'state_hash' => hash('sha256', 'fixture-'.$user->id), 'code' => 'ONE_USE_CODE', 'verifier' => 'ONE_USE_VERIFIER', 'status' => 'pending', 'expires_at' => now()->addMinutes(10)]));
    }

    private function client(bool $ambiguous = false): void
    {
        $client = Mockery::mock(GitHubClient::class);
        $client->shouldReceive('app')->once()->andReturn(['slug' => 'candler']);
        if ($ambiguous) {
            $client->shouldReceive('userToken')->once()->with('ONE_USE_CODE', 'ONE_USE_VERIFIER')->andThrow(new \RuntimeException('Unanswered exchange'));
        } else {
            $client->shouldReceive('userToken')->once()->with('ONE_USE_CODE', 'ONE_USE_VERIFIER')->andReturn('PRIVATE_TRANSIENT_TOKEN');
            $client->shouldReceive('permissions')->with(['contents' => 'read'])->andReturnNull();
            $client->shouldReceive('pageResponse')->once()->with('/user/installations', 'PRIVATE_TRANSIENT_TOKEN', 1)->andReturn(['body' => json_encode(['total_count' => 1, 'installations' => [['app_id' => 123, 'id' => 101, 'account' => ['login' => 'acme'], 'permissions' => ['contents' => 'read']]]]), 'next' => false]);
            $client->shouldReceive('pageResponse')->once()->with('/user/installations/101/repositories', 'PRIVATE_TRANSIENT_TOKEN', 1)->andReturn(['body' => json_encode(['total_count' => 2, 'repositories' => [['id' => 501, 'full_name' => 'acme/one', 'default_branch' => 'main'], ['id' => 502, 'full_name' => 'acme/two', 'default_branch' => 'stable']]]), 'next' => false]);
        }
        $this->app->instance(GitHubClient::class, $client);
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    private function scope(GitHubConnectionAttempt $attempt, callable $action): mixed
    {
        return app(TenantContext::class)->run($attempt->team_id, $action);
    }

    public function test_whole_attempt_publishes_once_after_private_staging_preserving_ids_old_mappings_and_audit(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $old = $this->scope($attempt, function (): array {
            $connection = GitHubConnection::create(['installation_id' => 101, 'account_login' => 'old-name', 'app_slug' => 'candler', 'verified_at' => now()->subDay()]);
            $one = GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 501, 'full_name' => 'acme/old', 'default_branch' => 'old', 'available' => false]);
            $retained = GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 999, 'full_name' => 'acme/retained', 'default_branch' => 'original']);

            return [$connection, $one, $retained];
        });
        $this->client();
        config(['cloud-trial.durable_work' => false]);
        $legacy = new CompleteGitHubConnection($attempt->team_id, $attempt->id);
        config(['cloud-trial.durable_work' => true]);
        $producer = new CompleteGitHubConnection($attempt->team_id, $attempt->id);
        $this->assertSame(25, $producer->timeout);
        config(['cloud-trial.durable_work' => false]);
        app()->call([$producer, 'handle']);
        app()->call([unserialize(serialize($producer)), 'handle']);
        $this->assertSame(1, CloudWorkItem::where('kind', 'github-connect')->count());
        $work = CloudWorkItem::where('kind', 'github-connect')->firstOrFail();
        $this->turn($work);
        app()->call([$legacy, 'handle']);
        $this->assertSame('pending', $work->fresh()->state);
        $this->scope($attempt, function () use ($old): void {
            $this->assertSame('old-name', $old[0]->fresh()->account_login);
            $this->assertSame('acme/old', $old[1]->fresh()->full_name);
            $this->assertSame(2, GitHubRepository::count());
        });
        $auth = DB::table('cloud_github_authorizations')->first();
        $this->assertNotSame('PRIVATE_TRANSIENT_TOKEN', $auth->token);
        $this->assertSame('PRIVATE_TRANSIENT_TOKEN', Crypt::decryptString($auth->token));
        $this->assertNull(GitHubConnectionAttempt::withoutGlobalScope('tenant')->findOrFail($attempt->id)->code);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->scope($attempt, function () use ($old, $attempt): void {
            $this->assertSame('acme', GitHubConnection::findOrFail($old[0]->id)->account_login);
            $this->assertSame('acme/one', GitHubRepository::findOrFail($old[1]->id)->full_name);
            $this->assertTrue(GitHubRepository::findOrFail($old[1]->id)->available);
            $this->assertSame('acme/retained', GitHubRepository::findOrFail($old[2]->id)->full_name);
            $this->assertSame(3, GitHubRepository::count());
            $this->assertSame('complete', $attempt->fresh()->status);
        });
        $this->assertSame(1, DB::table('audit_log')->where('action', 'github.connected')->count());
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        Http::assertNothingSent();
    }

    public function test_expiry_between_staging_and_publication_purges_token_and_does_not_grant_anything(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $this->client();
        $work = app(CloudGitHubConnection::class)->start($attempt->team_id, $attempt->id);
        $this->turn($work);
        $this->travel(11)->minutes();
        CloudGitHubConnection::purgeExpired();
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, DB::table('github_connections')->count());
        $this->assertSame(0, DB::table('github_repositories')->count());
        $this->assertSame('error', GitHubConnectionAttempt::withoutGlobalScope('tenant')->findOrFail($attempt->id)->status);
        Http::assertNothingSent();
    }

    public function test_unanswered_exchange_requires_reauthorization_and_never_calls_again(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $this->client(true);
        $work = app(CloudGitHubConnection::class)->start($attempt->team_id, $attempt->id);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $row = GitHubConnectionAttempt::withoutGlobalScope('tenant')->findOrFail($attempt->id);
        $this->assertSame('error', $row->status);
        $this->assertNull($row->code);
        $this->assertNull($row->verifier);
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        Http::assertNothingSent();
    }

    public function test_final_audit_failure_rolls_back_all_grants_and_purges_credentials(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $this->client();
        $work = app(CloudGitHubConnection::class)->start($attempt->team_id, $attempt->id);
        $this->turn($work);
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fired): void {
            if (! $fired && str_starts_with($sql, 'insert into "audit_log"')) {
                $fired = true;
                throw new \RuntimeException('Disposable final audit fault');
            }
        });
        $this->turn($work);
        $this->assertTrue($fired);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, DB::table('github_connections')->count());
        $this->assertSame(0, DB::table('github_repositories')->count());
        $this->assertSame(0, DB::table('audit_log')->where('action', 'github.connected')->count());
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        Http::assertNothingSent();
    }

    public function test_permission_revoked_after_staging_never_publishes_or_retains_token(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $this->client();
        $work = app(CloudGitHubConnection::class)->start($attempt->team_id, $attempt->id);
        $this->turn($work);
        DB::table('team_user')->where('team_id', $attempt->team_id)->where('user_id', $attempt->user_id)->update(['role' => 'viewer']);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, DB::table('github_connections')->count());
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        Http::assertNothingSent();
    }

    public function test_saved_paginated_pages_preserve_every_repository_and_unrelated_team(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $other = $this->attempt();
        $otherConnection = $this->scope($other, fn () => GitHubConnection::create(['installation_id' => 101, 'account_login' => 'other', 'app_slug' => 'other-app', 'verified_at' => now()]));
        $client = Mockery::mock(GitHubClient::class);
        $client->shouldReceive('app')->once()->andReturn(['slug' => 'candler']);
        $client->shouldReceive('userToken')->once()->andReturn('PRIVATE_TRANSIENT_TOKEN');
        $client->shouldReceive('permissions')->andReturnNull();
        $client->shouldReceive('pageResponse')->once()->with('/user/installations', 'PRIVATE_TRANSIENT_TOKEN', 1)->andReturn(['body' => json_encode(['total_count' => 1, 'installations' => [['id' => 101, 'app_id' => 123, 'account' => ['login' => 'acme'], 'permissions' => ['contents' => 'read']]]]), 'next' => false]);
        foreach ([1 => range(1, 100), 2 => range(101, 150)] as $page => $numbers) {
            $rows = array_map(fn ($id) => ['id' => $id, 'full_name' => 'acme/repo'.$id, 'default_branch' => 'main'], $numbers);
            $client->shouldReceive('pageResponse')->once()->with('/user/installations/101/repositories', 'PRIVATE_TRANSIENT_TOKEN', $page)->andReturn(['body' => json_encode(['total_count' => 150, 'repositories' => $rows]), 'next' => $page === 1]);
        }
        $this->app->instance(GitHubClient::class, $client);
        $work = app(CloudGitHubConnection::class)->start($attempt->team_id, $attempt->id);
        for ($i = 0; $i < 8 && $work->fresh()->state === 'pending'; $i++) {
            $this->turn($work);
        }
        $this->assertSame('done', $work->fresh()->state);
        $this->assertSame(150, DB::table('github_repositories')->where('team_id', $attempt->team_id)->count());
        $this->assertSame('other', DB::table('github_connections')->where('id', $otherConnection->id)->value('account_login'));
        $this->assertSame(150, $work->fresh()->progress['validated_repositories']);
        $this->assertNull(DB::table('cloud_github_authorizations')->value('response'));
        Http::assertNothingSent();
    }

    public function test_monotonic_turn_budget_yields_before_starting_another_provider_call(): void
    {
        Http::preventStrayRequests();
        $attempt = $this->attempt();
        $clock = 0.0;
        $service = new CloudGitHubConnection(function () use (&$clock): float {
            return $clock;
        });
        $this->app->instance(CloudGitHubConnection::class, $service);
        $client = Mockery::mock(GitHubClient::class);
        $client->shouldReceive('app')->once()->andReturnUsing(function () use (&$clock): array {
            $clock = 181.0;

            return ['slug' => 'candler'];
        });
        $client->shouldNotReceive('userToken');
        $client->shouldNotReceive('pageResponse');
        $this->app->instance(GitHubClient::class, $client);
        $work = $service->start($attempt->team_id, $attempt->id);
        $this->turn($work);
        $this->assertSame('pending', $work->fresh()->state);
        $this->assertSame('exchange', $work->fresh()->phase);
        $this->assertNull(DB::table('cloud_github_authorizations')->value('token'));
        $this->assertSame('ONE_USE_CODE', GitHubConnectionAttempt::withoutGlobalScope('tenant')->findOrFail($attempt->id)->code);
        Http::assertNothingSent();
    }
}
