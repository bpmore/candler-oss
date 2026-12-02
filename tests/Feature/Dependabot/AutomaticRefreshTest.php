<?php
namespace Tests\Feature\Dependabot;
use App\Jobs\{ImportDependabotPreview,SweepDependabotPreviews};
use App\Models\{Asset,DependabotRepository,GitHubConnection,GitHubRepository,User};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Tests\TestCase;

class AutomaticRefreshTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    protected function setUp(): void { parent::setUp();Queue::fake();Http::preventStrayRequests();config(['candler.dependabot.enabled'=>true]);$this->owner=User::factory()->withTwoFactor()->create();$this->actingAs($this->owner); }
    private function scope(callable $fn): mixed { return app(TenantContext::class)->run((int)$this->owner->current_team_id,$fn); }
    private function repo(bool $automatic=false): array
    {
        $connection=GitHubConnection::create(['installation_id'=>101,'account_login'=>'acme','app_slug'=>'candler','verified_at'=>now()]);
        GitHubRepository::create(['github_connection_id'=>$connection->id,'repository_id'=>501,'full_name'=>'acme/repo','default_branch'=>'main']);
        $asset=Asset::create(['type'=>'github_repo','name'=>'acme/repo','url'=>'https://github.com/acme/repo','github_connection_id'=>$connection->id,'github_repo_id'=>501]);
        $repo=DependabotRepository::create(['asset_id'=>$asset->id,'enabled'=>true,'automatic_refresh'=>$automatic,'status'=>'success','last_attempt_at'=>now()->subHours(7),'last_success_at'=>now()->subHours(7)]);
        return [$asset,$repo,$connection];
    }
    public function test_automatic_refresh_is_opt_in_and_sweep_is_silent_without_it(): void
    {
        $this->scope(fn ()=>$this->repo()); app()->call([new SweepDependabotPreviews,'handle']);
        Queue::assertNothingPushed();Http::assertNothingSent();
    }
    public function test_due_sweep_queues_once_and_repeated_sweeps_do_not_duplicate_it(): void
    {
        [,$repo]=$this->scope(fn ()=>$this->repo(true));
        app()->call([new SweepDependabotPreviews,'handle']);app()->call([new SweepDependabotPreviews,'handle']);
        Queue::assertPushed(ImportDependabotPreview::class,1);
        Queue::assertPushed(ImportDependabotPreview::class,fn ($job)=>$job->origin==='automatic');
        $this->scope(fn ()=>$this->assertSame('queued',$repo->fresh()->status));Http::assertNothingSent();
    }
    public function test_recent_attempt_failure_or_removed_access_is_not_automatically_retried(): void
    {
        $this->scope(function () {
            [,$repo,$connection]=$this->repo(true);
            $repo->update(['last_attempt_at'=>now()->subHours(5)]);app()->call([new SweepDependabotPreviews,'handle']);Queue::assertNothingPushed();
            $repo->update(['last_attempt_at'=>now()->subHours(7),'status'=>'error']);app()->call([new SweepDependabotPreviews,'handle']);Queue::assertNothingPushed();
            $repo->update(['status'=>'success']);$connection->update(['status'=>'disconnected']);app()->call([new SweepDependabotPreviews,'handle']);Queue::assertNothingPushed();
        });
    }
    public function test_disabled_feature_prevents_automatic_queueing(): void
    {
        $this->scope(fn ()=>$this->repo(true));config(['candler.dependabot.enabled'=>false]);app()->call([new SweepDependabotPreviews,'handle']);Queue::assertNothingPushed();
    }
    public function test_owner_can_opt_in_without_triggering_an_import_and_disable_resets_opt_in(): void
    {
        [$asset,$repo]=$this->scope(fn ()=>$this->repo());$url='/'.$this->owner->currentTeam->slug.'/assets/'.$asset->id.'/dependabot';
        $this->post($url,['action'=>'automatic_on'])->assertRedirect();Queue::assertNothingPushed();
        $this->scope(fn ()=>$this->assertTrue($repo->fresh()->automatic_refresh));
        $this->get($url)->assertOk()->assertSee('Automatic refresh: On');
        $this->post($url,['action'=>'disable'])->assertRedirect();
        $this->scope(function () use ($repo) { $this->assertFalse($repo->fresh()->automatic_refresh);$this->assertFalse($repo->fresh()->enabled); });
    }
    public function test_stale_queued_manual_refresh_can_be_requested_again(): void
    {
        [$asset,$repo]=$this->scope(function () { [$a,$r]=$this->repo();$r->update(['status'=>'queued','updated_at'=>now()->subMinutes(16)]);return [$a,$r]; });
        $this->post('/'.$this->owner->currentTeam->slug.'/assets/'.$asset->id.'/dependabot',['action'=>'refresh'])->assertRedirect();
        Queue::assertPushed(ImportDependabotPreview::class,1);
    }
    public function test_exact_six_hour_boundary_and_future_attempts(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-01T08:00:00Z'));
        [,$repo]=$this->scope(fn ()=>$this->repo(true));
        $this->scope(fn ()=>$repo->update(['last_attempt_at'=>now()->subHours(6)->addSecond()]));
        app()->call([new SweepDependabotPreviews,'handle']);Queue::assertNothingPushed();
        $this->scope(fn ()=>$repo->update(['last_attempt_at'=>now()->subHours(6)]));
        app()->call([new SweepDependabotPreviews,'handle']);Queue::assertPushed(ImportDependabotPreview::class,1);
    }
    public function test_member_and_other_team_cannot_enable_automatic_refresh(): void
    {
        [$asset,$repo]=$this->scope(fn ()=>$this->repo());
        $url='/'.$this->owner->currentTeam->slug.'/assets/'.$asset->id.'/dependabot';
        $member=User::factory()->withTwoFactor()->create();$this->owner->currentTeam->members()->attach($member,['role'=>'member']);
        $this->actingAs($member)->post($url,['action'=>'automatic_on'])->assertForbidden();
        $other=User::factory()->withTwoFactor()->create();
        $foreignUrl='/'.$other->currentTeam->slug.'/assets/'.$asset->id.'/dependabot';
        $this->actingAs($other)->post($foreignUrl,['action'=>'automatic_on'])->assertNotFound();
        $this->scope(fn ()=>$this->assertFalse($repo->fresh()->automatic_refresh));Queue::assertNothingPushed();
    }
    public function test_hourly_scheduler_lists_the_opt_in_sweep_without_running_it(): void
    {
        \Illuminate\Support\Facades\Artisan::call('schedule:list');
        $this->assertStringContainsString('candler-dependabot-previews',\Illuminate\Support\Facades\Artisan::output());
        $event=collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($event)=>$event->description==='candler-dependabot-previews');
        $this->assertNotNull($event);config(['candler.dependabot.enabled'=>false]);$this->assertFalse($event->filtersPass($this->app));
        Queue::assertNothingPushed();Http::assertNothingSent();
    }
    public function test_more_than_two_hundred_due_repositories_are_bounded_without_starving_the_remainder(): void
    {
        $this->scope(function () {
            $c=GitHubConnection::create(['installation_id'=>101,'account_login'=>'acme','app_slug'=>'candler','verified_at'=>now()]);
            for ($i=1;$i<=201;$i++) {
                GitHubRepository::create(['github_connection_id'=>$c->id,'repository_id'=>1000+$i,'full_name'=>'acme/repo'.$i,'default_branch'=>'main']);
                $asset=Asset::create(['type'=>'github_repo','name'=>'acme/repo'.$i,'url'=>'https://github.com/acme/repo'.$i,'github_connection_id'=>$c->id,'github_repo_id'=>1000+$i]);
                DependabotRepository::create(['asset_id'=>$asset->id,'enabled'=>true,'automatic_refresh'=>true,'status'=>'success','last_attempt_at'=>now()->subHours(7),'last_success_at'=>now()->subHours(7)]);
            }
        });
        app()->call([new SweepDependabotPreviews,'handle']);Queue::assertPushed(ImportDependabotPreview::class,200);
        app()->call([new SweepDependabotPreviews,'handle']);Queue::assertPushed(ImportDependabotPreview::class,201);
        Http::assertNothingSent();
    }
}
