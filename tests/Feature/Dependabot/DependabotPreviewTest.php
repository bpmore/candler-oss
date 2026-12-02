<?php
namespace Tests\Feature\Dependabot;

use App\Dependabot\DependabotClient;
use App\Enums\TeamRole;
use App\Jobs\ImportDependabotPreview;
use App\Models\{Asset,Component,DependabotImport,DependabotReport,DependabotRepository,Finding,GitHubConnection,GitHubRepository,NotificationLog,User};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http,Queue};
use Mockery;
use Tests\TestCase;

class DependabotPreviewTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    protected function setUp(): void
    {
        parent::setUp(); Queue::fake(); Http::preventStrayRequests();
        config(['candler.dependabot.enabled'=>true]);
        $this->owner=User::factory()->withTwoFactor()->create(); $this->actingAs($this->owner);
    }
    private function scope(callable $fn,?User $owner=null): mixed { return app(TenantContext::class)->run((int)($owner??$this->owner)->current_team_id,$fn); }
    private function setupRepo(): array
    {
        $c=GitHubConnection::create(['installation_id'=>101,'account_login'=>'acme','app_slug'=>'candler','verified_at'=>now()]);
        GitHubRepository::create(['github_connection_id'=>$c->id,'repository_id'=>501,'full_name'=>'acme/repo','default_branch'=>'main']);
        $asset=Asset::create(['type'=>'github_repo','name'=>'acme/repo','url'=>'https://github.com/acme/repo','github_connection_id'=>$c->id,'github_repo_id'=>501]);
        $repo=DependabotRepository::create(['asset_id'=>$asset->id,'enabled'=>true,'revision'=>1]);
        return [$asset,$repo,$c];
    }
    private function row(int $n=1,string $state='open',string $time='2026-10-29T12:00:00Z'): array
    {
        return ['number'=>$n,'state'=>$state,'updated_at'=>$time,'html_url'=>'https://github.com/acme/repo/security/dependabot/'.$n,
            'dependency'=>['package'=>['ecosystem'=>'npm','name'=>'lodash'],'manifest_path'=>'nested/package.json','version_requirement'=>'^4.17.0'],
            'security_advisory'=>['ghsa_id'=>'GHSA-abcd-1234-efgh','severity'=>'high','summary'=>'Synthetic report','cve_id'=>'CVE-2020-10000'],
            'security_vulnerability'=>['vulnerable_version_range'=>'<4.17.21','first_patched_version'=>['identifier'=>'4.17.21']]];
    }
    private function client(array|\Closure $rows): void
    {
        $mock=Mockery::mock(DependabotClient::class);
        $mock->shouldReceive('token')->with(101,501)->once()->andReturn('private-token');
        $expect=$mock->shouldReceive('alerts')->with('acme/repo','private-token')->once();
        $rows instanceof \Closure ? $expect->andReturnUsing($rows) : $expect->andReturn($rows);
        $this->app->instance(DependabotClient::class,$mock);
    }
    private function runJob(DependabotRepository $repo,int $revision=1,?int $team=null): void
    {
        app()->call([new ImportDependabotPreview($team??$repo->team_id,$repo->id,$revision),'handle']);
    }
    private function url(int $asset): string { return '/'.$this->owner->currentTeam->slug.'/assets/'.$asset.'/dependabot'; }

    public function test_complete_preview_preserves_evidence_without_creating_inventory_or_alerts(): void
    {
        $this->scope(function () {
            [$asset,$repo]=$this->setupRepo(); $this->client([$this->row()]); $this->runJob($repo);
            $report=DependabotReport::firstOrFail();
            $this->assertSame('success',$repo->fresh()->status);
            $this->assertSame('^4.17.0',$report->version_requirement);
            $this->assertSame('nested/package.json',$report->manifest_path);
            $this->assertSame('CVE-2020-10000',$report->evidence['security_advisory']['cve_id']);
            $stored=DB::table('dependabot_reports')->value('evidence');
            $this->assertStringNotContainsString('Synthetic report',$stored);
            $this->assertArrayNotHasKey('evidence',$report->toArray());
            $this->assertSame(0,Component::count()); $this->assertSame(0,Finding::count()); $this->assertSame(0,NotificationLog::count());
            $this->assertSame(1,DependabotImport::where('status','success')->count());
            $this->get($this->url($asset->id))->assertOk()->assertSee('No alerts are sent.')->assertSee('^4.17.0')->assertSee('comparison links');
        });
        Queue::assertNothingPushed();
    }
    public function test_repeat_import_is_idempotent_and_explicit_fixed_is_preserved(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo();
            $this->client([$this->row()]); $this->runJob($repo); $id=DependabotReport::first()->id;
            $this->client([$this->row()]); $this->runJob($repo);
            $this->assertSame(1,DependabotReport::count()); $this->assertSame($id,DependabotReport::first()->id);
            $this->client([$this->row(state:'fixed',time:'2026-10-29T13:00:00Z')]); $this->runJob($repo);
            $this->assertSame('fixed',DependabotReport::first()->state);
        });
    }
    public function test_empty_complete_import_marks_unobserved_without_claiming_fixed(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo(); $this->client([$this->row()]); $this->runJob($repo);
            $this->client([]); $this->runJob($repo);
            $report=DependabotReport::first();
            $this->assertFalse($report->seen_in_latest); $this->assertSame('open',$report->state);
            $this->assertSame('success',$repo->fresh()->status);
            $this->assertSame(0,DependabotImport::latest('id')->first()->records);
        });
    }
    public function test_partial_malformed_or_duplicate_snapshot_does_not_replace_prior_data(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo(); $this->client([$this->row()]); $this->runJob($repo); $complete=$repo->fresh()->last_success_at;
            foreach ([[$this->row(2),['number'=>3]],[$this->row(2),$this->row(2)]] as $rows) {
                $this->client($rows); $this->runJob($repo);
                $this->assertSame('error',$repo->fresh()->status); $this->assertEquals($complete,$repo->fresh()->last_success_at);
                $this->assertSame([1],DependabotReport::pluck('alert_number')->all()); $this->assertTrue(DependabotReport::first()->seen_in_latest);
            }
        });
    }
    public function test_network_failure_does_not_expose_provider_text_or_resolve_reports(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo(); $this->client([$this->row()]); $this->runJob($repo);
            $this->client(fn ()=>throw new \RuntimeException('secret-token sensitive-provider-response')); $this->runJob($repo);
            $this->assertSame('open',DependabotReport::first()->state); $this->assertSame('error',$repo->fresh()->status);
            $this->assertStringNotContainsString('secret',$repo->fresh()->last_error);
        });
    }
    public function test_stale_and_equal_time_conflicts_do_not_regress_source_state(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo(); $this->client([$this->row(state:'fixed',time:'2026-10-29T14:00:00Z')]); $this->runJob($repo);
            foreach (['2026-10-29T12:00:00Z','2026-10-29T14:00:00Z'] as $time) {
                $this->client([$this->row(time:$time)]); $this->runJob($repo);
                $this->assertSame('fixed',DependabotReport::first()->state); $this->assertSame('error',$repo->fresh()->status);
            }
        });
    }
    public function test_disabling_during_fetch_cancels_publication(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo();
            $this->client(function () use ($repo) { $repo->update(['enabled'=>false,'revision'=>2,'status'=>'disabled']); return [$this->row()]; });
            $this->runJob($repo);
            $this->assertSame(0,DependabotReport::count()); $this->assertSame('disabled',$repo->fresh()->status);
            $this->assertSame('cancelled',DependabotImport::first()->status);
        });
    }
    public function test_removed_permission_during_fetch_does_not_publish(): void
    {
        $this->scope(function () {
            [,$repo,$connection]=$this->setupRepo();
            $this->client(function () use ($connection) { $connection->update(['status'=>'disconnected']); return [$this->row()]; });
            $this->runJob($repo); $this->assertSame(0,DependabotReport::count()); $this->assertSame('error',$repo->fresh()->status);
        });
    }
    public function test_disabled_feature_or_stale_revision_or_foreign_team_job_makes_no_network_request(): void
    {
        [$asset,$repo]=$this->scope(fn ()=>$this->setupRepo());
        $client=Mockery::mock(DependabotClient::class); $client->shouldNotReceive('token'); $client->shouldNotReceive('alerts'); $this->app->instance(DependabotClient::class,$client);
        config(['candler.dependabot.enabled'=>false]); $this->runJob($repo);
        $this->get($this->url($asset->id))->assertNotFound();
        config(['candler.dependabot.enabled'=>true]); $this->runJob($repo,2);
        $other=User::factory()->withTwoFactor()->create(); $this->runJob($repo,1,$other->current_team_id);
        $this->scope(fn ()=>$this->assertSame(0,DependabotImport::count()));
    }
    public function test_revoked_access_before_import_stops_before_requesting_token(): void
    {
        $this->scope(function () {
            [,$repo,$connection]=$this->setupRepo(); $connection->update(['status'=>'disconnected']);
            $mock=Mockery::mock(DependabotClient::class); $mock->shouldNotReceive('token'); $this->app->instance(DependabotClient::class,$mock);
            $this->runJob($repo); $this->assertSame('error',$repo->fresh()->status);
        });
    }
    public function test_controller_queues_only_after_explicit_opt_in_and_disable_invalidates_old_jobs(): void
    {
        [$asset,$repo]=$this->scope(function () { [$a,$r]=$this->setupRepo(); $r->update(['enabled'=>false]); return [$a,$r]; });
        $this->get($this->url($asset->id))->assertOk()->assertSee('Enable preview and import'); Queue::assertNothingPushed();
        $this->post($this->url($asset->id),['action'=>'enable'])->assertRedirect();
        Queue::assertPushed(ImportDependabotPreview::class,1);
        $this->post($this->url($asset->id),['action'=>'refresh'])->assertRedirect();
        Queue::assertPushed(ImportDependabotPreview::class,1);
        $this->post($this->url($asset->id),['action'=>'disable'])->assertRedirect();
        $this->scope(function () use ($repo) { $this->assertFalse($repo->fresh()->enabled); $this->assertSame(3,$repo->fresh()->revision); });
    }
    public function test_members_cannot_read_or_change_preview_and_other_team_ids_are_denied(): void
    {
        [$asset]=$this->scope(fn ()=>$this->setupRepo());
        $member=User::factory()->withTwoFactor()->create(); $this->owner->currentTeam->members()->attach($member,['role'=>TeamRole::Member->value]);
        $this->actingAs($member); $this->get($this->url($asset->id))->assertForbidden();
        $this->post($this->url($asset->id),['action'=>'enable'])->assertForbidden();
        $other=User::factory()->withTwoFactor()->create();
        [$foreign]=$this->scope(fn ()=>$this->setupRepo(),$other);
        $this->actingAs($this->owner); $this->get($this->url($foreign->id))->assertNotFound();
        $this->post($this->url($foreign->id),['action'=>'enable'])->assertNotFound();
        Queue::assertNothingPushed();
    }
    public function test_reports_are_tenant_scoped_and_cross_team_parent_links_are_rejected(): void
    {
        [,$repo]=$this->scope(fn ()=>$this->setupRepo());
        $other=User::factory()->withTwoFactor()->create();
        $this->scope(function () use ($repo) {
            $this->assertNull(DependabotRepository::find($repo->id));
            $this->expectException(\Illuminate\Database\QueryException::class);
            DependabotImport::create(['dependabot_repository_id'=>$repo->id,'started_at'=>now()]);
        },$other);
    }
    public function test_failed_callback_cannot_change_another_attempt(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo();
            $run=DependabotImport::create(['dependabot_repository_id'=>$repo->id,'started_at'=>now()]);
            (new ImportDependabotPreview($repo->team_id,$repo->id,0))->failed(new \RuntimeException('private'));
            $this->assertSame('running',$run->fresh()->status);
        });
    }
    public function test_microsecond_precision_prevents_an_older_update_within_the_same_second_from_winning(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo();
            $this->client([$this->row(state:'fixed',time:'2026-10-29T14:00:00.456789Z')]); $this->runJob($repo);
            $this->client([$this->row(time:'2026-10-29T14:00:00.123456Z')]); $this->runJob($repo);
            $this->assertSame('fixed',DependabotReport::first()->state);
            $this->assertSame('456789',DependabotReport::first()->source_updated_at->format('u'));
            $this->assertSame('error',$repo->fresh()->status);
        });
    }
    public function test_import_history_records_explicit_manual_and_automatic_origin_and_revision(): void
    {
        $this->scope(function () {
            [,$repo]=$this->setupRepo();
            $this->client([$this->row()]);$this->runJob($repo);
            $run=DependabotImport::latest('id')->first();$this->assertSame('manual',$run->origin);$this->assertSame(1,$run->requested_revision);
            $this->client([$this->row()]);
            app()->call([new ImportDependabotPreview($repo->team_id,$repo->id,1,'automatic'),'handle']);
            $run=DependabotImport::latest('id')->first();$this->assertSame('automatic',$run->origin);$this->assertSame('success',$run->status);
        });
    }
    public function test_old_queued_payload_without_origin_remains_unknown_instead_of_inventing_manual_history(): void
    {
        $class=ImportDependabotPreview::class;
        $serialized='O:'.strlen($class).':"'.$class.'":3:{s:6:"teamId";i:1;s:12:"repositoryId";i:1;s:8:"revision";i:1;}';
        $old=unserialize($serialized,['allowed_classes'=>[$class]]);
        $this->assertSame('legacy',$old->origin);
    }
}
