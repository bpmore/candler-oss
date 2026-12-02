<?php
namespace Tests\Feature\Dependabot;

use App\Dependabot\RelatedFindings;
use App\Models\{Advisory,Asset,Component,DependabotReport,DependabotRepository,Finding,NotificationLog,User};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Tests\TestCase;

class RelatedFindingsTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    protected function setUp(): void { parent::setUp();Queue::fake();Http::preventStrayRequests();$this->owner=User::factory()->withTwoFactor()->create();$this->actingAs($this->owner);config(['candler.dependabot.enabled'=>true]); }
    private function scope(callable $fn,?User $owner=null): mixed { return app(TenantContext::class)->run((int)($owner??$this->owner)->current_team_id,$fn); }
    private function fixture(string $path='package-lock.json',string $ecosystem='npm'): array
    {
        $asset=Asset::create(['type'=>'github_repo','name'=>'test/repo','url'=>'https://github.com/test/repo']);
        $repo=DependabotRepository::create(['asset_id'=>$asset->id,'enabled'=>true,'status'=>'success']);
        $report=DependabotReport::create(['dependabot_repository_id'=>$repo->id,'alert_number'=>1,'state'=>'open','ecosystem'=>$ecosystem,'package_name'=>'example',
            'ghsa_id'=>'GHSA-abcd-1234-efgh','manifest_path'=>$path,'source_updated_at'=>now(),'content_hash'=>str_repeat('a',64),'evidence'=>['security_advisory'=>['ghsa_id'=>'GHSA-abcd-1234-efgh','cve_id'=>'CVE-2020-10000']]]);
        return [$asset,$report];
    }
    private function finding(Asset $asset,string $package='example',string $version='1.0.0',string $ecosystem='npm',string $cve='CVE-2020-10000'): Finding
    {
        $component=Component::create(['asset_id'=>$asset->id,'name'=>$package,'ecosystem'=>$ecosystem,'version'=>$version,'checked_version'=>$version,'check_status'=>'matched','last_checked_at'=>now()]);
        $advisory=Advisory::create(['source'=>'osv','source_id'=>'OSV-'.bin2hex(random_bytes(6)),'title'=>'Synthetic local advisory','cve_ids'=>[$cve],'severity'=>'High','raw'=>[],'last_ingested_at'=>now()]);
        return Finding::create(['component_id'=>$component->id,'advisory_id'=>$advisory->id,'detected_version'=>$version,'status'=>'open','affects_current_version'=>true,'matched_ranges'=>[],'first_seen_at'=>now(),'last_seen_at'=>now()]);
    }
    private function links(Asset $asset,DependabotReport $report): array { return app(RelatedFindings::class)->for($asset,collect([$report]))[$report->id]; }
    public function test_root_package_and_alias_are_related_without_mutating_findings_or_sending_alerts(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);$before=$finding->fresh()->toArray();
            $result=$this->links($asset,$report);$this->assertSame('related',$result['state']);$this->assertSame($finding->id,$result['links'][0]['id']);
            $this->assertSame('Local check: affected',$result['links'][0]['comparison']);
            $this->assertSame($before,$finding->fresh()->toArray());$this->assertSame(1,Finding::count());$this->assertSame(0,NotificationLog::count());
            $this->get('/'.$this->owner->currentTeam->slug.'/assets/'.$asset->id.'/dependabot')->assertOk()->assertSee('Related Candler findings')->assertSee('Shared identity does not confirm the same affected version.')->assertSee('Local check: affected');
        });Queue::assertNothingPushed();Http::assertNothingSent();
    }
    public function test_nested_or_unsupported_manifest_stays_source_only(): void
    {
        $this->scope(function () {
            foreach (['nested/package-lock.json','./package-lock.json','yarn.lock'] as $path) {
                [$asset,$report]=$this->fixture($path);$this->finding($asset);$result=$this->links($asset,$report);
                $this->assertSame('outside_coverage',$result['state']);$this->assertSame([],$result['links']);
            }
        });
    }
    public function test_shared_cve_does_not_cross_package_ecosystem_or_repository(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$this->finding($asset,'different');$this->finding($asset,ecosystem:'Packagist');
            [$other]=$this->fixture();$this->finding($other);
            $this->assertSame([],$this->links($asset,$report)['links']);
        });
    }
    public function test_multiple_versions_are_ambiguous_even_with_the_same_cve(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$this->finding($asset);$this->finding($asset,version:'2.0.0');
            $result=$this->links($asset,$report);$this->assertSame('ambiguous',$result['state']);$this->assertSame([],$result['links']);
        });
    }
    public function test_composer_identity_maps_to_packagist_and_ghsa_without_a_cve_can_relate(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture('composer.lock','composer');$finding=$this->finding($asset,ecosystem:'Packagist',cve:'');
            $finding->advisory->update(['source_id'=>$report->ghsa_id,'cve_ids'=>[]]);
            $this->assertSame($finding->id,$this->links($asset,$report)['links'][0]['id']);
        });
    }
    public function test_provider_fixed_or_dismissed_does_not_clear_an_affected_local_finding(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);
            foreach (['fixed','dismissed','auto_dismissed'] as $state) {
                $report->update(['state'=>$state]);$result=$this->links($asset,$report);
                $this->assertSame('GitHub state differs; review both sources.',$result['links'][0]['comparison']);
                $this->assertTrue($finding->fresh()->affects_current_version);$this->assertSame('open',$finding->fresh()->status);
            }
        });
    }
    public function test_stale_checked_version_and_withdrawn_advisory_remain_unknown(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);
            $finding->component->update(['checked_version'=>'0.9.0']);
            $this->assertSame('Current local check not confirmed.',$this->links($asset,$report)['links'][0]['comparison']);
            $finding->component->update(['checked_version'=>'1.0.0']);$finding->advisory->update(['withdrawn_at'=>now()]);
            $this->assertSame('Current local check not confirmed.',$this->links($asset,$report)['links'][0]['comparison']);
        });
    }
    public function test_unmatchable_or_removed_components_are_not_used_for_comparison(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);$finding->component->update(['removed_at'=>now()]);
            $this->assertSame([],$this->links($asset,$report)['links']);
            $finding->component->update(['removed_at'=>null,'status'=>'unmatchable']);
            $this->assertSame('version_unknown',$this->links($asset,$report)['state']);
        });
    }
    public function test_foreign_team_or_different_report_parent_cannot_create_links(): void
    {
        [$asset,$report]=$this->scope(function () { [$a,$r]=$this->fixture();$this->finding($a);return [$a,$r]; });
        $other=User::factory()->withTwoFactor()->create();
        $this->scope(function () use ($asset,$report) { $this->assertSame([] ,app(RelatedFindings::class)->for($asset,collect([$report]))); },$other);
        $this->scope(function () use ($asset,$report) { [$different]=$this->fixture();$this->assertSame('unavailable',$this->links($different,$report)['state']); });
    }
    public function test_comparison_link_uses_the_shared_identifier_instead_of_an_unrelated_first_cve(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);
            $finding->advisory->update(['cve_ids'=>['CVE-2020-99999','CVE-2020-10000']]);
            $link=$this->links($asset,$report)['links'][0];$this->assertSame('CVE-2020-10000',$link['identifier']);
            $url='/'.$this->owner->currentTeam->slug.'/findings/'.$link['id'].'?identifier='.$link['identifier'];
            $this->get($url)->assertOk()->assertViewHas('row',fn ($row)=>$row['id']==='CVE-2020-10000');
        });
    }
    public function test_provider_open_and_local_no_match_remain_a_visible_difference(): void
    {
        $this->scope(function () {
            [$asset,$report]=$this->fixture();$finding=$this->finding($asset);
            $finding->update(['affects_current_version'=>false,'status'=>'resolved']);$finding->component->update(['check_status'=>'clean']);
            $this->assertSame('GitHub state differs; review both sources.',$this->links($asset,$report)['links'][0]['comparison']);
            $this->assertFalse($finding->fresh()->affects_current_version);$this->assertSame('resolved',$finding->fresh()->status);
        });
    }
}
