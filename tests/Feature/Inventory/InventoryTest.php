<?php
namespace Tests\Feature\Inventory;

use App\Enums\TeamRole;
use App\Events\{KevCatalogChanged,WordPressAdvisoriesChanged};
use App\Feeds\{CachedFeeds,WordfenceImporter};
use App\Inventory\{FindingRows,Inventory,WordPressScan};
use App\Jobs\{RematchWordPress,ScanAsset,UpdateFindingKev};
use App\Matching\FixtureVerifier;
use App\Models\{Advisory,Asset,Component,FeedSync,Finding,FindingEvent,KevEntry,User};
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Event,Gate,Http,Queue};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); Queue::fake();
        $this->owner=User::factory()->withTwoFactor()->create();
        $this->actingAs($this->owner);
    }
    private function scoped(callable $callback, ?User $user=null): mixed
    {
        return app(TenantContext::class)->run(($user??$this->owner)->currentTeam->id,$callback);
    }
    private function sync(string $source): FeedSync
    {
        return FeedSync::create(['source'=>$source,'mode'=>'cache','status'=>'success','started_at'=>now(),'finished_at'=>now(),'data_as_of'=>now()]);
    }
    private function catalog(): Advisory
    {
        $sync=$this->sync('wordfence'); $this->sync('kev');
        $record=['id'=>'test-one','title'=>'Test vulnerability','cve'=>'CVE-2020-10000','cvss'=>['rating'=>'High','score'=>8.1], 'software'=>[['type'=>'plugin','slug'=>'test-plugin','affected_versions'=>['<= 1.0'=>['from_version'=>'*','from_inclusive'=>true,'to_version'=>'1.0','to_inclusive'=>true]]]]];
        app(WordfenceImporter::class)->batch([$record],$sync->id,now()->format('Y-m-d H:i:s'));
        return Advisory::firstOrFail();
    }
    private function site(): Asset { return app(Inventory::class)->createSite(['name'=>'Test site','url'=>'https://example.test']); }
    private function addComponent(Asset $asset, string $version='1.0', string $slug='test-plugin'): Component
    {
        return app(Inventory::class)->component($asset->id,['ecosystem'=>'wp-plugin','name'=>$slug,'version'=>$version]);
    }
    private function scan(Asset $asset): void { app()->call([new ScanAsset($asset->team_id,$asset->id),'handle']); }

    public function test_lifecycle_resolves_reopens_and_never_duplicates(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $component=$this->addComponent($site); $this->scan($site); $this->scan($site);
            $this->assertSame(1,Finding::count()); $this->assertSame(1,FindingEvent::count());
            $this->assertSame(['matched'=>1,'clean'=>0,'not_checked'=>0],$site->counts());
            Finding::first()->update(['status'=>'acknowledged']);
            $this->addComponent($site,'2.0');
            $this->assertNull(Finding::first()->affects_current_version);
            $this->assertSame(['matched'=>0,'clean'=>0,'not_checked'=>1],$site->counts());
            $this->scan($site); $finding=Finding::first();
            $this->assertSame('resolved',$finding->status); $this->assertFalse($finding->affects_current_version);
            $this->assertSame('clean',$component->fresh()->check_status);
            $this->addComponent($site,'1.0'); $this->scan($site);
            $this->assertSame('open',Finding::first()->status); $this->assertSame(1,Finding::count());
            $this->assertSame(['detected','resolved','reopened'],FindingEvent::pluck('event')->all());
            app(Inventory::class)->removeComponent($site->id,$component->id);
            $this->assertSame('resolved',Finding::first()->status); $this->scan($site);
            $this->assertSame('not_checked',$site->fresh()->last_scan_status);
            $this->assertSame('no components',$site->fresh()->last_scan_reason);
        });
    }
    public function test_ignored_findings_stay_ignored_across_upgrade_removal_and_readdition(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $component=$this->addComponent($site); $this->scan($site);
            Finding::first()->update(['status'=>'ignored','ignored_reason'=>'Accepted for test','ignored_by'=>$this->owner->id]);
            $this->addComponent($site,'2.0'); $this->scan($site);
            $this->assertSame('ignored',Finding::first()->status); $this->assertFalse(Finding::first()->affects_current_version);
            app(Inventory::class)->removeComponent($site->id,$component->id);
            $this->addComponent($site); $this->scan($site);
            $this->assertSame(1,Component::count()); $this->assertSame('ignored',Finding::first()->status);
            $this->assertTrue(Finding::first()->affects_current_version);
            app(Inventory::class)->removeAsset($site->id);
            $this->assertSame(0,Asset::count()); $this->assertSame('ignored',Finding::first()->status);
            $this->assertFalse(Finding::first()->affects_current_version);
        });
    }
    public function test_bad_versions_and_missing_catalog_never_resolve_old_findings(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $component=$this->addComponent($site); $this->scan($site);
            $this->addComponent($site,'latest'); $this->scan($site);
            $this->assertSame('unmatchable',$component->fresh()->status);
            $this->assertSame('error',$component->fresh()->check_status);
            $this->assertSame('open',Finding::first()->status); $this->assertNull(Finding::first()->affects_current_version);
            $this->addComponent($site,'2.0'); FeedSync::query()->update(['status'=>'failed']); $this->scan($site);
            $this->assertSame('error',$site->fresh()->last_scan_status);
            $this->assertSame('open',Finding::first()->status);
            $this->assertSame(['matched'=>0,'clean'=>0,'not_checked'=>1],$site->counts());
        });
    }
    public function test_uncovered_and_empty_assets_are_not_clean(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->scan($site); $this->assertSame('not_checked',$site->fresh()->last_scan_status);
            $component=$this->addComponent($site,'1.0','premium-unknown'); $this->scan($site);
            $this->assertSame('not_checked',$component->fresh()->check_status);
            $this->assertSame('partial',$site->fresh()->last_scan_status);
            $this->assertSame(['matched'=>0,'clean'=>0,'not_checked'=>1],$site->counts());
        });
    }
    public function test_each_new_model_is_scoped_and_protected_by_policy(): void
    {
        $this->catalog();
        $records=$this->scoped(function () {
            $site=$this->site(); $component=$this->addComponent($site); $this->scan($site);
            return [$site,$component,Finding::first(),FindingEvent::first()];
        });
        $outsider=User::factory()->withTwoFactor()->create();
        foreach ($records as $record) {
            $this->assertSame(0,$record::count(),'Missing tenant context must fail closed.');
            $this->scoped(function () use ($record,$outsider) {
                $this->assertNull($record::find($record->id));
                $this->assertFalse(Gate::forUser($outsider)->allows('view',$record));
            },$outsider);
            $this->scoped(fn ()=>$this->assertTrue(Gate::forUser($this->owner)->allows('view',$record->fresh()),$record::class));
        }
        $this->assertNull(app(TenantContext::class)->id());
    }
    public function test_wrong_team_parent_is_rejected_by_database(): void
    {
        $site=$this->scoped(fn ()=>$this->site()); $other=User::factory()->withTwoFactor()->create();
        $this->expectException(QueryException::class);
        $this->scoped(fn ()=>Component::create(['asset_id'=>$site->id,'ecosystem'=>'wp-plugin','name'=>'test','version'=>'1']),$other);
    }
    public function test_a_loaded_model_cannot_move_between_tenants(): void
    {
        $site=$this->scoped(fn ()=>$this->site()); $other=User::factory()->withTwoFactor()->create();
        $this->expectException(\LogicException::class);
        $this->scoped(fn ()=>$site->update(['name'=>'Stolen']),$other);
    }
    public function test_http_forms_render_and_reject_cross_team_ids(): void
    {
        $this->catalog();
        $site=$this->scoped(function () { $site=$this->site(); $this->addComponent($site); $this->scan($site); return $site; });
        $team=$this->owner->currentTeam->slug;
        $this->get("/$team/assets")->assertOk()->assertSee('Test site');
        $this->get("/$team/assets/$site->id")->assertOk()->assertSee('CVE-2020-10000')->assertSee('Exact installed version');
        $other=User::factory()->withTwoFactor()->create(); $this->actingAs($other); $otherSlug=$other->currentTeam->slug;
        $this->get("/$otherSlug/assets/$site->id")->assertNotFound();
        $this->post("/$otherSlug/assets/$site->id/scan")->assertNotFound();
        $this->get("/$team/assets")->assertForbidden();
    }
    public function test_viewer_can_read_but_cannot_change_any_inventory_endpoint(): void
    {
        $site=$this->scoped(fn ()=>$this->site());
        $viewer=User::factory()->withTwoFactor()->create();
        $this->owner->currentTeam->members()->attach($viewer,['role'=>TeamRole::Viewer->value]);
        $this->actingAs($viewer); $base='/'.$this->owner->currentTeam->slug.'/assets';
        $this->get($base)->assertOk()->assertDontSee('Add a WordPress site');
        $this->get("$base/$site->id")->assertOk();
        $this->post($base,['name'=>'Forbidden','url'=>'https://example.test'])->assertForbidden();
        $this->post("$base/import")->assertForbidden();
        $this->post("$base/$site->id/scan")->assertForbidden();
        $this->post("$base/$site->id/components")->assertForbidden();
        $this->patch("$base/$site->id/components/999")->assertForbidden();
        $this->delete("$base/$site->id/components/999")->assertForbidden();
        $this->delete("$base/$site->id")->assertForbidden();
    }
    public function test_csv_is_atomic_and_rejects_unknown_sites_and_core_aliases(): void
    {
        $this->scoped(function () {
            $site=$this->site();
            $file=tempnam(sys_get_temp_dir(),'candler-csv');
            try {
                file_put_contents($file,"case_id,asset,ecosystem,slug,version,notes\n1,Test site,wp-plugin,test-plugin,1.0,x\n2,Unknown,wp-plugin,test-other,1.0,x\n");
                try { app(Inventory::class)->importCsv($file); $this->fail('Unknown site should reject all rows'); }
                catch (ValidationException) { $this->assertSame(0,Component::count()); }
                try { app(Inventory::class)->component($site->id,['ecosystem'=>'wp-core','name'=>'alias','version'=>'1']); $this->fail('Core must be wordpress'); }
                catch (ValidationException) { $this->assertSame(0,Component::count()); }
            } finally { unlink($file); }
        });
    }
    public function test_catalog_events_queue_team_scoped_rematches_and_kev_updates(): void
    {
        $sites=[];
        foreach ([$this->owner,User::factory()->withTwoFactor()->create()] as $owner) $sites[]=$this->scoped(fn ()=>$this->site(),$owner);
        Event::dispatch(new WordPressAdvisoriesChanged(1)); Event::dispatch(new KevCatalogChanged(2,[],[]));
        Queue::assertPushed(RematchWordPress::class); Queue::assertPushed(UpdateFindingKev::class);
        (new RematchWordPress)->handle();
        foreach ($sites as $site) Queue::assertPushed(ScanAsset::class,fn ($job)=>$job->teamId===$site->team_id && $job->assetId===$site->id);
        // A forged queued team ID cannot touch an asset from another team.
        app()->call([new ScanAsset($sites[1]->team_id,$sites[0]->id),'handle']);
        $this->scoped(fn ()=>$this->assertNull($sites[0]->fresh()->last_scanned_at));
    }
    public function test_kev_flags_update_and_new_exploitation_is_recorded_once(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->addComponent($site); $this->scan($site);
            KevEntry::create(['cve_id'=>'CVE-2020-10000','date_added'=>'2026-10-28','due_date'=>'2026-11-28','known_ransomware_use'=>'Unknown','last_seen_sync_id'=>FeedSync::where('source','kev')->value('id')]);
            app()->call([new UpdateFindingKev,'handle']); app()->call([new UpdateFindingKev,'handle']);
            $this->assertTrue(Finding::first()->kev);
            $this->assertSame(1,FindingEvent::where('event','became_kev')->count());
            KevEntry::query()->delete(); app()->call([new UpdateFindingKev,'handle']); $this->assertFalse(Finding::first()->kev);
        });
    }
    public function test_shared_cves_group_without_losing_non_cve_source_records(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->addComponent($site); $this->scan($site); $first=Finding::with('advisory')->first();
            $advisory=$first->advisory->replicate(); $advisory->source='osv'; $advisory->source_id='OSV-OTHER'; $advisory->save();
            $other=$first->replicate(); $other->advisory_id=$advisory->id; $other->matched_ranges=[]; $other->save();
            $rows=app(FindingRows::class)->for(Finding::with('advisory')->get());
            $this->assertCount(1,$rows); $this->assertCount(2,$rows[0]['records']); $this->assertSame('wordfence',$rows[0]['finding']->advisory->source);
            $advisory->update(['cve_ids'=>[]]);
            $this->assertCount(2,app(FindingRows::class)->for(Finding::with('advisory')->get()));
        });
    }

    public function test_kev_discovered_during_a_pending_scan_is_not_lost(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->addComponent($site); $this->scan($site);
            $this->addComponent($site);
            KevEntry::create(['cve_id'=>'CVE-2020-10000','date_added'=>'2026-10-28','due_date'=>'2026-11-28','known_ransomware_use'=>'Unknown','last_seen_sync_id'=>FeedSync::where('source','kev')->value('id')]);
            app()->call([new UpdateFindingKev,'handle']);
            $this->assertTrue(Finding::first()->kev_alert_pending);
            $this->assertSame(0,FindingEvent::where('event','became_kev')->count());
            $this->scan($site); $this->scan($site);
            $this->assertFalse(Finding::first()->kev_alert_pending);
            $this->assertSame(1,FindingEvent::where('event','became_kev')->count());
        });
    }

    public function test_forged_component_ids_cannot_change_another_site(): void
    {
        $this->catalog();
        [$a,$b,$component]=$this->scoped(function () {
            $a=$this->site(); $b=$this->site(); return [$a,$b,$this->addComponent($b)];
        });
        $base='/'.$this->owner->currentTeam->slug.'/assets/'.$a->id;
        $this->patch("$base/components/$component->id",['version'=>'9.0'])->assertNotFound();
        $this->delete("$base/components/$component->id")->assertNotFound();
        $this->scoped(fn ()=>$this->assertSame('1.0',$component->fresh()->version));
    }

    public function test_core_and_themes_match_only_their_own_type(): void
    {
        $sync=$this->sync('wordfence'); $this->sync('kev'); $records=[];
        foreach (['plugin','theme','core'] as $type) $records[]=['id'=>$type,'title'=>$type,'software'=>[['type'=>$type,'slug'=>$type==='core'?'wordpress':'same-slug','affected_versions'=>['all'=>['from_version'=>'*','to_version'=>'*','from_inclusive'=>false,'to_inclusive'=>false]]]]];
        app(WordfenceImporter::class)->batch($records,$sync->id,now()->format('Y-m-d H:i:s'));
        $this->scoped(function () {
            $site=$this->site();
            foreach (['wp-plugin','wp-theme','wp-core'] as $type) app(Inventory::class)->component($site->id,['ecosystem'=>$type,'name'=>$type==='wp-core'?'wordpress':'same-slug','version'=>'1.0']);
            $this->scan($site); $this->assertSame(3,Finding::count());
            foreach (Finding::with(['advisory','component'])->get() as $finding) $this->assertSame('wp-'.$finding->advisory->source_id,$finding->component->ecosystem);
        });
    }

    public function test_nested_tenant_context_restores_after_an_exception(): void
    {
        $this->scoped(function () {
            $id=app(TenantContext::class)->id();
            try { app(TenantContext::class)->run(999999,fn ()=>throw new \RuntimeException('test')); } catch (\RuntimeException) {}
            $this->assertSame($id,app(TenantContext::class)->id());
        });
        $this->assertNull(app(TenantContext::class)->id());
    }

    public function test_old_failed_scan_cannot_overwrite_a_newer_completed_result(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->addComponent($site); $revision=(int)$site->fresh()->inventory_revision;
            $job=new ScanAsset($site->team_id,$site->id,$revision);
            $this->addComponent($site,'2.0'); $this->scan($site);
            $job->failed(new \RuntimeException('old error'));
            $this->assertSame('success',$site->fresh()->last_scan_status);
        });
    }

    public function test_a_resolved_richer_record_cannot_hide_an_open_match_for_the_same_cve(): void
    {
        $this->catalog();
        $this->scoped(function () {
            $site=$this->site(); $this->addComponent($site); $this->scan($site);
            $rich=Finding::with('advisory')->first();
            $advisory=$rich->advisory->replicate(); $advisory->source_id='second'; $advisory->save();
            $other=$rich->replicate(); $other->advisory_id=$advisory->id; $other->matched_ranges=[]; $other->save();
            $rich->update(['status'=>'resolved','affects_current_version'=>false]);
            $row=app(FindingRows::class)->for(Finding::with('advisory')->get())[0];
            $this->assertSame($rich->id,$row['finding']->id);
            $this->assertTrue($row['affects_current_version']);
            $this->assertSame('open',$row['status']);
        });
    }

    public function test_ignore_requires_a_reason_and_a_member_of_the_same_team(): void
    {
        $this->catalog(); $outsider=User::factory()->withTwoFactor()->create();
        $this->scoped(function () use ($outsider) {
            $site=$this->site(); $this->addComponent($site); $this->scan($site);
            foreach ([['ignored_reason'=>'','ignored_by'=>$this->owner->id],['ignored_reason'=>'Reason','ignored_by'=>$outsider->id]] as $bad) {
                try { Finding::first()->update(['status'=>'ignored']+$bad); $this->fail('Invalid ignore must fail'); }
                catch (ValidationException) { $this->assertSame('open',Finding::first()->status); }
            }
        });
    }

    public function test_real_cached_fixtures_through_http_forms_match_phase_one_exactly(): void
    {
        $wf=storage_path('app/feeds/wordfence-production.json'); $kev=storage_path('app/feeds/cisa-kev.json');
        if (!is_file($wf)||!is_file($kev)) $this->markTestSkipped('Real cached feeds are required for the Phase 4 gate.');
        $cache=new CachedFeeds;
        $records=$cache->wordfence($wf,['wp-file-manager','contact-form-7','essential-addons-for-elementor-lite'])['records'];
        $kevData=$cache->kev($kev);
        $sync=$this->sync('wordfence'); $kevSync=$this->sync('kev');
        app(WordfenceImporter::class)->batch($records,$sync->id,now()->format('Y-m-d H:i:s'));
        foreach ($kevData['entries'] as $entry) KevEntry::create(['cve_id'=>$entry['cveID'],'date_added'=>$entry['dateAdded'],'due_date'=>$entry['dueDate'],'known_ransomware_use'=>$entry['knownRansomwareCampaignUse'],'last_seen_sync_id'=>$kevSync->id]);
        $base='/'.$this->owner->currentTeam->slug.'/assets';
        foreach (['test-site-a','test-site-b','test-site-c'] as $name) $this->post($base,['name'=>$name,'url'=>'https://'.$name.'.example.test'])->assertRedirect();
        $this->post("$base/import",['csv'=>new UploadedFile(base_path('tests/Fixtures/candler-fixtures.csv'),'fixtures.csv','text/csv',null,true)])->assertRedirect()->assertSessionHas('importRows');
        $expected=json_decode(file_get_contents(base_path('tests/Fixtures/candler-expected.json')),true)['cases'];
        $csv=fopen(base_path('tests/Fixtures/candler-fixtures.csv'),'r'); $header=fgetcsv($csv,escape:''); $report=[];
        try {
            $this->scoped(function () use ($records,$kevData,$expected,$csv,$header,&$report) {
                foreach (Asset::all() as $site) $this->scan($site);
                $this->assertSame(6,Component::count());
                while (($values=fgetcsv($csv,escape:'')) !== false) {
                    $fixture=array_combine($header,$values); $case=(int)$fixture['case_id'];
                    $baseline=(new FixtureVerifier)->verify($fixture,$expected[$case-1],$records,$kevData['ids'],null);
                    if ($case>6) { $report[]=['case_id'=>$case,'status'=>'SKIPPED','reason'=>$case===7?'placeholder version':'not a WordPress component']; continue; }
                    $this->assertSame('PASS',$baseline['status']);
                    $site=Asset::where('name',$fixture['asset'])->firstOrFail();
                    $component=$site->activeComponents()->where('name',$fixture['slug'])->firstOrFail();
                    $findings=$component->findings()->with('advisory')->get();
                    $actual=$findings->mapWithKeys(fn ($f)=>[$f->advisory->source_id=>['ranges'=>$f->matched_ranges,'kev'=>$f->kev,'cve_ids'=>$f->advisory->cve_ids]])->all();
                    $wanted=collect($baseline['findings'])->mapWithKeys(fn ($f)=>[$f['record_id']=>['ranges'=>$f['ranges'],'kev'=>$f['kev'],'cve_ids'=>$f['cve_ids']]])->all();
                    ksort($actual); ksort($wanted); $this->assertSame($wanted,$actual,"Case $case full advisory/range/KEV parity");
                    $this->assertSame($baseline['component_status'],$component->check_status);
                    $report[]=['case_id'=>$case,'status'=>'PASS','advisory_count'=>count($actual),'findings'=>$actual];
                }
            });
        } finally { fclose($csv); }
        $siteId=$this->scoped(fn ()=>Asset::where('name','test-site-a')->value('id'));
        $this->get("$base/$siteId")->assertOk()->assertSee('CVE-2023-32243')->assertSee('KEV · known exploited');
        file_put_contents(storage_path('app/verify-inventory-results.json'),json_encode(['verified_at'=>now()->toIso8601String(),'method'=>'HTTP site forms, CSV upload, queued scanner, full advisory/range/CVE/KEV comparison to Phase 1','wordfence_sha256'=>hash_file('sha256',$wf),'cases'=>$report],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
}
