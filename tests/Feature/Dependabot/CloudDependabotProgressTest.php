<?php

namespace Tests\Feature\Dependabot;

use App\Dependabot\CloudDependabotProgress;
use App\Dependabot\DependabotClient;
use App\Dependabot\ReportNormalizer;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ImportDependabotPreview;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\DependabotImport;
use App\Models\DependabotReport;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class CloudDependabotProgressTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'candler.dependabot.enabled' => true, 'queue.default' => 'database',
            'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    private function fixture(): array
    {
        $user = User::factory()->create();

        return app(TenantContext::class)->run($user->currentTeam->id, function () use ($user): array {
            $connection = GitHubConnection::create(['installation_id' => 101, 'account_login' => 'acme', 'app_slug' => 'candler', 'verified_at' => now()]);
            GitHubRepository::create(['github_connection_id' => $connection->id, 'repository_id' => 501, 'full_name' => 'acme/repo', 'default_branch' => 'main']);
            $asset = Asset::create(['type' => 'github_repo', 'name' => 'acme/repo', 'url' => 'https://github.com/acme/repo', 'github_connection_id' => $connection->id, 'github_repo_id' => 501]);
            $repo = DependabotRepository::create(['asset_id' => $asset->id, 'enabled' => true, 'revision' => 1]);

            return [$user, $repo, $connection];
        });
    }

    private function row(int $number = 1): array
    {
        return ['number' => $number, 'state' => 'open', 'updated_at' => '2026-10-29T12:00:00Z',
            'html_url' => 'https://github.com/acme/repo/security/dependabot/'.$number,
            'dependency' => ['package' => ['ecosystem' => 'npm', 'name' => 'lodash']],
            'security_advisory' => ['ghsa_id' => 'GHSA-abcd-1234-efgh', 'severity' => 'high']];
    }

    private function scope(User $user, callable $operation): mixed
    {
        return app(TenantContext::class)->run($user->currentTeam->id, $operation);
    }

    private function start(DependabotRepository $repo): CloudWorkItem
    {
        $producer = new ImportDependabotPreview($repo->team_id, $repo->id, 1);
        $this->assertSame(25, $producer->timeout);
        app()->call([$producer, 'handle']);

        return CloudWorkItem::where('kind', 'dependabot')->firstOrFail();
    }

    private function client(array $pages): void
    {
        $client = Mockery::mock(DependabotClient::class);
        $client->shouldReceive('token')->with(101, 501)->times(count($pages))->andReturn('PRIVATE_RUNTIME_TOKEN');
        foreach ($pages as [$query,$rows,$next]) {
            $body = json_encode($rows, JSON_THROW_ON_ERROR);
            $client->shouldReceive('page')->with('acme/repo', 'PRIVATE_RUNTIME_TOKEN', $query)->once()
                ->andReturn(['body' => $body, 'bytes' => strlen($body), 'next' => $next]);
        }
        $this->app->instance(DependabotClient::class, $client);
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    public function test_paginated_response_is_saved_before_validation_and_only_complete_snapshot_publishes(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $duplicate = app(CloudDependabotProgress::class)->start($repo->team_id, $repo->id, 1, 'manual');
        $this->assertSame($work->id, $duplicate->id);
        $this->client([[[], [$this->row(1)], ['page' => '2']], [['page' => '2'], [$this->row(2)], null]]);
        $this->turn($work);
        $this->assertSame('validate-page', $work->fresh()->phase);
        $this->assertStringNotContainsString('PRIVATE_RUNTIME_TOKEN', DB::table('cloud_work_items')->value('progress'));
        $this->scope($user, fn () => $this->assertSame(0, DependabotReport::count()));
        $this->turn($work);
        $this->assertSame(1, DB::table('cloud_feed_records')->count());
        $this->travel(2)->hours();
        $this->turn($work);
        $this->turn($work);
        $this->scope($user, fn () => $this->assertSame(0, DependabotReport::count()));
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->scope($user, function () use ($repo): void {
            $this->assertSame([1, 2], DependabotReport::orderBy('alert_number')->pluck('alert_number')->all());
            $this->assertSame('success', $repo->fresh()->status);
            $this->assertSame(1, DependabotImport::count());
            $this->assertSame(2, DependabotImport::first()->records);
        });
        $this->turn($work);
        Http::assertNothingSent();
    }

    public function test_duplicate_cross_page_report_never_partially_replaces_previous_snapshot(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $this->client([[[], [$this->row(1)], ['page' => '2']], [['page' => '2'], [$this->row(1)], null]]);
        foreach (range(1, 4) as $_) {
            $this->turn($work);
        }
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(1, DB::table('cloud_feed_records')->count());
        $this->scope($user, function () use ($repo): void {
            $this->assertSame(0, DependabotReport::count());
            $this->assertSame('error', $repo->fresh()->status);
        });
    }

    public function test_access_or_revision_changes_cancel_saved_page_without_new_request(): void
    {
        Queue::fake();
        [$user,$repo,$connection] = $this->fixture();
        $work = $this->start($repo);
        $this->client([[[], [$this->row()], null]]);
        $this->turn($work);
        $this->scope($user, fn () => $repo->update(['revision' => 2]));
        $this->turn($work);
        $this->assertSame('superseded', $work->fresh()->state);
        $this->scope($user, function (): void {
            $this->assertSame(0, DependabotReport::count());
            $this->assertSame('cancelled', DependabotImport::first()->status);
        });
        Http::assertNothingSent();
    }

    public function test_ambiguous_provider_response_is_unknown_and_cannot_be_reissued(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $client = Mockery::mock(DependabotClient::class);
        $client->shouldReceive('token')->once()->andReturn('PRIVATE_RUNTIME_TOKEN');
        $client->shouldReceive('page')->once()->andThrow(new \RuntimeException('PRIVATE_PROVIDER_BODY'));
        $this->app->instance(DependabotClient::class, $client);
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->travel(1)->hour();
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->scope($user, function () use ($repo): void {
            $this->assertSame(0, DependabotReport::count());
            $this->assertStringNotContainsString('PRIVATE_PROVIDER_BODY', $repo->fresh()->last_error);
        });
    }

    public function test_active_budget_counts_provider_time_but_not_sleep_and_stops_before_publication(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $work->update(['progress' => array_replace($work->progress, ['active_seconds' => 470])]);
        $times = [10.0, 30.0];
        $this->app->instance(CloudDependabotProgress::class, new CloudDependabotProgress(function () use (&$times): float {
            return array_shift($times);
        }));
        $this->client([[[], [$this->row()], null]]);
        $this->turn($work);
        $this->assertSame(490, $work->fresh()->progress['active_seconds']);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->scope($user, fn () => $this->assertSame(0, DependabotReport::count()));
    }

    public function test_publication_failure_rolls_back_reports_flags_status_and_checkpoint(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $this->client([[[], [$this->row()], null]]);
        $this->turn($work);
        $this->turn($work);
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'dependabot_imports') && in_array('success', $query->bindings, true)) {
                throw new \RuntimeException('Disposable publication interruption.');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->scope($user, function (): void {
            $this->assertSame(0, DependabotReport::count());
            $this->assertSame('failed', DependabotImport::first()->status);
        });
    }

    public function test_real_client_page_preserves_request_deadlines_and_rejects_foreign_cursor_before_following(): void
    {
        $options = [];
        Http::fake(function ($request, array $settings) use (&$options) {
            $this->assertStringStartsWith('https://api.github.com/repos/acme/repo/dependabot/alerts', $request->url());
            $options = $settings;

            return Http::response([], 200, ['Link' => '<https://foreign.example/steal?after=cursor>; rel="next"']);
        });
        try {
            (new DependabotClient)->page('acme/repo', 'PRIVATE_TOKEN');
            $this->fail('Foreign cursor was accepted.');
        } catch (\RuntimeException) {
            $this->assertSame(45, $options['timeout']);
            $this->assertSame(10, $options['connect_timeout']);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.github.com/repos/acme/repo/dependabot/alerts'));
    }

    public function test_real_client_page_rejects_filter_changes_and_oversized_response_without_another_request(): void
    {
        Http::fake(['https://api.github.com/repos/acme/repo/dependabot/alerts*' => Http::sequence()
            ->push([], 200, ['Link' => '<https://api.github.com/repos/acme/repo/dependabot/alerts?after=cursor&state=open>; rel="next"'])
            ->push(str_repeat('x', 2 * 1024 * 1024 + 1))]);
        foreach ([1, 2] as $_) {
            try {
                (new DependabotClient)->page('acme/repo', 'PRIVATE_TOKEN');
                $this->fail('Invalid provider page was accepted.');
            } catch (\RuntimeException $error) {
                $this->assertStringNotContainsString('PRIVATE_TOKEN', $error->getMessage());
            }
        }
        Http::assertSentCount(2);
    }

    public function test_page_cap_stops_before_any_new_provider_request_or_publication(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $work = $this->start($repo);
        $work->update(['progress' => array_replace($work->progress, ['pages' => 100])]);
        $client = Mockery::mock(DependabotClient::class);
        $client->shouldNotReceive('token');
        $client->shouldNotReceive('page');
        $this->app->instance(DependabotClient::class, $client);
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->scope($user, fn () => $this->assertSame(0, DependabotReport::count()));
        Http::assertNothingSent();
    }

    public function test_empty_complete_snapshot_preserves_history_and_marks_prior_reports_unseen(): void
    {
        Queue::fake();
        [$user,$repo] = $this->fixture();
        $this->scope($user, function () use ($repo): void {
            $data = (new ReportNormalizer)->normalize($this->row(9), 'acme/repo');
            DependabotReport::create(['dependabot_repository_id' => $repo->id] + $data);
        });
        $work = $this->start($repo);
        $this->client([[[], [], null]]);
        $this->turn($work);
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('done', $work->fresh()->state);
        $this->scope($user, function (): void {
            $this->assertSame(1, DependabotReport::count());
            $this->assertFalse(DependabotReport::first()->seen_in_latest);
            $this->assertSame(0, DependabotImport::first()->records);
        });
    }

    public function test_same_revision_selection_change_cancels_snapshot_and_clears_importing_status(): void
    {
        Queue::fake();
        [$user,$repo,$connection] = $this->fixture();
        $work = $this->start($repo);
        $this->client([[[], [$this->row()], null]]);
        $this->turn($work);
        $this->scope($user, fn () => $connection->update(['installation_id' => 102]));
        $this->turn($work);
        $this->assertSame('superseded', $work->fresh()->state);
        $this->scope($user, function () use ($repo): void {
            $this->assertSame('error', $repo->fresh()->status);
            $this->assertSame('cancelled', DependabotImport::first()->status);
            $this->assertSame(0, DependabotReport::count());
        });
        Http::assertNothingSent();
    }
}
