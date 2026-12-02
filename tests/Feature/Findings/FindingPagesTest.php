<?php
namespace Tests\Feature\Findings;

use App\Findings\{AdvisoryDetails,FindingCatalog,FindingWorkflow};
use App\Inventory\FindingReconciler;
use App\Models\{Advisory,Asset,AuditLog,Component,FeedSync,Finding,FindingEvent,KevEntry,User};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FindingPagesTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    protected function setUp(): void
    {
        parent::setUp(); Queue::fake(); Http::preventStrayRequests();
        $this->owner=User::factory()->withTwoFactor()->create(); $this->actingAs($this->owner);
    }
    private function scoped(callable $callback,?User $user=null): mixed { return app(TenantContext::class)->run(($user??$this->owner)->current_team_id,$callback); }
    private function base(): string { return '/'.$this->owner->currentTeam->slug; }
    private function finding(?Component $component=null,string $cve='CVE-2020-10000',string $severity='High',string $source='wordfence',array $ranges=[]): Finding
    {
        if (!$component) {
            $asset=Asset::create(['type'=>'wordpress_site','name'=>'Fixture site','url'=>'https://example.test','last_scan_status'=>'success']);
            $component=Component::create(['asset_id'=>$asset->id,'ecosystem'=>'wp-plugin','name'=>'test-plugin','version'=>'1.0','check_status'=>'matched','checked_version'=>'1.0','last_checked_at'=>now()]);
        }
        $advisory=Advisory::create(['source'=>$source,'source_id'=>bin2hex(random_bytes(8)),'title'=>'Fixture advisory','summary'=>'A test summary','cve_ids'=>$cve?[$cve]:[],'severity'=>$severity,'raw'=>[],'last_ingested_at'=>now()]);
        return Finding::create(['component_id'=>$component->id,'advisory_id'=>$advisory->id,'status'=>'open','kev'=>false,'affects_current_version'=>true,'detected_version'=>$component->version,'matched_ranges'=>$ranges,'first_seen_at'=>now(),'last_seen_at'=>now()]);
    }
    private function kev(string $cve): void
    {
        $sync=FeedSync::create(['source'=>'kev','mode'=>'cache','status'=>'success','started_at'=>now(),'finished_at'=>now(),'data_as_of'=>now()]);
        KevEntry::create(['cve_id'=>$cve,'date_added'=>'2026-10-28','due_date'=>'2026-11-28','known_ransomware_use'=>'Unknown','last_seen_sync_id'=>$sync->id]);
    }
    private function selection(Finding $f,string $id='CVE-2020-10000'): string { return $f->id.'|'.$id; }

    public function test_finding_and_inventory_show_readable_source_notices_and_original_record_links(): void
    {
        $data=$this->scoped(function () {
            $finding=$this->finding();
            $finding->advisory->update(['raw'=>['references'=>['https://www.wordfence.com/threat-intel/vulnerabilities/id/0004db27-9ea6-4387-ab1d-b95558784ed9'], 'copyrights'=>[
                'defiant'=>['notice'=>'Copyright Defiant fixture','license'=>'Full source license fixture.','license_url'=>'https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/'],
                'mitre'=>['notice'=>'Copyright MITRE fixture','license'=>'MITRE full license fixture.','license_url'=>'https://www.cve.org/Legal/TermsOfUse'],
            ]]]);
            return ['finding_id'=>$finding->id,'asset_id'=>$finding->component->asset_id];
        });
        foreach ([$this->base().'/findings/'.$data['finding_id'],$this->base().'/assets/'.$data['asset_id'],$this->base().'/findings',$this->base().'/dashboard'] as $url) {
            $this->get($url)->assertOk()->assertSee('Source: Wordfence Intelligence')
                ->assertSee('Copyright Defiant fixture')->assertSee('Full source license fixture.')
                ->assertSee('Copyright MITRE fixture')->assertSee('MITRE full license fixture.')
                ->assertSee('href="https://www.wordfence.com/threat-intel/vulnerabilities/id/0004db27-9ea6-4387-ab1d-b95558784ed9"',false)
                ->assertSee('href="/data-sources"',false)->assertDontSee('Source attribution: {');
        }
    }

    public function test_dashboard_counts_deduplicate_cves_and_keep_unknown_checks_visible(): void
    {
        $this->scoped(function () {
            $f=$this->finding(); $this->finding($f->component,severity:'Critical',source:'osv');
            $pending=$this->finding(cve:'CVE-2020-10001'); $pending->update(['affects_current_version'=>null]);
            $pending->component->update(['check_status'=>'error','check_error'=>'Test check failed']);
            $this->kev('CVE-2020-10000');
        });
        $this->get($this->base().'/dashboard')->assertOk()->assertViewHas('openCount',2)->assertViewHas('kevCount',1)->assertViewHas('unknownFindingCount',1)
            ->assertViewHas('counts',fn ($counts)=>$counts===['matched'=>1,'clean'=>0,'not_checked'=>1])->assertSee('previous finding(s) need a fresh check');
    }
    public function test_grouping_keeps_richer_metadata_and_filters_on_highest_severity(): void
    {
        [$rich,$other]=$this->scoped(function () {
            $rich=$this->finding(severity:'Medium',ranges:[['label'=>'<=1.0','range'=>['from_version'=>'*','to_version'=>'1.0','from_inclusive'=>true,'to_inclusive'=>true]]]);
            return [$rich,$this->finding($rich->component,severity:'Critical',source:'osv')];
        });
        $this->get($this->base().'/findings?severity=Critical')->assertOk()->assertViewHas('rows',function ($rows) use ($rich) {
            return $rows->total()===1 && $rows->items()[0]['finding']->id===$rich->id && $rows->items()[0]['severity']==='Critical';
        });
    }
    public function test_kev_badge_is_for_the_grouped_cve_not_another_cve_in_the_same_advisory(): void
    {
        $this->scoped(function () {
            $f=$this->finding(); $f->advisory->update(['cve_ids'=>['CVE-2020-10000','CVE-2020-10001']]); $f->update(['kev'=>true]);
            $this->kev('CVE-2020-10001');
        });
        $this->get($this->base().'/findings?kev=yes')->assertViewHas('rows',fn ($rows)=>$rows->total()===1 && $rows->items()[0]['id']==='CVE-2020-10001');
        $this->get($this->base().'/dashboard')->assertViewHas('kevCount',1);
    }
    public function test_pagination_happens_after_deduplication(): void
    {
        $this->scoped(function () {
            $first=$this->finding();
            for ($i=0;$i<34;$i++) {
                $f=$i===0?$first:$this->finding($first->component,'CVE-2020-'.(10000+$i));
                $this->finding($first->component,'CVE-2020-'.(10000+$i),source:'osv');
            }
        });
        $this->get($this->base().'/findings')->assertViewHas('rows',fn ($rows)=>$rows->total()===34 && count($rows->items())===30);
        $this->get($this->base().'/findings?page=2')->assertViewHas('rows',fn ($rows)=>count($rows->items())===4);
    }
    public function test_detail_renders_ranges_fixes_kevs_and_source_history_without_raw_html(): void
    {
        $f=$this->scoped(function () {
            $f=$this->finding(ranges:[['label'=>'<=1.0','range'=>['from_version'=>'*','from_inclusive'=>true,'to_version'=>'1.0','to_inclusive'=>true]]]);
            $f->advisory->update(['summary'=>'<script>alert("test")</script>','raw'=>['software'=>[['type'=>'plugin','slug'=>'test-plugin','patched_versions'=>['1.1']]],'references'=>['javascript:alert(1)','https://example.test/advisory']]]);
            $this->kev('CVE-2020-10000'); FindingEvent::create(['finding_id'=>$f->id,'event'=>'detected','details'=>[],'created_at'=>now()]); return $f;
        });
        $this->get($this->base().'/findings/'.$f->id)->assertOk()->assertSee('1.1')->assertSee('Known exploited vulnerability')->assertSee('2026-11-28')->assertSee('Source references')
            ->assertSee('&lt;script&gt;',false)->assertDontSee('<script>alert("test")</script>',false)->assertDontSee('href="javascript:',false);
    }
    public function test_actions_update_every_current_source_report_and_record_the_actor(): void
    {
        [$a,$b]=$this->scoped(function () { $a=$this->finding(); return [$a,$this->finding($a->component,source:'osv')]; });
        $url=$this->base().'/findings/'.$a->id;
        $this->patch($url,['identifier'=>'CVE-2020-10000','action'=>'acknowledge'])->assertRedirect();
        $this->scoped(fn ()=>$this->assertSame(['acknowledged'],Finding::pluck('status')->unique()->values()->all()));
        $this->patch($url,['identifier'=>'CVE-2020-10000','action'=>'ignore','reason'=>'Accepted while upgrade is planned'])->assertRedirect();
        $this->scoped(function () { $this->assertSame(2,Finding::where('status','ignored')->where('ignored_by',$this->owner->id)->count()); });
        $this->patch($url,['identifier'=>'CVE-2020-10000','action'=>'reopen'])->assertRedirect();
        $this->scoped(function () { $this->assertSame(2,Finding::where('status','open')->count()); $this->assertSame(2,FindingEvent::where('event','user_reopened')->where('user_id',$this->owner->id)->count()); });
        $this->assertDatabaseHas('audit_log',['action'=>'finding.reopened','user_id'=>$this->owner->id]);
    }
    public function test_ignore_requires_a_real_reason_and_stays_ignored_after_a_rescan(): void
    {
        $f=$this->scoped(fn ()=>$this->finding()); $url=$this->base().'/findings/'.$f->id;
        $this->patch($url,['identifier'=>'CVE-2020-10000','action'=>'ignore','reason'=>'   '])->assertSessionHasErrors('reason');
        $this->patch($url,['identifier'=>'CVE-2020-10000','action'=>'ignore','reason'=>'Compensating control'])->assertRedirect();
        $this->scoped(function () use ($f) {
            app(FindingReconciler::class)->apply($f->component,[['advisory'=>$f->advisory,'ranges'=>[]]]);
            $this->assertSame('ignored',$f->fresh()->status); $this->assertSame('Compensating control',$f->fresh()->ignored_reason);
        });
    }
    public function test_source_identifier_cannot_be_forged_and_bulk_changes_are_atomic(): void
    {
        $f=$this->scoped(fn ()=>$this->finding());
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-99999','action'=>'acknowledge'])->assertUnprocessable();
        $this->post($this->base().'/findings/bulk-acknowledge',['selections'=>[$this->selection($f),'999999|CVE-2020-10000']])->assertNotFound();
        $this->scoped(fn ()=>$this->assertSame('open',$f->fresh()->status));
    }
    public function test_bulk_acknowledges_multiple_assets_once_even_with_shared_source_rows(): void
    {
        [$a,$b]=$this->scoped(fn ()=>[$this->finding(),$this->finding()]);
        $this->post($this->base().'/findings/bulk-acknowledge',['selections'=>[$this->selection($a),$this->selection($a),$this->selection($b)]])->assertRedirect();
        $this->scoped(function () { $this->assertSame(2,Finding::where('status','acknowledged')->count()); $this->assertSame(2,FindingEvent::where('event','user_acknowledged')->count()); });
    }
    public function test_viewers_can_read_but_cannot_change_findings_and_members_can(): void
    {
        $f=$this->scoped(fn ()=>$this->finding()); $viewer=User::factory()->withTwoFactor()->create();
        $this->owner->currentTeam->members()->attach($viewer,['role'=>'viewer']); $this->actingAs($viewer);
        $this->get($this->base().'/findings')->assertOk()->assertDontSee('Acknowledge selected findings');
        $this->get($this->base().'/findings/'.$f->id)->assertOk()->assertDontSee('Manage this finding');
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'acknowledge'])->assertForbidden();
        $this->post($this->base().'/findings/bulk-acknowledge',['selections'=>[$this->selection($f)]])->assertForbidden();
        $member=User::factory()->withTwoFactor()->create(); $this->owner->currentTeam->members()->attach($member,['role'=>'member']); $this->actingAs($member);
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'acknowledge'])->assertRedirect();
    }
    public function test_dashboard_list_detail_actions_and_audit_never_expose_another_team(): void
    {
        $other=User::factory()->withTwoFactor()->create(); $foreign=$this->scoped(fn ()=>$this->finding(cve:'CVE-2099-99999'),$other);
        $this->get($this->base().'/dashboard')->assertOk()->assertViewHas('openCount',0)->assertDontSee('CVE-2099-99999');
        $this->get($this->base().'/findings?status=all')->assertViewHas('rows',fn ($rows)=>$rows->total()===0);
        $this->get($this->base().'/findings/'.$foreign->id)->assertNotFound();
        $foreignAsset=$this->scoped(fn ()=>$foreign->fresh()->component->asset_id,$other);
        $this->get($this->base().'/findings?asset_id='.$foreignAsset)->assertNotFound();
        $this->patch($this->base().'/findings/'.$foreign->id,['identifier'=>'CVE-2099-99999','action'=>'acknowledge'])->assertNotFound();
        AuditLog::create(['team_id'=>$other->current_team_id,'action'=>'foreign.secret','subject_type'=>Finding::class,'subject_id'=>$foreign->id,'details'=>[]]);
        $this->get($this->base().'/audit-log')->assertOk()->assertDontSee('foreign.secret');
    }
    public function test_removed_asset_history_is_readable_but_not_mutable(): void
    {
        $f=$this->scoped(function () { $f=$this->finding(); $f->update(['status'=>'resolved','affects_current_version'=>false]); $f->component->asset->delete(); return $f; });
        $this->get($this->base().'/findings?status=resolved')->assertOk()->assertSee('Fixture site');
        $this->get($this->base().'/findings/'.$f->id)->assertOk()->assertSee('Removed')->assertDontSee('Manage this finding');
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'reopen'])->assertSessionHasErrors('action');
    }
    public function test_resolved_unaffected_findings_cannot_be_manually_made_active(): void
    {
        $f=$this->scoped(function () { $f=$this->finding(); $f->update(['status'=>'resolved','affects_current_version'=>false]); return $f; });
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'reopen'])->assertRedirect();
        $this->scoped(fn ()=>$this->assertSame('resolved',$f->fresh()->status));
    }
    public function test_audit_is_admin_only_and_redacts_secret_details(): void
    {
        $this->scoped(fn ()=>AuditLog::create(['team_id'=>$this->owner->current_team_id,'action'=>'example.audit','subject_type'=>Finding::class,'subject_id'=>1,'details'=>['webhook_url'=>'https://hooks.slack.com/services/T/B/SECRET']]));
        $this->get($this->base().'/audit-log')->assertOk()->assertSee('example.audit')->assertSee('REDACTED')->assertDontSee('services/T/B/SECRET');
        $member=User::factory()->withTwoFactor()->create(); $this->owner->currentTeam->members()->attach($member,['role'=>'member']); $this->actingAs($member);
        $this->get($this->base().'/audit-log')->assertForbidden();
    }
    public function test_fixed_versions_are_scoped_to_the_exact_package_and_git_shas_are_not_release_versions(): void
    {
        $this->scoped(function () {
            $f=$this->finding(); $f->advisory->update(['raw'=>['software'=>[['type'=>'plugin','slug'=>'other','patched_versions'=>['99.0']],['type'=>'theme','slug'=>'test-plugin','patched_versions'=>['88.0']],['type'=>'plugin','slug'=>'test-plugin','patched_versions'=>['1.1']]]]]);
            $this->assertSame(['1.1'],app(AdvisoryDetails::class)->fixedVersions($f->advisory->fresh(),$f->component));
            $f->component->update(['ecosystem'=>'npm','name'=>'lodash']);
            $f->advisory->update(['source'=>'osv','raw'=>['affected'=>[
                ['package'=>['ecosystem'=>'npm','name'=>'other'],'ranges'=>[['type'=>'SEMVER','events'=>[['fixed'=>'99.0']]]]],
                ['package'=>['ecosystem'=>'npm','name'=>'lodash'],'ranges'=>[['type'=>'GIT','events'=>[['fixed'=>str_repeat('a',40)]]],['type'=>'SEMVER','events'=>[['fixed'=>'4.17.21']]]]],
            ]]]);
            $this->assertSame(['4.17.21'],app(AdvisoryDetails::class)->fixedVersions($f->advisory->fresh(),$f->component->fresh()));
        });
    }
    public function test_pending_applicability_is_preserved_by_manual_actions_and_no_alert_is_created(): void
    {
        $f=$this->scoped(function () { $f=$this->finding(); $f->update(['affects_current_version'=>null]); return $f; });
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'ignore','reason'=>'Investigating'])->assertRedirect();
        $this->patch($this->base().'/findings/'.$f->id,['identifier'=>'CVE-2020-10000','action'=>'reopen'])->assertRedirect();
        $this->scoped(function () use ($f) { $this->assertNull($f->fresh()->affects_current_version); $this->assertSame('open',$f->fresh()->status); });
        Queue::assertNothingPushed();
    }
}
